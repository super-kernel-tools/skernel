<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Listener;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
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
        $listener = new BeforeApplicationStartListener(new HelpCommand(), new ListCommand(), new CompletionCommand());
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
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setName('super-kernel/skernel');
        $listener = new BeforeApplicationStartListener($helpCommand, $listCommand, $completionCommand);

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
    }

    public function testIgnoresApplicationsWithoutSymfonyConsoleSupport(): void
    {
        $application = $this->createMock(ApplicationInterface::class);
        $application->expects(self::never())->method('run');

        new BeforeApplicationStartListener(new HelpCommand(), new ListCommand(), new CompletionCommand())
            ->process(new BeforeApplicationStart($application));
    }
}
