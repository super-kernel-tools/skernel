<?php

declare(strict_types=1);

namespace Src\Configuration;

use function implode;
use function in_array;

/**
 * A step of a declared command or of a hook: an SKERNEL command with its words, as they are typed after `skernel` in
 * the project directory.
 */
final readonly class Step
{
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

    /** The step as it is typed, for messages */
    public function __toString(): string
    {
        return implode(' ', $this->words);
    }
}
