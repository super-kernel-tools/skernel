<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\Download;
use Src\Toolchain\Exception\DownloadNotFoundException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function file_put_contents;
use function glob;
use function hash;

use const GLOB_BRACE;

final class DownloadTest extends ToolchainTestCase
{
    public function testPublishesAFileWhoseDigestMatches(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/source', 'runtime'));

        Download::file(
            'file://' . $this->home . '/source',
            $this->home . '/target',
            hash('sha256', 'runtime'),
            'the runtime',
            new NullOutput(),
        );

        self::assertStringEqualsFile($this->home . '/target', 'runtime');
    }

    public function testRefusesAFileOfAnotherSizeThanExpected(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/source', 'runtime'));

        try {
            Download::files([
                [
                    'url'    => 'file://' . $this->home . '/source',
                    'target' => $this->home . '/target',
                    'sha256' => hash('sha256', 'runtime'),
                    'size'   => 8,
                ],
            ], 'a part', new NullOutput());
            self::fail('A download of another size than expected must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/source has 7 bytes instead of the expected 8.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/target');
    }

    public function testDownloadsNothingForAnEmptyList(): void
    {
        $output = new BufferedOutput();

        Download::files([], 'no parts', $output);

        self::assertSame('', $output->fetch());
    }

    public function testAcceptsADownloadThatReachesTheMinimumSpeed(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/source', 'runtime'));

        Download::file(
            'file://' . $this->home . '/source',
            $this->home . '/target',
            hash('sha256', 'runtime'),
            'the runtime',
            new NullOutput(),
            1,
            3600,
        );

        self::assertStringEqualsFile($this->home . '/target', 'runtime');
    }

    public function testAbandonsADownloadBelowTheMinimumSpeed(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/source', 'runtime'));

        try {
            Download::file(
                'file://' . $this->home . '/source',
                $this->home . '/target',
                hash('sha256', 'runtime'),
                'the runtime',
                new NullOutput(),
                1_000_000_000_000,
                0,
            );
            self::fail('A download below the minimum speed must be abandoned.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/source is too slow.',
                $exception->getMessage(),
            );
        }

        self::assertSame([
            $this->home . '/source',
        ], glob($this->home . '/{,.}*[!.]', GLOB_BRACE));
    }

    public function testReportsAMissingLocalFileAsNotFound(): void
    {
        try {
            Download::contents('file://' . $this->home . '/missing', new NullOutput());
            self::fail('A missing local file must be reported as not found.');
        } catch (DownloadNotFoundException $exception) {
            self::assertSame('Unable to download file://' . $this->home . '/missing.', $exception->getMessage());
        }
    }

    public function testDiscardsAFileWhoseDigestDiffers(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/source', 'tampered'));

        try {
            Download::file(
                'file://' . $this->home . '/source',
                $this->home . '/target',
                hash('sha256', 'runtime'),
                'the runtime',
                new NullOutput(),
            );
            self::fail('A download with a different digest must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/source does not match its expected checksum.',
                $exception->getMessage(),
            );
        }

        self::assertSame([
            $this->home . '/source',
        ], glob($this->home . '/{,.}*[!.]', GLOB_BRACE));
    }
}
