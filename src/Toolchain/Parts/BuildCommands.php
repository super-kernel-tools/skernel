<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_search;
use function array_slice;
use function array_values;
use function explode;
use function file_get_contents;
use function is_int;
use function preg_match;
use function preg_quote;
use function preg_split;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function unlink;

/**
 * The commands of a finished build that a set of parts repeats: the links of the CLI and of micro, and the compiler
 * of the table of extensions.
 *
 * They are what PHP's make would run, asked with the arguments of the build's own calls, which MakeRecorder kept.
 * A link through libtool, as on Linux, is the command that libtool would run in turn.
 *
 * @internal
 */
final readonly class BuildCommands
{
    /** @var array<string, string> The file that each program's link writes, relative to the sources */
    private const array PROGRAMS = [
        'cli'   => 'sapi/cli/php',
        'micro' => 'sapi/micro/micro.sfx',
    ];

    /**
     * @param array<string, list<string>> $links    The words of each program's link, by program
     * @param list<string>                $compiler The compiler and its flags that compile the table of extensions
     */
    public function __construct(public array $links, public array $compiler)
    {
    }

    /**
     * @param array<string, string> $environment The environment of the build's tools
     *
     * @throws RuntimeException When a call of the build was not recorded, or make or libtool does not show a command
     */
    public static function read(string $job, array $environment): self
    {
        $sources = $job . '/source/php-src';
        $run = static function (array $command) use ($sources, $environment): array {
            $process = new Process($command, $sources, $environment, null, null);
            $process->run();

            return preg_split('/\R/', $process->getOutput()) ?: [];
        };
        $make = static function (string $program, array $options, string $target) use ($job, $run): array {
            $recorded = @file_get_contents(MakeRecorder::call($job, $program));

            if (false === $recorded || '' === $recorded) {
                throw new RuntimeException(sprintf('The build did not record its make call for %s.', $program));
            }

            // Only the variables of the build's own call, without its options, such as its parallel jobs, and its
            // target.
            return $run([
                'make',
                '-n',
                ...$options,
                ...array_values(array_filter(
                    explode("\0", rtrim($recorded, "\0")),
                    static fn(string $argument): bool => 1 === preg_match('/\A[A-Za-z_][A-Za-z0-9_]*=/', $argument),
                )),
                $target,
            ]);
        };
        $writing = static function (array $lines, string $file, string $tool): string {
            $found = null;

            foreach ($lines as $line) {
                if (1 === preg_match('/ -o ' . preg_quote($file, '/') . '(?: |\z)/', $line)) {
                    $found = $line;
                }
            }

            return $found ?? throw new RuntimeException(sprintf('%s does not show the link of %s.', $tool, $file));
        };
        $links = [];

        foreach (self::PROGRAMS as $program => $file) {
            // make shows the link only of a program that is missing, and the build has installed both programs.
            @unlink($sources . '/' . $file);
            $words = ShellWords::split(
                $writing($make($program, [], 'cli' === $program ? $file : 'micro'), $file, 'make'),
            );
            $silent = array_search('--silent', $words, true);

            if (is_int($silent) && str_ends_with($words[1] ?? '', '/libtool')) {
                $words[$silent] = '-n';
                $words = ShellWords::split($writing($run($words), $file, 'libtool'));
            }

            $links[$program] = $words;
        }

        $compile = [];

        foreach ($make('cli', [
            '-W',
            'main/internal_functions_cli.c',
        ], 'main/internal_functions_cli.lo') as $line) {
            if (str_contains($line, ' --mode=compile ') && str_contains($line, 'main/internal_functions_cli.c')) {
                $compile = ShellWords::split($line);
            }
        }

        $start = array_search('--mode=compile', $compile, true);
        $end = array_search('-c', $compile, true);

        if (!is_int($start) || !is_int($end) || $end <= $start + 1) {
            throw new RuntimeException('make does not show the compile of the table of extensions.');
        }

        return new self($links, array_slice($compile, $start + 1, $end - $start - 1));
    }
}
