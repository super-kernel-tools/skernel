<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Command;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Command\CompleteCommand;
use Src\Command\PassesOnArguments;
use SuperKernel\Contract\ApplicationInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\ApplicationTester;

use function count;

final class CompleteCommandTest extends TestCase
{
    /** @return iterable<string, array{list<string>, list<string>, string}> */
    public static function passedOnWords(): iterable
    {
        yield 'the first word' => [
            [
                'skernel',
                'passes',
                're',
            ],
            [],
            're',
        ];
        yield 'an empty word after others' => [
            [
                'skernel',
                'passes',
                'require',
            ],
            [
                'require',
            ],
            '',
        ];
        yield 'a word after an option of SKERNEL with its value' => [
            [
                'skernel',
                '-d',
                'app',
                'passes',
                '--working-dir',
                'app',
                '--no-interaction',
                'require',
                'mono',
            ],
            [
                'require',
            ],
            'mono',
        ];
        yield 'options after --' => [
            [
                'skernel',
                'passes',
                '--',
                'require',
                '--d',
            ],
            [
                'require',
            ],
            '--d',
        ];
    }

    /**
     * @param list<string> $tokens The words on the command line; the last one is completed unless it is empty
     * @param list<string> $words  The words that the command passes on before the completed one
     *
     * @throws Exception If Console command initialization or execution fails
     */
    #[DataProvider('passedOnWords')]
    public function testPassesTheWordsOnToTheCommandsProgram(array $tokens, array $words, string $current): void
    {
        $command = $this->passingCommand();
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => (string) ('' === $current ? count($tokens) : count($tokens) - 1),
            '--input'   => $tokens,
        ]));

        self::assertSame([
            $words,
            $current,
        ], $command->received);
        self::assertSame("first\nsecond\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testLeavesTheOptionsOfSkernelBeforeDoubleDashToSymfonyConsole(): void
    {
        $command = $this->passingCommand();
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => '3',
            '--input'   => [
                'skernel',
                'passes',
                'require',
                '--work',
            ],
        ]));

        self::assertNull($command->received);
        self::assertStringContainsString("--working-dir\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testLeavesOtherCommandsToSymfonyConsole(): void
    {
        $command = $this->passingCommand();
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => '1',
            '--input'   => [
                'skernel',
                'pa',
            ],
        ]));

        self::assertNull($command->received);
        self::assertSame("passes\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testWritesTheSuggestionsForTheShell(): void
    {
        $tester = $this->tester($this->passingCommand());

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'zsh',
            '--current' => '2',
            '--input'   => [
                'skernel',
                'passes',
            ],
        ]));

        self::assertSame("first\nsecond\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testFindsACommandThatTheApplicationLoadsLazily(): void
    {
        $command = $this->passingCommand();
        $application = $this->application();
        $application->addCommand(new LazyCommand('passes', [], '', false, static fn(): Command => $command));
        $tester = new ApplicationTester($application);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => '2',
            '--input'   => [
                'skernel',
                'passes',
                'r',
            ],
        ]));

        self::assertSame([
            [],
            'r',
        ], $command->received);
    }

    private function tester(Command $command): ApplicationTester
    {
        $application = $this->application();
        $application->addCommand($command);

        return new ApplicationTester($application);
    }

    private function application(): Application
    {
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setAutoExit(false);
        $application->getDefinition()->addOption(new InputOption('working-dir', 'd', InputOption::VALUE_REQUIRED));
        $application->addCommand(new CompleteCommand());

        return $application;
    }

    /** A command that passes its arguments on and records what it was asked to complete */
    private function passingCommand(): Command
    {
        return new class('passes') extends Command implements PassesOnArguments {
            /** @var array{list<string>, string}|null */
            public ?array $received = null;

            public function completePassedOn(InputInterface $input, array $words, string $current): array
            {
                $this->received = [
                    $words,
                    $current,
                ];

                return [
                    'first',
                    'second',
                ];
            }

            protected function configure(): void
            {
                $this->addArgument('arguments', InputArgument::IS_ARRAY);
            }
        };
    }
}
