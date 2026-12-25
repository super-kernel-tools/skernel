<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Toolchain\Parts\ShellWords;
use Symfony\Component\Console\Exception\RuntimeException;

use function sprintf;

final class ShellWordsTest extends TestCase
{
    public function testSplitsAtBlanksAndKeepsQuotedBlanks(): void
    {
        self::assertSame([
            'zig-cc',
            '-DNAME=a b',
            '-DQUOTE="x"',
            '-DDOLLAR=$x',
            'main/main.o',
            'two words',
            '',
        ], ShellWords::split(
            "  zig-cc   '-DNAME=a b' -DQUOTE=\\\"x\\\" \"-DDOLLAR=\\\$x\" main/main.o\ttwo\\ words ''\n",
        ));
    }

    public function testJoinsTheQuotedPartsOfOneWord(): void
    {
        self::assertSame([
            '--with-config-file-path=',
            'a"b\'c',
        ], ShellWords::split("--with-config-file-path='' 'a\"b'\"'c\""));
    }

    /** @return iterable<string, array{string}> */
    public static function moreThanOneCommand(): iterable
    {
        yield 'sequence' => [
            'cc -o a a.o ; rm a.o',
        ];
        yield 'and' => [
            'cc -o a a.o && strip a',
        ];
        yield 'pipe' => [
            'cc -o a a.o | tee log',
        ];
    }

    #[DataProvider('moreThanOneCommand')]
    public function testRefusesALineOfMoreThanOneCommand(string $line): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(sprintf('The command %s is more than one command.', $line));

        ShellWords::split($line);
    }

    public function testRefusesAQuoteThatIsNotClosed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("A quote is not closed in the command cc '-DA=1.");

        ShellWords::split("cc '-DA=1");
    }
}
