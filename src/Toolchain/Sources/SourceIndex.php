<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_is_list;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function sprintf;

/**
 * Reads the indexes that the parts store publishes of its sources: `index.json` of a release `sources-<digest>`, with
 * the SHA-256 and size of each archive, and `index.json` of the append-only releases `sources-php-src` and
 * `sources-pecl`, which also name the source and version of each archive.
 *
 * @internal
 */
final class SourceIndex
{
    /** The file names that an index may give an archive, which become a path and a URL */
    private const string FILE = '~\A[A-Za-z0-9_+-][A-Za-z0-9._+-]*\z~';

    /** The versions that an index of versioned sources may name */
    private const string VERSION = '~\A[0-9]+(?:\.[0-9]+)*(?:[A-Za-z][A-Za-z0-9]*)?\z~';

    /**
     * @param string $index  The answer of the store
     * @param string $url    The index in messages
     * @param string $digest The digest of the manifest whose release the index is of
     *
     * @return array<string, array{sha256: string, size: int}> The archives of the release by file name
     *
     * @throws RuntimeException When the answer is not an index of sources of that manifest that this SKERNEL reads
     */
    public static function archives(string $index, string $url, string $digest): array
    {
        $decoded = json_decode($index, true);

        if (
            !is_array($decoded)
            || 1 !== ($decoded['format'] ?? null)
            || !is_array($decoded['files'] ?? null)
            || !array_is_list($decoded['files'])
        ) {
            throw new RuntimeException(sprintf('%s is not an index of sources that this SKERNEL reads.', $url));
        }

        if ($digest !== ($decoded['manifest'] ?? null)) {
            throw new RuntimeException(sprintf('%s names the sources of another manifest than %s.', $url, $digest));
        }

        $archives = [];

        foreach ($decoded['files'] as $file) {
            if (
                !is_array($file)
                || !is_string($file['name'] ?? null)
                || 1 !== preg_match(self::FILE, $file['name'])
                || !is_string($file['sha256'] ?? null)
                || 1 !== preg_match('~\A[0-9a-f]{64}\z~', $file['sha256'])
                || !is_int($file['size'] ?? null)
                || 0 > $file['size']
            ) {
                throw new RuntimeException(sprintf('%s is not an index of sources that this SKERNEL reads.', $url));
            }

            $archives[$file['name']] = [
                'sha256' => $file['sha256'],
                'size'   => $file['size'],
            ];
        }

        return $archives;
    }

    /**
     * @param mixed  $index The decoded answer of the store
     * @param string $url   The index in messages
     *
     * @return list<array{name: string, version: string, file: string, sha256: string, size: int}> The archives of the
     *                                                                                             release
     *
     * @throws RuntimeException When the answer is not an index of versioned sources that this SKERNEL reads
     */
    public static function releases(mixed $index, string $url): array
    {
        if (
            !is_array($index)
            || 1 !== ($index['format'] ?? null)
            || !is_array($index['files'] ?? null)
            || !array_is_list($index['files'])
        ) {
            throw new RuntimeException(sprintf('%s is not an index of sources that this SKERNEL reads.', $url));
        }

        $releases = [];

        foreach ($index['files'] as $file) {
            if (
                !is_array($file)
                || !is_string($file['name'] ?? null)
                || !is_string($file['version'] ?? null)
                || 1 !== preg_match(self::VERSION, $file['version'])
                || !is_string($file['file'] ?? null)
                || 1 !== preg_match(self::FILE, $file['file'])
                || !is_string($file['sha256'] ?? null)
                || 1 !== preg_match('~\A[0-9a-f]{64}\z~', $file['sha256'])
                || !is_int($file['size'] ?? null)
                || 0 > $file['size']
            ) {
                throw new RuntimeException(sprintf('%s is not an index of sources that this SKERNEL reads.', $url));
            }

            $releases[] = [
                'name'    => $file['name'],
                'version' => $file['version'],
                'file'    => $file['file'],
                'sha256'  => $file['sha256'],
                'size'    => $file['size'],
            ];
        }

        return $releases;
    }
}
