<?php

declare(strict_types=1);

namespace Src\Run;

use Src\Configuration\CommandDeclaration;
use Src\Configuration\Step;
use Src\Process\Skernel;
use Src\Project\Project;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function array_key_last;
use function count;
use function hrtime;
use function pcntl_async_signals;
use function pcntl_signal;
use function sprintf;
use function usleep;

use const SIGINT;
use const SIGTERM;

/**
 * Runs the steps of a declared command, each as an SKERNEL process in the project directory, as if its words were
 * typed after `skernel` there.
 *
 * The steps run in order, with the terminal when there is one, and the first that fails ends the command with its
 * exit status. The arguments of the command go to its last step. A watching command starts over from its first step
 * whenever a watched file changes, and after a step fails or the last one exits it waits for a change. SIGINT and
 * SIGTERM stop the running step first, so that it does not outlive SKERNEL.
 */
final readonly class StepRunner
{
    /** Microseconds between checks of the running step */
    private const int POLL = 100_000;

    /** Nanoseconds between snapshots of the project files */
    private const int WATCH_INTERVAL = 1_000_000_000;

    /** Seconds that a stopped step has to exit before it is killed */
    private const int STOP_TIMEOUT = 10;

    /**
     * Runs steps around a command of SKERNEL itself, such as the steps before a build; the first failure throws.
     *
     * @param list<Step> $steps
     * @param string     $place Where the steps belong, for the message, such as "build.before"
     *
     * @throws RuntimeException When a step cannot be started or fails
     */
    public function runAround(
        array           $steps,
        string          $place,
        string          $directory,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): void
    {
        $stopping = false;

        foreach ($steps as $step) {
            $status = $this->wait($this->start($step, $directory, $output, $errorOutput), $stopping);

            if (0 !== $status) {
                throw new RuntimeException(sprintf(
                    'The %s step "%s" failed with exit status %d.',
                    $place,
                    $step,
                    $status,
                ));
            }
        }
    }

    /**
     * @param list<string> $arguments The arguments of the command, which go to its last step
     *
     * @return int The exit status of the first step that failed, or of the last one
     *
     * @throws RuntimeException When a step of a command that does not watch cannot be started
     */
    public function run(
        Project            $project,
        CommandDeclaration $command,
        array              $arguments,
        OutputInterface    $output,
        OutputInterface    $errorOutput,
    ): int
    {
        $steps = $command->steps;
        $last = array_key_last($steps);
        $steps[$last] = $steps[$last]->withArguments($arguments);
        $stopping = false;
        pcntl_async_signals(true);

        foreach ([
            SIGINT,
            SIGTERM,
        ] as $signal) {
            pcntl_signal($signal, static function () use (&$stopping): void {
                $stopping = true;
            });
        }

        if (!$command->watch) {
            foreach ($steps as $step) {
                $status = $this->wait($this->start($step, $project->directory, $output, $errorOutput), $stopping);

                if (0 !== $status || $stopping) {
                    return $status;
                }
            }

            return 0;
        }

        return $this->watch($project, $command, $steps, $stopping, $output, $errorOutput);
    }

    /**
     * Supervises the steps of a watching command until SIGINT or SIGTERM arrives.
     *
     * @param non-empty-list<Step> $steps The steps, the last one with the command's arguments
     *
     * @return int The exit status of the step that ran when the command was stopped
     */
    private function watch(
        Project            $project,
        CommandDeclaration $command,
        array              $steps,
        bool              &$stopping,
        OutputInterface    $output,
        OutputInterface    $errorOutput,
    ): int
    {
        $index = 0;
        $process = $this->startOrReport($steps[$index], $project->directory, $output, $errorOutput);
        $snapshot = ProjectFiles::snapshot($project, $command->watchFiles);
        $checked = hrtime(true);
        $waiting = null === $process;

        while (true) {
            if ($stopping) {
                $process?->stop(self::STOP_TIMEOUT);

                return $process?->getExitCode() ?? 1;
            }

            if (!$waiting && null !== $process && !$process->isRunning()) {
                $status = $process->getExitCode() ?? 1;

                if (0 === $status && $index < count($steps) - 1) {
                    $process = $this->startOrReport($steps[++$index], $project->directory, $output, $errorOutput);
                    $waiting = null === $process;
                } else {
                    $errorOutput->writeln(sprintf(
                        '<comment>%s exited with status %d; waiting for a change.</comment>',
                        OutputFormatter::escape('"' . $steps[$index] . '"'),
                        $status,
                    ));
                    $waiting = true;
                }
            }

            if (self::WATCH_INTERVAL <= hrtime(true) - $checked) {
                $checked = hrtime(true);
                $current = ProjectFiles::snapshot($project, $command->watchFiles);

                if ($current !== $snapshot) {
                    $snapshot = $current;
                    $errorOutput->writeln('<comment>The project changed; starting over.</comment>');
                    $process?->stop(self::STOP_TIMEOUT);
                    $index = 0;
                    $process = $this->startOrReport($steps[$index], $project->directory, $output, $errorOutput);
                    $waiting = null === $process;
                }
            }

            usleep(self::POLL);
        }
    }

    /** Starts a step, or reports why it cannot start and returns null, so that a watching command waits for a change */
    private function startOrReport(
        Step            $step,
        string          $directory,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): ?Process
    {
        try {
            return $this->start($step, $directory, $output, $errorOutput);
        } catch (RuntimeException $exception) {
            $errorOutput->writeln(
                '<error>' . OutputFormatter::escape($exception->getMessage()) . ' Waiting for a change.</error>',
            );

            return null;
        }
    }

    /** @throws RuntimeException When SKERNEL cannot be started for the step */
    private function start(
        Step            $step,
        string          $directory,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): Process
    {
        $process = new Process([
            ...Skernel::command(),
            ...$step->words,
        ], $directory, null, null, null);
        $forward = null;

        if (Process::isTtySupported()) {
            $process->setTty(true);
        } else {
            $forward = static function (string $type, string $buffer) use ($output, $errorOutput): void {
                (Process::ERR === $type ? $errorOutput : $output)->write($buffer, false, OutputInterface::OUTPUT_RAW);
            };
        }

        try {
            $process->start($forward);
        } catch (ProcessStartFailedException $exception) {
            throw new RuntimeException(sprintf('Unable to start SKERNEL for the step "%s".', $step), 0, $exception);
        }

        return $process;
    }

    /** Waits for a step to exit, and stops it first when SIGINT or SIGTERM arrives */
    private function wait(Process $process, ?bool &$stopping): int
    {
        while ($process->isRunning()) {
            if (true === $stopping) {
                $process->stop(self::STOP_TIMEOUT);

                break;
            }

            usleep(self::POLL);
        }

        return $process->getExitCode() ?? 1;
    }
}
