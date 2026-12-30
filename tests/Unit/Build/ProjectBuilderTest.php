<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;
use SKERNEL\Generator\Diagnostic\Diagnostic;
use Src\Build\GeneratorLocator;
use Src\Build\MetadataGenerator;
use Src\Build\ProjectBuilder;
use Src\Configuration\BuildConfiguration;
use Src\Filesystem\Directory;
use Src\Project\Project;
use Src\Run\StepRunner;
use Src\Tests\Support\BuildApiStandIn;
use Src\Toolchain\Home;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_map;
use function chmod;
use function escapeshellarg;
use function file_put_contents;
use function implode;
use function is_dir;
use function json_encode;
use function mkdir;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

use const PHP_BINARY;

final class ProjectBuilderTest extends TestCase
{
    private const string CONTAINER = <<<'PHP'
        namespace SuperKernel\Context {
            final class ApplicationContext
            {
                public static function getContainer(): object
                {
                    echo "container\n";

                    return new class() {
                        public function has(string $id): bool
                        {
                            return %s && 'Psr\EventDispatcher\EventDispatcherInterface' === $id;
                        }

                        public function get(string $id): object
                        {
                            if ('SuperKernel\Di\Contract\DefinitionFactoryInterface' === $id) {
                                return \definitionFactory();
                            }

                            return new class() {
                                public function dispatch(object $event): object
                                {
                                    echo 'dispatched ', $event::class, "\n";

                                    return $event;
                                }
                            };
                        }
                    };
                }
            }
        }

        PHP;

    /** DI's definition factory, whose first lookup creates the definers that check the project's declarations */
    private const string DI = <<<'PHP'
        namespace SuperKernel\Di\Contract {
            interface DefinitionFactoryInterface
            {
            }
        }

        namespace {
            function definitionFactory(): SuperKernel\Di\Contract\DefinitionFactoryInterface
            {
                return new class() implements SuperKernel\Di\Contract\DefinitionFactoryInterface {
                    public function get(string $id): ?object
                    {
                        %s
                    }
                };
            }
        }

        PHP;

    /** A lookup that fails as DI's does when two classes declare a provider for the same class */
    private const string DUPLICATE = <<<'PHP'
        throw new RuntimeException(
            'Unable to obtain a definition for container entry "' . $id . '".',
            0,
            new InvalidArgumentException(
                'Unable to create annotated definer SuperKernel\Di\Definer\ProviderDefiner with the available'
                . ' bootstrap dependencies.',
                0,
                new InvalidArgumentException(
                    'Provider App\Clock is declared by both App\ClockProvider and App\OtherClockProvider.',
                ),
            ),
        );
        PHP;

    private const string EVENT = <<<'PHP'
        namespace SuperKernel\Event {
            final class ApplicationBuild
            {
            }
        }

        PHP;

    private const string LOADER = <<<'PHP'
        namespace {
            if (%s) {
                require __DIR__ . '/build-api.php';
            }

            spl_autoload_register(static function (string $class): void {
                if (str_starts_with($class, 'App\\')) {
                    require dirname(__DIR__) . '/src/' . substr($class, 4) . '.php';
                }

                if (str_starts_with($class, 'Library\\')) {
                    require __DIR__ . '/acme/library/src/' . substr($class, 8) . '.php';
                }
            });
        }

        PHP;

    /** Loads only the classes in the class map that the stand-in Composer writes, as an authoritative class map does */
    private const string AUTHORITATIVE_LOADER = <<<'PHP'
        namespace {
            require __DIR__ . '/build-api.php';

            $classMap = is_file(__DIR__ . '/composer/classmap.php') ? require __DIR__ . '/composer/classmap.php' : [];

            spl_autoload_register(static function (string $class) use ($classMap): void {
                if (isset($classMap[$class])) {
                    require $classMap[$class];
                }
            });
        }

        PHP;

    /** Maps every class under `src/` of the project in the working directory, as Composer's dump-autoload would */
    private const string DUMP = <<<'PHP'
        <?php

        $classMap = [];

        foreach (glob(getcwd() . '/src/*.php') as $file) {
            $classMap['App\\' . basename($file, '.php')] = $file;
        }

        file_put_contents(
            getcwd() . '/vendor/composer/classmap.php',
            '<?php return ' . var_export($classMap, true) . ';',
        );

        PHP;

    private string $directory;

    private string $project;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-builder-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = (string) realpath($directory);
        $this->project = $this->directory . '/project';
        self::assertNotFalse(file_put_contents($this->directory . '/dump.php', self::DUMP));
        $this->composer('exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->directory . '/dump.php'));
    }

    protected function tearDown(): void
    {
        Directory::remove($this->directory);
    }

    public function testRejectsAPhpBinaryThatIsNotFound(): void
    {
        $project = $this->project(true, true);
        $output = new BufferedOutput();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The PHP binary skernel-missing-php was not found.');

        try {
            $this->builder()->build(
                $project,
                [
                    'skernel-missing-php',
                ],
                $this->command(),
                new BuildConfiguration(),
                '1.0.0',
                $output,
            );
        } finally {
            self::assertSame('', $output->fetch());
        }
    }

    public function testGeneratesTheArtifactsAndPublishesTheBuildEventAfterCreatingTheContainer(): void
    {
        $output = new BufferedOutput();
        $project = $this->project(true, true);
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.2.3', $output);

        self::assertSame("container\ndispatched SuperKernel\\Event\\ApplicationBuild\n", $output->fetch());
        self::assertStringEqualsFile($project->vendorDirectory . '/.cache/build.json', '1.2.3');
    }

    public function testLooksUpTheDispatcherThroughDiBeforePublishingTheBuildEvent(): void
    {
        $output = new BufferedOutput();
        $this->builder()->build($this->project(true, true, di: 'echo "definition of ", $id, "\\n"; return null;'), [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame(
            "container\ndefinition of Psr\\EventDispatcher\\EventDispatcherInterface\n"
            . "dispatched SuperKernel\\Event\\ApplicationBuild\n",
            $output->fetch(),
        );
    }

    public function testFailsWithTheDeclarationsFirstWhenDiRejectsTheProjectsDeclarations(): void
    {
        $project = $this->project(true, true, di: self::DUPLICATE);
        $output = new BufferedOutput();

        try {
            $this->builder()->build($project, [
                PHP_BINARY,
            ], $this->command(), new BuildConfiguration(), '1.0.0', $output);
            self::fail('Built a project that declares a provider twice.');
        } catch (RuntimeException $exception) {
            self::assertSame('The project build failed with exit status 1.', $exception->getMessage());
        }

        self::assertSame(
            "container\n"
            . "Provider App\\Clock is declared by both App\\ClockProvider and App\\OtherClockProvider.\n"
            . 'Unable to create annotated definer SuperKernel\\Di\\Definer\\ProviderDefiner with the available'
            . " bootstrap dependencies.\n"
            . "Unable to obtain a definition for container entry \"Psr\\EventDispatcher\\EventDispatcherInterface\".\n",
            $output->fetch(),
        );
    }

    public function testStampsDevWhenTheRunningSkernelHasNoVersion(): void
    {
        $project = $this->project(true, true);
        $this->builder()->build(
            $project,
            [
                PHP_BINARY,
            ],
            $this->command(),
            new BuildConfiguration(),
            'UNKNOWN',
            new BufferedOutput(),
        );

        self::assertStringEqualsFile($project->vendorDirectory . '/.cache/build.json', 'dev');
    }

    public function testSkipsTheBuildEventWithoutADispatcher(): void
    {
        $output = new BufferedOutput();
        $this->builder()->build(
            $this->project(true, false),
            [
                PHP_BINARY,
            ],
            $this->command(),
            new BuildConfiguration(),
            '1.0.0',
            $output,
        );

        self::assertSame("container\n", $output->fetch());
    }

    public function testSkipsTheBuildEventWhenTheProjectDoesNotDeclareIt(): void
    {
        $output = new BufferedOutput();
        $this->builder()->build(
            $this->project(false, true),
            [
                PHP_BINARY,
            ],
            $this->command(),
            new BuildConfiguration(),
            '1.0.0',
            $output,
        );

        self::assertSame("container\n", $output->fetch());
    }

    public function testListsSkippedClassesAfterTheBuildAndSkipsAClassThatEndsTheProcess(): void
    {
        $project = $this->project(false, false);
        $this->source('Broken', '#[Missing] final class Broken {}');
        $this->source('Fatal', '#[\Attribute] final class Fatal implements \Countable {}');
        $this->source('Kept', '#[\Attribute] final class Kept {}');
        $output = new BufferedOutput();
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame(
            "container\n"
            . "SKERNEL skipped 2 classes whose attributes could not be collected:\n"
            . "  acme/app App\\Broken: Error: Attribute class \"App\\Missing\" not found\n"
            . '  acme/app App\\Fatal: fatal error: Class App\\Fatal contains 1 abstract method and must therefore be '
            . "declared abstract or implement the remaining methods (Countable::count)\n",
            $output->fetch(),
        );
    }

    public function testColorsTheHeaderOfSkippedClassesOnADecoratedOutput(): void
    {
        $project = $this->project(false, false);
        $this->source('Broken', '#[Missing] final class Broken {}');
        $output = new BufferedOutput(decorated: true);
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame(
            "container\n"
            . "\033[33mSKERNEL skipped 1 class whose attributes could not be collected:\033[39m\n"
            . "  acme/app App\\Broken: Error: Attribute class \"App\\Missing\" not found\n",
            $output->fetch(),
        );
    }

    public function testListsOnlyTheSkippedClassesOfTheProjectItself(): void
    {
        $project = $this->project(false, false);
        $this->source('Broken', '#[Missing] final class Broken {}');
        $this->dependency();
        $report = new MetadataGenerator(new GeneratorLocator(new Home()))->generate($project, [
            PHP_BINARY,
        ], '1.0.0', new BufferedOutput());

        self::assertSame('acme/app', $report->rootPackage);
        self::assertSame([
            'acme/app App\\Broken: Attribute class "App\\Missing" not found',
            'acme/library Library\\Optional: Attribute class "Other\\Missing" not found',
        ], array_map(
            static fn(Diagnostic $diagnostic): string => $diagnostic->package . ' ' . $diagnostic->class . ': '
                . $diagnostic->message,
            $report->diagnostics,
        ));

        $output = new BufferedOutput();
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame(
            "container\n"
            . "SKERNEL skipped 1 class whose attributes could not be collected:\n"
            . "  acme/app App\\Broken: Error: Attribute class \"App\\Missing\" not found\n",
            $output->fetch(),
        );
    }

    public function testListsNothingWhenOnlyClassesOfDependenciesAreSkipped(): void
    {
        $project = $this->project(false, false);
        $this->dependency();
        $output = new BufferedOutput();
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame("container\n", $output->fetch());
    }

    public function testRegeneratesTheComposerAutoloaderBeforeCollectingAttributes(): void
    {
        $project = $this->project(false, false, authoritative: true);
        $this->source('Added', '#[\Attribute] final class Added {}');
        $output = new BufferedOutput();
        $this->builder()->build($project, [
            PHP_BINARY,
        ], $this->command(), new BuildConfiguration(), '1.0.0', $output);

        self::assertSame("container\n", $output->fetch());
        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            $project->directory . " dump-autoload --no-interaction --no-dev --no-ansi\n",
        );
    }

    public function testKeepsTheDevelopmentAutoloadRulesOfADevelopmentInstallation(): void
    {
        $project = $this->project(false, false, dev: true);
        $this->builder()->build(
            $project,
            [
                PHP_BINARY,
            ],
            $this->command(),
            new BuildConfiguration(),
            '1.0.0',
            new BufferedOutput(),
        );

        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            $project->directory . " dump-autoload --no-interaction --dev --no-ansi\n",
        );
    }

    public function testStopsBeforeGeneratingWhenComposerFails(): void
    {
        $project = $this->project(true, true);
        $this->composer('echo "composer error" >&2; exit 3');
        $output = new BufferedOutput();

        try {
            $this->builder()->build(
                $project,
                [
                    PHP_BINARY,
                ],
                $this->command(),
                new BuildConfiguration(),
                '1.0.0',
                $output,
            );
            self::fail('Built a project whose autoloader could not be regenerated.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Regenerating the Composer autoloader failed with exit status 3.',
                $exception->getMessage(),
            );
        }

        self::assertSame("composer error\n", $output->fetch());
        self::assertFileDoesNotExist($project->vendorDirectory . '/.cache/build.json');
    }

    public function testRejectsAProjectWithoutTheMetadataPublisher(): void
    {
        $project = $this->project(true, true, false);
        $output = new BufferedOutput();

        try {
            $this->builder()->build(
                $project,
                [
                    PHP_BINARY,
                ],
                $this->command(),
                new BuildConfiguration(),
                '1.0.0',
                $output,
            );
            self::fail('Built a project without super-kernel/metadata.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'The project does not install super-kernel/metadata',
                $exception->getMessage(),
            );
        }

        self::assertSame('', $output->fetch());
    }

    private function builder(): ProjectBuilder
    {
        return new ProjectBuilder(new MetadataGenerator(new GeneratorLocator(new Home())), new StepRunner());
    }

    /** @return non-empty-list<string> The command that runs the stand-in Composer */
    private function command(): array
    {
        return [
            $this->directory . '/bin/composer',
        ];
    }

    /**
     * Writes the stand-in Composer, which records its working directory and arguments and then runs the given shell
     * code.
     */
    private function composer(string $code): void
    {
        if (!is_dir($this->directory . '/bin')) {
            self::assertTrue(mkdir($this->directory . '/bin', 0o700));
        }

        self::assertNotFalse(file_put_contents($this->directory . '/bin/composer', implode("\n", [
            '#!/bin/sh',
            'echo "$PWD $*" >> ' . escapeshellarg($this->directory . '/composer-arguments'),
            $code,
            '',
        ])));
        self::assertTrue(chmod($this->directory . '/bin/composer', 0o755));
    }

    /**
     * Writes a temporary project named acme/app, whose autoloader declares a recording container in place of
     * SuperKernel's and maps `App\` to `src/`, or with an authoritative class map loads only the classes that the
     * stand-in Composer mapped.
     *
     * @param string|null $di The body of DI's definition lookup, or null for a project without DI
     */
    private function project(
        bool    $event,
        bool    $dispatcher,
        bool    $metadata = true,
        bool    $authoritative = false,
        bool    $dev = false,
        ?string $di = null,
    ): Project
    {
        self::assertTrue(mkdir($this->project . '/src', 0o700, true));
        self::assertNotFalse(file_put_contents(
            $this->project . '/composer.json',
            '{"name": "acme/app", "autoload": {"psr-4": {"App\\\\": "src/"}}}',
        ));
        BuildApiStandIn::write($this->project, $this->project . '/vendor');
        self::assertNotFalse(file_put_contents(
            $this->project . '/vendor/composer/installed.json',
            (string) json_encode([
                'packages' => [],
                'dev'      => $dev,
            ]),
        ));
        $autoload = "<?php\n\n" . sprintf(self::CONTAINER, var_export($dispatcher, true)) . ($event ? self::EVENT : '')
            . (null === $di ? '' : sprintf(self::DI, $di))
            . ($authoritative ? self::AUTHORITATIVE_LOADER : sprintf(self::LOADER, var_export($metadata, true)));
        self::assertNotFalse(file_put_contents($this->project . '/vendor/autoload.php', $autoload));

        return new Project($this->project, $this->project . '/vendor', 'acme/app', null);
    }

    /**
     * Installs the dependency acme/library, whose class `Library\Optional` uses an attribute of a package that the
     * project does not install.
     */
    private function dependency(): void
    {
        self::assertTrue(mkdir($this->project . '/vendor/acme/library/src', 0o700, true));
        self::assertNotFalse(file_put_contents(
            $this->project . '/vendor/acme/library/src/Optional.php',
            "<?php\n\nnamespace Library;\n\n#[\\Other\\Missing] final class Optional {}\n",
        ));
        self::assertNotFalse(file_put_contents($this->project . '/composer.lock', (string) json_encode([
            'packages' => [
                [
                    'name'    => 'acme/library',
                    'version' => '1.0.0',
                    'dist'    => [
                        'reference' => 'library-reference',
                    ],
                    'autoload' => [
                        'psr-4' => [
                            'Library\\' => 'src/',
                        ],
                    ],
                ],
            ],
            'packages-dev' => [],
        ])));
    }

    private function source(string $class, string $declaration): void
    {
        self::assertNotFalse(file_put_contents(
            $this->project . '/src/' . $class . '.php',
            "<?php\n\nnamespace App;\n\n" . $declaration . "\n",
        ));
    }
}
