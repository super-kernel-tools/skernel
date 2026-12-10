<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Filesystem\Directory;
use Src\Project\ProjectLocator;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function is_dir;
use function sprintf;

/**
 * Removes what `build` and `package` write by default: the `target/` directory and the build artifacts.
 */
#[AttributeCommand(name: 'clean', description: "Remove the project's build output and build artifacts")]
final class CleanCommand extends Command
{
    use ProgramUsage;

    public function __construct(private readonly ProjectLocator $projectLocator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>clean</info> command removes the project's target/ directory and its build
            artifacts:

              <info>skernel clean</info>

            A package that the <info>package.output</info> setting put elsewhere stays. The next
            <info>skernel build</info> or <info>skernel run</info> generates the build artifacts again.
            HELP);
    }

    /** @throws RuntimeException When the project is invalid or a directory cannot be removed */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = $this->projectLocator->find($input->getOption('working-dir'));
        $removed = false;

        foreach ([
            $project->directory . '/target',
            $project->vendorDirectory . '/.cache',
        ] as $directory) {
            if (is_dir($directory)) {
                Directory::remove($directory);
                $output->writeln(sprintf('<info>Removed %s.</info>', OutputFormatter::escape($directory)));
                $removed = true;
            }
        }

        if (!$removed) {
            $output->writeln('<info>Nothing to clean.</info>');
        }

        return self::SUCCESS;
    }
}
