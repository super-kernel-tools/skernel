<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Build\ProjectBuilder;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * Regenerates the project's Composer autoloader and generates its build artifacts with its managed PHP; the
 * application loads them at start.
 *
 * The PHP version and the Composer come from the project's configuration file.
 *
 * @internal
 */
#[AttributeCommand(name: 'build', description: 'Generate the build artifacts that the project loads at start')]
final class BuildCommand extends Command
{
    use ProgramUsage;
    use SignalStop;

    public function __construct(
        private readonly ProjectRuntime $projectRuntime,
        private readonly ProjectBuilder $projectBuilder,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>build</info> command regenerates the project's Composer autoloader and
            generates the build artifacts that the application loads at start:

              <info>skernel build</info>

            An application that stops with a message naming <info>skernel build</info> needs
            it, such as after its dependencies changed. <info>skernel run</info> and
            <info>skernel package</info> build on their own.

            The project's dependencies must be installed:

              <info>skernel composer install</info>

            To build the project in another directory:

              <info>skernel build -d ../my-app</info>
            HELP);
    }

    /**
     * @throws RuntimeException When the project or its configuration is invalid, its managed PHP or Composer cannot be
     *                          provided, the project's build protocol differs, or the build cannot start or fails
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        [$project, $configuration, $runtime, $composer] = $this->projectRuntime->resolve($input, $errorOutput);
        $this->projectBuilder->build(
            $project,
            $runtime->command($configuration->ini),
            $composer,
            $configuration->build,
            (string) $this->getApplication()?->getVersion(),
            $errorOutput,
        );
        $output->writeln(sprintf(
            '<info>Build artifacts written to %s/.cache.</info>',
            OutputFormatter::escape($project->vendorDirectory),
        ));

        return self::SUCCESS;
    }
}
