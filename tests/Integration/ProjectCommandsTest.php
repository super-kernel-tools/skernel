<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Process\Skernel;
use Src\Tests\Support\BuildApiStandIn;
use Src\Tests\Support\ManagedPhpStandIn;
use Src\Tests\Support\SkernelShell;
use Src\Toolchain\DailyCache;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\Platform;
use Src\Toolchain\RuntimeProvider;
use Src\Toolchain\Sources\SourceStore;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

use function chmod;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function is_file;
use function is_link;
use function json_encode;
use function microtime;
use function mkdir;
use function preg_replace;
use function putenv;
use function realpath;
use function str_contains;
use function substr_count;
use function symlink;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function unlink;
use function usleep;

use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_RELEASE_VERSION;
use const SIGTERM;

/**
 * Runs the clean, new, run, exec, php, and self-update commands on temporary projects, whose managed PHP is the
 * running PHP and whose application is a stand-in, so that nothing is downloaded or compiled.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class ProjectCommandsTest extends TestCase
{
    private const string AUTOLOAD = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace SuperKernel\Context;

        require __DIR__ . '/build-api.php';

        final class ApplicationContext
        {
            public static function getContainer(): object
            {
                return new class() {
                    public function get(string $id): object
                    {
                        return new class() {
                            public function run(): never
                            {
                                $arguments = implode(' ', array_slice($_SERVER['argv'], 1));
                                echo 'started in ', basename(getcwd()), ' with ', $arguments, "\n";
                                fwrite(STDERR, "application error output\n");

                                if (in_array('settings', $_SERVER['argv'], true)) {
                                    echo 'memory_limit ', ini_get('memory_limit'), ', precision ', ini_get('precision'), "\n";
                                }

                                if (in_array('sleep', $_SERVER['argv'], true)) {
                                    sleep(60);
                                }

                                exit(in_array('fail', $_SERVER['argv'], true) ? 7 : 0);
                            }
                        };
                    }
                };
            }
        }

        PHP;

    /** A program that records its process ID and sleeps, and that needs a moment to clean up when SIGTERM stops it */
    private const string SLEEPER = <<<'PHP'
        #!/usr/bin/env php
        <?php

        declare(strict_types=1);

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function (): never {
            usleep(300_000);
            file_put_contents(getcwd() . '/sleeper.stopped', getmypid() . "\n", FILE_APPEND);

            exit(0);
        });
        file_put_contents(getcwd() . '/sleeper.pid', (string) getmypid());
        sleep(60);

        PHP;

    private string $directory;

    private string $project;

    private string $version;

    private Skernel $skernel;

    protected function setUp(): void
    {
        $this->skernel = Skernel::prepare();
        $directory = tempnam(sys_get_temp_dir(), 'skernel-commands-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = (string) realpath($directory);
        $this->project = $this->directory . '/project';
        $this->version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $this->write($this->project . '/composer.json', (string) json_encode([
            'name' => 'acme/demo',
        ]));
        $this->write($this->project . '/vendor/autoload.php', self::AUTOLOAD);
        BuildApiStandIn::write($this->project, $this->project . '/vendor');
        $this->write($this->project . '/vendor/composer/installed.json', (string) json_encode([
            'packages' => [
                [
                    'name' => 'super-kernel/context',
                ],
                [
                    'name' => 'super-kernel/di',
                ],
            ],
            'dev' => false,
        ]));
        $this->write($this->project . '/src/App.php', '<?php');
        $this->settings([]);
        $this->composer('');
        putenv('SKERNEL_HOME=' . $this->directory . '/home');

        try {
            $runtime = new RuntimeProvider(
                new Home(),
                new StaticPhpCli(new Home(), new ZigRelease(new Home())),
                new ZigRelease(new Home()),
                new ExtensionVersions(new DailyCache(new Home()), new SourceStore(new Home())),
                new PartsStore(new Home()),
                new SourceStore(new Home()),
            )->directory($this->version, new ExtensionRequirements([
                'phar',
                'tokenizer',
            ]), new NullOutput());
        } finally {
            putenv('SKERNEL_HOME');
        }

        self::assertTrue(mkdir($runtime, 0o700, true));
        ManagedPhpStandIn::install($runtime);
        self::assertTrue(touch($runtime . '/micro.sfx') && touch($runtime . '/manifest.json'));
    }

    protected function tearDown(): void
    {
        $this->skernel->remove();
        Directory::remove($this->directory);
    }

    public function testCleanRemovesTheBuildOutputAndTheBuildArtifacts(): void
    {
        $this->write($this->project . '/target/demo', 'package');
        $this->write($this->project . '/vendor/.cache/classes/demo.ser', 'cache');

        self::assertSame([
            'Removed ' . $this->project . '/target.',
            'Removed ' . $this->project . '/vendor/.cache.',
        ], $this->skernel('clean -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
        self::assertDirectoryDoesNotExist($this->project . '/target');
        self::assertDirectoryDoesNotExist($this->project . '/vendor/.cache');
        self::assertFileExists($this->project . '/vendor/autoload.php');
        self::assertFileExists($this->project . '/src/App.php');

        self::assertSame([
            'Nothing to clean.',
        ], $this->skernel('clean -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
    }

    public function testCleanLeavesALinkAndWhatItPointsToInPlace(): void
    {
        $this->write($this->directory . '/elsewhere/demo', 'package');
        self::assertTrue(symlink('../elsewhere', $this->project . '/target'));

        self::assertSame([
            'Left ' . $this->project . '/target, a link, in place.',
        ], $this->skernel('clean -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
        self::assertTrue(is_link($this->project . '/target'));
        self::assertFileExists($this->directory . '/elsewhere/demo');
    }

    public function testColorsTheResultWhenColorsAreForced(): void
    {
        self::assertSame([
            "\033[32mNothing to clean.\033[39m",
        ], $this->skernel('clean --ansi -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
    }

    public function testCleanWorksOnAProjectWhoseDependenciesAreNotInstalled(): void
    {
        Directory::remove($this->project . '/vendor');
        $this->write($this->project . '/target/demo', 'package');

        self::assertSame([
            'Removed ' . $this->project . '/target.',
        ], $this->skernel('clean -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
    }

    public function testRunForwardsTheArgumentsOutputAndExitStatusOfTheApplication(): void
    {
        $arguments = 'run -d ' . escapeshellarg($this->project);

        self::assertSame([
            'started in project with serve --port=1',
        ], $this->skernel($arguments . ' -- serve --port=1', $status));
        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            $this->project . " dump-autoload --no-interaction --no-dev --no-ansi\n",
        );

        self::assertSame([
            'application error output',
        ], $this->skernel($arguments . ' 2>&1 >/dev/null | grep application', $status, ''));

        $this->skernel($arguments . ' fail', $status);
        self::assertSame(7, $status);
    }

    public function testRunAndExecStartTheManagedPhpWithTheSettingsOfTheProject(): void
    {
        $this->settings([
            'ini' => [
                'memory_limit' => '123M',
                'precision'    => 7,
            ],
        ]);
        $this->write(
            $this->project . '/vendor/bin/tool',
            "#!/usr/bin/env php\n<?php echo ini_get('memory_limit'), ' ', ini_get('precision'), \"\\n\";\n",
        );

        self::assertSame([
            'started in project with settings',
            'memory_limit 123M, precision 7',
        ], $this->skernel('run -d ' . escapeshellarg($this->project) . ' settings', $status));
        self::assertSame(0, $status);
        self::assertSame([
            '123M 7',
        ], $this->skernel('exec -d ' . escapeshellarg($this->project) . ' tool', $status));
        self::assertSame(0, $status);
    }

    public function testARelativeHomeIsTheSameHomeForTheProgramsAndStepsThatStartInTheProject(): void
    {
        $this->settings([
            'commands' => [
                'home' => 'exec tool',
            ],
        ]);
        $this->write(
            $this->project . '/vendor/bin/tool',
            "#!/usr/bin/env php\n<?php echo getenv('SKERNEL_HOME'), \"\\n\";\n",
        );

        foreach ([
            'exec tool',
            'home',
        ] as $arguments) {
            exec(
                'cd ' . escapeshellarg($this->directory) . ' && PATH=' . escapeshellarg($this->path())
                . ' SKERNEL_HOME=home ' . SkernelShell::line($this->skernel) . ' -d project ' . $arguments
                . ' 2>/dev/null',
                $output,
                $status,
            );

            self::assertSame([
                $this->directory . '/home',
            ], $output, $arguments);
            self::assertSame(0, $status, $arguments);
            $output = [];
        }
    }

    public function testRunCompletionNeverStartsTheApplication(): void
    {
        $manifests = glob($this->directory . '/home/runtimes/*/php-*/*/manifest.json');
        self::assertIsArray($manifests);
        self::assertCount(1, $manifests);
        $this->write($manifests[0], (string) json_encode([
            'php'        => $this->version,
            'extensions' => [
                'phar',
                'tokenizer',
            ],
            'platform' => Platform::current(),
        ]));

        // Symfony Console answers no suggestions with an empty line.
        self::assertSame([
            '',
        ], $this->skernel('_complete --no-interaction -sbash -c6 -iskernel -i-d '
            . escapeshellarg('-i' . $this->project) . ' -irun -i-- -iserve -i--po', $status));
        self::assertSame(0, $status);
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testRunCompletesNothingWithoutAnInstalledManagedPhp(): void
    {
        // The managed PHP of setUp() has an empty manifest, which does not say what the runtime is.
        // Symfony Console answers no suggestions with an empty line.
        self::assertSame([
            '',
        ], $this->skernel('_complete --no-interaction -sbash -c4 -iskernel -i-d '
            . escapeshellarg('-i' . $this->project) . ' -irun -ise', $status));
        self::assertSame(0, $status);
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testAWatchingStartStartsOverOnAChangeAndStopsOnASignal(): void
    {
        $this->settings([
            'commands' => [
                'start' => [
                    'steps' => 'run sleep',
                    'watch' => true,
                ],
            ],
        ]);
        $process = $this->background('start', '-d', $this->project);
        $process->start();

        try {
            $this->waitFor(static fn(): bool => str_contains($process->getOutput(), 'started in project with sleep'));

            $this->write($this->project . '/runtime/app.log', 'not watched');
            usleep(1_300_000);
            self::assertSame(1, substr_count($process->getOutput(), 'started in project'));

            $this->write($this->project . '/src/App.php', '<?php // changed');
            $this->waitFor(static fn(): bool => 2 === substr_count($process->getOutput(), 'started in project'));
            self::assertStringContainsString('The project changed; starting over.', $process->getErrorOutput());
            self::assertSame(2, substr_count(
                (string) file_get_contents($this->directory . '/composer-arguments'),
                $this->project . " dump-autoload --no-interaction --no-dev --no-ansi\n",
            ));

            $process->signal(SIGTERM);
            $process->wait();
            self::assertFalse($process->isRunning());
        } finally {
            $process->stop(1);
        }
    }

    public function testAWatchingStartWaitsForAChangeAfterItsLastStepExits(): void
    {
        $this->settings([
            'commands' => [
                'start' => [
                    'steps' => 'run fail',
                    'watch' => true,
                ],
            ],
        ]);
        $process = $this->background('start', '-d', $this->project);
        $process->start();

        try {
            $this->waitFor(static fn(): bool => str_contains(
                $process->getErrorOutput(),
                '"run fail" exited with status 7; waiting for a change.',
            ));
            self::assertTrue($process->isRunning());

            $this->write($this->project . '/src/Fix.php', '<?php');
            $this->waitFor(static fn(): bool => 2 === substr_count($process->getOutput(), 'started in project'));
        } finally {
            $process->stop(1);
        }
    }

    public function testBuildRegeneratesTheAutoloaderWithTheComposerItFinds(): void
    {
        self::assertSame([
            'Build artifacts written to ' . $this->project . '/vendor/.cache.',
        ], $this->skernel('build -d ' . escapeshellarg($this->project), $status));
        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            $this->project . " dump-autoload --no-interaction --no-dev --no-ansi\n",
        );
    }

    public function testBuildAndRunStopWhenComposerFails(): void
    {
        $this->composer('exit 4');

        foreach ([
            'build',
            'run',
        ] as $command) {
            $output = $this->skernel(
                $command . ' -d ' . escapeshellarg($this->project),
                $status,
                '2>&1',
            );

            self::assertSame(1, $status);
            self::assertStringContainsString(
                'RegeneratingtheComposerautoloaderfailedwithexitstatus4.',
                (string) preg_replace('/\s+/', '', implode('', $output)),
            );
            self::assertStringNotContainsString('started in project', implode('', $output));
        }

        self::assertFileDoesNotExist($this->project . '/vendor/.cache/build.json');
    }

    public function testAWatchingStartWaitsForAChangeWhenComposerFailsOnARebuild(): void
    {
        $this->settings([
            'commands' => [
                'start' => [
                    'steps' => 'run sleep',
                    'watch' => true,
                ],
            ],
        ]);
        $process = $this->background('start', '-d', $this->project);
        $process->start();

        try {
            $this->waitFor(static fn(): bool => str_contains($process->getOutput(), 'started in project with sleep'));

            $this->composer('exit 4');
            $this->write($this->project . '/src/App.php', '<?php // changed');
            $this->waitFor(static fn(): bool => str_contains(
                $process->getErrorOutput(),
                '"run sleep" exited with status 1; waiting for a change.',
            ));
            self::assertStringContainsString(
                'Regenerating the Composer autoloader failed with exit status 4.',
                $process->getErrorOutput(),
            );
            self::assertTrue($process->isRunning());

            $this->composer('');
            $this->write($this->project . '/src/Fix.php', '<?php');
            $this->waitFor(static fn(): bool => 2 === substr_count($process->getOutput(), 'started in project'));
        } finally {
            $process->stop(1);
        }
    }

    public function testRunWithoutWatchingIgnoresChanges(): void
    {
        $process = new Process([
            ...$this->skernel->command,
            'run',
            '-d',
            $this->project,
            'sleep',
        ], null, [
            'SKERNEL_HOME' => $this->directory . '/home',
            'PATH'         => $this->path(),
        ], null, 60);
        $process->start();

        try {
            $this->waitFor(static fn(): bool => str_contains($process->getOutput(), 'started in project with sleep'));

            $this->write($this->project . '/src/App.php', '<?php // changed');
            usleep(1_300_000);
            self::assertSame(1, substr_count($process->getOutput(), 'started in project'));
            self::assertStringNotContainsString('starting over', $process->getErrorOutput());
        } finally {
            $process->stop(1);
        }
    }

    public function testADeclaredCommandRunsItsStepsInOrderAndStopsAtTheFirstFailure(): void
    {
        $this->settings([
            'commands' => [
                'ci' => [
                    'run serve',
                    'run fail',
                    'run never',
                ],
            ],
        ]);

        self::assertSame([
            'started in project with serve',
            'started in project with fail',
        ], $this->skernel('ci -d ' . escapeshellarg($this->project), $status));
        self::assertSame(7, $status);
    }

    public function testTestRunsItsDeclaredStepsAndPassesItsArgumentsToTheLastOne(): void
    {
        $this->settings([
            'commands' => [
                'test' => [
                    'build',
                    'run check',
                ],
            ],
        ]);

        self::assertSame([
            'Build artifacts written to ' . $this->project . '/vendor/.cache.',
            'started in project with check --filter=Route',
        ], $this->skernel('test -d ' . escapeshellarg($this->project) . ' -- --filter=Route', $status));
        self::assertSame(0, $status);
    }

    public function testStartExplainsWhatToDeclareWhenTheProjectDeclaresNothing(): void
    {
        $output = $this->skernel('start -d ' . escapeshellarg($this->project), $status, '2>&1');

        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Theprojectdeclaresnostartcommand;declareitsstepsinskernel.json.dist,asin{"commands":{"start":"runswoole:start"}}.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );
    }

    public function testListShowsTheCommandsThatTheProjectDeclares(): void
    {
        $this->settings([
            'commands' => [
                'test' => 'build',
                'lint' => [
                    'steps'       => 'exec tool',
                    'description' => 'Check the code style',
                ],
            ],
        ]);

        $output = implode("\n", $this->skernel('list --no-ansi -d ' . escapeshellarg($this->project), $status));

        self::assertSame(0, $status);
        self::assertMatchesRegularExpression('/Project commands:\n  lint +Check the code style\n/', $output);
        self::assertStringNotContainsString('test         Run build', $output);
    }

    public function testHelpAndListingsShowADeclaredDescriptionAsItIsWritten(): void
    {
        $description = 'Greet <fg=bogus>x</> and <error>hi</error>';
        $this->settings([
            'commands' => [
                'greet' => [
                    'steps'       => 'exec tool',
                    'description' => $description,
                ],
            ],
        ]);
        $project = ' -d ' . escapeshellarg($this->project);

        $help = $this->skernel('greet --help --no-ansi' . $project, $status);
        self::assertSame(0, $status);
        self::assertSame([
            'Description:',
            '  ' . $description,
        ], [
            $help[0],
            $help[1],
        ]);

        foreach ([
            'list --no-ansi',
            'list --format=md',
            'help greet --format=md',
        ] as $arguments) {
            self::assertStringContainsString(
                $description,
                implode("\n", $this->skernel($arguments . $project, $status)),
                $arguments,
            );
            self::assertSame(0, $status, $arguments);
        }

        // Machine formats carry a description as console markup, which is how SKERNEL keeps it from being styled.
        self::assertStringContainsString(
            (string) json_encode('Greet \\<fg=bogus\\>x\\</\\> and \\<error\\>hi\\</error\\>'),
            implode("\n", $this->skernel('list --format=json' . $project, $status)),
        );
    }

    public function testListNamesAnUnreadableConfigurationOnStderrAndListsWhatItCan(): void
    {
        $listing = [];

        foreach ([
            '',
            ' --format=json',
            ' --raw',
        ] as $format) {
            $listing[$format] = $this->skernel(
                'list --no-ansi' . $format . ' -d ' . escapeshellarg($this->project),
                $status,
            );
            self::assertSame(0, $status);
        }

        $this->settings([
            'commands' => [
                'Foo' => 'run',
            ],
        ]);
        $reason = 'The project\'s commands are not listed: skernel.json: "commands.Foo" must be named with lowercase'
            . ' letters and digits, joined by -, _, or :, such as format:check.';

        foreach ($listing as $format => $expected) {
            $arguments = 'list --no-ansi' . $format . ' -d ' . escapeshellarg($this->project);

            self::assertSame($expected, $this->skernel($arguments, $status), $format);
            self::assertSame(0, $status);
            self::assertSame(
                $reason,
                (string) preg_replace(
                    '/\s+/',
                    ' ',
                    implode(' ', $this->skernel($arguments, $status, '2>&1 >/dev/null')),
                ),
                $format,
            );
        }
    }

    public function testExecRunsAProgramOfTheBinDirectoryOnTheManagedPhp(): void
    {
        $this->write(
            $this->project . '/vendor/bin/tool',
            "#!/usr/bin/env php\n<?php echo 'tool on ', PHP_VERSION, ' with ', implode(' ', array_slice(\$argv, 1)), \"\\n\";\n",
        );

        self::assertSame([
            'tool on ' . $this->version . ' with --flag value',
        ], $this->skernel('exec -d ' . escapeshellarg($this->project) . ' tool -- --flag value', $status));
        self::assertSame(0, $status);
    }

    public function testExecRefusesAProgramThatIsNotInstalledOrNotPhp(): void
    {
        $this->write($this->project . '/vendor/bin/tool', "#!/bin/sh\necho shell\n");

        $output = $this->skernel('exec -d ' . escapeshellarg($this->project) . ' missing', $status, '2>&1');
        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Theprojecthasnoprogrammissingin' . $this->project . '/vendor/bin;ithastool.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );

        $output = $this->skernel('exec -d ' . escapeshellarg($this->project) . ' tool', $status, '2>&1');
        self::assertSame(1, $status);
        self::assertStringContainsString(
            'toolisnotaPHPprogram;execrunsthePHPprogramsoftheproject\'sdependenciesonitsmanagedPHP.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );
    }

    public function testPhpRunsTheManagedPhpWithItsArgumentsAndTheSettingsOfTheProject(): void
    {
        $this->settings([
            'ini' => [
                'memory_limit' => '123M',
            ],
        ]);
        $this->write(
            $this->project . '/bin/show.php',
            "<?php echo ini_get('memory_limit'), ' in ', basename(getcwd()), ' with ', "
            . "implode(' ', array_slice(\$argv, 1)), \"\\n\";\nexit(3);\n",
        );

        self::assertSame([
            '123M in project with --flag value',
        ], $this->skernel('php -d ' . escapeshellarg($this->project) . ' -- bin/show.php --flag value', $status));
        self::assertSame(3, $status);
        self::assertSame([
            $this->version,
        ], $this->skernel('php -d ' . escapeshellarg($this->project) . " -- -r 'echo PHP_VERSION;'", $status));
        self::assertSame(0, $status);
    }

    public function testPhpReadsWhatIsRedirectedIntoSkernel(): void
    {
        $this->write($this->directory . '/redirected.php', "<?php echo 'redirected ', 2 + 3, \"\\n\";\n");

        self::assertSame([
            'redirected 5',
        ], $this->skernel(
            'php -d ' . escapeshellarg($this->project),
            $status,
            '2>/dev/null < ' . escapeshellarg($this->directory . '/redirected.php'),
        ));
        self::assertSame(0, $status);
    }

    public function testAStepRunsAScriptOnTheManagedPhp(): void
    {
        $this->settings([
            'commands' => [
                'show' => 'php bin/show.php',
            ],
        ]);
        $this->write(
            $this->project . '/bin/show.php',
            "<?php echo 'shown with ', implode(' ', array_slice(\$argv, 1)), \"\\n\";\n",
        );

        self::assertSame([
            'shown with --now',
        ], $this->skernel('show -d ' . escapeshellarg($this->project) . ' -- --now', $status));
        self::assertSame(0, $status);
    }

    public function testPhpStopsItsScriptBeforeItExits(): void
    {
        $this->sleeper();
        $process = $this->background('php', '-d', $this->project, 'vendor/bin/sleeper');
        $process->start();

        try {
            $sleeper = $this->sleeping();
            $process->signal(SIGTERM);
            $process->wait();

            self::assertSame(143, $process->getExitCode());
            $this->assertStoppedGracefully($sleeper);
            self::assertSame('', $process->getErrorOutput(), 'a stop is not an error');
        } finally {
            $process->stop(1);
        }
    }

    public function testTheStepsAroundABuildRunBeforeAndAfterIt(): void
    {
        $this->write(
            $this->project . '/vendor/bin/tool',
            "#!/usr/bin/env php\n<?php file_put_contents(getcwd() . '/steps', \$argv[1] . \"\\n\", FILE_APPEND);\n",
        );
        $this->settings([
            'build' => [
                'before' => 'exec tool before',
                'after'  => [
                    'exec tool after',
                ],
            ],
        ]);

        $this->skernel('build -d ' . escapeshellarg($this->project), $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile($this->project . '/steps', "before\nafter\n");
    }

    public function testAFailingStepStopsTheBuildBeforeComposerRuns(): void
    {
        $this->write($this->project . '/vendor/bin/tool', "#!/usr/bin/env php\n<?php exit(3);\n");
        $this->settings([
            'build' => [
                'before' => 'exec tool',
            ],
        ]);

        $output = $this->skernel('build -d ' . escapeshellarg($this->project), $status, '2>&1');

        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Thebuild.beforestep"exectool"failedwithexitstatus3.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testExecStopsItsProgramBeforeItExits(): void
    {
        $this->sleeper();
        $process = $this->background('exec', '-d', $this->project, 'sleeper');
        $process->start();

        try {
            $sleeper = $this->sleeping();
            $process->signal(SIGTERM);
            $process->wait();

            self::assertSame(143, $process->getExitCode());
            $this->assertStoppedGracefully($sleeper);
            self::assertSame('', $process->getErrorOutput(), 'a stop is not an error');
        } finally {
            $process->stop(1);
        }
    }

    public function testAStoppedBuildStopsTheStepItRunsAndWhatTheStepRuns(): void
    {
        $this->sleeper();
        $this->settings([
            'build' => [
                'before' => 'exec sleeper',
            ],
        ]);
        $process = $this->background('build', '-d', $this->project);
        $process->start();

        try {
            $sleeper = $this->sleeping();
            $process->signal(SIGTERM);
            $process->wait();

            self::assertSame(143, $process->getExitCode());
            $this->assertStoppedGracefully($sleeper);
            self::assertSame('', $process->getErrorOutput());
            self::assertFileDoesNotExist($this->directory . '/composer-arguments', 'the build stops with its step');
        } finally {
            $process->stop(1);
        }
    }

    public function testAWatchingStartStopsTheBuildOfItsStepWhenItStartsOver(): void
    {
        $this->sleeper();
        $this->settings([
            'commands' => [
                'start' => [
                    'steps' => 'run sleep',
                    'watch' => true,
                ],
            ],
            'build' => [
                'before' => 'exec sleeper',
            ],
        ]);
        $process = $this->background('start', '-d', $this->project);
        $process->start();

        try {
            $first = $this->sleeping();
            $this->write($this->project . '/src/App.php', '<?php // changed');
            $second = $this->sleeping($first);

            $this->assertStoppedGracefully($first);

            $process->signal(SIGTERM);
            $process->wait();
            $this->assertStoppedGracefully($second);
        } finally {
            $process->stop(1);
        }
    }

    public function testStepsGetTheColorsAndInteractivityOfSkernel(): void
    {
        $this->settings([
            'composer' => $this->directory . '/path/composer',
            'commands' => [
                'ci'    => 'about',
                'about' => 'composer -- about',
            ],
            'build' => [
                'before' => 'composer -- about',
            ],
        ]);

        $this->skernel('--no-ansi -n ci -d ' . escapeshellarg($this->project), $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            $this->project . " --no-ansi --no-interaction about\n",
        );

        unlink($this->directory . '/composer-arguments');
        $this->skernel('--ansi build -d ' . escapeshellarg($this->project), $status);

        self::assertSame(0, $status);
        self::assertStringStartsWith(
            $this->project . " --ansi --no-interaction about\n",
            (string) file_get_contents($this->directory . '/composer-arguments'),
            'a step around a build asks no questions',
        );
    }

    public function testBuildUsesTheComposerOfTheConfigurationFile(): void
    {
        $this->write($this->project . '/tools/composer', implode("\n", [
            '#!/bin/sh',
            'echo "configured $*" >> ' . escapeshellarg($this->directory . '/composer-arguments'),
            '',
        ]));
        self::assertTrue(chmod($this->project . '/tools/composer', 0o755));
        $this->settings([
            'composer' => 'tools/composer',
        ]);

        $this->skernel('build -d ' . escapeshellarg($this->project), $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->directory . '/composer-arguments',
            "configured dump-autoload --no-interaction --no-dev --no-ansi\n",
        );
    }

    /** @return array<string, array{string}> */
    public static function projectSettingOptions(): array
    {
        return [
            'build --php' => [
                'build --php=8.4',
            ],
            'run --php' => [
                'run --php=8.4',
            ],
            'run --watch' => [
                'run --watch',
            ],
            'package --output' => [
                'package --output=app',
            ],
        ];
    }

    #[DataProvider('projectSettingOptions')]
    public function testRejectsAProjectSettingOnTheCommandLine(string $arguments): void
    {
        $output = $this->skernel($arguments . ' -d ' . escapeshellarg($this->project), $status, '2>&1');

        self::assertSame(1, $status);
        self::assertMatchesRegularExpression('/The "--\w+" option does not exist\./', implode(' ', $output));
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testNewCreatesAProjectFromTheSkeletonWithComposer(): void
    {
        $this->write(
            $this->directory . '/bin/composer',
            "#!/bin/sh\necho \"\$*\" > " . escapeshellarg($this->directory . '/arguments') . "\n",
        );
        self::assertTrue(chmod($this->directory . '/bin/composer', 0o755));
        $target = $this->directory . '/my-app';

        self::assertSame([
            'Project created in ' . $target . '.',
        ], $this->skernel(
            'new -n --composer=' . escapeshellarg($this->directory . '/bin/composer') . ' ' . escapeshellarg($target),
            $status,
        ));
        self::assertSame(0, $status);
        self::assertSame(
            'create-project super-kernel/skeleton ' . $target
            . " --stability=dev --no-interaction --no-progress --ignore-platform-reqs --no-ansi\n",
            file_get_contents($this->directory . '/arguments'),
        );
    }

    public function testNewResolvesARelativeDirectoryAgainstTheWorkingDirectoryOption(): void
    {
        $this->write(
            $this->directory . '/bin/composer',
            "#!/bin/sh\necho \"\$*\" > " . escapeshellarg($this->directory . '/arguments') . "\n",
        );
        self::assertTrue(chmod($this->directory . '/bin/composer', 0o755));

        $this->skernel(
            'new my-app -d ' . escapeshellarg(
                $this->directory,
            ) . ' --composer=' . escapeshellarg($this->directory . '/bin/composer'),
            $status,
        );

        self::assertSame(0, $status);
        self::assertStringContainsString(
            ' ' . $this->directory . '/my-app ',
            (string) file_get_contents($this->directory . '/arguments'),
        );
    }

    public function testNewRefusesADirectoryInUseAndReportsAFailedComposer(): void
    {
        $this->write($this->directory . '/bin/composer', "#!/bin/sh\nexit 3\n");
        self::assertTrue(chmod($this->directory . '/bin/composer', 0o755));
        $composer = '--composer=' . escapeshellarg($this->directory . '/bin/composer');

        $output = $this->skernel('new ' . $composer . ' ' . escapeshellarg($this->project), $status, '2>&1 >/dev/null');
        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Thedirectory' . $this->project . 'alreadyexistsandisnotempty.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );

        $output = $this->skernel(
            'new ' . $composer . ' ' . escapeshellarg($this->directory . '/app'),
            $status,
            '2>&1 >/dev/null',
        );
        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Creatingtheprojectfailedwithexitstatus3.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );
    }

    public function testSelfUpdateRefusesToReplaceASourceCheckout(): void
    {
        $output = $this->skernel('self-update', $status, '2>&1 >/dev/null');

        self::assertSame(1, $status);
        self::assertStringContainsString(
            'SKERNEL is running from source; update it with Git instead.',
            implode(' ', $output),
        );
    }

    /**
     * Writes the stand-in Composer that commands find first in PATH: it reports a Composer 2 version, records its
     * working directory and arguments otherwise, and then runs the given shell code.
     */
    private function composer(string $code): void
    {
        $this->write($this->directory . '/path/composer', implode("\n", [
            '#!/bin/sh',
            'if [ "$1" = --version ]; then printf "Composer version 2.10.3\nPHP version 8.4.27\n"; exit 0; fi',
            'echo "$PWD $*" >> ' . escapeshellarg($this->directory . '/composer-arguments'),
            $code,
            '',
        ]));
        self::assertTrue(chmod($this->directory . '/path/composer', 0o755));
    }

    /**
     * Writes the project's `skernel.json` with the running PHP version and the given settings.
     *
     * @param array<string, mixed> $settings
     */
    private function settings(array $settings): void
    {
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php' => $this->version,
            ...$settings,
        ]));
    }

    /** The PATH in which commands find the stand-in Composer first */
    private function path(): string
    {
        return $this->directory . '/path:' . getenv('PATH');
    }

    /** Installs vendor/bin/sleeper, which writes its process ID into the project's sleeper.pid and then sleeps */
    private function sleeper(): void
    {
        $this->write($this->project . '/vendor/bin/sleeper', self::SLEEPER);
    }

    /** Asserts that SIGTERM gave the sleeper with the given process ID the time to clean up, and that it exited */
    private function assertStoppedGracefully(int $sleeper): void
    {
        self::assertStringContainsString(
            $sleeper . "\n",
            (string) @file_get_contents($this->project . '/sleeper.stopped'),
            'the program had time to clean up after SIGTERM',
        );
        self::assertDirectoryDoesNotExist('/proc/' . $sleeper, 'the program does not outlive SKERNEL');
    }

    /** The process ID that the running sleeper wrote, once it has written one other than the given one */
    private function sleeping(?int $other = null): int
    {
        $file = $this->project . '/sleeper.pid';
        $this->waitFor(static fn(): bool => is_file($file) && '' !== (string) file_get_contents($file)
            && $other !== (int) file_get_contents($file));

        return (int) file_get_contents($file);
    }

    /** SKERNEL from source with the given arguments, started by the caller, with the test's home and PATH */
    private function background(string ...$arguments): Process
    {
        return new Process([
            ...$this->skernel->command,
            ...$arguments,
        ], null, [
            'SKERNEL_HOME' => $this->directory . '/home',
            'PATH'         => $this->path(),
        ], null, 60);
    }

    /** @return list<string> */
    private function skernel(string $arguments, ?int &$status, string $redirection = '2>/dev/null'): array
    {
        exec(
            'PATH=' . escapeshellarg($this->path())
            . ' SKERNEL_HOME=' . escapeshellarg($this->directory . '/home') . ' '
            . SkernelShell::line($this->skernel) . ' ' . $arguments . ' ' . $redirection,
            $output,
            $status,
        );

        return $output;
    }

    /** @param callable(): bool $condition */
    private function waitFor(callable $condition): void
    {
        $deadline = microtime(true) + 20;

        while (!$condition()) {
            self::assertLessThan($deadline, microtime(true), 'Timed out waiting for the application.');
            usleep(50_000);
        }
    }

    private function write(string $path, string $contents): void
    {
        @mkdir(dirname($path), 0o700, true);
        self::assertNotFalse(file_put_contents($path, $contents));
    }
}
