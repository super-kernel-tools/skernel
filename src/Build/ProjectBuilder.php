<?php

declare(strict_types=1);

namespace Src\Build;

use SKERNEL\Generator\Diagnostic\DiagnosticFormatter;
use Src\Configuration\BuildConfiguration;
use Src\Process\Exception\StoppedException;
use Src\Process\PhpScript;
use Src\Project\Project;
use Src\Run\StepRunner;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;
use function var_export;

/**
 * Writes a project's build artifacts in separate PHP processes without creating or running the application.
 *
 * Composer first regenerates the project's autoloader, so that the build and the application see the classes added
 * since the project's dependencies were installed. The first PHP process then generates the package and annotation
 * records. The second bootstraps the project's container from them, without any class the first loaded, and publishes
 * `SuperKernel\Event\ApplicationBuild` so that components write the artifacts they prepare at build time, such as AOP
 * proxies. Projects without that event or a PSR-14 dispatcher have no listener for it, so the event is skipped. Before
 * that, it has DI create its definers, which check the project's declarations, so that a declaration that DI or a
 * component rejects, such as a provider that two classes declare, fails the build with the declarations named first.
 *
 * @internal
 */
final readonly class ProjectBuilder
{
    private const string ENTRY = <<<'PHP'
        <?php

        declare(strict_types=1);

        require %s;

        $container = SuperKernel\Context\ApplicationContext::getContainer();

        // DI checks the project's declarations, such as a provider that two classes declare, when it first creates its
        // definers, which a lookup does; has() would only answer false. The causes are written innermost first, so
        // that the first line names the declarations.
        if (interface_exists(SuperKernel\Di\Contract\DefinitionFactoryInterface::class)) {
            try {
                $container->get(SuperKernel\Di\Contract\DefinitionFactoryInterface::class)
                    ->get(Psr\EventDispatcher\EventDispatcherInterface::class);
            } catch (Throwable $throwable) {
                $causes = [];

                for ($cause = $throwable; null !== $cause; $cause = $cause->getPrevious()) {
                    array_unshift($causes, $cause->getMessage());
                }

                fwrite(STDERR, implode(PHP_EOL, $causes) . PHP_EOL);

                exit(1);
            }
        }

        if (
            class_exists(SuperKernel\Event\ApplicationBuild::class)
            && $container->has(Psr\EventDispatcher\EventDispatcherInterface::class)
        ) {
            $container->get(Psr\EventDispatcher\EventDispatcherInterface::class)
                ->dispatch(new SuperKernel\Event\ApplicationBuild());
        }

        PHP;

    public function __construct(private MetadataGenerator $metadataGenerator, private StepRunner $stepRunner)
    {
    }

    /**
     * Runs the build in the project directory with the given PHP command, its binary a path or a name looked up in PATH,
     * forwards everything the processes write, and then lists the project's own classes whose attributes could not be
     * collected. The skipped classes of its dependencies are not listed, because the project cannot change them; the
     * records keep every skipped class.
     *
     * The project's `build.before` steps run first, in the directory being built, and its `build.after` steps last.
     *
     * @param non-empty-list<string> $php            The command that starts PHP
     * @param non-empty-list<string> $composer       The command that runs Composer
     * @param BuildConfiguration     $build          The steps around the build
     * @param string                 $skernelVersion The running SKERNEL's version, `UNKNOWN` or empty when it has none
     *
     * @throws RuntimeException When a step fails, Composer cannot be started or fails, the PHP binary is not found or
     *                          cannot be started, the project's build protocol differs, or either PHP process fails
     * @throws StoppedException When SIGINT or SIGTERM stopped a step or a process of the build
     */
    public function build(
        Project            $project,
        array              $php,
        array              $composer,
        BuildConfiguration $build,
        string             $skernelVersion,
        OutputInterface    $output,
    ): void
    {
        $this->stepRunner->runAround($build->before, 'build.before', $project->directory, $output);
        ComposerAutoloader::regenerate($project, $composer, $output);
        $report = $this->metadataGenerator->generate(
            $project,
            $php,
            '' === $skernelVersion || 'UNKNOWN' === $skernelVersion ? 'dev' : $skernelVersion,
            $output,
        );
        $entry = sprintf(self::ENTRY, var_export($project->vendorDirectory . '/autoload.php', true));
        $status = PhpScript::run($entry, $php, $project->directory, $output);

        if (0 !== $status) {
            throw new RuntimeException(sprintf('The project build failed with exit status %d.', $status));
        }

        foreach (DiagnosticFormatter::format($report->projectDiagnostics()) as $index => $line) {
            $line = OutputFormatter::escape($line);
            // The first line is the header that says how many classes were skipped.
            $output->writeln(0 === $index ? '<comment>' . $line . '</comment>' : $line);
        }

        $this->stepRunner->runAround($build->after, 'build.after', $project->directory, $output);
    }
}
