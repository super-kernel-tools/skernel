<?php

declare(strict_types=1);

namespace Src\Configuration;

use function array_map;
use function escapeshellarg;
use function implode;
use function in_array;
use function preg_match;

/**
 * A step of a declared command or of a hook: an SKERNEL command with its words, as they are typed after `skernel` in
 * the project directory.
 *
 * @internal
 */
final readonly class Step
{
    /** A word that a shell reads as it is written */
    private const string PLAIN = '~^[\w@%+=:,./-]+$~';

    /** @param non-empty-list<non-empty-string> $words The command's name, followed by its arguments and options */
    public function __construct(public array $words)
    {
    }

    /** The name of the SKERNEL command that the step runs */
    public function command(): string
    {
        return $this->words[0];
    }

    /**
     * Appends arguments that the step passes on, after a `--` unless the step already has one, so that they reach the
     * program even when they start with a dash.
     *
     * @param list<string> $arguments
     */
    public function withArguments(array $arguments): self
    {
        if ([] === $arguments) {
            return $this;
        }

        return new self([
            ...$this->words,
            ...(in_array('--', $this->words, true) ? [] : [
                '--',
            ]),
            ...$arguments,
        ]);
    }

    /** The step as it is typed in a shell, for messages: each word that holds a space or a shell character is quoted */
    public function __toString(): string
    {
        return implode(' ', array_map(
            static fn(string $word): string => 1 === preg_match(self::PLAIN, $word) ? $word : escapeshellarg($word),
            $this->words,
        ));
    }
}
