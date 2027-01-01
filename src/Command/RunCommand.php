<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Contract\PassesOnArgumentsInterface;
use Src\Run\ProjectRunner;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the project and runs it from source with its managed PHP, with the arguments of its application.
 *
 * @internal
 */
#[AttributeCommand(name: 'run', description: 'Build the project and run it with the arguments of its application')]
final class RunCommand extends Command implements PassesOnArgumentsInterface
{
    use ProgramUsage;
    use SignalStop;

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
            to the application, as they go to a packaged one, for example to run one of its
            commands:

              <info>skernel run app:import</info>

            Put <info>--</info> before the arguments when they include options for the application:

              <info>skernel run -- list --raw</info>

            Press Ctrl+C to stop the application. The project starts with <info>skernel start</info>,
            whose steps its skernel.json declares, and which can restart it on changes.
            HELP);
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of the application, such as app:import; put options after --',
        );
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
            $runtime->command($configuration->ini),
            $composer,
            $input->getArgument('arguments'),
            $configuration->build,
            (string) $this->getApplication()?->getVersion(),
            $output,
            $errorOutput,
        );
    }
}
