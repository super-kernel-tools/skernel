<?php

declare(strict_types=1);

namespace Src\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Process\Skernel;
use Src\Project\ProjectLocator;
use Src\Tests\Support\ManagedPhpStandIn;
use Src\Tests\Support\SkernelShell;
use Src\Toolchain\DailyCache;
use Src\Toolchain\Extensions;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\RuntimeProvider;
use Src\Toolchain\Sources\SourceStore;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Output\NullOutput;

use function array_column;
use function array_diff;
use function array_filter;
use function chmod;
use function count;
use function dirname;
use function end;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_replace;
use function putenv;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_RELEASE_VERSION;

/**
 * Starts SKERNEL from source as its steps and tests do, with the source entry that Skernel::prepare() generates.
 */
final class SkernelBootstrapTest extends TestCase
{
    private const string LOGO = <<<'LOGO'
           _____ __ __ __________  _   __________
          / ___// //_// ____/ __ \/ | / / ____/ /
          \__ \/ ,<  / __/ / /_/ /  |/ / __/ / /
         ___/ / /| |/ /___/ _, _/ /|  / /___/ /___
        /____/_/ |_/_____/_/ |_/_/ |_/_____/_____/
        LOGO;

    private const array COMMANDS = [
        'build',
        'clean',
        'completion',
        'composer',
        'exec',
        'help',
        'list',
        'new',
        'package',
        'php',
        'run',
        'self-update',
        'start',
        'test',
    ];

    private Skernel $skernel;

    protected function setUp(): void
    {
        $this->skernel = Skernel::prepare();
    }

    protected function tearDown(): void
    {
        $this->skernel->remove();
    }

    public function testSourceEntryIsATemporaryScriptThatRemoveDeletes(): void
    {
        [$php, $entry] = $this->skernel->command;

        self::assertSame(PHP_BINARY, $php);
        self::assertSame(2, count($this->skernel->command));
        self::assertFileExists($entry);
        self::assertStringContainsString(
            'SKERNEL\\Generator\\Entry\\SelfBuild::run(' . var_export(dirname(__DIR__), true) . ');',
            (string) file_get_contents($entry),
        );

        $this->skernel->remove();

        self::assertFileDoesNotExist($entry);
    }

    /** @throws JsonException When the root manifest is not valid JSON */
    public function testVersionReportsSKERNELWithTheRootPackageVersion(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $expected = isset($manifest['version']) ? 'SKERNEL ' . $manifest['version'] : 'SKERNEL';

        $output = $this->bootstrap('--version', $status);
        $lines = array_filter($output);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame($expected, end($lines));
    }

    /** @throws JsonException When the root manifest or the build stamp is not valid JSON */
    public function testStartingFromSourceGeneratesTheBuildArtifactsOfSKERNELItself(): void
    {
        $root = dirname(__DIR__);
        $manifest = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $stamp = $root . '/vendor/.cache/build.json';
        @unlink($stamp);

        $output = $this->bootstrap('--version', $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertFileExists($stamp);
        $build = json_decode((string) file_get_contents($stamp), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $build['protocol']);
        self::assertSame($manifest['version'] ?? 'dev', $build['skernel']);
    }

    public function testOverviewOpensWithTheSKERNELLogo(): void
    {
        $output = $this->bootstrap('--no-ansi', $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString(self::LOGO . "\nSKERNEL", implode("\n", $output));
    }

    public function testHelpWithoutACommandShowsTheOverview(): void
    {
        $overview = $this->bootstrap('--no-ansi', $status);
        self::assertSame(0, $status, implode("\n", $overview));

        foreach ([
            '--help',
            '-h',
            'help',
            'list',
        ] as $arguments) {
            self::assertSame($overview, $this->bootstrap($arguments . ' --no-ansi', $status), $arguments);
            self::assertSame(0, $status, $arguments);
        }
    }

    public function testHelpOfTheListCommandIsNotTheOverview(): void
    {
        foreach ([
            'help list',
            'list --help',
        ] as $arguments) {
            $output = $this->bootstrap($arguments . ' --no-ansi', $status);

            self::assertSame(0, $status, implode("\n", $output));
            self::assertContains('  skernel list [options] [--] [<namespace>]', $output);
        }
    }

    /** @throws JsonException When standard output is not exactly the JSON listing */
    public function testEveryCommandExplainsItselfWithAnExample(): void
    {
        $output = $this->bootstrap('list --format=json', $status, '2>/dev/null');
        $listing = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        $commands = array_filter($listing['commands'], static fn(array $command): bool => !$command['hidden']);

        self::assertSame(0, $status);
        self::assertEqualsCanonicalizing(self::COMMANDS, array_column($commands, 'name'));

        foreach ($commands as $command) {
            self::assertStringStartsWith('The <info>' . $command['name'] . '</info> command ', $command['help']);
            self::assertStringContainsString("\n  <info>skernel " . $command['name'], $command['help']);
            // The path of the running program is another one on every start.
            self::assertStringNotContainsString($this->skernel->command[1], $command['help']);
        }
    }

    /** @throws JsonException When standard output is not exactly the JSON listing */
    public function testEveryUsageStartsWithTheProgramName(): void
    {
        $output = $this->bootstrap('list --format=json', $status, '2>/dev/null');
        $listing = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        $commands = array_filter($listing['commands'], static fn(array $command): bool => !$command['hidden']);

        self::assertSame(0, $status);
        self::assertEqualsCanonicalizing(self::COMMANDS, array_column($commands, 'name'));

        foreach ($commands as $command) {
            self::assertCount(1, $command['usage']);
            self::assertMatchesRegularExpression('/^skernel ' . $command['name'] . '( |$)/', $command['usage'][0]);
        }
    }

    public function testUsageErrorShowsTheUsageWithTheProgramName(): void
    {
        $output = $this->bootstrap('new', $status, '2>&1 >/dev/null');

        self::assertSame(1, $status, implode("\n", $output));
        self::assertContains('skernel new [--composer COMPOSER] [--] <directory>', $output);
    }

    /** @throws JsonException When standard output is not exactly the JSON listing */
    public function testStandardOutputCarriesOnlyTheCommandOutput(): void
    {
        $output = $this->bootstrap('list --format=json', $status, '2>/dev/null');
        $listing = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $status);
        self::assertSame('SKERNEL', $listing['application']['name']);
    }

    public function testShellCompletionSuggestsTheCommands(): void
    {
        $output = $this->bootstrap('_complete --no-interaction -sbash -c1 -a1 -iskernel', $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([], array_diff(self::COMMANDS, $output));
    }

    public function testSkippedClassesOfSKERNELItselfAreNotWritten(): void
    {
        $output = $this->bootstrap('--version', $status, '2>&1 >/dev/null');

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([], $output);
    }

    public function testLogRecordsBelowWarningAreNotWritten(): void
    {
        $output = $this->bootstrap('list --format=json', $status, '2>&1 >/dev/null');

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringNotContainsString('[INFO]', implode("\n", $output));
    }

    public function testBuildWritesTheBuildArtifactsOfTheProjectWithItsManagedPhp(): void
    {
        $root = dirname(__DIR__);
        $home = tempnam(sys_get_temp_dir(), 'skernel-home-');
        self::assertIsString($home);
        self::assertTrue(unlink($home));
        putenv('SKERNEL_HOME=' . $home);
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

        try {
            // Provision the managed runtime with the running PHP so that the build neither downloads nor compiles.
            $runtime = new RuntimeProvider(
                new Home(),
                new StaticPhpCli(new Home(), new ZigRelease(new Home())),
                new ZigRelease(new Home()),
                new ExtensionVersions(new DailyCache(new Home()), new SourceStore(new Home())),
                new PartsStore(new Home()),
                new SourceStore(new Home()),
            )->directory(
                $version,
                Extensions::required(new ProjectLocator()->locate($root)),
                new NullOutput(),
            );
            self::assertTrue(mkdir($runtime, 0o700, true));
            ManagedPhpStandIn::install($runtime);
            self::assertTrue(touch($runtime . '/micro.sfx') && touch($runtime . '/manifest.json'));
            // A stand-in Composer found first in PATH keeps the build from regenerating SKERNEL's own autoloader.
            self::assertTrue(mkdir($home . '/path', 0o700));
            self::assertNotFalse(file_put_contents($home . '/path/composer', implode("\n", [
                '#!/bin/sh',
                'if [ "$1" = --version ]; then printf "Composer version 2.10.3\nPHP version 8.4.27\n"; exit 0; fi',
                'echo "$PWD $*" >> ' . escapeshellarg($home . '/composer-arguments'),
                '',
            ])));
            self::assertTrue(chmod($home . '/path/composer', 0o755));
            // SKERNEL has no configuration file, so php.net's answer, cached here, selects the running PHP's version.
            self::assertTrue(mkdir($home . '/cache', 0o700));
            self::assertNotFalse(file_put_contents($home . '/cache/php-releases.json', (string) json_encode([
                'active' => [
                    'checked' => time(),
                    'data'    => [
                        (string) PHP_MAJOR_VERSION => [
                            PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION => [
                                'version' => $version,
                            ],
                        ],
                    ],
                ],
            ])));

            $output = $this->bootstrap(
                'build -d ' . escapeshellarg($root),
                $status,
                '2>/dev/null',
                'SKERNEL_HOME=' . escapeshellarg($home) . ' PATH=' . escapeshellarg($home . '/path:' . getenv('PATH')),
            );

            self::assertSame(0, $status);
            self::assertSame([
                'Build artifacts written to ' . $root . '/vendor/.cache.',
            ], $output);
            self::assertFileExists($root . '/vendor/.cache/packages.ser');
            self::assertStringEqualsFile(
                $home . '/composer-arguments',
                $root . " dump-autoload --no-interaction --dev --no-ansi\n",
            );
        } finally {
            putenv('SKERNEL_HOME');
            Directory::remove($home);
        }
    }

    public function testBuildRejectsADirectoryWithoutAProject(): void
    {
        $missing = dirname(__DIR__) . '/missing';
        // A wide terminal keeps Console from breaking the long path inside a word.
        $output = $this->bootstrap('build -d ' . escapeshellarg($missing), $status, '2>&1 >/dev/null', 'COLUMNS=1000');
        $message = (string) preg_replace('/\s+/', ' ', implode(' ', $output));

        self::assertSame(1, $status);
        self::assertStringContainsString('The project directory ' . $missing . ' does not exist.', $message);
    }

    /** @return list<string> */
    private function bootstrap(
        string $arguments,
        ?int  &$status,
        string $redirection = '2>&1',
        string $environment = '',
    ): array
    {
        $command = SkernelShell::line($this->skernel) . ' ' . $arguments . ' ' . $redirection;

        exec(('' === $environment ? '' : $environment . ' ') . $command, $output, $status);

        return $output;
    }
}
