<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Configuration\ConfigurationLoader;
use Src\Contract\PassesOnArgumentsInterface;
use Src\Process\ProcessRunner;
use Src\Project\ProjectLocator;
use Src\Toolchain\ManagedPhp;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function sprintf;
use function stream_isatty;

use const STDIN;

/**
 * Runs the project's managed PHP with the given arguments, so that a script or a line of code runs on the PHP that
 * the project is built with, with its extensions and settings, and without a PHP on the machine.
 *
 * @internal
 */
#[AttributeCommand(name: 'php', description: 'Run the project\'s managed PHP with the given arguments')]
final class PhpCommand extends Command implements PassesOnArgumentsInterface
{
    use ProgramUsage;
    use SignalStop;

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
            The <info>php</info> command runs the project's managed PHP with the arguments, in the
            project directory and with the PHP settings of the project's skernel.json:

              <info>skernel php bin/import.php users.csv</info>

            Put <info>--</info> before the arguments when they include options for PHP:

              <info>skernel php -- -r 'echo PHP_VERSION, PHP_EOL;'</info>
              <info>skernel php -- -m</info>

            PHP reads what is piped or redirected into SKERNEL:

              <info>skernel php < bin/import.php</info>

            It does not build. The project's commands use it in their steps, as in its
            skernel.json:

              <info>{"commands": {"import": "php bin/import.php"}}</info>
            HELP);
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of PHP, such as a script and its own arguments; put options after --',
        );
    }

    /**
     * @return int The exit status of PHP
     *
     * @throws RuntimeException When the project or its configuration is invalid, or the managed PHP cannot be provided
     *                          or started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $project = $this->projectLocator->locate($input->getOption('working-dir'));
        $configuration = $this->configurationLoader->load($project->directory);
        $runtime = $this->managedPhp->runtime($project, $configuration->php, $configuration->prebuilt, $errorOutput);
        $process = new Process([
            ...$runtime->command($configuration->ini),
            ...$input->getArgument('arguments'),
        ], $project->directory, null, null, null);
        $forward = null;
        // PHP has to read a script or data that is piped or redirected into SKERNEL, which the terminal would replace.
        $redirected = !stream_isatty(STDIN);

        if (!$redirected && Process::isTtySupported()) {
            $process->setTty(true);
        } else {
            if ($redirected) {
                $process->setInput(STDIN);
            }

            $forward = static function (string $type, string $buffer) use ($output, $errorOutput): void {
                (Process::ERR === $type ? $errorOutput : $output)->write($buffer, false, OutputInterface::OUTPUT_RAW);
            };
        }

        return ProcessRunner::wait($process, $forward, sprintf('the PHP binary %s', $runtime->php));
    }
}
