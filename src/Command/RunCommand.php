<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Run\ProjectRunner;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds and runs the project from source with its managed PHP, and when the project's configuration file enables
 * watching, rebuilds and restarts it whenever a watched file changes.
 */
#[AttributeCommand(name: 'run', description: 'Build and run the project, and restart it on changes when it watches')]
final class RunCommand extends Command implements PassesOnArguments
{
    use ProgramUsage;

    public function __construct(
        private readonly ProjectRuntime $projectRuntime,
        private readonly ProjectRunner  $projectRunner,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>run</info> command builds the project and runs it from source. The arguments go
            to the application, for example to start its Swoole server:

              <info>skernel run swoole:start</info>

            Put <info>--</info> before the arguments when they include options for the application:

              <info>skernel run -- list --raw</info>

            Press Ctrl+C to stop the application. To restart it whenever a file changes,
            turn watching on in the project's skernel.json:

              <info>{"run": {"watch": true}}</info>
            HELP);
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of the application, such as swoole:start; put options after --',
        );
    }

    /**
     * The application completes its commands and their options, when the project is installed and built and its
     * managed PHP is installed.
     */
    public function completePassedOn(InputInterface $input, array $words, string $current): array
    {
        try {
            [$project, $runtime] = $this->projectRuntime->installed($input);
        } catch (RuntimeException) {
            return [];
        }

        return null === $runtime ? [] : $this->projectRunner->complete($project, $runtime->php, $words, $current);
    }

    /**
     * @return int The exit status of the application
     *
     * @throws RuntimeException When the project or its configuration is invalid, its managed PHP or Composer cannot be
     *                          provided, or the application cannot be built or started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        [$project, $configuration, $runtime, $composer] = $this->projectRuntime->resolve($input, $errorOutput);

        return $this->projectRunner->run(
            $project,
            $runtime->php,
            $composer,
            $input->getArgument('arguments'),
            $configuration->run,
            (string) $this->getApplication()?->getVersion(),
            $output,
            $errorOutput,
        );
    }
}
