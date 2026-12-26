<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\BuildJob;

use function file_put_contents;
use function glob;
use function mkdir;
use function preg_quote;

final class BuildJobTest extends ToolchainTestCase
{
    public function testNamesTheJobAfterWhatItBuildsAndStartsWithoutWhatAFailedBuildLeft(): void
    {
        self::assertTrue(mkdir($this->home . '/work/runtime-8.4.27-key', 0o700, true));
        self::assertNotFalse(file_put_contents($this->home . '/work/runtime-8.4.27-key/left', ''));

        $job = new BuildJob($this->home . '/work', 'runtime-8.4.27-key');

        self::assertSame($this->home . '/work/runtime-8.4.27-key', $job->directory);
        self::assertDirectoryExists($job->directory);
        self::assertFileDoesNotExist($job->directory . '/left');
    }

    public function testRunsInADirectoryOfItsOwnWhileAnotherBuildHoldsTheName(): void
    {
        $first = new BuildJob($this->home . '/work', 'runtime-8.4.27-key');

        $second = new BuildJob($this->home . '/work', 'runtime-8.4.27-key');

        self::assertSame($this->home . '/work/runtime-8.4.27-key', $first->directory);
        self::assertMatchesRegularExpression(
            '~^' . preg_quote($this->home, '~') . '/work/runtime-8\.4\.27-key-[0-9a-f]{14}\.[0-9]{8}$~',
            $second->directory,
        );
        self::assertDirectoryExists($second->directory);
    }

    public function testGivesTheNameFreeWhenABuildEndsAndKeepsTheJobOfOneThatFailed(): void
    {
        $failed = new BuildJob($this->home . '/work', 'runtime-8.4.27-key');
        self::assertNotFalse(file_put_contents($failed->directory . '/log', 'failed'));
        unset($failed);

        self::assertFileExists($this->home . '/work/runtime-8.4.27-key/log');
        self::assertSame(
            $this->home . '/work/runtime-8.4.27-key',
            new BuildJob($this->home . '/work', 'runtime-8.4.27-key')->directory,
        );
    }

    public function testRemovesTheJobAndItsLockAfterABuildThatSucceeded(): void
    {
        $job = new BuildJob($this->home . '/work', 'runtime-8.4.27-key');

        $job->remove();

        self::assertSame([], glob($this->home . '/work/*') ?: []);
        self::assertSame(
            $this->home . '/work/runtime-8.4.27-key',
            new BuildJob($this->home . '/work', 'runtime-8.4.27-key')->directory,
        );
    }
}
