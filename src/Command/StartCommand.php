<?php

declare(strict_types=1);

namespace Src\Command;

use SuperKernel\Command\Attribute\Command as AttributeCommand;

/**
 * Starts the project with the steps that its configuration file declares for start, and restarts it on changes when
 * the declaration watches.
 *
 * @internal
 */
#[AttributeCommand(name: 'start', description: 'Start the project with the steps that its skernel.json declares')]
final class StartCommand extends LifecycleCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->setHelp(<<<'HELP'
            The <info>start</info> command starts the project with the steps that its skernel.json
            declares for start, as in a project created with skernel new:

              <info>skernel start</info>

            A declaration such as this one builds the project and starts its Swoole server,
            and starts over whenever a watched file changes:

              <info>{"commands": {"start": {"steps": "run swoole:start", "watch": true}}}</info>

            Arguments after the command go to its last step. Press Ctrl+C to stop the
            project.
            HELP);
    }

    protected function example(): string
    {
        return '"run swoole:start"';
    }
}
