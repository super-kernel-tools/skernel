<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use function array_map;
use function array_search;
use function array_slice;
use function array_splice;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function is_file;
use function is_int;
use function is_string;
use function realpath;
use function str_ends_with;
use function str_starts_with;
use function substr;

/**
 * The link of one program of a build, read as what a set of parts repeats away from the build: its objects, the flags
 * that keep their meaning elsewhere, and the build's own static libraries in the order of the link.
 *
 * Search paths, include paths, definitions, warnings, and run paths name the build's directories and are left out.
 * On macOS a system library or framework is left out too, because a text stub of the set stands for it.
 *
 * @internal
 */
final readonly class LinkCommand
{
    /**
     * @param list<string> $objects   The objects, relative to PHP's sources
     * @param list<string> $flags     The flags of the link
     * @param list<string> $libraries The file names of the build's static libraries
     */
    public function __construct(public array $objects, public array $flags, public array $libraries)
    {
    }

    /**
     * @param list<string> $words The words of the link, its compiler first
     * @param string       $job   The job of the build, which holds its libraries
     */
    public static function parse(array $words, string $job, bool $macos): self
    {
        $written = array_search('-o', $words, true);

        if (is_int($written)) {
            array_splice($words, $written, 2);
        }

        $words = array_map(
            static fn(string $word): string => str_ends_with($word, '.lo') ? substr($word, 0, -3) . '.o' : $word,
            array_slice($words, 1),
        );
        $search = [];

        foreach ($words as $word) {
            if (str_starts_with($word, '-L')) {
                $search[] = substr($word, 2);
            }
        }

        $root = (string) realpath($job);
        $objects = [];
        $flags = [];
        $libraries = [];

        for ($position = 0; $position < count($words); ++$position) {
            $word = $words[$position];

            if (str_ends_with($word, '.o')) {
                $objects[] = $word;
            } elseif ('-framework' === $word || '-Wl,--rpath' === $word || '-rpath' === $word) {
                ++$position;
            } elseif (str_ends_with($word, '.a') && str_starts_with($word, '/')) {
                $libraries[] = basename($word);
            } elseif (str_starts_with($word, '-l')) {
                $found = null;

                foreach ($search as $directory) {
                    $found ??= is_file($directory . '/lib' . substr($word, 2) . '.a') ? realpath($directory) : null;
                }

                if (is_string($found) && str_starts_with($found, $root)) {
                    $libraries[] = 'lib' . substr($word, 2) . '.a';
                } elseif (!$macos) {
                    $flags[] = $word;
                }
            } elseif (
                !str_starts_with($word, '-Wl,-rpath')
                && !str_starts_with($word, '-L')
                && !str_starts_with($word, '-I')
                && !str_starts_with($word, '-D')
                && !str_starts_with($word, '-std=')
                && !(str_starts_with($word, '-W') && !str_starts_with($word, '-Wl,'))
                && (!$macos || '-Wl,-dead_strip' === $word || '-dead_strip' === $word)
            ) {
                $flags[] = $word;
            }
        }

        return new self($objects, $flags, array_values(array_unique($libraries)));
    }
}
