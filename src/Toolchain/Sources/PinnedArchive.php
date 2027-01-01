<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_all;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * An archive that SKERNEL's source manifest pins by the content of its tar stream: a source of a build, or a tool such
 * as static-php-cli's pkg-config.
 *
 * @internal
 */
final readonly class PinnedArchive
{
    /** The file names that the parts store gives a pinned archive */
    private const string FILE = '~\A[A-Za-z0-9._+-]+\.tar\.gz\z~';

    /** The paths of members that an archive of a tool unpacks, and where they go */
    private const string MEMBER = '~\A[A-Za-z0-9._+-]+(?:/[A-Za-z0-9._+-]+)*\z~';

    /**
     * @param string                $name      The name of the source, as static-php-cli names it, or of the tool
     * @param string                $file      The name of the archive in the parts store
     * @param string                $tarSha256 The SHA-256 digest of the tar stream
     * @param int                   $tarBytes  The bytes of the tar stream
     * @param array<string, string> $extract   For a tool, the path of each member to unpack by its path in the tar
     *                                         stream, relative to where the tool is installed
     */
    public function __construct(
        public string $name,
        public string $version,
        public string $file,
        public string $tarSha256,
        public int    $tarBytes,
        public array  $extract = [],
    )
    {
    }

    /**
     * Reads the entry of an archive from a source manifest.
     *
     * @param string $manifest The manifest in messages
     *
     * @throws RuntimeException When the entry lacks a field or holds a value that this SKERNEL does not accept
     */
    public static function of(string $name, mixed $entry, string $manifest): self
    {
        $extract = is_array($entry) ? $entry['extract'] ?? [] : null;

        if (
            !is_array($entry)
            || !is_string($entry['version'] ?? null)
            || !is_string($entry['file'] ?? null)
            || 1 !== preg_match(self::FILE, $entry['file'])
            || !is_string($entry['tar-sha256'] ?? null)
            || 1 !== preg_match('~\A[0-9a-f]{64}\z~', $entry['tar-sha256'])
            || !is_int($entry['tar-bytes'] ?? null)
            || 0 >= $entry['tar-bytes']
            || !is_array($extract)
            || !array_all(
                $extract,
                static fn(mixed $target, int|string $member): bool => is_string($member)
                    && is_string($target)
                    && 1 === preg_match(self::MEMBER, $member)
                    && 1 === preg_match(self::MEMBER, $target),
            )
        ) {
            throw new RuntimeException(
                sprintf('%s pins %s in a form that this SKERNEL does not read.', $manifest, $name),
            );
        }

        return new self($name, $entry['version'], $entry['file'], $entry['tar-sha256'], $entry['tar-bytes'], $extract);
    }
}
