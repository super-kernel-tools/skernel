<?php

declare(strict_types=1);

namespace Src\Process;

use Src\Process\Exception\StoppedException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function sprintf;
use function usleep;

use const SIGINT;
use const SIGTERM;

/**
 * Runs the processes that SKERNEL waits for, so that none of them outlives SKERNEL.
 *
 * While a process runs, SIGINT and SIGTERM stop it first, with SIGTERM and then SIGKILL after a grace period, and then
 * end the wait with a {@see StoppedException}; the handlers that were installed before return afterwards.
 *
 * @internal
 */
final class ProcessRunner
{
    /** Seconds that a stopped process has to exit before it is killed */
    public const int STOP_TIMEOUT = 10;

    /** Microseconds between checks of the running process, short enough not to hold back what it writes */
    private const int POLL = 10_000;

    /**
     * Runs a command without a timeout and forwards everything it writes.
     *
     * @param non-empty-list<string> $command
     * @param string                 $description What the command runs in messages, such as "the PHP binary php"
     * @param array<string, string>  $environment Variables added to the inherited environment
     *
     * @return int The exit status of the command
     *
     * @throws RuntimeException When the command cannot be started
     * @throws StoppedException When SIGINT or SIGTERM stopped the command
     */
    public static function run(
        array           $command,
        string          $directory,
        OutputInterface $output,
        string          $description,
        array           $environment = [],
    ): int
    {
        return self::wait(
            new Process($command, $directory, $environment, null, null),
            static function (string $type, string $buffer) use ($output): void {
                $output->write($buffer, false, OutputInterface::OUTPUT_RAW);
            },
            $description,
        );
    }

    /**
     * Starts a process and waits for it to exit.
     *
     * @param (callable(string, string): void)|null $forward     Receives what the process writes, unless it has the
     *                                                           terminal
     * @param string                                $description What the process runs in messages, such as "the PHP
     *                                                           binary php"
     * @param int                                   $stopTimeout Seconds that the process has to exit after SIGTERM
     *
     * @return int The exit status of the process
     *
     * @throws RuntimeException When the process cannot be started
     * @throws StoppedException When SIGINT or SIGTERM stopped the process
     */
    public static function wait(
        Process   $process,
        ?callable $forward,
        string    $description,
        int       $stopTimeout = self::STOP_TIMEOUT,
    ): int
    {
        $signal = null;
        $handlers = [];
        pcntl_async_signals(true);

        foreach ([
            SIGINT,
            SIGTERM,
        ] as $stop) {
            $handlers[$stop] = pcntl_signal_get_handler($stop);
            pcntl_signal($stop, static function (int $received) use (&$signal): void {
                $signal ??= $received;
            });
        }

        try {
            try {
                $process->start($forward);
            } catch (ProcessStartFailedException $exception) {
                throw new RuntimeException(sprintf('Unable to start %s.', $description), 0, $exception);
            }

            while (null === $signal && $process->isRunning()) {
                usleep(self::POLL);
            }

            if (null !== $signal) {
                $process->stop($stopTimeout);
            }
        } finally {
            foreach ($handlers as $stop => $handler) {
                pcntl_signal($stop, $handler);
            }
        }

        // A signal that arrives as the process exits stops SKERNEL as well.
        if (null !== $signal) {
            throw new StoppedException($signal);
        }

        return $process->getExitCode() ?? 1;
    }
}
