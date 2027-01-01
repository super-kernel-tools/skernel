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

use function preg_replace;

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

    /** @throws Exception If Console command initialization or execution fails */
    public function testHelpSaysThatAPackageOrHomebrewInstallsTheScripts(): void
    {
        [$status, $help, $error] = $this->complete(new CompletionCommand(), [
            '--help' => true,
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame('', $error);
        // Symfony Console indents each line of the help, the empty ones too, so trailing spaces are dropped first.
        self::assertStringContainsString(<<<'HELP'
            Help:
              The completion command prints the script that completes SKERNEL's commands
              and their options in bash, zsh, and fish. A .deb or .rpm package and Homebrew
              install these scripts already, so nothing needs to be added. With the
              standalone binary in your PATH, add the line for your shell to its
              configuration file and start a new shell.

              For bash, in ~/.bashrc; the script needs the bash-completion package:
            HELP, preg_replace('/ +$/m', '', $help));
    }

    /**
     * @param array<string, bool|string> $arguments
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
