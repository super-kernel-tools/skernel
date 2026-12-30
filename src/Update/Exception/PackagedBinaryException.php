<?php

declare(strict_types=1);

namespace Src\Update\Exception;

use Symfony\Component\Console\Exception\RuntimeException;

use function implode;

/**
 * Refuses to replace a SKERNEL binary that a package manager installed, saying how to upgrade it instead.
 *
 * `self-update` writes the summary and the commands as lines of their own rather than in an error block, which wraps
 * at the terminal's width and would cut a command in two; elsewhere the message holds both, one command per line.
 *
 * @internal
 */
final class PackagedBinaryException extends RuntimeException
{
    /**
     * @param string       $summary  What installed SKERNEL, and how to upgrade it
     * @param list<string> $commands The commands that upgrade it, in order
     */
    public function __construct(public readonly string $summary, public readonly array $commands)
    {
        parent::__construct($summary . "\n  " . implode("\n  ", $commands));
    }
}
