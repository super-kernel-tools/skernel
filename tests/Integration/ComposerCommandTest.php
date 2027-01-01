<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Process\Skernel;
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

use function chmod;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function is_dir;
use function json_encode;
use function mkdir;
use function preg_replace;
use function putenv;
use function realpath;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;

/**
 * Runs `composer` through SKERNEL from source with stand-in Composers that record how they were started.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class ComposerCommandTest extends TestCase
{
    /** Records the directory, the arguments, and both platform variables, then writes to both streams */
    private const string RECORD = 'printf "%s|%s|%s|%s\n" "$PWD" "$*" "${COMPOSER_IGNORE_PLATFORM_REQ-unset}" '
        . '"${COMPOSER_IGNORE_PLATFORM_REQS-unset}" >> ';

    private string $directory;

    private string $project;

    private Skernel $skernel;

    protected function setUp(): void
    {
        $this->skernel = Skernel::prepare();
        $directory = tempnam(sys_get_temp_dir(), 'skernel-composer-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = (string) realpath($directory);
        $this->project = $this->directory . '/project';
        $this->write($this->project . '/composer.json', (string) json_encode([
            'name' => 'acme/demo',
        ]));
        $this->executable($this->directory . '/path/composer', self::RECORD . escapeshellarg($this->record('path')));
    }

    protected function tearDown(): void
    {
        $this->skernel->remove();
        Directory::remove($this->directory);
    }

    public function testRunsTheConfiguredComposerInTheProjectWithTheGivenArguments(): void
    {
        $this->configure(implode("\n", [
            self::RECORD . escapeshellarg($this->record('configured')),
            'echo "Composer output"',
            'echo "Composer progress" >&2',
            'exit 3',
        ]));

        self::assertSame([
            'Composer output',
        ], $this->skernel('composer -d ' . escapeshellarg($this->project) . ' -- update -W --dry-run', $status));
        self::assertSame(3, $status);
        self::assertStringEqualsFile(
            $this->record('configured'),
            $this->project . "|--no-ansi update -W --dry-run|ext-*|unset\n",
        );
        self::assertStringContainsString('Composer progress', (string) file_get_contents($this->directory . '/stderr'));
        self::assertFileDoesNotExist($this->record('path'));
    }

    public function testKeepsTheArgumentsOfAComposerScriptLast(): void
    {
        $this->configure(self::RECORD . escapeshellarg($this->record('configured')));

        $this->skernel(
            'composer -d ' . escapeshellarg($this->project) . ' -- run-script test -- --filter Order',
            $status,
        );

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->record('configured'),
            $this->project . "|--no-ansi run-script test -- --filter Order|ext-*|unset\n",
        );
    }

    public function testForwardsForcedColorsAndNoInteraction(): void
    {
        $this->configure(self::RECORD . escapeshellarg($this->record('configured')));

        $this->skernel('--ansi -n composer -d ' . escapeshellarg($this->project) . ' install', $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->record('configured'),
            $this->project . "|--ansi --no-interaction install|ext-*|unset\n",
        );
    }

    public function testKeepsThePlatformChoiceOfTheEnvironment(): void
    {
        $this->configure(self::RECORD . escapeshellarg($this->record('configured')));

        $this->skernel(
            'composer -d ' . escapeshellarg($this->project) . ' update',
            $status,
            'COMPOSER_IGNORE_PLATFORM_REQS=1',
        );

        self::assertSame(0, $status);
        self::assertStringEqualsFile($this->record('configured'), $this->project . "|--no-ansi update|unset|1\n");
    }

    public function testUsesItsOwnComposerRatherThanOneInThePath(): void
    {
        $this->write($this->project . '/skernel.json', '{}');
        $home = $this->directory . '/home';
        $composer = $home . '/tools/composer/2.11.4/composer.phar';
        $this->write($composer, '');
        $this->write($home . '/cache/php-releases.json', (string) json_encode([
            '8.4' => [
                'checked' => time(),
                'data'    => [
                    'version' => '8.4.27',
                ],
            ],
        ]));
        putenv('SKERNEL_HOME=' . $home);

        try {
            $runtime = new RuntimeProvider(
                new Home(),
                new StaticPhpCli(new Home(), new ZigRelease(new Home())),
                new ZigRelease(new Home()),
                new ExtensionVersions(new DailyCache(new Home()), new SourceStore(new Home())),
                new PartsStore(new Home()),
                new SourceStore(new Home()),
            )->directory('8.4.27', new ExtensionRequirements([
                'curl',
                'filter',
                'iconv',
                'openssl',
                'phar',
                'tokenizer',
                'zip',
                'zlib',
            ]), new NullOutput());
        } finally {
            putenv('SKERNEL_HOME');
        }

        $this->executable($runtime . '/php', self::RECORD . escapeshellarg($this->record('own')));
        self::assertTrue(touch($runtime . '/manifest.json'));

        $this->skernel('composer -d ' . escapeshellarg($this->project) . ' show', $status);

        self::assertSame(0, $status);
        self::assertStringEqualsFile(
            $this->record('own'),
            $this->project . '|-n ' . $composer . " --no-ansi show|ext-*|unset\n",
        );
        self::assertFileDoesNotExist($this->record('path'));
    }

    public function testCompletionNeverStartsTheConfiguredComposer(): void
    {
        $this->configure(self::RECORD . escapeshellarg($this->record('configured')) . "\nprintf 'require\\nremove\\n'");

        // Symfony Console answers no suggestions with an empty line.
        self::assertSame([
            '',
        ], $this->skernel('_complete --no-interaction -sbash -c4 -iskernel -i-d '
            . escapeshellarg('-i' . $this->project) . ' -icomposer -ire', $status));
        self::assertSame(0, $status);
        self::assertFileDoesNotExist($this->record('configured'));
    }

    public function testCompletesNothingAndDownloadsNothingWithoutAComposer(): void
    {
        $this->write($this->project . '/skernel.json', '{}');

        // Symfony Console answers no suggestions with an empty line.
        self::assertSame([
            '',
        ], $this->skernel('_complete --no-interaction -sbash -c4 -iskernel -i-d ' . escapeshellarg(
            '-i' . $this->project,
        )
            . ' -icomposer', $status));
        self::assertSame(0, $status);
        self::assertDirectoryDoesNotExist($this->directory . '/home/tools');
        self::assertDirectoryDoesNotExist($this->directory . '/home/runtimes');
        self::assertFileDoesNotExist($this->record('path'));
    }

    public function testRequiresAComposerJson(): void
    {
        self::assertTrue(mkdir($this->directory . '/empty'));

        $this->skernel('composer -d ' . escapeshellarg($this->directory . '/empty') . ' show', $status);

        self::assertSame(1, $status);
        // The Console wraps the message to the width of the terminal.
        self::assertStringContainsString(
            (string) preg_replace(
                '/\s+/',
                '',
                'No composer.json found in ' . $this->directory . '/empty; run SKERNEL in a project directory, name one'
                . ' with -d, or create one with skernel new.',
            ),
            (string) preg_replace('/\s+/', '', (string) file_get_contents($this->directory . '/stderr')),
        );
    }

    /** Configures a stand-in Composer by its absolute path in the project's configuration file */
    private function configure(string $script): void
    {
        $this->executable($this->directory . '/configured/composer', $script);
        $this->write($this->project . '/skernel.json', (string) json_encode([
            'composer' => $this->directory . '/configured/composer',
        ]));
    }

    private function record(string $name): string
    {
        return $this->directory . '/' . $name . '.record';
    }

    /**
     * Runs SKERNEL from source with the stand-in PATH and SKERNEL home, writing STDERR to a file.
     *
     * @return list<string> The lines that SKERNEL wrote to STDOUT
     */
    private function skernel(string $arguments, ?int &$status, string $environment = ''): array
    {
        exec(
            $environment . ' PATH=' . escapeshellarg($this->directory . '/path:' . getenv('PATH'))
            . ' SKERNEL_HOME=' . escapeshellarg($this->directory . '/home') . ' '
            . SkernelShell::line(
                $this->skernel,
            ) . ' ' . $arguments . ' 2>' . escapeshellarg($this->directory . '/stderr') . ' </dev/null',
            $output,
            $status,
        );

        return $output;
    }

    private function executable(string $path, string $script): void
    {
        $this->write($path, "#!/bin/sh\n" . $script . "\n");
        self::assertTrue(chmod($path, 0o755));
    }

    private function write(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            self::assertTrue(mkdir(dirname($path), 0o700, true));
        }

        self::assertNotFalse(file_put_contents($path, $contents));
        self::assertTrue(file_exists($path));
    }
}
