<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Listener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Src\Command\CompleteCommand;
use Src\Command\CompletionCommand;
use Src\Command\DeclaredCommand;
use Src\Command\HelpCommand;
use Src\Command\ListCommand;
use Src\Command\UnavailableCommand;
use Src\Configuration\ConfigurationLoader;
use Src\Filesystem\Directory;
use Src\Listener\BeforeApplicationStartListener;
use Src\Project\ProjectLocator;
use Src\Run\StepRunner;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ApplicationInterface;
use SuperKernel\Event\BeforeApplicationStart;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;

use function array_filter;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

final class BeforeApplicationStartListenerTest extends TestCase
{
    private string $project;

    /** @var list<string> */
    private array $argv;

    protected function setUp(): void
    {
        $this->argv = $_SERVER['argv'];
        $this->project = sys_get_temp_dir() . '/skernel-listener-' . uniqid();
        self::assertTrue(mkdir($this->project));
        self::assertNotFalse(file_put_contents($this->project . '/composer.json', '{"name": "acme/billing"}'));
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;
        Directory::remove($this->project);
    }

    public function testDeclaresTheStartupEvent(): void
    {
        $attributes = new ReflectionClass(BeforeApplicationStartListener::class)->getAttributes(Listener::class);

        self::assertCount(1, $attributes);
        self::assertSame([
            BeforeApplicationStart::class,
        ], $this->listener()->listen());
    }

    public function testPresentsTheConsoleAsSKERNELWithItsOwnHelpListAndCompletionCommands(): void
    {
        $helpCommand = new HelpCommand();
        $listCommand = new ListCommand();
        $completionCommand = new CompletionCommand();
        $completeCommand = new CompleteCommand();
        $application = $this->application();
        $_SERVER['argv'] = [
            'skernel',
            'build',
        ];
        $listener = new BeforeApplicationStartListener(
            $helpCommand,
            $listCommand,
            $completionCommand,
            $completeCommand,
            new ProjectLocator(),
            new ConfigurationLoader(),
            new StepRunner(),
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

    /** @param list<string> $arguments */
    #[DataProvider('readingCommands')]
    public function testAddsTheDeclaredCommandsWhenTheTypedNameMayBeOne(array $arguments): void
    {
        $this->declare('{"commands": {"lint": "exec php-cs-fixer -- check", "start": "run swoole:start"}}');
        $application = $this->process($arguments);

        self::assertInstanceOf(DeclaredCommand::class, $application->get('lint'));
        self::assertFalse($application->has('start'), 'start is a built-in command that runs the declared steps');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function readingCommands(): iterable
    {
        yield 'the declared name' => [
            [
                'lint',
            ],
        ];
        yield 'an abbreviation' => [
            [
                'li',
            ],
        ];
        yield 'list' => [
            [
                'list',
            ],
        ];
        yield 'no command' => [
            [],
        ];
        yield 'help for it' => [
            [
                'help',
                'lint',
            ],
        ];
    }

    /** @param list<string> $arguments */
    #[DataProvider('notReadingCommands')]
    public function testNeverReadsTheConfigurationForACompletionOrABuiltInCommand(array $arguments): void
    {
        $this->declare('{"commands": "not an object"}');
        $application = $this->process($arguments);

        self::assertFalse($application->has('lint'));
        self::assertSame([], array_filter(
            $application->all(),
            static fn(Command $command): bool => $command instanceof UnavailableCommand,
        ));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function notReadingCommands(): iterable
    {
        yield 'a completion' => [
            [
                '_complete',
                '--no-interaction',
                '-sbash',
                '-c1',
                '-iskernel',
            ],
        ];
        yield 'new' => [
            [
                'new',
                'my-app',
            ],
        ];
        yield 'self-update' => [
            [
                'self-update',
            ],
        ];
    }

    public function testReportsAnUnreadableConfigurationForAnUnknownName(): void
    {
        $this->declare('{"commands": {"lint": {"watch": true}}}');
        $application = $this->process([
            'lint',
        ]);

        self::assertInstanceOf(UnavailableCommand::class, $application->get('lint'));
    }

    public function testAddsNothingOutsideAProject(): void
    {
        $application = $this->process([
            'lint',
        ], $this->project . '/missing');

        self::assertFalse($application->has('lint'));
    }

    public function testIgnoresApplicationsWithoutSymfonyConsoleSupport(): void
    {
        $application = $this->createMock(ApplicationInterface::class);
        $application->expects(self::never())->method('run');

        $this->listener()->process(new BeforeApplicationStart($application));
    }

    private function declare(string $contents): void
    {
        self::assertNotFalse(file_put_contents($this->project . '/skernel.json.dist', $contents));
    }

    /** @param list<string> $arguments The words after the program's name and the project-directory option */
    private function process(array $arguments, ?string $directory = null): Application
    {
        $application = $this->application();
        $_SERVER['argv'] = [
            'skernel',
            '-d',
            $directory ?? $this->project,
            ...$arguments,
        ];
        $this->listener()->process(new BeforeApplicationStart($application));

        return $application;
    }

    private function application(): Application
    {
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setName('super-kernel/skernel');
        $application->addCommand(new Command('build'));
        $application->addCommand(new Command('new'));
        $application->addCommand(new Command('self-update'));

        return $application;
    }

    private function listener(): BeforeApplicationStartListener
    {
        return new BeforeApplicationStartListener(
            new HelpCommand(),
            new ListCommand(),
            new CompletionCommand(),
            new CompleteCommand(),
            new ProjectLocator(),
            new ConfigurationLoader(),
            new StepRunner(),
        );
    }
}
