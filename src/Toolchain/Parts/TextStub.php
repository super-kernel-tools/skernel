<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function sort;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Writes a text stub of a system library of macOS that names only the symbols a build's programs take from it, so
 * that Zig links those programs on a Mac without Apple's SDK.
 *
 * Zig carries the symbols of libSystem itself. The weak symbols are those that the library defines weakly, such as
 * operator new, which a program binds by a lookup through every image instead of to the library.
 *
 * @internal
 */
final class TextStub
{
    private const string CLASS_PREFIX = '_OBJC_CLASS_$_';

    private const string METACLASS_PREFIX = '_OBJC_METACLASS_$_';

    /**
     * @param MachO        $program A program of the build that loads the library
     * @param list<string> $symbols
     * @param list<string> $weak
     *
     * @throws RuntimeException When the program does not load the library
     */
    public static function write(MachO $program, string $library, array $symbols, array $weak = []): string
    {
        $loaded = null;

        foreach ($program->libraries as $candidate) {
            $loaded = $library === $candidate['name'] ? $candidate : $loaded;
        }

        if (null === $loaded) {
            throw new RuntimeException(sprintf('The program of the build does not load %s.', $library));
        }

        $target = $program->architecture . '-macos';
        $quote = static fn(string $symbol): string => str_contains($symbol, '$') ? "'" . $symbol . "'" : $symbol;
        $plain = array_values(array_filter(
            $symbols,
            static fn(string $symbol): bool => !str_starts_with($symbol, self::CLASS_PREFIX)
                && !str_starts_with($symbol, self::METACLASS_PREFIX),
        ));
        $classes = array_map(
            static fn(string $symbol): string => substr($symbol, strlen(self::CLASS_PREFIX)),
            array_values(array_filter(
                $symbols,
                static fn(string $symbol): bool => str_starts_with($symbol, self::CLASS_PREFIX),
            )),
        );
        sort($plain);
        sort($classes);
        sort($weak);
        $lines = [
            '--- !tapi-tbd',
            'tbd-version:     4',
            sprintf('targets:         [ %s ]', $target),
            sprintf("install-name:    '%s'", $library),
            sprintf('current-version: %s', $loaded['current']),
            sprintf('compatibility-version: %s', $loaded['compatibility']),
            'exports:',
            sprintf('  - targets:         [ %s ]', $target),
            sprintf('    symbols:         [ %s ]', implode(', ', array_map($quote, $plain))),
        ];

        if ([] !== $classes) {
            $lines[] = sprintf('    objc-classes:    [ %s ]', implode(', ', $classes));
        }

        if ([] !== $weak) {
            $lines[] = sprintf('    weak-symbols:    [ %s ]', implode(', ', array_map($quote, $weak)));
        }

        return implode("\n", $lines) . "\n...\n";
    }
}
