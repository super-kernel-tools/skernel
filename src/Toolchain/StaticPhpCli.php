<?php

declare(strict_types=1);

namespace Src\Toolchain;

use PharData;
use Src\Filesystem\Directory;
use Src\Process\AnsiOption;
use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_map;
use function chmod;
use function count;
use function explode;
use function is_executable;
use function is_file;
use function preg_replace;
use function preg_split;
use function rename;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function uniqid;
use function unlink;

/**
 * Runs the pinned static-php-cli release, downloading and verifying its self-contained binary on first use.
 *
 * Its downloads and packages live in the SKERNEL home; sources and build output stay in the caller's job. Before the
 * first run it installs the pinned Zig release into its package root, see ZigRelease. On Linux it builds statically
 * linked musl binaries for the architecture's baseline CPU with that Zig, so no system toolchain has to be installed
 * with sudo; on every platform the Zig links PHP from parts. static-php-cli also installs its own pkg-config there, as
 * its doctor command would; SKERNEL never runs that command, which may try to install system packages with sudo.
 */
final readonly class StaticPhpCli
{
    private const string VERSION = '2.8.5';

    private const string RELEASES = 'https://github.com/crazywhalecc/static-php-cli/releases/download/';

    /** @var array<string, array{string, string}> Release asset and SHA-256 digest by platform */
    private const array ASSETS = [
        'linux-aarch64' => [
            'spc-linux-aarch64.tar.gz',
            '675a3840dcdc4ed041fe20eaa54310ce019a9984c1c03951df9ec66df5795213',
        ],
        'linux-x86_64' => [
            'spc-linux-x86_64.tar.gz',
            '523ba4279c54c7a377156c0dd3a36adf92ee64b01e9a7f5e9e2ec084b8e458e5',
        ],
        'macos-aarch64' => [
            'spc-macos-aarch64.tar.gz',
            'acf2f25d56d0cbf8e65aa82e5054fef555f7be7c5c38046c6e0819f266d83225',
        ],
        'macos-x86_64' => [
            'spc-macos-x86_64.tar.gz',
            'e8b798048f62ca4960764196543b60ae703f7174aa418824cf542aeec1d2cd6a',
        ],
        'windows-x86_64' => [
            'spc-windows-x64.exe',
            '425b54ab857e21409c1fd9b818899ffebabd1e2817ef0a0ed5ae8a3d9f5b463b',
        ],
    ];

    private ZigRelease $zig;

    public function __construct(private Home $home, ZigMirrors $zigMirrors)
    {
        $this->zig = new ZigRelease($home, $zigMirrors);
    }

    public function version(): string
    {
        return self::VERSION;
    }

    /** Identifies the releases that build a runtime, which a change of either must rebuild */
    public function toolchain(): string
    {
        return self::VERSION . ' zig-' . $this->zig->version();
    }

    /**
     * The target that static-php-cli builds for when SKERNEL names one: on Linux a static musl program for the baseline
     * CPU of the architecture, since a native target needs the features of the building CPU.
     *
     * @throws RuntimeException When the platform is unsupported
     */
    public function target(): ?string
    {
        $platform = Platform::current();

        return str_starts_with($platform, 'linux-') ? substr($platform, strlen('linux-')) . '-linux-musl' : null;
    }

    /**
     * Lists the extensions that static-php-cli builds beside each extension, as its own list names them.
     *
     * @return array<string, list<string>> The extensions that each extension depends on, by extension
     *
     * @throws RuntimeException When static-php-cli cannot be installed or does not list the extensions
     * @throws StoppedException When SIGINT or SIGTERM stopped static-php-cli
     */
    public function dependencies(string $job, OutputInterface $output): array
    {
        $listing = new BufferedOutput();
        $status = $this->run([
            'dev:extensions',
            '--columns=ext-depends',
            '--no-motd',
        ], $job, $listing);
        $table = $listing->fetch();
        $dependencies = [];

        // Each row of the table is a name and its dependencies, separated by commas, between box-drawing bars.
        foreach (preg_split('/\R/', (string) preg_replace('/\e\[[0-9;]*m/', '', $table)) ?: [] as $line) {
            $cells = array_map(trim(...), explode('│', $line));

            if (4 === count($cells) && '' !== $cells[1] && 'name' !== $cells[1]) {
                $dependencies[$cells[1]] = '' === $cells[2] ? [] : array_map(trim(...), explode(',', $cells[2]));
            }
        }

        if (0 !== $status || [] === $dependencies) {
            $output->write($table);

            throw new RuntimeException(sprintf(
                'static-php-cli %s does not list the dependencies of its extensions (exit status %d).',
                self::VERSION,
                $status,
            ));
        }

        return $dependencies;
    }

    /**
     * Installs static-php-cli and, through it, the pinned Zig, unless both are installed already.
     *
     * @throws RuntimeException When the platform is unsupported, or static-php-cli or Zig cannot be installed
     * @throws StoppedException When SIGINT or SIGTERM stopped the installation of Zig
     */
    public function zig(string $job, OutputInterface $output): Zig
    {
        $home = $this->home->directory();
        $platform = Platform::current();
        [$asset, $digest] = self::ASSETS[$platform] ?? throw new RuntimeException(sprintf(
            'static-php-cli %s has no release for %s.',
            self::VERSION,
            $platform,
        ));
        $directory = $home . '/tools/spc/' . self::VERSION;
        $executable = $directory . (str_starts_with($platform, 'windows-') ? '/spc.exe' : '/spc');

        if (!is_file($executable)) {
            $staging = $directory . '.' . uniqid('', true);

            try {
                Directory::create($staging);
                Download::file(
                    self::RELEASES . self::VERSION . '/' . $asset,
                    $staging . '/' . $asset,
                    $digest,
                    'static-php-cli ' . self::VERSION,
                    $output,
                );

                if (str_ends_with($asset, '.tar.gz')) {
                    new PharData($staging . '/' . $asset)->extractTo($staging, null, true);
                    unlink($staging . '/' . $asset);
                } else {
                    rename($staging . '/' . $asset, $staging . '/spc.exe');
                }

                chmod($staging . (str_starts_with($platform, 'windows-') ? '/spc.exe' : '/spc'), 0o755);

                if (!@rename($staging, $directory) && !is_file($executable)) {
                    throw new RuntimeException(sprintf('Unable to install static-php-cli into %s.', $directory));
                }
            } catch (RuntimeException $exception) {
                throw $exception;
            } catch (Throwable $throwable) {
                throw new RuntimeException(
                    sprintf('Unable to unpack static-php-cli %s.', self::VERSION),
                    0,
                    $throwable,
                );
            } finally {
                Directory::remove($staging);
            }
        }

        return $this->zig->install($executable, sprintf('static-php-cli %s', self::VERSION), $platform, $job, [
            'DOWNLOAD_PATH' => $home . '/downloads',
            'PKG_ROOT_PATH' => $home . '/pkgroot/' . $platform,
        ], $output);
    }

    /**
     * Runs a static-php-cli command in a job directory, which also holds its sources and build output.
     *
     * @param non-empty-list<string> $arguments
     * @param array<string, string>  $environment Variables that static-php-cli gets besides its own, such as a PATH
     *
     * @return int The exit status of static-php-cli
     *
     * @throws RuntimeException When the platform is unsupported, or the binary, Zig, or pkg-config cannot be installed
     *                          or started
     * @throws StoppedException When SIGINT or SIGTERM stopped static-php-cli
     */
    public function run(array $arguments, string $job, OutputInterface $output, array $environment = []): int
    {
        $zig = $this->zig($job, $output);
        $home = $this->home->directory();
        $platform = Platform::current();
        $executable = $home . '/tools/spc/' . self::VERSION
            . (str_starts_with($platform, 'windows-') ? '/spc.exe' : '/spc');
        $environment = [
            'BUILD_ROOT_PATH' => $job . '/buildroot',
            'DOWNLOAD_PATH'   => $home . '/downloads',
            'PKG_ROOT_PATH'   => $home . '/pkgroot/' . $platform,
            'SOURCE_PATH'     => $job . '/source',
            ...$zig->environment,
            ...$environment,
        ];

        $target = $this->target();

        if (null !== $target) {
            $environment['SPC_TARGET'] = $target;
        }

        $pkgConfig = $environment['PKG_ROOT_PATH'] . '/bin/pkg-config';

        if (!str_starts_with($platform, 'windows-') && !is_executable($pkgConfig)) {
            $status = ProcessRunner::run([
                $executable,
                'install-pkg',
                'pkg-config',
                AnsiOption::matching($output),
            ], $job, $output, sprintf('static-php-cli %s', self::VERSION), $environment);

            if (0 !== $status) {
                throw new RuntimeException(sprintf(
                    'static-php-cli could not install pkg-config (exit status %d).',
                    $status,
                ));
            }
        }

        return ProcessRunner::run([
            $executable,
            ...$arguments,
            AnsiOption::matching($output),
        ], $job, $output, sprintf('static-php-cli %s', self::VERSION), $environment);
    }
}
