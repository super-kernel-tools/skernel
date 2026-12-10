<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Command;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Command\HelpCommand;
use Src\Command\ListCommand;
use SuperKernel\Contract\ApplicationInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

final class HelpCommandTest extends TestCase
{
    /** @return iterable<string, array{array<string, string|bool>}> */
    public static function listingsOfTheHelpCommand(): iterable
    {
        yield 'plain text' => [
            [],
        ];
        yield 'raw' => [
            [
                '--raw' => true,
            ],
        ];
        yield 'JSON' => [
            [
                '--format' => 'json',
            ],
        ];
    }

    /** @return iterable<string, array{array<string, string|bool>, string}> */
    public static function describedCommands(): iterable
    {
        yield 'named command' => [
            [
                'command'      => 'help',
                'command_name' => 'list',
            ],
            'List SKERNEL commands',
        ];
        yield 'help itself' => [
            [
                'command'      => 'help',
                'command_name' => 'help',
            ],
            'Display help for an SKERNEL command',
        ];
        yield 'command with --help' => [
            [
                'command' => 'list',
                '--help'  => true,
            ],
            'List SKERNEL commands',
        ];
        yield 'help with --help' => [
            [
                'command' => 'help',
                '--help'  => true,
            ],
            'Display help for an SKERNEL command',
        ];
    }

    public function testDescribesItselfAsSKERNELHelp(): void
    {
        $command = new HelpCommand();

        self::assertSame('help', $command->getName());
        self::assertSame('Display help for an SKERNEL command', $command->getDescription());
    }

    /**
     * @param array<string, string|bool> $input
     *
     * @throws Exception If Console command initialization or execution fails
     */
    #[DataProvider('describedCommands')]
    public function testDisplaysHelpForTheGivenCommand(array $input, string $description): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->run($input));
        self::assertStringStartsWith("Description:\n  " . $description . "\n", $tester->getDisplay(true));
    }

    /**
     * @param array<string, string|bool> $options
     *
     * @throws Exception If Console command initialization or execution fails
     */
    #[DataProvider('listingsOfTheHelpCommand')]
    public function testDisplaysTheOverviewWithoutACommand(array $options): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->run([
            'command' => 'list',
            ...$options,
        ]));
        $overview = $tester->getDisplay(true);
        self::assertSame(Command::SUCCESS, $tester->run([
            'command' => 'help',
            ...$options,
        ]));
        self::assertSame($overview, $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testDisplaysTheOverviewForTheHelpOptionWithoutACommand(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->run([]));
        $overview = $tester->getDisplay(true);

        foreach ([
            '--help',
            '-h',
        ] as $option) {
            self::assertSame(Command::SUCCESS, $tester->run([
                $option => true,
            ]));
            self::assertSame($overview, $tester->getDisplay(true));
        }
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testDisplaysTheOverviewAfterTheHelpOfACommand(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->run([
            'command' => 'list',
            '--help'  => true,
        ]));
        self::assertSame(Command::SUCCESS, $tester->run([
            'command' => 'help',
        ]));
        self::assertStringContainsString('Available commands:', $tester->getDisplay(true));
    }

    private function tester(): ApplicationTester
    {
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setAutoExit(false);
        $application->addCommand(new HelpCommand());
        $application->addCommand(new ListCommand());

        return new ApplicationTester($application);
    }
}
