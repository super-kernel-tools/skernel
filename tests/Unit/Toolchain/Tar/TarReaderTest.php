<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Tar;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Toolchain\Tar\TarInput;
use Src\Toolchain\Tar\TarReader;
use Src\Toolchain\Tar\TarStream;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function array_map;
use function array_sum;
use function chmod;
use function chr;
use function decoct;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function filesize;
use function fopen;
use function gzencode;
use function hash;
use function implode;
use function is_file;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function mkdir;
use function ord;
use function readlink;
use function sprintf;
use function str_pad;
use function str_repeat;
use function str_split;
use function strlen;
use function strrpos;
use function substr;
use function substr_replace;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const STR_PAD_LEFT;

/**
 * Unpacks tar streams whose headers the test writes byte by byte, in the ustar, pax, and GNU layouts, and archives
 * that GNU tar writes, and refuses what would leave the directory or is not a whole archive.
 */
final class TarReaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-tar-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory . '/target', 0o700, true));
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        Directory::remove($this->directory);
    }

    public function testUnpacksUstarFilesDirectoriesAndLinksWithTheirModes(): void
    {
        $long = str_repeat('d', 90) . '/' . str_repeat('f', 90);
        $tar = $this->archive([
            $this->entry('zig/', '5', '', 0o755),
            $this->entry('zig/zig', '0', "#!/bin/sh\necho 0.17.1\n", 0o755),
            $this->entry('zig/lib/std.zig', '0', 'pub const std = {};', 0o644),
            $this->entry('zig/lib/link', '2', '', 0o777, 'std.zig'),
            $this->entry('zig/' . $long, '0', 'long', 0o600),
        ]);

        [$size, $digest] = $this->extract($tar);

        self::assertSame(strlen($tar), $size);
        self::assertSame(hash('sha256', $tar), $digest);
        self::assertStringEqualsFile($this->directory . '/target/zig', "#!/bin/sh\necho 0.17.1\n");
        self::assertSame('755', decoct(fileperms($this->directory . '/target/zig') & 0o777));
        self::assertSame('644', decoct(fileperms($this->directory . '/target/lib/std.zig') & 0o777));
        self::assertSame('std.zig', readlink($this->directory . '/target/lib/link'));
        self::assertStringEqualsFile($this->directory . '/target/' . $long, 'long');
        self::assertSame('600', decoct(fileperms($this->directory . '/target/' . $long) & 0o777));
    }

    public function testTakesThePathLinkTargetAndSizeOfAPaxHeader(): void
    {
        $path = 'zig/' . str_repeat('p', 150) . '/' . str_repeat('q', 150);
        $target = str_repeat('t', 200);
        $tar = $this->archive([
            $this->entry('ignored', 'g', $this->pax([
                'comment' => 'global',
            ]), 0o644),
            $this->entry('PaxHeaders/1', 'x', $this->pax([
                'path'  => $path,
                'size'  => '5',
                'mtime' => '1.5',
            ]), 0o644),
            // The header's own size is what a pax size replaces.
            substr_replace($this->entry('short', '0', '', 0o644), '', 512) . $this->padded('12345'),
            $this->entry('PaxHeaders/2', 'x', $this->pax([
                'path'     => 'zig/link',
                'linkpath' => $target,
            ]), 0o644),
            $this->entry('short-link', '2', '', 0o777, 'short'),
        ]);

        $this->extract($tar);

        self::assertStringEqualsFile(
            $this->directory . '/target/' . str_repeat('p', 150) . '/' . str_repeat('q', 150),
            '12345',
        );
        self::assertSame($target, readlink($this->directory . '/target/link'));
    }

    public function testTakesTheLongNameAndLinkTargetOfGnuEntriesAndIgnoresTheirPrefixBytes(): void
    {
        $name = 'zig/' . str_repeat('n', 150);
        $target = str_repeat('k', 150);
        $tar = $this->archive([
            $this->entry('././@LongLink', 'L', $name . "\0", 0o644, '', 'gnu'),
            $this->entry(substr($name, 0, 100), '0', 'gnu', 0o644, '', 'gnu', 'atime and ctime live here'),
            $this->entry('././@LongLink', 'K', $target . "\0", 0o644, '', 'gnu'),
            $this->entry('zig/link', '2', '', 0o777, substr($target, 0, 100), 'gnu'),
        ]);

        $this->extract($tar);

        self::assertStringEqualsFile($this->directory . '/target/' . str_repeat('n', 150), 'gnu');
        self::assertSame($target, readlink($this->directory . '/target/link'));
    }

    public function testReadsASizeInBaseTwoHundredFiftySix(): void
    {
        $entry = $this->entry('zig/file', '0', '', 0o644);
        // 300 bytes as a base-256 number: the high bit marks it, and the last two bytes hold 0x01 0x2C.
        $entry = $this->checksummed(
            substr_replace($entry, chr(0x80) . str_repeat("\0", 9) . chr(0x01) . chr(0x2C), 124, 12),
        );
        $tar = $this->archive([
            substr($entry, 0, 512) . $this->padded(str_repeat('b', 300)),
        ]);

        $this->extract($tar);

        self::assertStringEqualsFile($this->directory . '/target/file', str_repeat('b', 300));
    }

    public function testReplacesAFileOrLinkOfTheSameNameThatAnEarlierEntryMade(): void
    {
        $tar = $this->archive([
            $this->entry('zig/a', '0', 'first', 0o644),
            $this->entry('zig/a', '2', '', 0o777, 'b'),
            $this->entry('zig/b', '2', '', 0o777, 'c'),
            $this->entry('zig/b', '0', 'second', 0o644),
        ]);

        $this->extract($tar);

        self::assertSame('b', readlink($this->directory . '/target/a'));
        self::assertTrue(is_file($this->directory . '/target/b'));
        self::assertStringEqualsFile($this->directory . '/target/b', 'second');
    }

    public function testUnpacksAGzipStreamInConstantMemory(): void
    {
        $content = str_repeat("\0\1\2\3", 4 * 1024 * 1024);
        $tar = $this->archive([
            $this->entry('zig/big', '0', $content, 0o644),
        ]);
        self::assertNotFalse(file_put_contents($this->directory . '/archive.tar.gz', gzencode($tar, 1)));
        $expected = hash('sha256', $tar);
        $length = strlen($tar);
        unset($content, $tar);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $source = fopen('compress.zlib://' . $this->directory . '/archive.tar.gz', 'rb');
        self::assertNotFalse($source);

        try {
            $stream = new TarStream($source, 'the archive', $length);
            TarReader::extract(new TarInput($stream), $this->directory . '/target', 1);
            [$size, $digest] = $stream->finish();
        } finally {
            fclose($source);
        }

        self::assertSame($length, $size);
        self::assertSame($expected, $digest);
        self::assertSame(16 * 1024 * 1024, (int) filesize($this->directory . '/target/big'));
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testUnpacksThePaxAndGnuArchivesOfGnuTar(): void
    {
        $tar = new ExecutableFinder()->find('tar');

        if (null === $tar) {
            self::markTestSkipped('GNU tar is not installed.');
        }

        $source = $this->directory . '/source/zig-0.17.1';
        $long = str_repeat('l', 120) . '/' . str_repeat('m', 120);
        self::assertTrue(mkdir($source . '/' . $long, 0o755, true));
        self::assertNotFalse(file_put_contents($source . '/' . $long . '/' . str_repeat('x', 110) . '.zig', 'deep'));
        self::assertNotFalse(file_put_contents($source . '/zig', 'zig'));
        self::assertTrue(chmod($source . '/zig', 0o755));
        self::assertTrue(symlink('zig', $source . '/zig-link'));
        self::assertTrue(symlink('../zig', $source . '/' . str_repeat('l', 120) . '/up'));

        foreach ([
            'pax',
            'gnu',
        ] as $format) {
            $archive = $this->directory . '/' . $format . '.tar';
            $process = new Process([
                $tar,
                '--format=' . $format,
                '-cf',
                $archive,
                '-C',
                $this->directory . '/source',
                'zig-0.17.1',
            ]);
            self::assertSame(0, $process->run(), $process->getErrorOutput());
            $target = $this->directory . '/' . $format;
            self::assertTrue(mkdir($target));

            $this->extract((string) file_get_contents($archive), $target);

            self::assertStringEqualsFile($target . '/' . $long . '/' . str_repeat('x', 110) . '.zig', 'deep', $format);
            self::assertSame('755', decoct(fileperms($target . '/zig') & 0o777), $format);
            self::assertSame('zig', readlink($target . '/zig-link'), $format);
            self::assertSame('../zig', readlink($target . '/' . str_repeat('l', 120) . '/up'), $format);
        }
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function refusedArchives(): iterable
    {
        yield 'an absolute path' => [
            [
                self::header('/etc/passwd', '0', 0, 0o644),
            ],
            'the archive holds /etc/passwd, which leads out of the directory it is unpacked into.',
        ];

        yield 'a path that goes up' => [
            [
                self::header('zig/../../outside', '0', 0, 0o644),
            ],
            'the archive holds zig/../../outside, which leads out of the directory it is unpacked into.',
        ];

        yield 'a link to an absolute path' => [
            [
                self::header('zig/link', '2', 0, 0o777, '/etc'),
            ],
            'the archive holds the symbolic link zig/link to /etc, which leads out of the directory it is unpacked into.',
        ];

        yield 'a link that goes up too far' => [
            [
                self::header('zig/lib/link', '2', 0, 0o777, '../../outside'),
            ],
            'the archive holds the symbolic link zig/lib/link to ../../outside, which leads out of the directory it is '
            . 'unpacked into.',
        ];

        yield 'a link that goes up after it went down' => [
            [
                self::header('zig/link', '2', 0, 0o777, 'lib/../..'),
            ],
            'the archive holds the symbolic link zig/link to lib/../.., which leads out of the directory it is unpacked '
            . 'into.',
        ];

        yield 'a file through a link' => [
            [
                self::header('zig/lib', '2', 0, 0o777, '.'),
                self::header('zig/lib/file', '0', 0, 0o644),
            ],
            'the archive holds zig/lib/file, which passes through %s/target/lib, a symbolic link or a file that it '
            . 'holds.',
        ];

        yield 'a hard link' => [
            [
                self::header('zig/hard', '1', 0, 0o644, 'zig/zig'),
            ],
            'the archive holds zig/hard of the type a hard link, which SKERNEL does not unpack.',
        ];

        yield 'a device' => [
            [
                self::header('zig/device', '3', 0, 0o644),
            ],
            "the archive holds zig/device of the type '3', which SKERNEL does not unpack.",
        ];
    }

    /**
     * @param list<string> $entries
     */
    #[DataProvider('refusedArchives')]
    public function testRefusesWhatLeadsOutOfTheDirectoryOrIsNotAFileADirectoryOrALink(
        array  $entries,
        string $message,
    ): void
    {
        try {
            $this->extract($this->archive($entries));
            self::fail('A refused archive was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame(sprintf($message, $this->directory), $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->directory . '/outside');
    }

    public function testRefusesAHeaderWhoseChecksumDiffers(): void
    {
        $entry = $this->entry('zig/file', '0', 'content', 0o644);
        $entry[0] = 'Z';

        try {
            $this->extract($this->archive([
                $entry,
            ]));
            self::fail('The stream was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame('the archive holds a header whose checksum does not match.', $exception->getMessage());
        }
    }

    public function testRefusesAStreamThatEndsWithinAFile(): void
    {
        $tar = $this->archive([
            $this->entry('zig/file', '0', str_repeat('c', 2000), 0o644),
        ]);

        try {
            $this->extract(substr($tar, 0, 1500));
            self::fail('The stream was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame('the archive ends before its end-of-archive entry.', $exception->getMessage());
        }
    }

    public function testRefusesAStreamThatEndsBeforeItsEndOfArchiveEntry(): void
    {
        try {
            $this->extract($this->entry('zig/file', '0', 'content', 0o644));
            self::fail('The stream was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame('the archive ends before its end-of-archive entry.', $exception->getMessage());
        }
    }

    public function testRefusesAStreamLongerThanItsLimit(): void
    {
        $tar = $this->archive([
            $this->entry('zig/file', '0', str_repeat('c', 5000), 0o644),
        ]);

        try {
            $this->extract($tar, null, 4096);
            self::fail('The stream was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame('the archive holds more than 4096 bytes.', $exception->getMessage());
        }
    }

    /**
     * Writes the header of an entry, whose checksum it computes.
     *
     * @param 'gnu'|'ustar' $layout Whether the magic is GNU's, whose prefix bytes hold other fields, or ustar's
     * @param string        $prefix What the 155 bytes of ustar's prefix hold
     */
    private static function header(
        string $name,
        string $type,
        int    $size,
        int    $mode,
        string $link = '',
        string $layout = 'ustar',
        string $prefix = '',
    ): string
    {
        // ustar splits a long name at a slash into its prefix and its name.
        if ('ustar' === $layout && 100 < strlen($name) && '' === $prefix) {
            $slash = strrpos(substr($name, 0, 156), '/');
            self::assertIsInt($slash);
            $prefix = substr($name, 0, $slash);
            $name = substr($name, $slash + 1);
        }

        $octal = static fn(int $number, int $length): string => str_pad(
            decoct($number),
            $length - 1,
            '0',
            STR_PAD_LEFT,
        ) . "\0";
        $block = str_pad($name, 100, "\0")
            . $octal($mode, 8)
            . $octal(1000, 8)
            . $octal(1000, 8)
            . $octal($size, 12)
            . $octal(0, 12)
            . '        '
            . $type
            . str_pad($link, 100, "\0")
            . ('gnu' === $layout ? "ustar  \0" : "ustar\x0000")
            . str_pad('user', 32, "\0")
            . str_pad('group', 32, "\0")
            . str_repeat("\0", 16)
            . str_pad($prefix, 155, "\0");

        return self::checksum(str_pad($block, 512, "\0"));
    }

    /** Writes the checksum of a header into it */
    private static function checksum(string $block): string
    {
        $block = substr_replace($block, '        ', 148, 8);
        $sum = array_sum(array_map(ord(...), str_split(substr($block, 0, 512))));

        return substr_replace($block, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
    }

    /**
     * Writes an entry: its header and its contents, padded to whole blocks.
     *
     * @param 'gnu'|'ustar' $layout Whether the magic is GNU's or ustar's
     * @param string        $prefix What the 155 bytes of ustar's prefix hold
     */
    private function entry(
        string $name,
        string $type,
        string $content,
        int    $mode,
        string $link = '',
        string $layout = 'ustar',
        string $prefix = '',
    ): string
    {
        return self::header($name, $type, strlen($content), $mode, $link, $layout, $prefix) . $this->padded($content);
    }

    /** Recomputes the checksum of the header at the start of an entry */
    private function checksummed(string $entry): string
    {
        return self::checksum(substr($entry, 0, 512)) . substr($entry, 512);
    }

    /** Pads contents to whole blocks */
    private function padded(string $content): string
    {
        return $content . str_repeat("\0", (512 - strlen($content) % 512) % 512);
    }

    /**
     * @param array<string, string> $records
     */
    private function pax(array $records): string
    {
        $pax = '';

        foreach ($records as $key => $value) {
            // The length counts its own digits.
            $record = ' ' . $key . '=' . $value . "\n";
            $length = strlen($record) + strlen((string) strlen($record));
            $length = strlen($record) + strlen((string) $length);
            $pax .= $length . $record;
        }

        return $pax;
    }

    /**
     * Ends entries with the two blocks of zeros and pads them to a record of 20 blocks, as tar does.
     *
     * @param list<string> $entries
     */
    private function archive(array $entries): string
    {
        $tar = implode('', $entries) . str_repeat("\0", 1024);

        return $tar . str_repeat("\0", (10240 - strlen($tar) % 10240) % 10240);
    }

    /**
     * Unpacks a tar stream, leaving out the one directory that holds everything.
     *
     * @return array{int, string} The bytes of the stream and its SHA-256 digest
     */
    private function extract(string $tar, ?string $target = null, int $limit = 1 << 40): array
    {
        self::assertNotFalse(file_put_contents($this->directory . '/archive.tar', $tar));
        $source = fopen($this->directory . '/archive.tar', 'rb');
        self::assertNotFalse($source);

        try {
            $stream = new TarStream($source, 'the archive', $limit);
            TarReader::extract(new TarInput($stream), $target ?? $this->directory . '/target', 1);

            return $stream->finish();
        } finally {
            fclose($source);
        }
    }
}
