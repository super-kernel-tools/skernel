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
use function is_link;
use function sprintf;

/**
 * Removes what `build` and `package` write by default: the `target/` directory and the build artifacts.
 *
 * @internal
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

            A package that the <info>package.output</info> setting put elsewhere stays,
            and so does a link in place of either, with what it points to. The next
            <info>skernel build</info> or <info>skernel run</info> generates the build
            artifacts again.
            HELP);
    }

    /** @throws RuntimeException When the project is invalid or a directory cannot be removed */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = $this->projectLocator->find($input->getOption('working-dir'));
        $found = false;

        foreach ([
            $project->directory . '/target',
            $project->vendorDirectory . '/.cache',
        ] as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $found = true;

            // A link is the developer's own arrangement; removing it or what it points to would change more than
            // the project's build output.
            if (is_link($directory)) {
                $output->writeln(sprintf(
                    '<comment>Left %s, a link, in place.</comment>',
                    OutputFormatter::escape($directory),
                ));

                continue;
            }

            Directory::remove($directory);
            $output->writeln(sprintf('<info>Removed %s.</info>', OutputFormatter::escape($directory)));
        }

        if (!$found) {
            $output->writeln('<info>Nothing to clean.</info>');
        }

        return self::SUCCESS;
    }
}
