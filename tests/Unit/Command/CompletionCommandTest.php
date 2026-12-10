<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Command;

use Exception;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Src\Command\CompletionCommand;
use SuperKernel\Contract\ApplicationInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\DumpCompletionCommand;
use Symfony\Component\Console\Tester\ApplicationTester;

final class CompletionCommandTest extends TestCase
{
    /** @throws Exception If Console command initialization or execution fails */
    #[TestWith([
        'bash',
    ])]
    #[TestWith([
        'fish',
    ])]
    #[TestWith([
        'zsh',
    ])]
    public function testPrintsTheScriptOfSymfonyConsole(string $shell): void
    {
        [$status, $script, $error] = $this->complete(new CompletionCommand(), [
            'shell' => $shell,
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('_complete', $script);
        self::assertSame('', $error);
        self::assertSame($this->complete(new DumpCompletionCommand(), [
            'shell' => $shell,
        ])[1], $script);
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testDetectsTheShellAsSymfonyConsoleDoes(): void
    {
        self::assertSame(
            $this->complete(new DumpCompletionCommand(), []),
            $this->complete(new CompletionCommand(), []),
        );
    }

    /** @throws Exception If Console command initialization or execution fails */
    public function testRejectsAnUnsupportedShellOnStandardError(): void
    {
        [$status, $script, $error] = $this->complete(new CompletionCommand(), [
            'shell' => 'tcsh',
        ]);

        self::assertSame(Command::INVALID, $status);
        self::assertSame('', $script);
        self::assertStringContainsString('Detected shell "tcsh"', $error);
    }

    /**
     * @param array<string, string> $arguments
     *
     * @return array{int, string, string} The exit status, the standard output, and the standard error
     *
     * @throws Exception If Console command initialization or execution fails
     */
    private function complete(Command $command, array $arguments): array
    {
        $application = new class() extends Application implements ApplicationInterface {};
        $application->setAutoExit(false);
        $application->addCommand($command);
        $tester = new ApplicationTester($application);
        $status = $tester->run([
            'command' => 'completion',
            ...$arguments,
        ], [
            'capture_stderr_separately' => true,
        ]);

        return [
            $status,
            $tester->getDisplay(true),
            $tester->getErrorOutput(true),
        ];
    }
}
