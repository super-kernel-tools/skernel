<?php

declare(strict_types=1);

namespace Src\Listener;

use Src\Command\CompleteCommand;
use Src\Command\CompletionCommand;
use Src\Command\HelpCommand;
use Src\Command\ListCommand;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ListenerInterface;
use SuperKernel\Event\BeforeApplicationStart;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputOption;

/**
 * Presents the console as SKERNEL, adds the global project-directory option, and replaces Symfony's help, list, and
 * completion commands, and the hidden _complete command, with SKERNEL's own.
 */
#[Listener]
final readonly class BeforeApplicationStartListener implements ListenerInterface
{
    public function __construct(
        private HelpCommand       $helpCommand,
        private ListCommand       $listCommand,
        private CompletionCommand $completionCommand,
        private CompleteCommand   $completeCommand,
    )
    {
    }

    public function listen(): array
    {
        return [
            BeforeApplicationStart::class,
        ];
    }

    /**
     * @psalm-param BeforeApplicationStart $event
     */
    public function process(object $event): void
    {
        $application = $event->application();

        if ($application instanceof Application) {
            $application->setName('SKERNEL');
            $definition = $application->getDefinition();
            $definition->setOptions([
                ...$definition->getOptions(),
                'help' => new InputOption(
                    'help',
                    'h',
                    InputOption::VALUE_NONE,
                    'Display help for the given command, or the overview when no command is given',
                ),
                'working-dir' => new InputOption(
                    'working-dir',
                    'd',
                    InputOption::VALUE_REQUIRED,
                    'Use the given directory as the project directory instead of the current one',
                ),
            ]);
            $application->addCommand($this->helpCommand);
            $application->addCommand($this->listCommand);
            $application->addCommand($this->completionCommand);
            $application->addCommand($this->completeCommand);
        }
    }
}
