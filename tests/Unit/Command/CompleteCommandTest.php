<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Command;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Command\CompleteCommand;
use Src\Contract\PassesOnArgumentsInterface;
use SuperKernel\Contract\ApplicationInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\ApplicationTester;

use function count;
use function trim;

final class CompleteCommandTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function passedOnWords(): iterable
    {
        yield 'the first word' => [
            [
                'skernel',
                'passes',
                're',
            ],
            're',
        ];
        yield 'an empty word after others' => [
            [
                'skernel',
                'passes',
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
            '--d',
        ];
    }

    /**
     * @param list<string> $tokens The words on the command line; the last one is completed unless it is empty
     *
     * @throws Exception If Console command initialization or execution fails
     */
    #[DataProvider('passedOnWords')]
    public function testOffersNothingForAWordThatTheCommandPassesOn(array $tokens, string $current): void
    {
        $command = $this->passingCommand();
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => (string) ('' === $current ? count($tokens) : count($tokens) - 1),
            '--input'   => $tokens,
        ]));

        self::assertFalse($command->asked, 'the word belongs to the other program, which completion never starts');
        self::assertSame('', trim($tester->getDisplay(true)), 'the shell gets no suggestions');
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testLeavesTheOptionsOfSkernelBeforeDoubleDashToSymfonyConsole(): void
    {
        $tester = $this->tester($this->passingCommand());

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

        self::assertStringContainsString("--working-dir\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testLeavesTheCommandNamesToSymfonyConsole(): void
    {
        $tester = $this->tester($this->passingCommand());

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'bash',
            '--current' => '1',
            '--input'   => [
                'skernel',
                'pa',
            ],
        ]));

        self::assertSame("passes\n", $tester->getDisplay(true));
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testWritesNoSuggestionsForAnyShell(): void
    {
        $command = $this->passingCommand();
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->run([
            'command'   => '_complete',
            '--shell'   => 'zsh',
            '--current' => '2',
            '--input'   => [
                'skernel',
                'passes',
            ],
        ]));

        self::assertFalse($command->asked);
        self::assertSame('', trim($tester->getDisplay(true)), 'the shell gets no suggestions');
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

        self::assertFalse($command->asked);
        self::assertSame('', trim($tester->getDisplay(true)), 'the shell gets no suggestions');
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

    /** A command that passes its arguments on and would suggest words for them, recording whether it was asked */
    private function passingCommand(): Command
    {
        return new class('passes') extends Command implements PassesOnArgumentsInterface {
            public bool $asked = false;

            public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
            {
                $this->asked = true;
                $suggestions->suggestValues([
                    'first',
                    'second',
                ]);
            }

            protected function configure(): void
            {
                $this->addArgument('arguments', InputArgument::IS_ARRAY);
            }
        };
    }
}
