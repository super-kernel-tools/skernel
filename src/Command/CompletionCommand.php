<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\DumpCompletionCommand;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints Symfony Console's completion script for a shell, and explains how to install it for SKERNEL.
 *
 * @internal
 */
final class CompletionCommand extends Command
{
    use ProgramUsage;

    protected function configure(): void
    {
        $command = new DumpCompletionCommand();

        $this->setName('completion');
        $this->setDescription($command->getDescription());
        $this->setDefinition($command->getDefinition());
        $this->setHelp(<<<'HELP'
            The <info>completion</info> command prints the script that completes SKERNEL's commands
            and their options in bash, zsh, and fish. A .deb or .rpm package and Homebrew
            install these scripts already, so nothing needs to be added. With the
            standalone binary in your PATH, add the line for your shell to its
            configuration file and start a new shell.

            For bash, in ~/.bashrc; the script needs the bash-completion package:

              <info>eval "$(skernel completion bash)"</info>

            For zsh, in ~/.zshrc after compinit:

              <info>eval "$(skernel completion zsh)"</info>

            For fish, in ~/.config/fish/config.fish:

              <info>eval "$(skernel completion fish)"</info>

            Or install the script as a file, and again after <info>skernel self-update</info>:

              <info>skernel completion bash | sudo tee /etc/bash_completion.d/skernel</info>
            HELP);
    }

    /** @throws ExceptionInterface When Symfony Console's command does not accept the input */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return new DumpCompletionCommand()->run(new ArrayInput([
            'shell'   => $input->getArgument('shell'),
            '--debug' => $input->getOption('debug'),
        ]), $output);
    }
}
