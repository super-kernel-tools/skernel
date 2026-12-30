<?php

declare(strict_types=1);

namespace Src\Command;

use SuperKernel\Command\Attribute\Command as AttributeCommand;

/**
 * Tests the project with the steps that its configuration file declares for test.
 *
 * @internal
 */
#[AttributeCommand(name: 'test', description: 'Test the project with the steps that its skernel.json declares')]
final class TestCommand extends LifecycleCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->setHelp(<<<'HELP'
            The <info>test</info> command tests the project with the steps that its skernel.json
            declares for test, as in a project created with skernel new:

              <info>skernel test</info>

            A declaration such as this one builds the project and runs PHPUnit on its
            managed PHP:

              <info>{"commands": {"test": ["build", "exec phpunit"]}}</info>

            Arguments after the command go to its last step:

              <info>skernel test -- --filter=Route</info>
            HELP);
    }

    protected function example(): string
    {
        return '["build", "exec phpunit"]';
    }
}
