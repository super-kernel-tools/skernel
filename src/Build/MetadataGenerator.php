<?php

declare(strict_types=1);

namespace Src\Build;

use SKERNEL\Generator\Constants\ReportStatus;
use SKERNEL\Generator\Exception\GeneratorException;
use SKERNEL\Generator\Exception\ProtocolMismatchException;
use SKERNEL\Generator\Exchange\Report;
use SKERNEL\Generator\Exchange\Request;
use SKERNEL\Generator\Publish\Protocol;
use Src\Process\Exception\StoppedException;
use Src\Process\Executable;
use Src\Process\ProcessRunner;
use Src\Project\Project;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Runs the generator in the project's own PHP process, so that SKERNEL never loads the project's code.
 *
 * @internal
 */
final readonly class MetadataGenerator
{
    public function __construct(private GeneratorLocator $generatorLocator)
    {
    }

    /**
     * Runs the generator again without each class that ends its process with a fatal error, and forwards whatever
     * the process writes.
     *
     * @param non-empty-list<string> $php            The command that starts PHP, its binary a path or a name looked up
     *                                               in PATH
     * @param non-empty-string       $skernelVersion
     *
     * @return Report The report of the run that built, with every skipped class in scan order
     *
     * @throws RuntimeException When the PHP binary is not found, the project's build protocol differs, or the build
     *                          fails
     * @throws StoppedException When SIGINT or SIGTERM stopped the build process
     */
    public function generate(
        Project         $project,
        array           $php,
        string          $skernelVersion,
        OutputInterface $output,
    ): Report
    {
        $command = Executable::command($php, 'PHP');
        $request = tempnam(sys_get_temp_dir(), 'skernel-request-');
        $reportPath = tempnam(sys_get_temp_dir(), 'skernel-report-');
        $fatalClasses = [];

        if (false === $request || false === $reportPath) {
            throw new RuntimeException('Unable to create the temporary files of the build.');
        }

        $entry = null;

        try {
            $entry = $this->generatorLocator->entry();

            while (true) {
                new Request(
                    $project->directory,
                    $project->vendorDirectory,
                    $skernelVersion,
                    $fatalClasses,
                )->write($request);

                if (false === file_put_contents($reportPath, '')) {
                    throw new RuntimeException(sprintf('Unable to reset the build report %s.', $reportPath));
                }

                $status = ProcessRunner::run(
                    [
                        ...$command,
                        $entry->path,
                        $request,
                        $reportPath,
                    ],
                    $project->directory,
                    $output,
                    sprintf('the PHP binary %s', $php[0]),
                );
                $report = Report::read($reportPath)
                    ?? throw new RuntimeException(sprintf('The build ended with exit status %d.', $status));

                switch ($report->status) {
                    case ReportStatus::Built:
                        return $report;

                    case ReportStatus::ProtocolMismatch:
                        throw new RuntimeException(
                            new ProtocolMismatchException($report->projectProtocol, Protocol::supported())
                                ->getMessage(),
                        );

                    case ReportStatus::ClassFatal:
                        if (null === $report->class || isset($fatalClasses[$report->class])) {
                            throw new RuntimeException(sprintf(
                                'The build ended with a fatal error: %s',
                                $report->message,
                            ));
                        }

                        $fatalClasses[$report->class] = (string) $report->message;

                        break;

                    case ReportStatus::Failed:
                        throw new RuntimeException(sprintf('The build failed: %s', $report->message));
                }
            }
        } catch (GeneratorException $exception) {
            throw new RuntimeException($exception->getMessage(), 0, $exception);
        } finally {
            $entry?->remove();
            @unlink($request);
            @unlink($reportPath);
        }
    }
}
