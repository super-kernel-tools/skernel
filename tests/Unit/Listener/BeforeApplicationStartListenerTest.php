<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Listener;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Src\Command\CompleteCommand;
use Src\Command\CompletionCommand;
use Src\Command\HelpCommand;
use Src\Command\ListCommand;
use Src\Listener\BeforeApplicationStartListener;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ApplicationInterface;
use SuperKernel\Event\BeforeApplicationStart;
use Symfony\Component\Console\Application;

final class BeforeApplicationStartListenerTest extends TestCase
{
    public function testDeclaresTheStartupEvent(): void
    {
        $listener = new BeforeApplicationStartListener(
            new HelpCommand(),
            new ListCommand(),
            new CompletionCommand(),
            new CompleteCommand(),
        );
        $attributes = new ReflectionClass(BeforeApplicationStartListener::class)->getAttributes(Listener::class);

        self::assertCount(1, $attributes);
        self::assertSame([
            BeforeApplicationStart::class,
        ], $listener->listen());
    }

    public function testPresentsTheConsoleAsSKERNELWithItsOwnHelpListAndCompletionCommands(): void
    {
        $helpCommand = new HelpCommand();
        $listCommand = new ListCommand();
        $completionCommand = new CompletionCommand();
        $completeCommand = new CompleteCommand();
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setName('super-kernel/skernel');
        $listener = new BeforeApplicationStartListener(
            $helpCommand,
            $listCommand,
            $completionCommand,
            $completeCommand,
        );

        $listener->process(new BeforeApplicationStart($application));

        $workingDirectory = $application->getDefinition()->getOption('working-dir');

        self::assertSame('SKERNEL', $application->getName());
        self::assertSame('d', $workingDirectory->getShortcut());
        self::assertTrue($workingDirectory->isValueRequired());
        self::assertSame(
            'Display help for the given command, or the overview when no command is given',
            $application->getDefinition()->getOptionForShortcut('h')->getDescription(),
        );
        self::assertSame($helpCommand, $application->get('help'));
        self::assertSame($listCommand, $application->get('list'));
        self::assertSame($completionCommand, $application->get('completion'));
        self::assertSame($completeCommand, $application->get('_complete'));
    }

    public function testIgnoresApplicationsWithoutSymfonyConsoleSupport(): void
    {
        $application = $this->createMock(ApplicationInterface::class);
        $application->expects(self::never())->method('run');

        new BeforeApplicationStartListener(
            new HelpCommand(),
            new ListCommand(),
            new CompletionCommand(),
            new CompleteCommand(),
        )
            ->process(new BeforeApplicationStart($application));
    }
}
