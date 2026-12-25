<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use PHPUnit\Framework\Assert;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Platform;

use function dirname;
use function file_put_contents;
use function hash;
use function is_dir;
use function json_encode;
use function mkdir;
use function substr;

/**
 * Stands in for a set of parts that a build kept: an index with every entry that a link reads, and a file of each
 * part that the index names, with its digest.
 */
final class PartsSetStandIn
{
    /**
     * @param array<string, mixed> $index The entries that replace those of an empty set for PHP 8.4.29 on this
     *                                    platform; digests given under `sha256` replace those of the written files
     */
    public static function write(string $directory, array $index): void
    {
        $index += [
            'format'   => PartsExporter::FORMAT,
            'php'      => '8.4.29',
            'platform' => Platform::current(),
            'recipe'   => 'recipe',
            'target'   => 'x86_64-linux-musl',
            'programs' => [
                'cli' => [
                    'flags'     => [],
                    'libraries' => [],
                ],
                'micro' => [
                    'flags'     => [],
                    'libraries' => [],
                ],
            ],
            'objects'         => [],
            'libraries'       => [],
            'table'           => [],
            'loader'          => false,
            'zend-extensions' => [],
            'stubs'           => [],
            'extensions'      => [],
            'needs'           => [],
            'library-needs'   => [],
        ];
        $index['needs'] += [
            'core' => [
                'extensions' => [],
                'libraries'  => [],
                'system'     => [],
            ],
        ];
        $parts = [];

        foreach ($index['objects'] as $object) {
            if (isset($object['variants'])) {
                foreach ($object['variants'] as $variant) {
                    $parts[] = substr($object['file'], 0, -2) . '.' . $variant . '.o';
                }
            } else {
                $parts[] = $object['file'];
            }
        }

        foreach ($index['programs'] as $program) {
            foreach ($program['libraries'] as $library) {
                $parts[] = 'lib/' . $library;
            }
        }

        foreach ($index['stubs'] as $stub) {
            $parts[] = $stub;
        }

        $digests = [];

        if (!is_dir($directory)) {
            Assert::assertTrue(mkdir($directory, 0o700, true));
        }

        foreach ($parts as $part) {
            if (!is_dir(dirname($directory . '/' . $part))) {
                Assert::assertTrue(mkdir(dirname($directory . '/' . $part), 0o700, true));
            }

            Assert::assertNotFalse(file_put_contents($directory . '/' . $part, $part));
            $digests[$part] = hash('sha256', $part);
        }

        $index['sha256'] = ($index['sha256'] ?? []) + $digests;
        Assert::assertNotFalse(file_put_contents($directory . '/index.json', (string) json_encode($index)));
    }
}
