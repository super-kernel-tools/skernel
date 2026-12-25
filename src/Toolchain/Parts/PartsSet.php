<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Project\JsonFile;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_all;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function is_array;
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
     * @return self|null The set, or null when its index is missing, unreadable, or of another format
     */
    public static function read(string $directory): ?self
    {
        try {
            $index = JsonFile::decode($directory . '/index.json');
        } catch (RuntimeException) {
            return null;
        }

        if (
            !is_array($index)
            || PartsExporter::FORMAT !== ($index['format'] ?? null)
            || !is_array($index['extensions'] ?? null)
            || !is_array($index['needs'] ?? null)
            || !is_array($index['programs'] ?? null)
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
