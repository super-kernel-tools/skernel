<?php

declare(strict_types=1);

namespace Src\Toolchain\Tar;

use HashContext;
use Symfony\Component\Console\Exception\RuntimeException;

use function feof;
use function fread;
use function hash_final;
use function hash_init;
use function hash_update;
use function sprintf;
use function strlen;

/**
 * Reads a tar stream piece by piece while it hashes and counts what it reads, so that the stream is checked against
 * its pinned digest and size in the same pass that unpacks it, and is refused once it grows past its limit, before it
 * fills the disk.
 *
 * @internal
 */
final class TarStream
{
    /** Bytes read at a time when the stream is read to its end */
    private const int CHUNK = 1048576;

    private readonly HashContext $hash;

    private int $read = 0;

    /**
     * @param resource $source      The tar stream, such as a `compress.zlib://` stream of a `.tar.gz`
     * @param string   $description The archive in messages
     * @param int      $limit       The most bytes that the stream may hold
     */
    public function __construct(
        private readonly mixed $source,
        public readonly string $description,
        private readonly int   $limit,
    )
    {
        $this->hash = hash_init('sha256');
    }

    /**
     * Reads at most a number of bytes, and at least one.
     *
     * @throws RuntimeException When the stream has ended, cannot be read, or grows past its limit
     */
    public function chunk(int $length): string
    {
        $data = feof($this->source) ? '' : @fread($this->source, $length);

        if (false === $data) {
            throw new RuntimeException(sprintf('Unable to read %s.', $this->description));
        }

        if ('' === $data) {
            throw new RuntimeException(sprintf('%s ends before its end-of-archive entry.', $this->description));
        }

        hash_update($this->hash, $data);
        $this->read += strlen($data);

        if ($this->limit < $this->read) {
            throw new RuntimeException(sprintf('%s holds more than %d bytes.', $this->description, $this->limit));
        }

        return $data;
    }

    /**
     * Reads the stream to its end, which holds the padding of the last record.
     *
     * @return array{int, string} The bytes of the whole stream and its SHA-256 digest
     *
     * @throws RuntimeException When the stream cannot be read or grows past its limit
     */
    public function finish(): array
    {
        while (!feof($this->source)) {
            $data = @fread($this->source, self::CHUNK);

            if (false === $data) {
                throw new RuntimeException(sprintf('Unable to read %s.', $this->description));
            }

            hash_update($this->hash, $data);
            $this->read += strlen($data);

            if ($this->limit < $this->read) {
                throw new RuntimeException(sprintf('%s holds more than %d bytes.', $this->description, $this->limit));
            }
        }

        return [
            $this->read,
            hash_final($this->hash),
        ];
    }
}
