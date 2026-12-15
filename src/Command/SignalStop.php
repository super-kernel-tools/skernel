<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Process\Exception\StoppedException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Ends a command with the exit status of a stop, 128 plus the signal number, when SIGINT or SIGTERM stopped a process
 * that it waited for. The stop is not reported as an error, and every `finally` on the way out has cleaned up.
 *
 * @internal
 */
trait SignalStop
{
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (StoppedException $exception) {
            return $exception->status();
        }
    }
}
