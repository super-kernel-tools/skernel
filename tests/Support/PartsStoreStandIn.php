<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use Phar;
use PharData;
use PHPUnit\Framework\Assert;

use function basename;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function glob;
use function hash;
use function hash_file;
use function is_dir;
use function json_decode;
use function json_encode;
use function ksort;
use function mkdir;
use function preg_replace;
use function rename;
use function sort;
use function sprintf;
use function str_replace;
use function substr;
use function uniqid;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Stands in for a release of the parts store: packs a set that PartsSetStandIn wrote, as the store's pack-parts.php
 * does, into one archive for each group and the index of its platform with the archive of each group.
 */
final class PartsStoreStandIn
{
    /**
     * @param string $set     A set of parts with an index
     * @param string $release The directory of the release, which receives the archives and `<platform>.json`
     *
     * @return array<string, mixed> The published index
     */
    public static function publish(string $set, string $release): array
    {
        $index = json_decode((string) file_get_contents($set . '/index.json'), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($index);
        $groups = [];

        foreach ($index['objects'] as $object) {
            $group = 'core' === $object['group'] ? 'core' : 'ext/' . $object['group'];

            foreach ($object['variants'] ?? [] as $variant) {
                $groups[$group][] = substr($object['file'], 0, -2) . '.' . $variant . '.o';
            }

            if (!isset($object['variants'])) {
                $groups[$group][] = $object['file'];
            }
        }

        foreach ($index['libraries'] as $library) {
            $groups['lib/' . $library][] = 'lib/' . $library;
        }

        foreach ($index['stubs'] as $stub) {
            $groups['stubs'][] = $stub;
        }

        $digests = $index['sha256'];

        foreach (glob($set . '/license/*') ?: [] as $license) {
            $groups['license'][] = 'license/' . basename($license);
            $digests['license/' . basename($license)] = hash_file('sha256', $license);
        }

        if (!is_dir($release)) {
            Assert::assertTrue(mkdir($release, 0o700, true));
        }

        ksort($groups);
        $index['archives'] = [];

        foreach ($groups as $group => $files) {
            sort($files);
            $content = [];

            foreach ($files as $file) {
                $content[$file] = $digests[$file];
            }

            $name = sprintf(
                '%s-%s-%s.tar.gz',
                $index['platform'],
                preg_replace('/[^A-Za-z0-9._-]/', '-', str_replace('/', '-', $group)),
                substr(hash('sha256', (string) json_encode($content, JSON_UNESCAPED_SLASHES)), 0, 16),
            );
            // Phar keeps an archive that it opened by its path, so each archive is built under a name of its own.
            $tar = $release . '/' . uniqid('group-', true) . '.tar';
            $archive = new PharData($tar);

            foreach ($files as $file) {
                $archive->addFile($set . '/' . $file, $file);
            }

            $archive->compress(Phar::GZ);
            unset($archive);
            Assert::assertTrue(unlink($tar));
            Assert::assertTrue(rename($tar . '.gz', $release . '/' . $name));
            $index['archives'][$group] = [
                'name'   => $name,
                'sha256' => hash_file('sha256', $release . '/' . $name),
                'size'   => filesize($release . '/' . $name),
                'files'  => $content,
            ];
        }

        self::write($release, $index);

        return $index;
    }

    /**
     * Replaces the index of a release, such as with a changed digest of an archive.
     *
     * @param array<string, mixed> $index
     */
    public static function write(string $release, array $index): void
    {
        Assert::assertNotFalse(file_put_contents(
            $release . '/' . $index['platform'] . '.json',
            (string) json_encode($index, JSON_UNESCAPED_SLASHES),
        ));
    }
}
