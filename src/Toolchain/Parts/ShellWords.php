<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;

use function in_array;
use function sprintf;
use function str_contains;
use function strlen;
use function strpos;
use function substr;

/**
 * Splits one command line, as make and libtool print it, into its words with the quoting rules of a POSIX shell.
 *
 * Nothing is expanded: the lines are printed after make has expanded its variables, and a line that holds more than
 * one command is refused instead of being split at an operator.
 *
 * @internal
 */
final class ShellWords
{
    /**
     * @return list<string>
     *
     * @throws RuntimeException When a quote is not closed or the line holds more than one command
     */
    public static function split(string $line): array
    {
        $words = [];
        $word = null;
        $length = strlen($line);

        for ($index = 0; $index < $length; ++$index) {
            $character = $line[$index];

            if (' ' === $character || "\t" === $character || "\n" === $character || "\r" === $character) {
                if (null !== $word) {
                    $words[] = $word;
                    $word = null;
                }

                continue;
            }

            $word ??= '';

            if ("'" === $character) {
                $end = strpos($line, "'", $index + 1);

                if (false === $end) {
                    throw new RuntimeException(sprintf('A quote is not closed in the command %s.', $line));
                }

                $word .= substr($line, $index + 1, $end - $index - 1);
                $index = $end;

                continue;
            }

            if ('"' === $character) {
                for (++$index; $index < $length && '"' !== $line[$index]; ++$index) {
                    if ('\\' === $line[$index] && $index + 1 < $length && str_contains(
                        "\$`\"\\\n",
                        $line[$index + 1],
                    )) {
                        ++$index;
                    }

                    $word .= $line[$index];
                }

                if ($index >= $length) {
                    throw new RuntimeException(sprintf('A quote is not closed in the command %s.', $line));
                }

                continue;
            }

            if ('\\' === $character && $index + 1 < $length) {
                $word .= $line[++$index];

                continue;
            }

            $word .= $character;
        }

        if (null !== $word) {
            $words[] = $word;
        }

        foreach ($words as $candidate) {
            if (in_array($candidate, [
                ';',
                '&&',
                '||',
                '|',
                '&',
            ], true)) {
                throw new RuntimeException(sprintf('The command %s is more than one command.', $line));
            }
        }

        return $words;
    }
}
