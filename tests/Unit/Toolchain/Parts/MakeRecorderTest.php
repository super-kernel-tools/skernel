<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\MakeRecorder;
use Symfony\Component\Process\Process;

use function file_get_contents;
use function file_put_contents;
use function getenv;
use function is_string;
use function mkdir;
use function putenv;

use const PATH_SEPARATOR;

final class MakeRecorderTest extends ToolchainTestCase
{
    private string|false $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = getenv('PATH');
        // The make that the recorder runs records its arguments and builds nothing.
        $this->executable($this->home . '/system/make', 'echo "$*" >> ' . $this->home . '/make.log');
        putenv('PATH=' . $this->home . '/system' . PATH_SEPARATOR . (is_string($this->path) ? $this->path : ''));
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->path) ? 'PATH=' . $this->path : 'PATH');
        parent::tearDown();
    }

    public function testKeepsTheObjectsOfTheCliBuildBeforeMicroIsBuilt(): void
    {
        $job = $this->home . '/work/job';
        $sources = $job . '/source/php-src';
        self::assertTrue(mkdir($sources . '/main', 0o700, true));
        self::assertTrue(mkdir($sources . '/sapi/cli', 0o700, true));
        file_put_contents($sources . '/main/php.h', '');
        file_put_contents($sources . '/Makefile', '');
        file_put_contents($sources . '/main/main.o', 'cli object');
        $directory = MakeRecorder::write($job);
        self::assertIsString($directory);

        $this->make($directory, $sources, 'cli');
        file_put_contents($sources . '/sapi/cli/php', 'cli');
        $this->make($directory, $sources, 'micro');
        file_put_contents($sources . '/main/main.o', 'micro object');
        $this->make($directory, $sources, 'micro');

        self::assertSame('cli object', file_get_contents(MakeRecorder::objects($job) . '/main/main.o'));
        self::assertSame("-j4\0EXTRA_CFLAGS=-Os -g\0cli\0", file_get_contents(MakeRecorder::call($job, 'cli')));
        self::assertSame("-j4\0EXTRA_CFLAGS=-Os -g\0micro\0", file_get_contents(MakeRecorder::call($job, 'micro')));
        self::assertSame(
            "-j4 EXTRA_CFLAGS=-Os -g cli\n-j4 EXTRA_CFLAGS=-Os -g micro\n-j4 EXTRA_CFLAGS=-Os -g micro\n",
            file_get_contents($this->home . '/make.log'),
        );
    }

    public function testBuildsOnWhenTheObjectsCannotBeKept(): void
    {
        $job = $this->home . '/work/job';
        $sources = $job . '/source/php-src';
        self::assertTrue(mkdir($sources . '/sapi/cli', 0o700, true));
        self::assertTrue(mkdir($sources . '/main', 0o700, true));
        file_put_contents($sources . '/main/php.h', '');
        file_put_contents($sources . '/Makefile', '');
        file_put_contents($sources . '/sapi/cli/php', 'cli');
        $directory = MakeRecorder::write($job);
        self::assertIsString($directory);
        // A file where the directory of the objects belongs makes their copy fail.
        file_put_contents($job . '/objects', '');

        $this->make($directory, $sources, 'micro');

        self::assertDirectoryDoesNotExist(MakeRecorder::objects($job));
        self::assertDirectoryDoesNotExist(MakeRecorder::objects($job) . '.part');
        self::assertSame("-j4 EXTRA_CFLAGS=-Os -g micro\n", file_get_contents($this->home . '/make.log'));
    }

    public function testRecordsNothingOfAnotherTree(): void
    {
        $job = $this->home . '/work/job';
        self::assertTrue(mkdir($job . '/source/openssl', 0o700, true));
        $directory = MakeRecorder::write($job);
        self::assertIsString($directory);

        $this->make($directory, $job . '/source/openssl', 'micro');

        self::assertFileDoesNotExist(MakeRecorder::call($job, 'micro'));
        self::assertDirectoryDoesNotExist(MakeRecorder::objects($job));
        self::assertSame("-j4 EXTRA_CFLAGS=-Os -g micro\n", file_get_contents($this->home . '/make.log'));
    }

    public function testLeavesTheBuildAloneWhenNoMakeIsInstalled(): void
    {
        putenv('PATH=' . $this->home . '/nowhere');

        self::assertNull(MakeRecorder::write($this->home . '/work/job'));
    }

    private function make(string $directory, string $tree, string $target): void
    {
        new Process([
            $directory . '/make',
            '-j4',
            'EXTRA_CFLAGS=-Os -g',
            $target,
        ], $tree)->mustRun();
    }
}
