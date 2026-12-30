<?php

declare(strict_types=1);

namespace Src\Run;

use Src\Build\ProjectBuilder;
use Src\Configuration\BuildConfiguration;
use Src\Process\Exception\StoppedException;
use Src\Process\Executable;
use Src\Project\Project;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

use function file_put_contents;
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
 * Builds a project and runs it from source in a separate PHP process, with the arguments of its application.
 *
 * The build comes first, so the application loads an autoloader and artifacts that match its sources. The process
 * runs the standard application entry sequence in the project directory, with the terminal when there is one. SIGINT
 * and SIGTERM stop the application first, so that it does not outlive SKERNEL. A run never watches: a declared
 * command that watches starts it over instead.
 *
 * @internal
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

    /** Seconds that a stopped application has to exit before it is killed */
    private const int STOP_TIMEOUT = 10;

    public function __construct(private ProjectBuilder $projectBuilder)
    {
    }

    /**
     * @param non-empty-list<string> $php            The command that starts PHP, its binary a path or a name looked up
     *                                               in PATH
     * @param non-empty-list<string> $composer       The command that runs Composer
     * @param list<string>           $arguments      The arguments of the application
     * @param BuildConfiguration     $build          The steps around the build
     * @param string                 $skernelVersion The running SKERNEL's version, `UNKNOWN` or empty when it has none
     *
     * @return int The exit status of the application
     *
     * @throws RuntimeException When the PHP binary is not found or cannot be started, the build fails, or the
     *                          temporary entry script cannot be written
     * @throws StoppedException When SIGINT or SIGTERM stopped a step or a process of the build
     */
    public function run(
        Project            $project,
        array              $php,
        array              $composer,
        array              $arguments,
        BuildConfiguration $build,
        string             $skernelVersion,
        OutputInterface    $output,
        OutputInterface    $errorOutput,
    ): int
    {
        $php = Executable::command($php, 'PHP');
        $this->projectBuilder->build($project, $php, $composer, $build, $skernelVersion, $errorOutput);
        $script = tempnam(sys_get_temp_dir(), 'skernel-');

        if (false === $script) {
            throw new RuntimeException('Unable to create a temporary PHP script.');
        }

        try {
            $entry = sprintf(self::ENTRY, var_export($project->vendorDirectory . '/autoload.php', true));

            if (false === file_put_contents($script, $entry)) {
                throw new RuntimeException(sprintf('Unable to write the temporary PHP script %s.', $script));
            }

            $process = new Process([
                ...$php,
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

            try {
                $process->start($forward);
            } catch (ProcessStartFailedException $exception) {
                throw new RuntimeException(sprintf('Unable to start the PHP binary %s.', $php[0]), 0, $exception);
            }

            while ($process->isRunning()) {
                if ($stopping) {
                    $process->stop(self::STOP_TIMEOUT);

                    break;
                }

                usleep(self::POLL);
            }

            return $process->getExitCode() ?? 1;
        } finally {
            unlink($script);
        }
    }
}
