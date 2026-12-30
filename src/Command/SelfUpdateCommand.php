<?php

declare(strict_types=1);

namespace Src\Command;

use Phar;
use Src\Update\Exception\PackagedBinaryException;
use Src\Update\SelfUpdater;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * Replaces a standalone SKERNEL with the binary of the latest GitHub Release.
 *
 * @internal
 */
#[AttributeCommand(name: 'self-update', description: 'Replace SKERNEL with the binary of the latest GitHub Release')]
final class SelfUpdateCommand extends Command
{
    use ProgramUsage;

    public function __construct(private readonly SelfUpdater $selfUpdater)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>self-update</info> command replaces this SKERNEL with the latest release:

              <info>skernel self-update</info>

            The download is verified against the SHA-256 digest that GitHub reports for
            it. When SKERNEL already has that version, nothing is downloaded.

            A SKERNEL installed from its .deb or .rpm package, or with Homebrew, is upgraded
            with that package manager instead: self-update replaces nothing and says how.

            SKERNEL run from source is updated with Git instead.
            HELP);
    }

    /**
     * @throws RuntimeException When SKERNEL runs from source, the latest release has no verified binary for this
     *                          platform, or the binary cannot be replaced
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $binary = Phar::running(false);

        if ('' === $binary) {
            throw new RuntimeException('SKERNEL is running from source; update it with Git instead.');
        }

        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $tag = $this->selfUpdater->update($binary, (string) $this->getApplication()?->getVersion(), $errorOutput);
        } catch (PackagedBinaryException $exception) {
            // An error block wraps at the terminal's width and would cut the commands in two.
            $errorOutput->writeln('<error>' . OutputFormatter::escape($exception->summary) . '</error>');

            foreach ($exception->commands as $command) {
                $errorOutput->writeln('  ' . OutputFormatter::escape($command));
            }

            return self::FAILURE;
        }

        if (null === $tag) {
            $output->writeln('<info>SKERNEL is up to date.</info>');

            return self::SUCCESS;
        }

        $output->writeln(sprintf('<info>SKERNEL updated to %s.</info>', OutputFormatter::escape($tag)));

        // The PHAR of this process has been replaced, so loading one more class from it would read the wrong bytes.
        exit(self::SUCCESS);
    }
}
