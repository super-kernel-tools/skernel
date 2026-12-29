<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Platform;
use Src\Update\SelfUpdater;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function chmod;
use function clearstatcache;
use function file_put_contents;
use function fileperms;
use function hash;
use function is_file;
use function is_link;
use function mkdir;
use function symlink;

/**
 * Installs releases whose assets are local files, so that nothing is downloaded.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class SelfUpdaterTest extends ToolchainTestCase
{
    private string $binary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->binary = $this->home . '/skernel';
        self::assertNotFalse(file_put_contents($this->binary, 'old'));
        self::assertTrue(chmod($this->binary, 0o750));
    }

    public function testReplacesTheBinaryAndKeepsItsPermissions(): void
    {
        self::assertSame(
            'v2.0.0',
            new SelfUpdater()->install($this->binary, '1.0.0', $this->release(), new NullOutput()),
        );

        self::assertStringEqualsFile($this->binary, 'new');
        clearstatcache();
        self::assertSame(0o750, fileperms($this->binary) & 0o777);
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testNamesTheBinaryItDownloads(): void
    {
        $output = new BufferedOutput();

        new SelfUpdater()->install($this->binary, '1.0.0', $this->release(), $output);

        self::assertSame('Downloading SKERNEL v2.0.0 for ' . Platform::current() . ".\n", $output->fetch());
    }

    public function testLeavesABinaryOfTheLatestVersion(): void
    {
        self::assertNull(new SelfUpdater()->install($this->binary, 'v2.0.0', $this->release(), new NullOutput()));
        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testReplacesAnyOtherVersionEvenAHigherOne(): void
    {
        self::assertSame(
            'v2.0.0',
            new SelfUpdater()->install($this->binary, 'v3.0.0', $this->release(), new NullOutput()),
        );
        self::assertStringEqualsFile($this->binary, 'new');
    }

    public function testRefusesBeforeDownloadingWhenTheDirectoryCannotBeWritten(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'tampered'));
        self::assertTrue(chmod($this->home, 0o555));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A binary in a directory that cannot be written must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertSame('Unable to replace ' . $this->binary . '.', $exception->getMessage());
        } finally {
            self::assertTrue(chmod($this->home, 0o700));
        }

        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testKeepsTheBinaryWhenTheDownloadDoesNotMatchItsDigest(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'tampered'));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A download that does not match its digest must not be installed.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('does not match its expected checksum', $exception->getMessage());
        }

        self::assertStringEqualsFile($this->binary, 'old');
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testReplacesTheFileThatALinkNames(): void
    {
        self::assertTrue(mkdir($this->home . '/bin'));
        self::assertTrue(symlink($this->binary, $this->home . '/bin/skernel'));

        new SelfUpdater()->install($this->home . '/bin/skernel', '1.0.0', $this->release(), new NullOutput());

        self::assertStringEqualsFile($this->binary, 'new');
        self::assertTrue(is_link($this->home . '/bin/skernel'));
    }

    public function testRefusesAPackagedBinaryBeforeReadingTheLatestRelease(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/INSTALLER', "deb\n"));
        $output = new BufferedOutput();

        try {
            new SelfUpdater()->update($this->binary, '1.0.0', $output);
            self::fail('A binary that a package installed must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'SKERNEL was installed from its .deb package, so self-update replaces nothing.',
                $exception->getMessage(),
            );
        }

        self::assertSame('', $output->fetch());
        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testRefusesToInstallOverAPackagedBinary(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/INSTALLER', "rpm\n"));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A binary that a package installed must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'SKERNEL was installed from its .rpm package, so self-update replaces nothing.',
                $exception->getMessage(),
            );
        }

        self::assertStringEqualsFile($this->binary, 'old');
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testRejectsAReleaseWithoutABinaryForThisPlatform(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The SKERNEL release v2.0.0 has no binary named skernel-' . Platform::current() . '.',
        );

        new SelfUpdater()->install($this->binary, '1.0.0', [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name' => 'skernel-other',
                ],
            ],
        ], new NullOutput());
    }

    public function testRejectsABinaryWithoutADigest(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The SKERNEL release v2.0.0 reports no SHA-256 digest for skernel-' . Platform::current() . '.',
        );

        new SelfUpdater()->install($this->binary, '1.0.0', [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name'                 => 'skernel-' . Platform::current(),
                    'browser_download_url' => 'file://' . $this->home . '/asset',
                    'digest'               => null,
                ],
            ],
        ], new NullOutput());
    }

    /** @return array<string, mixed> A release as the GitHub API describes it, whose asset holds "new" */
    private function release(): array
    {
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'new'));

        return [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name'                 => 'skernel-' . Platform::current(),
                    'browser_download_url' => 'file://' . $this->home . '/asset',
                    'digest'               => 'sha256:' . hash('sha256', 'new'),
                ],
            ],
        ];
    }
}
