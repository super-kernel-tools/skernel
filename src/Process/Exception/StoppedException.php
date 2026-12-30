<?php

declare(strict_types=1);

namespace Src\Process\Exception;

use RuntimeException;

use function sprintf;

/**
 * Ends what SKERNEL does after SIGINT or SIGTERM stopped the process that it waited for, so that every `finally` on
 * the way out cleans up before the command exits with 128 plus the signal number, as a shell reports such a stop.
 *
 * A stop is not an error: the exception is none of the Console exceptions that SKERNEL reports or falls back on, so
 * nothing on the way out takes it for a failure to work around.
 *
 * @internal
 */
final class StoppedException extends RuntimeException
{
    public function __construct(public readonly int $signal)
    {
        parent::__construct(sprintf('Stopped by signal %d.', $signal));
    }

    /** The exit status of a command that the signal stopped */
    public function status(): int
    {
        return 128 + $this->signal;
    }
}
