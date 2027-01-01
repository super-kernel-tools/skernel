<?php

declare(strict_types=1);

namespace Src\Toolchain\Tar;

use Symfony\Component\Console\Exception\RuntimeException;

use function fwrite;
use function min;
use function sprintf;
use function strlen;

/**
 * Reads the pieces of a tar stream that have a known length: headers and the records of pax and GNU entries whole, and
 * the contents of files a piece at a time into their files.
 *
 * @internal
 */
final readonly class TarInput
{
    /** Bytes of a file's contents read at a time */
    private const int CHUNK = 1048576;

    public function __construct(public TarStream $stream)
    {
    }

    /**
     * Reads exactly a number of bytes.
     *
     * @throws RuntimeException When the stream ends before, cannot be read, or grows past its limit
     */
    public function read(int $length): string
    {
        $data = '';

        while (strlen($data) < $length) {
            $data .= $this->stream->chunk($length - strlen($data));
        }

        return $data;
    }

    /**
     * Copies a number of bytes into a file, or passes over them without one, a piece at a time.
     *
     * @param resource|null $target The open file, or null to pass over the bytes
     * @param string        $file   The file in messages
     *
     * @throws RuntimeException When the stream ends before, cannot be read, or grows past its limit, or the file cannot
     *                          be written
     */
    public function copy(int $length, mixed $target, string $file): void
    {
        while (0 < $length) {
            $data = $this->stream->chunk(min($length, self::CHUNK));
            $length -= strlen($data);

            if (null !== $target && strlen($data) !== @fwrite($target, $data)) {
                throw new RuntimeException(sprintf('Unable to write %s.', $file));
            }
        }
    }
}
