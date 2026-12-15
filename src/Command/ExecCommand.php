<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Configuration\ConfigurationLoader;
use Src\Project\JsonFile;
use Src\Project\Project;
use Src\Project\ProjectLocator;
use Src\Toolchain\ManagedPhp;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_values;
use function fclose;
use function fgets;
use function fopen;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function preg_match;
use function scandir;
use function sort;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;

/**
 * Runs a PHP program that the project's dependencies install in Composer's bin directory, such as PHPUnit, on the
 * project's managed PHP, so that it has the extensions that the project's dependencies require.
 */
#[AttributeCommand(name: 'exec', description: 'Run a program of the project\'s dependencies on the managed PHP')]
final class ExecCommand extends Command implements PassesOnArguments
{
    use ProgramUsage;

    public function __construct(
        private readonly ProjectLocator      $projectLocator,
        private readonly ConfigurationLoader $configurationLoader,
        private readonly ManagedPhp          $managedPhp,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>exec</info> command runs a program that the project's dependencies install in
            Composer's bin directory, such as PHPUnit, on the project's managed PHP:

              <info>skernel exec phpunit</info>

            Put <info>--</info> before the arguments when they include options for the program:

              <info>skernel exec phpunit -- --filter=Route</info>

            It does not build. The project's commands use it in their steps, as in its
            skernel.json:

              <info>{"commands": {"test": ["build", "exec phpunit"]}}</info>
            HELP);
        $this->addArgument(
            'program',
            InputArgument::REQUIRED,
            'The name of the program in Composer\'s bin directory, such as phpunit',
        );
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of the program; put options after --',
        );
    }

    /**
     * @return int The exit status of the program
     *
     * @throws RuntimeException When the project or its configuration is invalid, the program is not a PHP program of
     *                          its bin directory, or the managed PHP cannot be provided or started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $project = $this->projectLocator->locate($input->getOption('working-dir'));
        $program = $this->program($project, (string) $input->getArgument('program'));
        $configuration = $this->configurationLoader->load($project->directory);
        $runtime = $this->managedPhp->runtime($project, $configuration->php, $configuration->prebuilt, $errorOutput);
        $process = new Process([
            $runtime->php,
            $program,
            ...$input->getArgument('arguments'),
        ], $project->directory, null, null, null);
        $forward = null;

        if (Process::isTtySupported()) {
            $process->setTty(true);
        } else {
            $forward = static function (string $type, string $buffer) use ($output, $errorOutput): void {
                (Process::ERR === $type ? $errorOutput : $output)->write($buffer, false, OutputInterface::OUTPUT_RAW);
            };
        }

        try {
            return $process->run($forward);
        } catch (ProcessStartFailedException $exception) {
            throw new RuntimeException(sprintf('Unable to start the PHP binary %s.', $runtime->php), 0, $exception);
        }
    }

    /**
     * Finds a PHP program in the project's Composer bin directory.
     *
     * @throws RuntimeException When the name is not a file name, the program is not installed, or it is not PHP
     */
    private function program(Project $project, string $name): string
    {
        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            throw new RuntimeException(sprintf(
                'The program %s is not a name of Composer\'s bin directory, such as phpunit.',
                $name,
            ));
        }

        $directory = $this->binDirectory($project);
        $program = $directory . '/' . $name;

        if (!is_file($program)) {
            $programs = is_dir($directory) ? array_values(array_filter(
                scandir($directory) ?: [],
                static fn(string $file): bool => !str_starts_with($file, '.') && is_file($directory . '/' . $file),
            )) : [];
            sort($programs);

            throw new RuntimeException([] === $programs
                ? sprintf('The project has no programs in %s; run skernel composer install first.', $directory)
                : sprintf(
                    'The project has no program %s in %s; it has %s.',
                    $name,
                    $directory,
                    implode(', ', $programs),
                ));
        }

        $handle = fopen($program, 'r');
        $line = false === $handle ? false : fgets($handle);

        if (false !== $handle) {
            fclose($handle);
        }

        // Composer's proxy of a PHP program, and the program itself, run on PHP; any other interpreter is not managed.
        if (is_string($line) && str_starts_with($line, '#!') && !str_contains($line, 'php')) {
            throw new RuntimeException(sprintf(
                '%s is not a PHP program; exec runs the PHP programs of the project\'s dependencies on its managed PHP.',
                $name,
            ));
        }

        return $program;
    }

    /** The project's Composer bin directory: its `config.bin-dir`, by default the bin directory of its vendor one */
    private function binDirectory(Project $project): string
    {
        $manifest = JsonFile::decode($project->directory . '/composer.json');
        $configured = is_array($manifest) && is_array($manifest['config'] ?? null)
            ? $manifest['config']['bin-dir'] ?? null
            : null;
        $directory = is_string($configured) && '' !== $configured
            ? str_replace('{$vendor-dir}', $project->vendorDirectory, $configured)
            : $project->vendorDirectory . '/bin';

        return str_starts_with($directory, '/') ? $directory : $project->directory . '/' . $directory;
    }
}
