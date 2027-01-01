<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Tests\Support\SourceStoreStandIn;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\Sources\SourceStore;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\StaticPhpCliSources;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Output\BufferedOutput;

use function file_put_contents;
use function fileinode;
use function is_executable;
use function json_encode;
use function mkdir;
use function sha1_file;
use function time;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

final class StaticPhpCliSourcesTest extends ToolchainTestCase
{
    /**
     * static-php-cli 2.8.5's Downloader::downloadFile() locks an archive with `source_type`, `filename`, `move_path`,
     * and `lock_as`, to which LockFile::lockSource() adds the file's `sha1_file()` as `hash`, and LockFile::put()
     * writes the lock with JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES. `filename` is relative to DOWNLOAD_PATH, and
     * `lock_as` 1 is SPC_DOWNLOAD_SOURCE; micro, swoole, and redis move into PHP's sources as its source.json places
     * them.
     */
    public function testLocksEachSourceInTheDownloadsOfTheJobAsStaticPhpCliLocksAnArchive(): void
    {
        $job = $this->home . '/work/job';
        $store = $this->sources([
            'micro',
            'zlib',
        ]);
        $output = new BufferedOutput();

        self::assertFalse(new StaticPhpCliSources($this->cli(), $store)->prepare(
            $job,
            '8.4.29',
            new ExtensionRequirements([
                'phar',
                'redis',
                'swoole',
                'tokenizer',
            ]),
            [
                'redis'  => '6.3.0',
                'swoole' => '6.2.8',
            ],
            $output,
        ));

        $downloads = $job . '/downloads';
        $lock = [];

        foreach ([
            'micro'   => 'micro-1.0.tar.gz',
            'zlib'    => 'zlib-1.0.tar.gz',
            'php-src' => 'php-8.4.29.tar.gz',
            'redis'   => 'redis-6.3.0.tgz',
            'swoole'  => 'swoole-6.2.8.tgz',
        ] as $name => $file) {
            $lock[$name] = [
                'source_type' => 'archive',
                'filename'    => $file,
                'move_path'   => [
                    'micro'  => 'php-src/sapi/micro',
                    'redis'  => 'php-src/ext/redis',
                    'swoole' => 'php-src/ext/swoole',
                ][$name] ?? null,
                'lock_as' => 1,
                'hash'    => sha1_file($downloads . '/' . $file),
            ];
        }

        self::assertStringEqualsFile(
            $downloads . '/.lock.json',
            (string) json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
        // Each source is a link to the file that the home keeps.
        self::assertSame(
            fileinode($this->home . '/sources/' . $store->manifest->sources[1]->tarSha256 . '.tar.gz'),
            fileinode($downloads . '/zlib-1.0.tar.gz'),
        );
        self::assertTrue(is_executable($this->home . '/pkgroot/' . Platform::current() . '/bin/pkg-config'));
        self::assertStringNotContainsString('static-php-cli downloads', $output->fetch());
    }

    public function testNamesTheExtensionsWhoseSourcesTheManifestDoesNotPinBeforeStaticPhpCliDownloadsThem(): void
    {
        $output = new BufferedOutput();

        self::assertTrue(new StaticPhpCliSources($this->cli(), $this->sources([
            'zlib',
        ]))->prepare($this->home . '/work/job', '8.4.29', new ExtensionRequirements([
            'ffi',
            'phar',
            'snmp',
            'tokenizer',
        ]), [], $output));

        self::assertStringEndsWith(
            "static-php-cli downloads the sources of ffi, snmp, which SKERNEL's source manifest does not pin.\n",
            $output->fetch(),
        );
    }

    /**
     * Publishes sources of a manifest for phar, redis, swoole, and tokenizer, with PHP 8.4.29, redis 6.3.0, and swoole
     * 6.2.8, in the store below `store/` in the home.
     *
     * @param list<string> $sources
     */
    private function sources(array $sources): SourceStore
    {
        $manifest = SourceStoreStandIn::publish($this->home . '/store', $sources, [
            'phar',
            'redis',
            'swoole',
            'tokenizer',
        ]);
        $php = SourceStoreStandIn::append(
            $this->home . '/store',
            'sources-php-src',
            'php',
            '8.4.29',
            'php-8.4.29.tar.gz',
        );
        SourceStoreStandIn::append($this->home . '/store', 'sources-pecl', 'redis', '6.3.0', 'redis-6.3.0.tgz');
        SourceStoreStandIn::append($this->home . '/store', 'sources-pecl', 'swoole', '6.2.8', 'swoole-6.2.8.tgz');
        @mkdir($this->home . '/cache', 0o700);
        self::assertNotFalse(file_put_contents($this->home . '/cache/php-releases.json', (string) json_encode([
            '8.4.29' => [
                'checked' => time(),
                'data'    => [
                    'version' => '8.4.29',
                    'source'  => [
                        [
                            'filename' => 'php-8.4.29.tar.gz',
                            'sha256'   => $php,
                        ],
                    ],
                ],
            ],
        ])));

        return new SourceStore(new Home(), 'file://' . $this->home . '/store/', $manifest);
    }

    private function cli(): StaticPhpCli
    {
        return new StaticPhpCli(new Home(), new ZigRelease(new Home()));
    }
}
