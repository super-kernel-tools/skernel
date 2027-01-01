<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\StaticPhpCliZig;
use Src\Toolchain\Zig;

use function decoct;
use function fileperms;
use function glob;
use function hash_file;
use function is_link;
use function readlink;

use const GLOB_BRACE;

/**
 * Lays out a Zig stand-in as static-php-cli 2.8.5 expects it in its package root.
 */
final class StaticPhpCliZigTest extends ToolchainTestCase
{
    /** @var array<string, string> The SHA-256 digests of the wrappers that static-php-cli 2.8.5 writes, by name */
    private const array WRAPPERS = [
        'zig-cc'      => 'f026e07c7f77c7b127333f7a4a7032130247dc194b341a890502b2561a3c405f',
        'zig-c++'     => '0614b2e01b7d6d4504c72a9798ae1e827079dae0c745ebcbe903a70b859ed3d1',
        'zig-ar'      => 'cee0a3b9d1c5cb4ef088b8b17ff58a05f89eb69afec093787ed96e860c3d8bca',
        'zig-ld.lld'  => '849a15b246ad112c632440f8e9cc8995a33cfb7030c82f959de304cddacad158',
        'zig-ranlib'  => '2d2d443296b25d3e2ddf6f2aba7243c8a597c1dda7fe85f8df8a6c6c3d80d6e7',
        'zig-objcopy' => '93c372c058df48a8a480115634d757cd4397d238c163e9cabbf4bd44b4b2db52',
    ];

    public function testLinksZigAndWritesTheWrappersOfStaticPhpCli(): void
    {
        $zig = $this->zig();

        StaticPhpCliZig::write($zig, $this->home . '/pkgroot/zig');

        self::assertTrue(is_link($this->home . '/pkgroot/zig/zig'));
        self::assertSame($zig->executable, readlink($this->home . '/pkgroot/zig/zig'));

        foreach (self::WRAPPERS as $name => $digest) {
            self::assertSame($digest, hash_file('sha256', $this->home . '/pkgroot/zig/' . $name), $name);
            self::assertSame('755', decoct(fileperms($this->home . '/pkgroot/zig/' . $name) & 0o777), $name);
        }

        self::assertSame([
            $this->home . '/pkgroot/zig',
        ], glob($this->home . '/pkgroot/{,.}*[!.]', GLOB_BRACE) ?: []);
    }

    public function testReplacesAZigThatStaticPhpCliInstalledItself(): void
    {
        $this->executable($this->home . '/pkgroot/zig/zig', 'echo 0.16.0');
        $this->executable($this->home . '/pkgroot/zig/lib/std.zig', '');
        $zig = $this->zig();

        StaticPhpCliZig::write($zig, $this->home . '/pkgroot/zig');

        self::assertSame($zig->executable, readlink($this->home . '/pkgroot/zig/zig'));
        self::assertDirectoryDoesNotExist($this->home . '/pkgroot/zig/lib');
    }

    public function testLeavesALayoutForTheSameZigAsItIs(): void
    {
        $zig = $this->zig();
        StaticPhpCliZig::write($zig, $this->home . '/pkgroot/zig');
        $this->executable($this->home . '/pkgroot/zig/marker', '');

        StaticPhpCliZig::write($zig, $this->home . '/pkgroot/zig');

        self::assertFileExists($this->home . '/pkgroot/zig/marker');
    }

    public function testRelinksALayoutForAnotherZig(): void
    {
        StaticPhpCliZig::write($this->zig('0.17.0'), $this->home . '/pkgroot/zig');
        $zig = $this->zig();

        StaticPhpCliZig::write($zig, $this->home . '/pkgroot/zig');

        self::assertSame($zig->executable, readlink($this->home . '/pkgroot/zig/zig'));
    }

    private function zig(string $version = '0.17.1'): Zig
    {
        $this->executable($this->home . '/tools/zig/' . $version . '/zig', 'echo ' . $version);

        return new Zig($this->home . '/tools/zig/' . $version . '/zig', []);
    }
}
