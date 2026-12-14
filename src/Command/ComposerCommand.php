<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Composer\ComposerLocator;
use Src\Composer\ManagedComposer;
use Src\Configuration\ConfigurationLoader;
use Src\Process\AnsiOption;
use Src\Process\Executable;
use Src\Process\PassedOnCompletion;
use Src\Project\ProjectLocator;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function getenv;
use function sprintf;

/**
 * Runs Composer in the project with the given arguments, so that a project's dependencies change without a PHP or a
 * Composer on the machine.
 *
 * It uses the Composer of the configuration file's `composer` setting, or else SKERNEL's own, which runs on a managed
 * PHP of the branch that SuperKernel requires; a Composer found in PATH runs on whatever PHP it was installed with.
 * Composer checks the PHP version but not the `ext-*` requirements, because SKERNEL builds the managed PHP of a project
 * with the extensions that its installation requires.
 */
#[AttributeCommand(name: 'composer', description: 'Run Composer in the project with SKERNEL\'s Composer and PHP')]
final class ComposerCommand extends Command implements PassesOnArguments
{
    use ProgramUsage;

    /** The extension requirements that Composer leaves to SKERNEL, unless the environment chooses its own */
    private const string IGNORED_PLATFORM_REQUIREMENTS = 'ext-*';

    public function __construct(
        private readonly ProjectLocator      $projectLocator,
        private readonly ConfigurationLoader $configurationLoader,
        private readonly ComposerLocator     $composerLocator,
        private readonly ManagedComposer     $managedComposer,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>composer</info> command runs Composer in the project, so that its dependencies
            change without a PHP or a Composer on the machine:

              <info>skernel composer install</info>
              <info>skernel composer update</info>

            Put <info>--</info> before the arguments when they include options for Composer:

              <info>skernel composer -- require monolog/monolog -W</info>

            It runs SKERNEL's own Composer, unless the <info>composer</info> setting in the project's
            skernel.json names another one.

            It does not build. After the dependencies change, run <info>skernel build</info>, or
            <info>skernel run</info>, which builds first.
            HELP);
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The Composer command and its arguments, such as require monolog/monolog; put options after --',
        );
    }

    /** Composer completes its commands, options, and packages, when it is available without being downloaded. */
    public function completePassedOn(InputInterface $input, array $words, string $current): array
    {
        try {
            $project = $this->projectLocator->find($input->getOption('working-dir'));
            $configuration = $this->configurationLoader->load($project->directory);
            $composer = null === $configuration->composer ? $this->managedComposer->installed() : [
                Executable::find($configuration->composer, 'Composer'),
            ];
        } catch (RuntimeException) {
            return [];
        }

        return null === $composer
            ? []
            : PassedOnCompletion::suggest($composer, $project->directory, 'composer', $words, $current);
    }

    /**
     * @return int The exit status of Composer
     *
     * @throws RuntimeException When the project has no composer.json, its configuration file is invalid, or Composer
     *                          cannot be provided or started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $project = $this->projectLocator->find($input->getOption('working-dir'));
        $configuration = $this->configurationLoader->load($project->directory);
        $composer = null === $configuration->composer
            ? $this->managedComposer->command($configuration->prebuilt, $errorOutput)
            : $this->composerLocator->command($configuration->composer, $configuration->prebuilt, $errorOutput);
        $environment = [];

        // A choice of ignored platform requirements in the environment replaces SKERNEL's.
        if (false === getenv('COMPOSER_IGNORE_PLATFORM_REQ') && false === getenv('COMPOSER_IGNORE_PLATFORM_REQS')) {
            $environment['COMPOSER_IGNORE_PLATFORM_REQ'] = self::IGNORED_PLATFORM_REQUIREMENTS;
        }

        // SKERNEL's own options go first, so that the given arguments, including a Composer script's own --, stay last.
        $process = new Process([
            ...$composer,
            AnsiOption::matching($output),
            ...($input->isInteractive() ? [] : [
                '--no-interaction',
            ]),
            ...$input->getArgument('arguments'),
        ], $project->directory, $environment, null, null);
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
            throw new RuntimeException(sprintf('Unable to start the Composer binary %s.', $composer[0]), 0, $exception);
        }
    }
}
