<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\HelpCommand as ConsoleHelpCommand;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Displays help for an SKERNEL command, or the overview of SKERNEL when no command is named.
 *
 * @internal
 */
final class HelpCommand extends ConsoleHelpCommand
{
    use ProgramUsage;

    /** Whether the Console already chose the command to describe, as it does for a command with --help */
    private bool $commandChosen = false;

    public function setCommand(Command $command): void
    {
        parent::setCommand($command);

        $this->commandChosen = true;
    }

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription('Display help for an SKERNEL command');
        $this->setHelp(<<<'HELP'
            The <info>help</info> command shows the help of a command, as the command's <info>--help</info>
            option does:

              <info>skernel help new</info>
              <info>skernel new --help</info>

            Without a command it shows the overview of SKERNEL.

            To get the help for another program to read:

              <info>skernel help new --format=json</info>
            HELP);
        // Without a default, a missing name is distinguishable from the name of this command.
        $this->getDefinition()->getArgument('command_name')->setDefault(null);
    }

    /** @throws ExceptionInterface When the command does not exist or the format is not supported */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $chosen = $this->commandChosen;
        $this->commandChosen = false;

        // The Console replaces --help without a command with input that names only its default command, list; the first
        // argument of every other input that names a command to describe is the help command.
        if ($chosen || (null !== $input->getArgument('command_name') && 'list' !== $input->getFirstArgument())) {
            return parent::execute($input, $output);
        }

        return $this->getApplication()->get('list')->run(new ArrayInput([
            '--format' => $input->getOption('format'),
            '--raw'    => $input->getOption('raw'),
        ]), $output);
    }
}
