<?php

declare(strict_types=1);

namespace Src\Process;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function trim;

/**
 * Asks a Symfony Console program, such as Composer or the project's application, to complete the words that SKERNEL
 * passes on to it.
 *
 * @internal
 */
final class PassedOnCompletion
{
    /** Seconds that the program has to answer, which a completion that searches packages online may need */
    private const int TIMEOUT = 10;

    /**
     * @param non-empty-list<string> $command The command that starts the program
     * @param string                 $program The program's name, which the program ignores
     * @param list<string>           $words   The words passed on to the program before the one being completed
     * @param string                 $current The word being completed, which may be empty
     *
     * @return list<string> The program's suggestions, or none when it cannot answer in time
     */
    public static function suggest(
        array  $command,
        string $directory,
        string $program,
        array  $words,
        string $current,
    ): array
    {
        // As Symfony's completion scripts do, an empty word is left out, and the index still counts it.
        $process = new Process([
            ...$command,
            '_complete',
            '--no-interaction',
            '-sbash',
            '-c' . (count($words) + 1),
            ...array_map(
                static fn(string $word): string => '-i' . $word,
                array_filter([
                    $program,
                    ...$words,
                    $current,
                ], static fn(string $word): bool => '' !== $word),
            ),
        ], $directory, null, null, self::TIMEOUT);

        try {
            $process->run();
        } catch (ExceptionInterface) {
            return [];
        }

        if (!$process->isSuccessful()) {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), explode("\n", $process->getOutput())),
            static fn(string $suggestion): bool => '' !== $suggestion,
        ));
    }
}
