<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_all;
use function array_is_list;
use function file_get_contents;
use function hash;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;
use function substr;

/**
 * SKERNEL's source manifest: the sources of a build that depend neither on the PHP version nor on the PECL releases of
 * a project, each pinned by the digest and size of its tar stream, the extensions that they serve on each platform, and
 * static-php-cli's pkg-config for each platform.
 *
 * The file is a byte-for-byte copy of `sources/manifest.json` of the parts store's repository, which publishes its
 * archives as the release `sources-<digest>`. Its digest, the first 16 hex characters of the file's SHA-256, names that
 * release and is part of the recipe of every build, so a new manifest builds every runtime anew.
 *
 * @internal
 */
final readonly class SourceManifest
{
    /** The manifest that SKERNEL carries */
    private const string FILE = __DIR__ . '/manifest.json';

    /** The first 16 hex characters of the SHA-256 of the file */
    public string $digest;

    /** @var list<PinnedArchive> The sources of a build, in the order of the manifest */
    public array $sources;

    /** @var array<string, list<string>> The extensions whose sources the manifest pins, by platform */
    public array $extensions;

    /** @var array<string, array<string, PinnedArchive>> The tools, by name and platform */
    public array $tools;

    /**
     * @param string $file The manifest, or the one that SKERNEL carries
     *
     * @throws RuntimeException When the file cannot be read or is not a source manifest that this SKERNEL reads
     */
    public function __construct(string $file = self::FILE)
    {
        $contents = @file_get_contents($file);
        $manifest = false === $contents ? null : json_decode($contents, true);
        $unread = sprintf('%s is not a source manifest that this SKERNEL reads.', $file);

        if (
            !is_array($manifest)
            || 1 !== ($manifest['format'] ?? null)
            || !is_array($manifest['sources'] ?? null)
            || !is_array($manifest['extensions'] ?? null)
            || !is_array($manifest['tools'] ?? null)
        ) {
            throw new RuntimeException($unread);
        }

        $sources = [];

        foreach ($manifest['sources'] as $name => $entry) {
            $sources[] = PinnedArchive::of((string) $name, $entry, $file);
        }

        $extensions = [];

        foreach ($manifest['extensions'] as $platform => $names) {
            if (
                !is_array($names)
                || !array_is_list($names)
                || !array_all($names, static fn(mixed $name): bool => is_string($name))
            ) {
                throw new RuntimeException($unread);
            }

            $extensions[(string) $platform] = $names;
        }

        $tools = [];

        foreach ($manifest['tools'] as $name => $platforms) {
            foreach (is_array($platforms) ? $platforms : throw new RuntimeException($unread) as $platform => $entry) {
                $tools[(string) $name][(string) $platform] = PinnedArchive::of((string) $name, $entry, $file);
            }
        }

        $this->digest = substr(hash('sha256', (string) $contents), 0, 16);
        $this->sources = $sources;
        $this->extensions = $extensions;
        $this->tools = $tools;
    }
}
