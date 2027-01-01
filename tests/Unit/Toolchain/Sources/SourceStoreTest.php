<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Sources;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Src\Filesystem\Directory;
use Src\Tests\Support\SourceStoreStandIn;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\Sources\SourceManifest;
use Src\Toolchain\Sources\SourceStore;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_column;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function glob;
use function gzencode;
use function hash;
use function hash_file;
use function is_executable;
use function json_decode;
use function json_encode;
use function mkdir;
use function putenv;
use function str_repeat;
use function strlen;
use function substr;
use function time;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

final class SourceStoreTest extends ToolchainTestCase
{
    public function testKeepsTheSourcesOfABuildInTheHomeOnceTheyHoldWhatTheManifestPins(): void
    {
        $manifest = $this->publish();
        $php = $this->php();
        $swoole = SourceStoreStandIn::append(
            $this->home . '/store',
            'sources-pecl',
            'swoole',
            '6.2.8',
            'swoole-6.2.8.tgz',
        );
        $output = new BufferedOutput();

        $sources = $this->sources($manifest)->fetch('8.4.29', [
            'swoole' => '6.2.8',
        ], $this->home . '/pkgroot', $output);

        self::assertSame(
            'Downloading 4 sources of PHP 8.4.29 for ' . Platform::current() . " and pkg-config (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertSame([
            [
                'name' => 'libxml2',
                'file' => 'libxml2-1.0.tar.gz',
                'path' => $this->home . '/sources/' . $manifest->sources[0]->tarSha256 . '.tar.gz',
            ],
            [
                'name' => 'zlib',
                'file' => 'zlib-1.0.tar.gz',
                'path' => $this->home . '/sources/' . $manifest->sources[1]->tarSha256 . '.tar.gz',
            ],
            [
                'name' => 'php-src',
                'file' => 'php-8.4.29.tar.gz',
                'path' => $this->home . '/sources/' . $php . '.tar.gz',
            ],
            [
                'name' => 'swoole',
                'file' => 'swoole-6.2.8.tgz',
                'path' => $this->home . '/sources/' . $swoole . '.tar.gz',
            ],
        ], $sources);

        foreach (array_column($sources, 'path') as $path) {
            self::assertFileExists($path);
        }

        self::assertSame($php, hash_file('sha256', $this->home . '/sources/' . $php . '.tar.gz'));
        self::assertTrue(is_executable($this->home . '/pkgroot/bin/pkg-config'));
        self::assertSame([
            'bin/pkg-config',
        ], $this->files($this->home . '/pkgroot'));
        self::assertSame([], glob($this->home . '/work/*') ?: []);

        // A later build takes every source from the home, and the store is no longer read.
        Directory::remove($this->home . '/store');
        $output = new BufferedOutput();

        self::assertSame($sources, $this->sources($manifest)->fetch('8.4.29', [
            'swoole' => '6.2.8',
        ], $this->home . '/pkgroot', $output));
        self::assertSame('', $output->fetch());
    }

    public function testStopsWhenAnArchiveDoesNotHoldTheTarStreamThatTheManifestPins(): void
    {
        $manifest = $this->publish();
        $this->php();
        // The store serves another archive under the name, with an index that agrees with it.
        $release = $this->home . '/store/sources-' . $manifest->digest;
        $archive = (string) gzencode(str_repeat("\0", 1024), 9);
        self::assertNotFalse(file_put_contents($release . '/zlib-1.0.tar.gz', $archive));
        $index = json_decode((string) file_get_contents($release . '/index.json'), true);
        self::assertIsArray($index);

        foreach ($index['files'] as $number => $file) {
            if ('zlib-1.0.tar.gz' === $file['name']) {
                $index['files'][$number]['sha256'] = hash('sha256', $archive);
                $index['files'][$number]['size'] = strlen($archive);
            }
        }

        self::assertNotFalse(file_put_contents(
            $release . '/index.json',
            json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ));

        try {
            $this->sources($manifest)->fetch('8.4.29', [], null, new BufferedOutput());
            self::fail('An archive that does not hold the pinned tar stream must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $release . '/zlib-1.0.tar.gz does not hold the pinned source zlib 1.0.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/sources/' . $manifest->sources[1]->tarSha256 . '.tar.gz');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testStopsWhenTheStoreLacksTheReleaseOfTheManifest(): void
    {
        $manifest = $this->publish();
        $this->php();
        Directory::remove($this->home . '/store/sources-' . $manifest->digest);

        try {
            $this->sources($manifest)->fetch('8.4.29', [], null, new BufferedOutput());
            self::fail('A build whose sources the store lacks must stop.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The parts store cannot give the sources of PHP 8.4.29: Unable to download file://' . $this->home
                . '/store/sources-' . $manifest->digest . '/index.json. A build takes its sources from the parts store '
                . 'or the mirror that SKERNEL_PARTS_STORE names.',
                $exception->getMessage(),
            );
        }
    }

    public function testNamesTheMirrorThatCannotBeReached(): void
    {
        $manifest = $this->publish();
        $this->php();
        putenv('SKERNEL_PARTS_STORE=https://127.0.0.1:1/skernel-parts');

        try {
            new SourceStore(new Home(), null, $manifest)->fetch('8.4.29', [], null, new BufferedOutput());
            self::fail('A build whose mirror cannot be reached must stop.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'The mirror that SKERNEL_PARTS_STORE names cannot give the sources of PHP 8.4.29: Unable to download '
                . 'https://127.0.0.1:1/skernel-parts/sources-php-src/index.json',
                $exception->getMessage(),
            );
        }
    }

    public function testRefusesTheSourceOfPhpWhoseDigestIsNotTheOneThatPhpNetPublishes(): void
    {
        $manifest = $this->publish();
        $held = SourceStoreStandIn::append(
            $this->home . '/store',
            'sources-php-src',
            'php',
            '8.4.29',
            'php-8.4.29.tar.gz',
        );
        $this->answer(str_repeat('a', 64));

        try {
            $this->sources($manifest)->fetch('8.4.29', [], null, new BufferedOutput());
            self::fail('A source of PHP with another digest than php.net publishes must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The parts store holds php-8.4.29.tar.gz with the SHA-256 ' . $held . ', not the one that php.net '
                . 'publishes, ' . str_repeat('a', 64) . '.',
                $exception->getMessage(),
            );
        }
    }

    public function testStopsWhenPhpNetPublishesNoDigestOfTheSourceOfPhp(): void
    {
        $manifest = $this->publish();
        $this->answer(null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            "php.net's release index publishes no SHA-256 of php-8.4.29.tar.gz, against which SKERNEL checks the "
            . 'source of PHP 8.4.29.',
        );

        $this->sources($manifest)->fetch('8.4.29', [], null, new BufferedOutput());
    }

    public function testListsTheReleasesOfPeclThatTheStoreHolds(): void
    {
        $sha256 = SourceStoreStandIn::append(
            $this->home . '/store',
            'sources-pecl',
            'redis',
            '6.3.0',
            'redis-6.3.0.tgz',
        );

        self::assertSame([
            [
                'name'    => 'redis',
                'version' => '6.3.0',
                'file'    => 'redis-6.3.0.tgz',
                'sha256'  => $sha256,
                'size'    => (int) filesize($this->home . '/store/sources-pecl/redis-6.3.0.tgz'),
            ],
        ], $this->sources($this->publish())->pecl(new BufferedOutput()));
    }

    /** Publishes a manifest of libxml2 and zlib with pkg-config in the store below `store/` in the home */
    private function publish(): SourceManifest
    {
        return SourceStoreStandIn::publish($this->home . '/store', [
            'libxml2',
            'zlib',
        ], [
            'phar',
            'tokenizer',
        ]);
    }

    /**
     * Appends the source of PHP 8.4.29 to the store's `sources-php-src`, with php.net's answer naming its digest.
     *
     * @return string The digest
     */
    private function php(): string
    {
        $sha256 = SourceStoreStandIn::append(
            $this->home . '/store',
            'sources-php-src',
            'php',
            '8.4.29',
            'php-8.4.29.tar.gz',
        );
        $this->answer($sha256);

        return $sha256;
    }

    /** Caches php.net's answer for PHP 8.4.29, naming the digest of its `.tar.gz` or none */
    private function answer(?string $sha256): void
    {
        @mkdir($this->home . '/cache', 0o700);
        self::assertNotFalse(file_put_contents($this->home . '/cache/php-releases.json', (string) json_encode([
            '8.4.29' => [
                'checked' => time(),
                'data'    => [
                    'version' => '8.4.29',
                    'date'    => '02 Jul 2026',
                    'source'  => null === $sha256 ? [] : [
                        [
                            'filename' => 'php-8.4.29.tar.gz',
                            'name'     => 'PHP 8.4.29 (tar.gz)',
                            'sha256'   => $sha256,
                            'date'     => '02 Jul 2026',
                        ],
                    ],
                ],
            ],
        ])));
    }

    private function sources(SourceManifest $manifest): SourceStore
    {
        return new SourceStore(new Home(), 'file://' . $this->home . '/store/', $manifest);
    }

    /** @return list<string> The files below a directory, by their relative paths */
    private function files(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        )) as $file) {
            $files[] = substr((string) $file, strlen($directory) + 1);
        }

        return $files;
    }
}
