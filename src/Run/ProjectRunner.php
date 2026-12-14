<?php

declare(strict_types=1);

namespace Src\Run;

use Src\Build\ProjectBuilder;
use Src\Configuration\RunConfiguration;
use Src\Process\Executable;
use Src\Process\PassedOnCompletion;
use Src\Project\Project;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function file_put_contents;
use function hrtime;
use function pcntl_async_signals;
use function pcntl_signal;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;
use function var_export;

use const SIGINT;
use const SIGTERM;

/**
 * Runs a project from source in a separate PHP process, and when watching restarts it whenever a watched file changes.
 *
 * Every start builds the project first, so the application loads an autoloader and artifacts that match its sources.
 * The process runs the standard application entry sequence in the project directory. A watched application that exits
 * on its own, or whose build fails, is started again by the next change, so that a fix restarts one that crashed.
 * SIGINT and SIGTERM stop the application first, so that it does not outlive SKERNEL.
 */
final readonly class ProjectRunner
{
    private const string ENTRY = <<<'PHP'
        <?php

        declare(strict_types=1);

        require %s;

        (static fn(): never => SuperKernel\Context\ApplicationContext::getContainer()
            ->get(SuperKernel\Contract\ApplicationInterface::class)
            ->run())();

        PHP;

    /** Microseconds between checks of the running process */
    private const int POLL = 100_000;

    /** Nanoseconds between snapshots of the project files */
    private const int WATCH_INTERVAL = 1_000_000_000;

    /** Seconds that a stopped application has to exit before it is killed */
    private const int STOP_TIMEOUT = 10;

    public function __construct(private ProjectBuilder $projectBuilder)
    {
    }

    /**
     * Asks the application for the completions of a word of its arguments, as a shell completion does.
     *
     * @param list<string> $words   The arguments before the word being completed
     * @param string       $current The word being completed, which may be empty
     *
     * @return list<string> The application's suggestions, or none when it cannot answer, such as before a build
     */
    public function complete(Project $project, string $phpBinary, array $words, string $current): array
    {
        $script = tempnam(sys_get_temp_dir(), 'skernel-');

        if (false === $script) {
            return [];
        }

        try {
            $entry = sprintf(self::ENTRY, var_export($project->vendorDirectory . '/autoload.php', true));

            return false === file_put_contents($script, $entry) ? [] : PassedOnCompletion::suggest([
                $phpBinary,
                $script,
            ], $project->directory, 'application', $words, $current);
        } finally {
            unlink($script);
        }
    }

    /**
     * @param string                 $phpBinary      A path or a name looked up in PATH
     * @param non-empty-list<string> $composer       The command that runs Composer
     * @param list<string>           $arguments      The arguments of the application
     * @param RunConfiguration       $run            Whether and which files the run watches
     * @param string                 $skernelVersion The running SKERNEL's version, `UNKNOWN` or empty when it has none
     *
     * @return int The exit status of the application
     *
     * @throws RuntimeException When the PHP binary is not found or cannot be started, the first build fails, or the
     *                          temporary entry script cannot be written
     */
    public function run(
        Project          $project,
        string           $phpBinary,
        array            $composer,
        array            $arguments,
        RunConfiguration $run,
        string           $skernelVersion,
        OutputInterface  $output,
        OutputInterface  $errorOutput,
    ): int
    {
        $command = [
            Executable::find($phpBinary, 'PHP'),
        ];
        $script = tempnam(sys_get_temp_dir(), 'skernel-');

        if (false === $script) {
            throw new RuntimeException('Unable to create a temporary PHP script.');
        }

        try {
            $entry = sprintf(self::ENTRY, var_export($project->vendorDirectory . '/autoload.php', true));

            if (false === file_put_contents($script, $entry)) {
                throw new RuntimeException(sprintf('Unable to write the temporary PHP script %s.', $script));
            }

            $builder = $this->projectBuilder;
            $start = static function () use (
                $builder,
                $phpBinary,
                $composer,
                $skernelVersion,
                $command,
                $script,
                $arguments,
                $project,
                $output,
                $errorOutput,
            ): Process {
                $builder->build($project, $phpBinary, $composer, $skernelVersion, $errorOutput);
                $process = new Process([
                    ...$command,
                    $script,
                    ...$arguments,
                ], $project->directory, null, null, null);
                $forward = null;

                if (Process::isTtySupported()) {
                    $process->setTty(true);
                } else {
                    $forward = static function (string $type, string $buffer) use ($output, $errorOutput): void {
                        (Process::ERR === $type ? $errorOutput : $output)->write(
                            $buffer,
                            false,
                            OutputInterface::OUTPUT_RAW,
                        );
                    };
                }

                try {
                    $process->start($forward);
                } catch (ProcessStartFailedException $exception) {
                    throw new RuntimeException(
                        sprintf('Unable to start the PHP binary %s.', $command[0]),
                        0,
                        $exception,
                    );
                }

                return $process;
            };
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

            $process = $start();
            $snapshot = $run->watch ? ProjectFiles::snapshot($project, $run->watchFiles) : [];
            $checked = hrtime(true);
            $reported = false;

            while (true) {
                $running = null !== $process && $process->isRunning();

                if ($stopping) {
                    $process?->stop(self::STOP_TIMEOUT);

                    return $process?->getExitCode() ?? 1;
                }

                if (!$running && !$run->watch) {
                    return $process?->getExitCode() ?? 1;
                }

                if (null !== $process && !$running && !$reported) {
                    $errorOutput->writeln(sprintf(
                        '<comment>The application exited with status %d; waiting for a change.</comment>',
                        $process->getExitCode() ?? 1,
                    ));
                    $reported = true;
                }

                if ($run->watch && self::WATCH_INTERVAL <= hrtime(true) - $checked) {
                    $checked = hrtime(true);
                    $current = ProjectFiles::snapshot($project, $run->watchFiles);

                    if ($current !== $snapshot) {
                        $snapshot = $current;
                        $errorOutput->writeln('<comment>The project changed; restarting.</comment>');
                        $process?->stop(self::STOP_TIMEOUT);

                        try {
                            $process = $start();
                            $reported = false;
                        } catch (RuntimeException $exception) {
                            $process = null;
                            $errorOutput->writeln(
                                '<error>' . OutputFormatter::escape($exception->getMessage())
                                . ' Waiting for a change.</error>',
                            );
                        }
                    }
                }

                usleep(self::POLL);
            }
        } finally {
            unlink($script);
        }
    }
}
