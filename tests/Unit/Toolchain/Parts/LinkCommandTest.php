<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\LinkCommand;

use function mkdir;
use function touch;

final class LinkCommandTest extends ToolchainTestCase
{
    public function testKeepsWhatALinkOnLinuxMeansAwayFromTheBuild(): void
    {
        $job = $this->home . '/work/job';
        self::assertTrue(mkdir($job . '/buildroot/lib', 0o700, true));
        self::assertTrue(touch($job . '/buildroot/lib/libz.a'));

        $link = LinkCommand::parse([
            'zig-cc',
            '-std=gnu23',
            '-fno-common',
            '-Wall',
            '-Wl,--export-dynamic',
            '-I' . $job . '/buildroot/include',
            '-DZEND_SIGNALS',
            '-L' . $job . '/buildroot/lib',
            '-Wl,-rpath,' . $job . '/buildroot/lib',
            '-Wl,--rpath',
            $job . '/buildroot/lib',
            'main/main.lo',
            'ext/standard/basic_functions.o',
            $job . '/buildroot/lib/libssl.a',
            '-lz',
            '-lpthread',
            '-o',
            'sapi/cli/php',
            $job . '/buildroot/lib/libssl.a',
        ], $job, false);

        self::assertSame([
            'main/main.o',
            'ext/standard/basic_functions.o',
        ], $link->objects);
        self::assertSame([
            '-fno-common',
            '-Wl,--export-dynamic',
            '-lpthread',
        ], $link->flags);
        self::assertSame([
            'libssl.a',
            'libz.a',
        ], $link->libraries);
    }

    public function testLeavesTheSystemOfABuildOnMacosToTheStubs(): void
    {
        $link = LinkCommand::parse([
            'cc',
            '-Os',
            '-Wl,-dead_strip',
            '-framework',
            'CoreFoundation',
            'main/main.o',
            '-lresolv',
            '-lc++',
            '-o',
            'sapi/micro/micro.sfx',
        ], $this->home, true);

        self::assertSame([
            'main/main.o',
        ], $link->objects);
        self::assertSame([
            '-Wl,-dead_strip',
        ], $link->flags);
        self::assertSame([], $link->libraries);
    }
}
