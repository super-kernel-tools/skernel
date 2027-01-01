<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Toolchain\Platform;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function mkdir;
use function readlink;
use function strlen;
use function substr;

/**
 * Runs a recording static-php-cli script with a Zig that is installed already, so that nothing is downloaded.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class StaticPhpCliTest extends ToolchainTestCase
{
    private const string RECORD = 'printf "%s|%s|%s|%s\n" "$*" "$SPC_TARGET" "$PKG_ROOT_PATH" "$SOURCE_PATH"';

    public function testRunsWithTheInstalledZigForAStaticMuslTarget(): void
    {
        $packages = $this->home . '/pkgroot/' . Platform::current();
        $staticPhpCli = $this->staticPhpCli(self::RECORD);
        $this->executable($packages . '/bin/pkg-config', 'exit 0');
        $job = $this->job();
        $output = new BufferedOutput();

        self::assertSame(0, $staticPhpCli->run([
            'download',
            '--for-extensions=phar',
        ], $job, $output));
        self::assertSame(
            'download --for-extensions=phar --no-ansi|' . self::target() . '|' . $packages . '|' . $job . "/source\n",
            $output->fetch(),
        );
        // static-php-cli finds the Zig that SKERNEL installed in its package root, with its wrappers.
        self::assertSame($this->home . '/tools/zig/0.17.1/zig', readlink($packages . '/zig/zig'));
        self::assertFileExists($packages . '/zig/zig-cc');
    }

    public function testInstallsPkgConfigThroughStaticPhpCliBeforeTheFirstRun(): void
    {
        $packages = $this->home . '/pkgroot/' . Platform::current();
        $staticPhpCli = $this->staticPhpCli(self::RECORD);
        $job = $this->job();
        $output = new BufferedOutput();

        self::assertSame(0, $staticPhpCli->run([
            'download',
        ], $job, $output));
        self::assertSame(
            'install-pkg pkg-config --no-ansi|' . self::target() . '|' . $packages . '|' . $job . "/source\n"
            . 'download --no-ansi|' . self::target() . '|' . $packages . '|' . $job . "/source\n",
            $output->fetch(),
        );
    }

    public function testFailsWhenPkgConfigCannotBeInstalled(): void
    {
        $staticPhpCli = $this->staticPhpCli('exit 3');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('static-php-cli could not install pkg-config (exit status 3).');

        $staticPhpCli->run([
            'download',
        ], $this->job(), new BufferedOutput());
    }

    public function testKeepsTheCachesOfZigInTheHome(): void
    {
        $staticPhpCli = $this->staticPhpCli('echo "$ZIG_GLOBAL_CACHE_DIR|$ZIG_LOCAL_CACHE_DIR|$PATH"');
        $this->executable($this->home . '/pkgroot/' . Platform::current() . '/bin/pkg-config', 'exit 0');
        $output = new BufferedOutput();

        self::assertSame(0, $staticPhpCli->run([
            'build',
        ], $this->job(), $output, [
            'PATH' => '/recorder:/usr/bin:/bin',
        ]));
        self::assertSame(
            $this->home . '/cache/zig/global|' . $this->home . "/cache/zig/local|/recorder:/usr/bin:/bin\n",
            $output->fetch(),
        );
        self::assertSame(self::target(), $staticPhpCli->target());
    }

    public function testListsTheExtensionsThatStaticPhpCliBuildsBesideEachExtension(): void
    {
        $staticPhpCli = $this->staticPhpCli(
            '[ "$1 $2 $3" = "dev:extensions --columns=ext-depends --no-motd" ] || exit 9; '
            . 'printf \'Extensions:\n ┌────────┬───────────────────┐\n'
            . ' │\033[2m name   \033[22m│\033[2m ext-depends       \033[22m│\n'
            . ' ├────────┼───────────────────┤\n'
            . ' │ curl   │                   │\n'
            . ' │ swoole │ zlib,openssl,curl │\n'
            . ' └────────┴───────────────────┘\n\'',
        );
        $this->executable($this->home . '/pkgroot/' . Platform::current() . '/bin/pkg-config', 'exit 0');

        self::assertSame([
            'curl'   => [],
            'swoole' => [
                'zlib',
                'openssl',
                'curl',
            ],
        ], $staticPhpCli->dependencies($this->job(), new BufferedOutput()));
    }

    public function testFailsWhenStaticPhpCliListsNoExtensions(): void
    {
        $staticPhpCli = $this->staticPhpCli('echo "no table"; exit 1');
        $this->executable($this->home . '/pkgroot/' . Platform::current() . '/bin/pkg-config', 'exit 0');
        $output = new BufferedOutput();

        try {
            $staticPhpCli->dependencies($this->job(), $output);
            self::fail('static-php-cli listed dependencies.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'static-php-cli 2.8.5 does not list the dependencies of its extensions (exit status 1).',
                $exception->getMessage(),
            );
        }

        self::assertSame("no table\n", $output->fetch());
    }

    private static function target(): string
    {
        return substr(Platform::current(), strlen('linux-')) . '-linux-musl';
    }

    private function job(): string
    {
        $job = $this->home . '/work/job';
        self::assertTrue(mkdir($job, 0o700, true));

        return $job;
    }
}
