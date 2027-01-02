<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use Phar;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use RecursiveIteratorIterator;
use Src\Filesystem\Directory;
use Src\Package\MicroSettings;
use Src\Process\Skernel;
use Src\Tests\Support\BuildApiStandIn;
use Src\Tests\Support\ManagedPhpStandIn;
use Src\Tests\Support\SkernelShell;
use Src\Toolchain\DailyCache;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\RuntimeProvider;
use Src\Toolchain\Sources\SourceStore;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Output\NullOutput;

use function array_filter;
use function chmod;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function json_encode;
use function mkdir;
use function preg_replace;
use function putenv;
use function realpath;
use function sort;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function var_export;

use const PHP_BINARY;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_RELEASE_VERSION;

/**
 * Packages a temporary project with a recording Composer script and a managed runtime provisioned from the running
 * PHP, so that nothing is downloaded or compiled.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class PackageCommandTest extends TestCase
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
                    public function has(string $id): bool
                    {
                        return false;
                    }

                    public function get(string $id): object
                    {
                        return new class() {
                            public function run(): void
                            {
                                echo 'running from ', basename(\Phar::running(false)) ?: 'source', "\n";
                            }
                        };
                    }
                };
            }
        }

        PHP;

    private const array PACKAGES = [
        [
            'name' => 'super-kernel/context',
        ],
        [
            'name' => 'super-kernel/di',
        ],
    ];

    /** The files that the build adds to every package of the test project */
    private const array BUILT = [
        'vendor/.cache/build.json',
        'vendor/autoload.php',
        'vendor/build-api.php',
        'vendor/composer/installed.json',
        'vendor/composer/installed.php',
    ];

    private string $directory;

    private string $project;

    private string $version;

    private Skernel $skernel;

    protected function setUp(): void
    {
        $this->skernel = Skernel::prepare();
        $directory = tempnam(sys_get_temp_dir(), 'skernel-package-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = (string) realpath($directory);
        $this->project = $this->directory . '/project';
        $this->version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
        $this->vendor($this->directory . '/template');
        $this->vendor($this->project);
        $this->write($this->project . '/composer.json', (string) json_encode([
            'name'    => 'acme/demo',
            'require' => [
                'php' => '>=8.4',
            ],
        ]));
        $this->write($this->project . '/composer.lock', '{"packages": [], "packages-dev": []}');
        $this->write($this->project . '/src/App.php', '<?php');
        $this->write($this->project . '/.env', 'SECRET=1');
        $this->write($this->project . '/.git/HEAD', 'ref: refs/heads/main');
        $this->write($this->project . '/target/stale', 'stale');
        $this->write($this->directory . '/installed-dev.json', (string) json_encode([
            'packages' => self::PACKAGES,
            'dev'      => true,
        ]));
        $this->write($this->directory . '/bin/composer', implode("\n", [
            '#!/bin/sh',
            'if [ "$1" = --version ]; then printf "Composer version 2.10.3\nPHP version 8.4.27\n"; exit 0; fi',
            // Which files an archive holds only Composer decides, so the real one answers archive.
            'if [ "$1" = archive ]; then',
            '    COMPOSER_HOME=' . escapeshellarg($this->directory . '/composer-home') . ' exec '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/vendor/bin/composer') . ' "$@"',
            'fi',
            'if [ "$1" = dump-autoload ]; then',
            '    echo "$PWD $*" >> ' . escapeshellarg($this->directory . '/dump-arguments'),
            '    exit 0',
            'fi',
            'printf "%s" "$*" > ' . escapeshellarg($this->directory . '/composer-arguments'),
            'cp -R ' . escapeshellarg($this->directory . '/template/vendor') . ' vendor',
            'case "$*" in *--no-dev*) ;; *) cp ' . escapeshellarg($this->directory . '/installed-dev.json')
            . ' vendor/composer/installed.json ;; esac',
            '',
        ]));
        self::assertTrue(chmod($this->directory . '/bin/composer', 0o755));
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
        $this->write($runtime . '/micro.sfx', 'MICRO');
        $this->write($runtime . '/manifest.json', '{}');
    }

    protected function tearDown(): void
    {
        $this->skernel->remove();
        Directory::remove($this->directory);
    }

    public function testPackagesAPharWithoutMetadataSecretsConfigurationOrOldOutput(): void
    {
        $this->settings([
            'phar' => true,
        ]);
        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'Package written to ' . $this->project . '/target/demo.phar.',
        ], $output);
        self::assertSame(
            'install --no-interaction --no-progress --ignore-platform-reqs --no-dev --no-ansi',
            file_get_contents($this->directory . '/composer-arguments'),
        );
        $this->assertDumpedInTheStagedCopy('--no-dev');
        self::assertStringStartsWith(
            "#!/usr/bin/env php\n",
            (string) file_get_contents($this->project . '/target/demo.phar'),
        );
        self::assertSame([
            'composer.json',
            'composer.lock',
            'src/App.php',
            ...self::BUILT,
        ], $this->entries($this->project . '/target/demo.phar'));

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->project . '/target/demo.phar'), $run, $status);

        self::assertSame(0, $status);
        self::assertSame([
            'running from demo.phar',
        ], $run);
    }

    public function testLeavesOutTheFilesThatComposerArchiveLeavesOut(): void
    {
        $this->write($this->project . '/.gitattributes', implode("\n", [
            '[attr]local export-ignore',
            '/tests export-ignore',
            '/NOTES.md export-ignore',
            '/scratch local',
            '',
        ]));
        $this->write($this->project . '/composer.json', (string) json_encode([
            'name'    => 'acme/demo',
            'require' => [
                'php' => '>=8.4',
            ],
            'archive' => [
                'exclude' => [
                    '/docs',
                    '!/docs/keep.md',
                ],
            ],
            'scripts' => [
                'pre-archive-cmd' => 'touch ' . escapeshellarg($this->directory . '/archive-script'),
            ],
        ]));
        $this->write($this->project . '/tests/AppTest.php', '<?php');
        $this->write($this->project . '/NOTES.md', 'notes');
        $this->write($this->project . '/scratch/draft.txt', 'draft');
        $this->write($this->project . '/docs/guide.md', 'guide');
        $this->write($this->project . '/docs/keep.md', 'keep');
        $this->settings([
            'phar' => true,
        ]);

        $output = $this->package($status, '2>&1');

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'Package written to ' . $this->project . '/target/demo.phar.',
        ], $output, 'Composer\'s archive writes nothing while it succeeds');
        self::assertSame([
            '.gitattributes',
            'composer.json',
            'composer.lock',
            'docs/keep.md',
            'src/App.php',
            ...self::BUILT,
        ], $this->entries($this->project . '/target/demo.phar'));
        self::assertFileDoesNotExist($this->directory . '/archive-script', 'the archive runs no project script');
    }

    public function testKeepsTheManifestAndTheLockThatTheArchiveLeavesOut(): void
    {
        $this->write($this->project . '/.gitattributes', "/composer.lock export-ignore\n");
        $this->write($this->project . '/composer.json', (string) json_encode([
            'name'    => 'acme/demo',
            'require' => [
                'php' => '>=8.4',
            ],
            'archive' => [
                'exclude' => [
                    '/composer.json',
                ],
            ],
        ]));
        $this->settings([
            'phar' => true,
        ]);

        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            '.gitattributes',
            'composer.json',
            'composer.lock',
            'src/App.php',
            ...self::BUILT,
        ], $this->entries($this->project . '/target/demo.phar'));
    }

    /**
     * A name given to Composer's archive would join its excludes, unanchored, as a developer's own `composer archive`
     * excludes only its default names.
     */
    public function testKeepsAFileThatIsNamedAsAnArchive(): void
    {
        $this->write($this->project . '/assets/selection.tar', 'tar');
        $this->settings([
            'phar' => true,
        ]);

        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'assets/selection.tar',
            'composer.json',
            'composer.lock',
            'src/App.php',
            ...self::BUILT,
        ], $this->entries($this->project . '/target/demo.phar'));
    }

    public function testRefusesAnArchiveThatComposerDidNotWrite(): void
    {
        $this->write($this->directory . '/bin/silent-composer', implode("\n", [
            '#!/bin/sh',
            'if [ "$1" = --version ]; then printf "Composer version 2.10.3\nPHP version 8.4.27\n"; exit 0; fi',
            'if [ "$1" = archive ]; then exit 0; fi',
            'printf "%s" "$*" > ' . escapeshellarg($this->directory . '/composer-arguments'),
            '',
        ]));
        self::assertTrue(chmod($this->directory . '/bin/silent-composer', 0o755));
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php'      => $this->version,
            'composer' => $this->directory . '/bin/silent-composer',
        ]));

        $output = (string) preg_replace('/\s+/', '', implode('', $this->package($status, '2>&1 >/dev/null')));

        self::assertSame(1, $status);
        self::assertMatchesRegularExpression('~Unabletoread/\S+/selection\.~', $output);
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testReportsAFailingArchiveWithComposersOutputBeforeInstalling(): void
    {
        $this->write($this->directory . '/bin/failing-composer', implode("\n", [
            '#!/bin/sh',
            'if [ "$1" = --version ]; then printf "Composer version 2.10.3\nPHP version 8.4.27\n"; exit 0; fi',
            'if [ "$1" = archive ]; then echo "The archive broke." >&2; exit 3; fi',
            'printf "%s" "$*" > ' . escapeshellarg($this->directory . '/composer-arguments'),
            '',
        ]));
        self::assertTrue(chmod($this->directory . '/bin/failing-composer', 0o755));
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php'      => $this->version,
            'composer' => $this->directory . '/bin/failing-composer',
        ]));

        $output = (string) preg_replace('/\s+/', ' ', implode(' ', $this->package($status, '2>&1 >/dev/null')));

        self::assertSame(1, $status);
        self::assertStringContainsString('The archive broke.', $output);
        self::assertStringContainsString(
            'Selecting the files of the packaged copy with composer archive failed with exit status 3.',
            $output,
        );
        self::assertFileDoesNotExist($this->directory . '/composer-arguments');
    }

    public function testRunsTheStepsAroundPackagingInTheProjectAndAroundTheBuildInTheStagedCopy(): void
    {
        $tool = "#!/usr/bin/env php\n<?php file_put_contents(" . var_export($this->directory . '/steps', true)
            . ", getcwd() . ' ' . \$argv[1] . \"\\n\", FILE_APPEND);\n";
        $this->write($this->directory . '/template/vendor/bin/tool', $tool);
        $this->write($this->project . '/vendor/bin/tool', $tool);
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php'      => $this->version,
            'composer' => $this->directory . '/bin/composer',
            'build'    => [
                'before' => 'exec tool build-before',
                'after'  => 'exec tool build-after',
            ],
            'package' => [
                'phar'   => true,
                'before' => 'exec tool package-before',
                'after'  => 'exec tool package-after',
            ],
        ]));

        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        $steps = explode("\n", trim((string) file_get_contents($this->directory . '/steps')));
        self::assertCount(4, $steps);
        self::assertSame($this->project . ' package-before', $steps[0]);
        self::assertStringEndsWith('/project build-before', $steps[1]);
        self::assertStringStartsNotWith($this->project . ' ', $steps[1]);
        self::assertStringEndsWith('/project build-after', $steps[2]);
        self::assertSame($this->project . ' package-after', $steps[3]);
        self::assertSame([], array_filter(
            $this->entries($this->project . '/target/demo.phar'),
            static fn(string $entry): bool => str_starts_with($entry, 'skernel.json'),
        ), 'the configuration written for the build leaves the copy before the archive is made');
    }

    public function testPackagesAStandaloneBinaryWithTheManagedMicroRuntime(): void
    {
        $this->settings([
            'dev' => true,
        ]);
        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'Package written to ' . $this->project . '/target/demo.',
        ], $output);
        self::assertSame(
            'install --no-interaction --no-progress --ignore-platform-reqs --no-ansi',
            file_get_contents($this->directory . '/composer-arguments'),
        );
        $this->assertDumpedInTheStagedCopy('--dev');
        $binary = (string) file_get_contents($this->project . '/target/demo');
        self::assertStringStartsWith('MICRO<?php', $binary);
    }

    public function testWritesTheSettingsOfTheProjectIntoAStandaloneBinaryButNotIntoAPhar(): void
    {
        foreach ([
            false,
            true,
        ] as $phar) {
            $this->write($this->project . '/skernel.json', (string) json_encode([
                'php'      => $this->version,
                'composer' => $this->directory . '/bin/composer',
                'ini'      => [
                    'memory_limit' => '256M',
                    'precision'    => 7,
                ],
                'package' => [
                    'phar' => $phar,
                ],
            ]));
            $output = $this->package($status);

            self::assertSame(0, $status, implode("\n", $output));
            self::assertStringStartsWith($phar ? "#!/usr/bin/env php\n" : 'MICRO' . MicroSettings::block([
                'memory_limit' => '256M',
                'precision'    => '7',
            ]) . '<?php', (string) file_get_contents($this->project . '/target/demo' . ($phar ? '.phar' : '')));
        }
    }

    public function testWritesThePackageToTheOutputOfTheDistributedConfigurationFile(): void
    {
        $this->write($this->project . '/skernel.json.dist', (string) json_encode([
            'php'      => $this->version,
            'composer' => $this->directory . '/bin/composer',
            'package'  => [
                'output' => 'dist/demo.phar',
                'phar'   => true,
            ],
        ]));

        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'Package written to ' . $this->project . '/dist/demo.phar.',
        ], $output);
        self::assertFileExists($this->project . '/dist/demo.phar');
        self::assertNotContains('skernel.json.dist', $this->entries($this->project . '/dist/demo.phar'));
    }

    public function testRejectsAMicroRuntimeThatIsNotFound(): void
    {
        $this->settings([
            'runtime' => 'build/micro.sfx',
        ]);

        $output = $this->package($status, '2>&1 >/dev/null');

        self::assertSame(1, $status);
        self::assertStringContainsString(
            'Themicroruntime' . $this->project . '/build/micro.sfxwasnotfound.',
            (string) preg_replace('/\s+/', '', implode('', $output)),
        );
    }

    public function testPackagesAProjectWhoseDependenciesAreNotInstalled(): void
    {
        Directory::remove($this->project . '/vendor');
        $this->settings([
            'phar' => true,
        ]);

        $output = $this->package($status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            'Package written to ' . $this->project . '/target/demo.phar.',
        ], $output);
        self::assertDirectoryDoesNotExist($this->project . '/vendor');
    }

    public function testFindsAWorkingComposerWhenNoneIsConfigured(): void
    {
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php'     => $this->version,
            'package' => [
                'phar' => true,
            ],
        ]));

        exec(
            'PATH=' . escapeshellarg($this->directory . '/bin:/usr/bin:/bin')
            . ' HOME=' . escapeshellarg($this->directory)
            . ' SKERNEL_HOME=' . escapeshellarg($this->directory . '/home') . ' '
            . SkernelShell::line($this->skernel) . ' package -d ' . escapeshellarg($this->project) . ' 2>/dev/null',
            $output,
            $status,
        );

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringStartsWith(
            'install --no-interaction',
            (string) file_get_contents($this->directory . '/composer-arguments'),
        );
    }

    public function testRejectsAProjectWithoutALockFile(): void
    {
        unlink($this->project . '/composer.lock');

        $output = $this->package($status, '2>&1 >/dev/null');

        self::assertSame(1, $status);
        self::assertStringContainsString(
            'The project in ' . $this->project . ' has no composer.lock; run skernel composer install first.',
            (string) preg_replace('/\s+/', ' ', implode(' ', $output)),
        );
    }

    /**
     * Writes the project's `skernel.json` with the running PHP version, the stand-in Composer, and the given
     * `package` settings.
     *
     * @param array<string, mixed> $package
     */
    private function settings(array $package): void
    {
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'php'      => $this->version,
            'composer' => $this->directory . '/bin/composer',
            'package'  => $package,
        ]));
    }

    /** @return list<string> */
    private function package(?int &$status, string $redirection = '2>/dev/null'): array
    {
        $command = 'SKERNEL_HOME=' . escapeshellarg($this->directory . '/home') . ' '
            . SkernelShell::line($this->skernel) . ' package -d ' . escapeshellarg($this->project) . ' ' . $redirection;

        exec($command, $output, $status);

        return $output;
    }

    /** Asserts that the build regenerated the autoloader once, in the staged copy rather than the project */
    private function assertDumpedInTheStagedCopy(string $mode): void
    {
        $line = (string) file_get_contents($this->directory . '/dump-arguments');

        self::assertStringEndsWith('/project dump-autoload --no-interaction ' . $mode . " --no-ansi\n", $line);
        self::assertStringStartsNotWith($this->project . ' ', $line);
        self::assertSame(1, substr_count($line, "\n"));
    }

    private function vendor(string $directory): void
    {
        $this->write($directory . '/vendor/autoload.php', self::AUTOLOAD);
        BuildApiStandIn::write($directory, $directory . '/vendor');
        $this->write($directory . '/vendor/composer/installed.json', (string) json_encode([
            'packages' => self::PACKAGES,
            'dev'      => false,
        ]));
    }

    /** @return list<string> */
    private function entries(string $archive): array
    {
        $prefix = 'phar://' . $archive . '/';
        $entries = [];

        foreach (new RecursiveIteratorIterator(new Phar($archive)) as $entry) {
            $path = (string) $entry->getPathname();
            $entries[] = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
        }

        sort($entries);

        return $entries;
    }

    private function write(string $path, string $contents): void
    {
        @mkdir(dirname($path), 0o700, true);
        self::assertNotFalse(file_put_contents($path, $contents));
    }
}
