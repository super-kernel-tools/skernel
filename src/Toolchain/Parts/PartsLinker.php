<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Src\Toolchain\Zig;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_flip;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function file_put_contents;
use function hash_file;
use function implode;
use function in_array;
use function is_file;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function substr;
use function trim;

/**
 * Links a program of PHP, the CLI or micro, from a set of parts for some of its extensions, with Zig alone.
 *
 * The table of the chosen extensions is written as plain C without PHP's headers, so that nothing but the set and Zig
 * is needed. A program for Linux is stripped as it is linked; a program for macOS links against the text stubs of
 * the set, which take the place of Apple's SDK.
 *
 * @internal
 */
final class PartsLinker
{
    /** Lines of Zig's messages that a failed link reports */
    private const int MESSAGES = 30;

    /**
     * @param list<string> $extensions The extensions to link, which the set must cover; those they need come along
     * @param string       $program    `cli` or `micro`
     * @param string       $work       A directory for the table of extensions
     *
     * @throws RuntimeException When the table cannot be written, or Zig cannot compile it or link the program
     * @throws StoppedException When SIGINT or SIGTERM stopped Zig
     */
    public static function link(
        PartsSet $set,
        array    $extensions,
        string   $program,
        string   $file,
        Zig      $zig,
        string   $work,
    ): void
    {
        $index = $set->index;
        $closure = $set->closure($extensions);
        $selected = array_flip($closure['extensions']);
        $table = [];

        foreach ($index['table'] as $entry) {
            if (true === $entry['always'] || isset($selected[$entry['extension']])) {
                $table[] = $entry['symbol'];
            }
        }

        $source = "typedef struct _zend_module_entry zend_module_entry;\n";

        foreach ($table as $symbol) {
            $source .= sprintf("extern zend_module_entry %s;\n", $symbol);
        }

        $source .= "int php_register_extensions(zend_module_entry * const * ptr, int count);\n"
            . "static zend_module_entry * const php_builtin_extensions[] = {\n";

        foreach ($table as $symbol) {
            $source .= sprintf("\t&%s,\n", $symbol);
        }

        $source .= "};\n"
            . "__attribute__((visibility(\"default\"))) int php_register_internal_extensions(void)\n{\n"
            . sprintf("\treturn php_register_extensions(php_builtin_extensions, %d);\n}\n", count($table));

        if (true === ($index['loader'] ?? false)) {
            // The build left the registration of its static Zend extensions to the table, which names the chosen.
            $source .= "typedef struct _zend_extension zend_extension;\n"
                . "extern void zend_register_extension(zend_extension *new_extension, void *handle);\n";
            $registered = array_values(array_filter(
                $index['zend-extensions'] ?? [],
                static fn(array $entry): bool => isset($selected[$entry['extension']]),
            ));

            foreach ($registered as $entry) {
                $source .= sprintf("extern zend_extension %s;\n", $entry['symbol']);
            }

            $source .= "int zend_load_static_extensions(void)\n{\n";

            foreach ($registered as $entry) {
                $source .= sprintf("\tzend_register_extension(&%s, 0);\n", $entry['symbol']);
            }

            $source .= "\treturn 0;\n}\n";
        }

        if (false === file_put_contents($work . '/table.c', $source)) {
            throw new RuntimeException(sprintf('Unable to write %s/table.c.', $work));
        }

        $objects = [];

        foreach ($index['objects'] as $entry) {
            if (
                in_array($program, $entry['programs'], true)
                && ('core' === $entry['group'] || isset($selected[$entry['group']]))
            ) {
                $objects[] = isset($entry['variants'])
                    ? substr($entry['file'], 0, -2) . '.' . $program . '.o'
                    : $entry['file'];
            }
        }

        $flags = $index['programs'][$program]['flags'];
        $needed = array_flip($closure['libraries']);
        $libraries = [];

        foreach ($index['programs'][$program]['libraries'] as $name) {
            if (isset($needed[$name])) {
                $libraries[] = 'lib/' . $name;
            }
        }

        $stubs = [];

        foreach ($closure['system'] as $library) {
            if (isset($index['stubs'][$library])) {
                $stubs[] = $index['stubs'][$library];
            }
        }

        // A part that no longer matches its digest is never linked.
        foreach ([
            ...$objects,
            ...$libraries,
            ...$stubs,
        ] as $part) {
            $digest = is_file(
                $set->directory . '/' . $part,
            ) ? hash_file('sha256', $set->directory . '/' . $part) : null;

            if (null === $digest || $digest !== ($index['sha256'][$part] ?? null)) {
                throw new RuntimeException(sprintf(
                    'The part %s in %s does not match its digest.',
                    $part,
                    $set->directory,
                ));
            }
        }

        $absolute = static fn(string $part): string => $set->directory . '/' . $part;
        $macos = str_contains($index['target'], '-macos');
        $commands = [
            [
                $zig->executable,
                'cc',
                '-target',
                $index['target'],
                '-fPIC',
                '-Os',
                // As in the build, only what PHP exports is visible, which php_register_internal_extensions() is.
                '-fvisibility=hidden',
                '-c',
                $work . '/table.c',
                '-o',
                $work . '/table.o',
            ],
            [
                $zig->executable,
                'cc',
                '-target',
                $index['target'],
                ...array_filter($flags, static fn(string $flag): bool => !str_starts_with($flag, '-l')),
                ...$macos ? [] : [
                    '-s',
                ],
                ...array_map($absolute, $objects),
                $work . '/table.o',
                ...array_map($absolute, $libraries),
                ...array_filter($flags, static fn(string $flag): bool => str_starts_with($flag, '-l')),
                ...array_map($absolute, $stubs),
                '-o',
                $file,
            ],
        ];

        foreach ($commands as $command) {
            $messages = '';
            $status = ProcessRunner::wait(
                new Process($command, $work, $zig->environment, null, null),
                static function (string $type, string $buffer) use (&$messages): void {
                    $messages .= $buffer;
                },
                'Zig',
            );

            if (0 !== $status) {
                throw new RuntimeException(sprintf(
                    'Zig could not link the %s of PHP %s from its parts (exit status %d): %s',
                    'cli' === $program ? 'CLI' : 'micro runtime',
                    $index['php'],
                    $status,
                    implode("\n", array_slice(preg_split('/\R/', trim($messages)) ?: [], 0, self::MESSAGES)),
                ));
            }
        }
    }
}
