<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use PharData;
use PharFileInfo;
use PHPUnit\Framework\Assert;
use Src\Filesystem\Directory;
use Src\Toolchain\Platform;
use Src\Toolchain\Sources\SourceManifest;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function gzencode;
use function hash;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_match;
use function strlen;
use function uniqid;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Stands in for the sources of the parts store: a source manifest and its release `sources-<digest>`, as the store's
 * `sources/publish.sh` publishes them, and the append-only releases `sources-php-src` and `sources-pecl`, as its
 * `scripts/mirror-sources.sh` appends to them. Every archive is a real `.tar.gz` of one directory.
 */
final class SourceStoreStandIn
{
    /**
     * Publishes a manifest of sources at version 1.0 and a pkg-config for this platform, and their release.
     *
     * @param string       $store      The directory that the store's release tags follow
     * @param list<string> $sources    The names of the sources
     * @param list<string> $extensions The extensions that the manifest pins for this platform
     *
     * @return SourceManifest The manifest, which is also written as `manifest.json` into the store
     */
    public static function publish(string $store, array $sources, array $extensions): SourceManifest
    {
        $platform = Platform::current();
        $entries = [];
        $archives = [];

        foreach ($sources as $name) {
            $file = $name . '-1.0.tar.gz';
            [$entries[$name], $archives[$file]] = self::pinned($store, $file, [
                $name . '-1.0/README' => $name . " 1.0\n",
            ]);
        }

        $tool = 'pkg-config-' . $platform . '-1.0.tar.gz';
        [$pkgConfig, $archives[$tool]] = self::pinned($store, $tool, [
            'buildroot/bin/pkg-config'       => "#!/bin/sh\necho 0.29.2\n",
            'buildroot/share/aclocal/pkg.m4' => "dnl pkg.m4\n",
        ]);
        self::write($store . '/manifest.json', [
            'format'     => 1,
            'extensions' => [
                $platform => $extensions,
            ],
            'sources' => $entries,
            'tools'   => [
                'pkg-config' => [
                    $platform => [
                        ...$pkgConfig,
                        'extract' => [
                            'buildroot/bin/pkg-config' => 'bin/pkg-config',
                        ],
                    ],
                ],
            ],
        ]);
        $manifest = new SourceManifest($store . '/manifest.json');
        $release = $store . '/sources-' . $manifest->digest;
        $files = [];

        foreach ($archives as $file => $archive) {
            self::put($release . '/' . $file, $archive);
            $files[] = [
                'name'   => $file,
                'sha256' => hash('sha256', $archive),
                'size'   => strlen($archive),
            ];
        }

        self::write($release . '/index.json', [
            'format'   => 1,
            'manifest' => $manifest->digest,
            'files'    => $files,
        ]);

        return $manifest;
    }

    /**
     * Appends an archive of a source to an append-only release and to its index.
     *
     * @param string $release Such as `sources-php-src` or `sources-pecl`
     * @param string $name    Such as `php` or `swoole`
     *
     * @return string The SHA-256 digest of the archive
     */
    public static function append(string $store, string $release, string $name, string $version, string $file): string
    {
        $archive = (string) gzencode(self::tar($store, [
            $name . '-' . $version . '/README' => $name . ' ' . $version . "\n",
        ]), 9);
        self::put($store . '/' . $release . '/' . $file, $archive);
        $index = is_file($store . '/' . $release . '/index.json')
            ? json_decode((string) file_get_contents($store . '/' . $release . '/index.json'), true)
            : null;
        $index = [
            'format' => 1,
            'files'  => [
                ...($index['files'] ?? []),
                [
                    'name'     => $name,
                    'version'  => $version,
                    'file'     => $file,
                    'sha256'   => hash('sha256', $archive),
                    'size'     => strlen($archive),
                    'mirrored' => '2027-01-01',
                ],
            ],
        ];
        self::write($store . '/' . $release . '/index.json', $index);

        return hash('sha256', $archive);
    }

    /**
     * @param array<string, string> $files The content of each file by its path in the tar stream
     *
     * @return array{array<string, mixed>, string} The manifest's entry of the archive and the archive
     */
    private static function pinned(string $store, string $file, array $files): array
    {
        $tar = self::tar($store, $files);
        $archive = (string) gzencode($tar, 9);

        return [
            [
                'version'         => '1.0',
                'upstream'        => 'https://sources.example.com/' . $file,
                'upstream-sha256' => hash('sha256', $archive),
                'tar-sha256'      => hash('sha256', $tar),
                'tar-bytes'       => strlen($tar),
                'file'            => $file,
                'license'         => [],
            ],
            $archive,
        ];
    }

    /**
     * @param array<string, string> $files The content of each file by its path, of which those in a `bin/` are
     *                                     executable
     *
     * @return string The tar stream
     */
    private static function tar(string $store, array $files): string
    {
        $work = $store . '/.work-' . uniqid('', true);
        Assert::assertTrue(mkdir($work, 0o700, true));
        $phar = new PharData($work . '/archive.tar');

        foreach ($files as $path => $content) {
            $phar->addFromString($path, $content);

            if (1 === preg_match('~(?:\A|/)bin/~', $path)) {
                $entry = $phar[$path];
                Assert::assertInstanceOf(PharFileInfo::class, $entry);
                $entry->chmod(0o755);
            }
        }

        unset($phar);
        $tar = (string) file_get_contents($work . '/archive.tar');
        Assert::assertSame((int) filesize($work . '/archive.tar'), strlen($tar));
        Directory::remove($work);

        return $tar;
    }

    /** @param array<string, mixed> $data */
    private static function write(string $file, array $data): void
    {
        self::put($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function put(string $file, string $content): void
    {
        if (!is_dir(dirname($file))) {
            Assert::assertTrue(mkdir(dirname($file), 0o700, true));
        }

        Assert::assertNotFalse(file_put_contents($file, $content));
    }
}
