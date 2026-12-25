<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;

use function basename;
use function dirname;
use function file_put_contents;
use function hash_file;
use function is_file;
use function json_encode;
use function rename;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Publishes the binaries of a managed runtime that a job staged, with the manifest that records how they were made.
 *
 * @internal
 */
final class RuntimeDirectory
{
    /**
     * Writes the manifest with the digests of both binaries and renames the staged directory to the runtime's own,
     * which a concurrent job may have published first.
     *
     * @param string               $staged   The directory that holds both binaries under the names of the runtime
     * @param array<string, mixed> $manifest What the manifest records besides the digests
     *
     * @throws RuntimeException When the manifest cannot be written or the runtime cannot be published
     */
    public static function publish(Runtime $runtime, string $staged, array $manifest): void
    {
        $php = basename($runtime->php);
        $micro = basename($runtime->micro);
        $manifest['sha256'] = [
            $php   => hash_file('sha256', $staged . '/' . $php),
            $micro => hash_file('sha256', $staged . '/' . $micro),
        ];
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (false === $encoded || false === file_put_contents($staged . '/manifest.json', $encoded . "\n")) {
            throw new RuntimeException(sprintf('Unable to write %s/manifest.json.', $staged));
        }

        $directory = dirname($runtime->php);
        Directory::create(dirname($directory));

        if (!@rename($staged, $directory) && !is_file($directory . '/manifest.json')) {
            throw new RuntimeException(sprintf('Unable to publish the runtime to %s.', $directory));
        }
    }
}
