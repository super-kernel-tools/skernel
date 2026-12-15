<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\ListCommand as ConsoleListCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\DescriptorHelper;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function ksort;
use function max;
use function sprintf;
use function str_pad;
use function strlen;

/**
 * Lists SKERNEL commands, in plain text as the overview that opens with the SKERNEL logo.
 *
 * The overview is SKERNEL's own, because Symfony's does not name the program in its usage.
 */
final class ListCommand extends ConsoleListCommand
{
    use ProgramUsage;

    private const string LOGO = <<<'LOGO'
           _____ __ __ __________  _   __________
          / ___// //_// ____/ __ \/ | / / ____/ /
          \__ \/ ,<  / __/ / /_/ /  |/ / __/ / /
         ___/ / /| |/ /___/ _, _/ /|  / /___/ /___
        /____/_/ |_/_____/_/ |_/_/ |_/_____/_____/
        LOGO;

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription('List SKERNEL commands');
        $this->setHelp(<<<'HELP'
            The <info>list</info> command shows the overview of SKERNEL with its options and commands:

              <info>skernel list</info>

            To list the commands for another program to read:

              <info>skernel list --raw</info>
              <info>skernel list --format=json</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('txt' !== $input->getOption('format')
            || $input->getOption('raw')
            || null !== $input->getArgument('namespace')) {
            return parent::execute($input, $output);
        }

        $application = $this->getApplication();
        $commands = array_filter($application->all(), static fn(Command $command): bool => !$command->isHidden());
        ksort($commands);
        $width = max(array_map(strlen(...), array_keys($commands)));

        $output->writeln(self::LOGO, OutputInterface::OUTPUT_RAW);
        $output->writeln([
            $application->getHelp(),
            '',
            '<comment>Usage:</comment>',
            '  skernel \<command> [options] [arguments]',
            '',
        ]);
        new DescriptorHelper()->describe($output, new InputDefinition($application->getDefinition()->getOptions()));
        $output->writeln([
            '',
            '',
            '<comment>Available commands:</comment>',
        ]);

        $declared = array_filter($commands, static fn(Command $command): bool => $command instanceof DeclaredCommand);

        foreach (array_diff_key($commands, $declared) as $name => $command) {
            $output->writeln(sprintf('  <info>%s</info>  %s', str_pad($name, $width), $command->getDescription()));
        }

        if ([] !== $declared) {
            $output->writeln([
                '',
                '<comment>Project commands:</comment>',
            ]);

            foreach ($declared as $name => $command) {
                $output->writeln(sprintf(
                    '  <info>%s</info>  %s',
                    str_pad($name, $width),
                    OutputFormatter::escape($command->getDescription()),
                ));
            }
        }

        $output->writeln([
            '',
            'Run <info>skernel \<command> --help</info> to read more about a command.',
        ]);

        return self::SUCCESS;
    }
}
