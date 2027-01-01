<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PharData;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function file_get_contents;
use function file_put_contents;
use function filesize;
use function getenv;
use function glob;
use function gzencode;
use function hash_file;
use function is_string;
use function mkdir;
use function putenv;
use function str_repeat;
use function unlink;

/**
 * Installs a stand-in for a Zig release from a parts store below the home, whose `.tar.gz` the test writes.
 */
final class ZigReleaseTest extends ToolchainTestCase
{
    private const array VARIABLES = [
        'http_proxy',
        'HTTP_PROXY',
        'https_proxy',
        'HTTPS_PROXY',
        'no_proxy',
        'NO_PROXY',
    ];

    private const string BASE = 'zig-test-0.17.1';

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIABLES as $variable) {
            $this->previous[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $variable => $value) {
            putenv(is_string($value) ? $variable . '=' . $value : $variable);
        }

        parent::tearDown();
    }

    public function testInstallsTheStoreArchiveIntoItsVersionsDirectoryOfTheHome(): void
    {
        $output = new BufferedOutput();

        $zig = $this->release($this->publishTar())->install($output);

        self::assertSame($this->home . '/tools/zig/0.17.1/zig', $zig->executable);
        self::assertSame([
            'ZIG_GLOBAL_CACHE_DIR' => $this->home . '/cache/zig/global',
            'ZIG_LOCAL_CACHE_DIR'  => $this->home . '/cache/zig/local',
        ], $zig->environment);
        self::assertSame("Downloading Zig 0.17.1.\n", $output->fetch());
        self::assertStringEqualsFile($this->home . '/tools/zig/0.17.1/lib/std.zig', 'pub const std = {};');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
        self::assertDirectoryDoesNotExist($this->home . '/pkgroot');
        self::assertDirectoryDoesNotExist($this->home . '/downloads');
    }

    public function testInstallsNothingOnceTheReleaseIsInstalled(): void
    {
        $release = $this->release($this->publishTar());
        $release->install(new BufferedOutput());
        self::assertTrue(unlink($this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz'));
        $output = new BufferedOutput();

        $zig = $release->install($output);

        self::assertSame('', $output->fetch());
        self::assertFileExists($zig->executable);
    }

    public function testTakesOverTheZigOfThisReleaseThatStaticPhpCliInstalled(): void
    {
        $installed = $this->home . '/pkgroot/' . Platform::current() . '/zig';
        $this->executable($installed . '/zig', 'echo 0.17.1');
        self::assertNotFalse(file_put_contents($installed . '/lib', 'the library'));
        $output = new BufferedOutput();

        $zig = $this->release($this->publishTar())->install($output);

        self::assertSame('', $output->fetch());
        self::assertSame($this->home . '/tools/zig/0.17.1/zig', $zig->executable);
        self::assertStringEqualsFile($this->home . '/tools/zig/0.17.1/lib', 'the library');
        self::assertDirectoryDoesNotExist($installed);
    }

    public function testDownloadsTheReleaseWhenStaticPhpCliInstalledAnotherOne(): void
    {
        $installed = $this->home . '/pkgroot/' . Platform::current() . '/zig';
        $this->executable($installed . '/zig', 'echo 0.16.0');
        $output = new BufferedOutput();

        $zig = $this->release($this->publishTar())->install($output);

        self::assertSame("Downloading Zig 0.17.1.\n", $output->fetch());
        self::assertStringEqualsFile($this->home . '/tools/zig/0.17.1/lib/std.zig', 'pub const std = {};');
        self::assertSame($this->home . '/tools/zig/0.17.1/zig', $zig->executable);
        self::assertFileExists($installed . '/zig');
    }

    public function testReplacesAnInstallationOfTheReleaseThatDoesNotWork(): void
    {
        $this->executable($this->home . '/tools/zig/0.17.1/zig', 'exit 1');

        $this->release($this->publishTar())->install(new BufferedOutput());

        self::assertStringEqualsFile($this->home . '/tools/zig/0.17.1/lib/std.zig', 'pub const std = {};');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testRefusesAStoreArchiveWhoseTarStreamIsNotTheOfficialOne(): void
    {
        $tar = $this->publishTar();
        $tar['stream'] = str_repeat('0', 64);

        try {
            $this->release($tar)->install(new BufferedOutput());
            self::fail('A tar stream with another digest than the official one was installed.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz does not hold '
                . 'the tar stream of the official archive ' . self::BASE . '.tar.xz.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->home . '/tools/zig');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testRefusesAStoreArchiveWhoseTarStreamIsLongerThanTheOfficialOne(): void
    {
        $tar = $this->publishTar();
        $tar['size'] -= 512;

        try {
            $this->release($tar)->install(new BufferedOutput());
            self::fail('A tar stream longer than the official one was installed.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz holds more '
                . 'than ' . $tar['size'] . ' bytes.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->home . '/tools/zig');
    }

    public function testRefusesAZigThatDoesNotReportTheVersion(): void
    {
        try {
            $this->release($this->publishTar('0.16.0'))->install(new BufferedOutput());
            self::fail('A Zig of another version was installed.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The Zig of file://' . $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz does not report the '
                . 'version 0.17.1.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->home . '/tools/zig');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testTakesTheStoreArchiveFromTheMirrorThatTheVariableNames(): void
    {
        $output = new BufferedOutput();
        // Nothing listens there, so the download fails and names the address it was given.
        putenv('SKERNEL_PARTS_STORE=https://127.0.0.1:1/skernel-parts');

        try {
            $this->release($this->publishTar(), true)->install($output);
            self::fail('A mirror that cannot be reached must stop the installation.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to download https://127.0.0.1:1/skernel-parts/zig-0.17.1/' . self::BASE . '.tar.gz.',
                $exception->getMessage(),
            );
        }

        self::assertSame("Downloading Zig 0.17.1 from 127.0.0.1.\n", $output->fetch());
    }

    /**
     * Writes a Zig release as a tar, and the parts store's `.tar.gz` of it below the home.
     *
     * @param string $version The version that the Zig of the tar reports
     *
     * @return array{stream: string, size: int} The digest and the bytes of the tar stream
     */
    private function publishTar(string $version = '0.17.1'): array
    {
        $tar = $this->home . '/' . self::BASE . '.tar';
        $archive = new PharData($tar);
        $archive->addFromString(self::BASE . '/zig', "#!/bin/sh\necho " . $version . "\n");
        $archive[self::BASE . '/zig']->chmod(0o755);
        $archive->addFromString(self::BASE . '/lib/std.zig', 'pub const std = {};');
        unset($archive);
        self::assertTrue(mkdir($this->home . '/store/zig-0.17.1', 0o700, true));
        self::assertNotFalse(file_put_contents(
            $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz',
            (string) gzencode((string) file_get_contents($tar), 9),
        ));
        $published = [
            'stream' => (string) hash_file('sha256', $tar),
            'size'   => (int) filesize($tar),
        ];
        self::assertTrue(unlink($tar));

        return $published;
    }

    /**
     * @param array{stream: string, size: int} $tar
     * @param bool                             $mirror Whether the store is the one that SKERNEL_PARTS_STORE names
     */
    private function release(array $tar, bool $mirror = false): ZigRelease
    {
        return new ZigRelease(new Home(), $mirror ? null : 'file://' . $this->home . '/store/', [
            Platform::current() => [
                self::BASE,
                $tar['stream'],
                $tar['size'],
            ],
        ]);
    }
}
