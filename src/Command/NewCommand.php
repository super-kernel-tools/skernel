<?php

declare(strict_types=1);

namespace Src\Command;

use FilesystemIterator;
use Src\Composer\ComposerLocator;
use Src\Process\AnsiOption;
use Src\Process\ProcessRunner;
use Src\Project\AbsolutePath;
use Src\Toolchain\TrustedCertificates;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function file_exists;
use function getcwd;
use function is_dir;
use function iterator_count;
use function sprintf;

/**
 * Creates a project from the SuperKernel skeleton with Composer.
 *
 * A released SKERNEL creates the skeleton at exactly its own version; one without a version, such as SKERNEL run from
 * source, creates it from the development line. Platform requirements are not checked against the PHP that runs
 * Composer, because the project runs on its managed PHP, which `build`, `run`, and `package` provide later.
 *
 * On an interactive console Composer runs on the terminal, so that the skeleton can ask whether to add a bootstrap
 * entry; otherwise Composer runs without interaction and the skeleton takes its default, no entry.
 *
 * @internal
 */
#[AttributeCommand(name: 'new', description: 'Create a project from the SuperKernel skeleton')]
final class NewCommand extends Command
{
    use ProgramUsage;
    use SignalStop;

    private const string SKELETON = 'super-kernel/skeleton';

    public function __construct(private readonly ComposerLocator $composerLocator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>new</info> command creates a project from the SuperKernel skeleton:

              <info>skernel new my-app</info>

            The directory is relative to the current directory, or to the one that
            <info>-d</info> names, and must be new or empty. The machine needs no PHP or
            Composer: SKERNEL uses the first working Composer 2 on PHP 8.4 or later it
            finds, or else its own. To choose the Composer binary yourself:

              <info>skernel new my-app --composer=/usr/local/bin/composer</info>

            The skeleton asks whether to add a bootstrap entry script. A project built and
            started with SKERNEL needs none, because SKERNEL writes its entry itself; with
            <info>--no-interaction</info> the answer is no.

            Then start the project. As the skeleton declares <info>start</info>, it builds
            the project, starts its server, and starts over whenever a watched file
            changes:

              <info>cd my-app</info>
              <info>skernel start</info>
            HELP);
        $this->addArgument('directory', InputArgument::REQUIRED, 'The directory of the new project');
        $this->addOption(
            'composer',
            null,
            InputOption::VALUE_REQUIRED,
            "The Composer binary that creates the project, by default a working Composer 2 or else SKERNEL's own",
        );
    }

    /**
     * @throws RuntimeException When the directory is in use, Composer cannot be provided or started, or it fails, for a
     *                          released SKERNEL also when the skeleton of its version does not exist
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $current = (string) getcwd();
        $base = AbsolutePath::resolve($input->getOption('working-dir') ?? $current, $current);
        $directory = AbsolutePath::resolve($input->getArgument('directory'), $base);

        if (
            file_exists($directory)
            && (!is_dir($directory) || 0 < iterator_count(new FilesystemIterator($directory)))
        ) {
            throw new RuntimeException(sprintf('The directory %s already exists and is not empty.', $directory));
        }

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $version = (string) $this->getApplication()?->getVersion();
        $released = '' !== $version && 'UNKNOWN' !== $version;
        // No project exists yet whose configuration file could ask for a local build of SKERNEL's own Composer's PHP.
        $process = new Process([
            ...$this->composerLocator->command($input->getOption('composer'), true, $errorOutput),
            'create-project',
            self::SKELETON,
            $directory,
            $released ? $version : '--stability=dev',
            ...($input->isInteractive() ? [] : [
                '--no-interaction',
            ]),
            '--no-progress',
            '--ignore-platform-reqs',
            AnsiOption::matching($errorOutput),
        ], $current, TrustedCertificates::resolve()->environment(), null, null);
        $forward = null;

        if (Process::isTtySupported()) {
            $process->setTty(true);
        } else {
            $forward = static function (string $type, string $buffer) use ($errorOutput): void {
                $errorOutput->write($buffer, false, OutputInterface::OUTPUT_RAW);
            };
        }

        $status = ProcessRunner::wait($process, $forward, 'Composer');

        if (0 !== $status) {
            $message = sprintf('Creating the project failed with exit status %d.', $status);

            throw new RuntimeException($released ? sprintf(
                '%s This SKERNEL creates %s %s; if Composer could not find that version, run skernel self-update'
                . ' and create the project again.',
                $message,
                self::SKELETON,
                $version,
            ) : $message);
        }

        $output->writeln(sprintf('<info>Project created in %s.</info>', OutputFormatter::escape($directory)));

        return self::SUCCESS;
    }
}
