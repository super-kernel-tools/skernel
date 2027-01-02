<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Sources;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\Sources\PinnedArchive;
use Src\Toolchain\Sources\SourceManifest;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function dirname;
use function file_put_contents;
use function hash_file;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class SourceManifestTest extends TestCase
{
    /**
     * The manifest is `sources/manifest.json` of super-kernel-tools/parts at 8ac6436, which the store published as the
     * release `sources-c10d28299c059537`, whose asset `manifest.json` has this SHA-256 as GitHub reports it.
     */
    public function testCarriesTheManifestWhoseReleaseTheStorePublished(): void
    {
        self::assertSame(
            'c10d28299c0595379a5120ff4574c4cdb03bfbf8cd924e6ff03ac046482ecffe',
            hash_file('sha256', dirname(__DIR__, 4) . '/src/Toolchain/Sources/manifest.json'),
        );
        self::assertSame('c10d28299c059537', new SourceManifest()->digest);
    }

    public function testReadsTheSourcesTheirExtensionsAndPkgConfigForEachPlatform(): void
    {
        $manifest = new SourceManifest();
        $names = array_map(static fn(PinnedArchive $source): string => $source->name, $manifest->sources);

        self::assertCount(30, $manifest->sources);
        self::assertContains('micro', $names);
        self::assertNotContains('php-src', $names);
        self::assertNotContains('swoole', $names);
        self::assertEquals(new PinnedArchive(
            'micro',
            'fb6d497b6f4cf138ee3851a30c905d64b7b19aed',
            'micro-fb6d497b6f4c.tar.gz',
            '052ac1cba3d1157de0750c0f25861ee3e08f12ce372a034c4d5a00057f0ee5a2',
            1474560,
        ), $manifest->sources[20]);
        self::assertSame([
            'linux-aarch64',
            'linux-x86_64',
            'macos-aarch64',
            'macos-x86_64',
        ], array_keys($manifest->extensions));
        self::assertCount(54, $manifest->extensions['linux-x86_64']);
        self::assertSame([
            'gmp',
        ], array_values(array_diff($manifest->extensions['linux-x86_64'], $manifest->extensions['macos-x86_64'])));
        self::assertSame(4, count($manifest->tools['pkg-config']));
        self::assertSame([
            'buildroot/bin/pkg-config' => 'bin/pkg-config',
        ], $manifest->tools['pkg-config']['linux-x86_64']->extract);
        self::assertSame(
            'pkg-config-linux-x86_64-2026.2.17.tar.gz',
            $manifest->tools['pkg-config']['linux-x86_64']->file,
        );
    }

    public function testRefusesAManifestOfAnotherFormat(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'skernel-manifest-');
        self::assertIsString($file);

        try {
            self::assertNotFalse(
                file_put_contents($file, '{"format": 2, "extensions": {}, "sources": {}, "tools": {}}'),
            );
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs($file . ' is not a source manifest that this SKERNEL reads.');

            new SourceManifest($file);
        } finally {
            unlink($file);
        }
    }

    public function testRefusesASourcePinnedWithoutTheDigestOfItsTarStream(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'skernel-manifest-');
        self::assertIsString($file);

        try {
            self::assertNotFalse(file_put_contents(
                $file,
                '{"format": 1, "extensions": {}, "tools": {}, "sources": {"zlib": {"version": "1.4", "file": '
                . '"zlib-1.4.tar.gz", "tar-bytes": 1}}}',
            ));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs($file . ' pins zlib in a form that this SKERNEL does not read.');

            new SourceManifest($file);
        } finally {
            unlink($file);
        }
    }
}
