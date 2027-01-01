<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources;

use Src\Filesystem\Directory;
use Src\Toolchain\Tar\TarInput;
use Src\Toolchain\Tar\TarReader;
use Src\Toolchain\Tar\TarStream;
use Symfony\Component\Console\Exception\RuntimeException;

use function fclose;
use function fopen;
use function hash_equals;
use function sprintf;

/**
 * Accepts an archive of the parts store only when its tar stream is the one that SKERNEL's source manifest pins, which
 * no store or mirror can change: the `.tar.gz` is decompressed and read to its end, hashed and counted as it is read,
 * and refused once it grows past the pinned size.
 *
 * @internal
 */
final class PinnedStream
{
    /**
     * @param string      $archive The downloaded `.tar.gz`
     * @param string      $url     Where it was downloaded from, in messages
     * @param string|null $target  A directory to unpack the archive into as it is read, or null to read it only
     *
     * @throws RuntimeException When the archive cannot be decompressed or read, or does not hold the pinned tar stream
     */
    public static function check(string $archive, PinnedArchive $pin, string $url, ?string $target): void
    {
        if (null !== $target) {
            Directory::create($target);
        }

        $source = @fopen('compress.zlib://' . $archive, 'rb');

        if (false === $source) {
            throw new RuntimeException(sprintf('Unable to decompress %s.', $archive));
        }

        $mismatch = sprintf(
            'The download of %s does not hold the pinned source %s %s.',
            $url,
            $pin->name,
            $pin->version,
        );

        try {
            $stream = new TarStream($source, 'The download of ' . $url, $pin->tarBytes);

            if (null !== $target) {
                TarReader::extract(new TarInput($stream), $target, 0);
            }

            [$read, $hash] = $stream->finish();
        } catch (RuntimeException $exception) {
            throw new RuntimeException($mismatch, 0, $exception);
        } finally {
            fclose($source);
        }

        if ($pin->tarBytes !== $read || !hash_equals($pin->tarSha256, $hash)) {
            throw new RuntimeException($mismatch);
        }
    }
}
