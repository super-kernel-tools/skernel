<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Project\JsonFile;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_all;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function is_array;
use function is_bool;
use function is_string;
use function sort;

/**
 * A set of parts on this machine, with its index as PartsExporter wrote it, and what a link of some of its extensions
 * takes from it.
 *
 * @internal
 */
final readonly class PartsSet
{
    /** @param array<string, mixed> $index */
    public function __construct(public string $directory, public array $index)
    {
    }

    /**
     * @return self|null The set, or null when its index is missing, unreadable, of another format, or lacks or
     *                   mistypes an entry that a link reads
     */
    public static function read(string $directory): ?self
    {
        try {
            $index = JsonFile::decode($directory . '/index.json');
        } catch (RuntimeException) {
            return null;
        }

        $strings = static fn(mixed $list): bool => is_array($list) && array_is_list($list)
            && array_all($list, static fn(mixed $item): bool => is_string($item));
        $records = static fn(mixed $list, array $keys): bool => is_array($list) && array_is_list($list)
            && array_all($list, static fn(mixed $record): bool => is_array($record) && array_all(
                $keys,
                static fn(string $type, string $key): bool => 'string' === $type
                    ? is_string($record[$key] ?? null)
                    : ('bool' === $type ? is_bool($record[$key] ?? null) : $strings($record[$key] ?? null)),
            ));
        $needs = static fn(mixed $map): bool => is_array($map) && array_all(
            $map,
            static fn(mixed $need): bool => is_array($need) && array_all(
                $need,
                static fn(mixed $names): bool => $strings($names),
            ),
        );
        $programs = $index['programs'] ?? null;

        if (
            !is_array($index)
            || PartsExporter::FORMAT !== ($index['format'] ?? null)
            || !is_string($index['php'] ?? null)
            || !is_string($index['platform'] ?? null)
            || !is_string($index['target'] ?? null)
            || !is_array($index['extensions'] ?? null)
            || !array_all(
                $index['extensions'],
                static fn(mixed $version): bool => null === $version || is_string($version),
            )
            || !$needs($index['needs'] ?? null)
            || !isset($index['needs']['core'])
            || !$needs($index['library-needs'] ?? null)
            || !is_array($programs)
            || !array_all([
                'cli',
                'micro',
            ], static fn(string $program): bool => $strings($programs[$program]['flags'] ?? null)
                && $strings($programs[$program]['libraries'] ?? null))
            || !$records($index['objects'] ?? null, [
                'file'     => 'string',
                'group'    => 'string',
                'programs' => 'list',
            ])
            || !$records($index['table'] ?? null, [
                'extension' => 'string',
                'symbol'    => 'string',
                'always'    => 'bool',
            ])
            || !$records($index['zend-extensions'] ?? [], [
                'extension' => 'string',
                'symbol'    => 'string',
            ])
            || !is_bool($index['loader'] ?? false)
            || !is_array($index['stubs'] ?? null)
            || !array_all($index['stubs'], static fn(mixed $stub): bool => is_string($stub))
            || !is_array($index['sha256'] ?? null)
        ) {
            return null;
        }

        return new self($directory, $index);
    }

    /** @return array<string, string|null> The version of each extension of the set, by extension */
    public function extensions(): array
    {
        $extensions = [];

        foreach ($this->index['extensions'] as $name => $version) {
            $extensions[(string) $name] = is_string($version) ? $version : null;
        }

        return $extensions;
    }

    /**
     * Names what a link of the chosen extensions takes from the set: those extensions with every one they need, and
     * the libraries and system libraries of all of them and of the core.
     *
     * @param list<string> $chosen Extensions of the set
     *
     * @return array{extensions: list<string>, libraries: list<string>, system: list<string>}
     */
    public function closure(array $chosen): array
    {
        $needs = $this->index['needs'];
        $extensions = [];
        $todo = [
            ...$chosen,
            ...$needs['core']['extensions'] ?? [],
        ];

        while ([] !== $todo) {
            $name = (string) array_pop($todo);

            if (!isset($extensions[$name]) && isset($needs[$name])) {
                $extensions[$name] = true;
                $todo = [
                    ...$todo,
                    ...$needs[$name]['extensions'] ?? [],
                ];
            }
        }

        // The loop above has emptied the list, which now collects the libraries.
        $libraries = [];
        $system = [];

        foreach ([
            'core',
            ...array_keys($extensions),
        ] as $group) {
            $todo = [
                ...$todo,
                ...$needs[$group]['libraries'] ?? [],
            ];

            foreach ($needs[$group]['system'] ?? [] as $library) {
                $system[$library] = true;
            }
        }

        while ([] !== $todo) {
            $name = (string) array_pop($todo);

            if (!isset($libraries[$name])) {
                $libraries[$name] = true;
                $todo = [
                    ...$todo,
                    ...$this->index['library-needs'][$name]['libraries'] ?? [],
                ];

                foreach ($this->index['library-needs'][$name]['system'] ?? [] as $library) {
                    $system[$library] = true;
                }
            }
        }

        $sorted = static function (array $names): array {
            $names = array_map(strval(...), array_keys($names));
            sort($names);

            return $names;
        };

        return [
            'extensions' => $sorted($extensions),
            'libraries'  => $sorted($libraries),
            'system'     => $sorted($system),
        ];
    }

    /**
     * Whether every chosen extension is in the set.
     *
     * @param list<string> $chosen
     */
    public function covers(array $chosen): bool
    {
        return array_all($chosen, fn(string $name): bool => array_key_exists($name, $this->index['extensions']));
    }
}
