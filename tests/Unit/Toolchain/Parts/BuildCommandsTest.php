<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\BuildCommands;
use Src\Toolchain\Parts\MakeRecorder;
use Symfony\Component\Console\Exception\RuntimeException;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function is_string;
use function mkdir;
use function putenv;

use const PATH_SEPARATOR;

/**
 * Reads the commands of a build from a make and a libtool that print what PHP's would.
 */
final class BuildCommandsTest extends ToolchainTestCase
{
    private string $job;

    private string|false $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = getenv('PATH');
        putenv('PATH=' . $this->home . '/bin' . PATH_SEPARATOR . (is_string($this->path) ? $this->path : ''));
        $this->job = $this->home . '/work/job';
        $sources = $this->job . '/source/php-src';
        self::assertTrue(mkdir($sources . '/sapi/cli', 0o700, true));
        self::assertTrue(mkdir(dirname(MakeRecorder::call($this->job, 'cli')), 0o700, true));
        file_put_contents($sources . '/sapi/cli/php', 'installed already');
        file_put_contents(MakeRecorder::call($this->job, 'cli'), "-j\08\0EXTRA_CFLAGS=-Os -g\0cli\0");
        file_put_contents(MakeRecorder::call($this->job, 'micro'), "-j8\0EXTRA_CFLAGS=-Os -g\0micro\0");
        $this->executable($sources . '/libtool', 'case "$*" in '
            . '"-n --tag=CC --mode=link zig-cc -Os main/main.lo -o sapi/cli/php") '
            . 'echo "zig-cc -Os \'-DA=1 2\' main/main.o -o sapi/cli/php -lz";; *) exit 1;; esac');
        $this->executable($this->home . '/bin/make', 'echo "$*" >> ' . $this->home . '/make.log; '
            . 'for last in "$@"; do :; done; case "$last" in '
            . 'sapi/cli/php) [ ! -e sapi/cli/php ] && echo "/bin/sh $PWD/libtool --silent --tag=CC --mode=link '
            . 'zig-cc -Os main/main.lo -o sapi/cli/php";; '
            . 'micro) echo "mkdir -p sapi/micro"; echo "cc -Os main/main.o -o sapi/micro/micro.sfx -lresolv";; '
            . 'main/internal_functions_cli.lo) echo "/bin/sh $PWD/libtool --silent --tag=CC --mode=compile zig-cc '
            . '-Imain/ -Os -c main/internal_functions_cli.c -o main/internal_functions_cli.lo";; esac');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->path) ? 'PATH=' . $this->path : 'PATH');
        parent::tearDown();
    }

    public function testReadsTheLinksOfBothProgramsAndTheCompilerOfTheTable(): void
    {
        $commands = BuildCommands::read($this->job, $this->environment());

        self::assertSame([
            'cli' => [
                'zig-cc',
                '-Os',
                '-DA=1 2',
                'main/main.o',
                '-o',
                'sapi/cli/php',
                '-lz',
            ],
            'micro' => [
                'cc',
                '-Os',
                'main/main.o',
                '-o',
                'sapi/micro/micro.sfx',
                '-lresolv',
            ],
        ], $commands->links);
        self::assertSame([
            'zig-cc',
            '-Imain/',
            '-Os',
        ], $commands->compiler);
        self::assertSame(
            "-n EXTRA_CFLAGS=-Os -g sapi/cli/php\n"
            . "-n EXTRA_CFLAGS=-Os -g micro\n"
            . "-n -W main/internal_functions_cli.c EXTRA_CFLAGS=-Os -g main/internal_functions_cli.lo\n",
            file_get_contents($this->home . '/make.log'),
        );
    }

    public function testFailsWithoutTheRecordedCallOfAProgram(): void
    {
        file_put_contents(MakeRecorder::call($this->job, 'micro'), '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The build did not record its make call for micro.');

        BuildCommands::read($this->job, $this->environment());
    }

    public function testFailsWhenMakeShowsNoLink(): void
    {
        $this->executable($this->home . '/bin/make', 'exit 0');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('make does not show the link of sapi/cli/php.');

        BuildCommands::read($this->job, $this->environment());
    }

    /** @return array<string, string> The environment of the build's tools, which the commands run in */
    private function environment(): array
    {
        return [
            'SPC_TARGET' => 'x86_64-linux-musl',
        ];
    }
}
