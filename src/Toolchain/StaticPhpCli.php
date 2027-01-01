<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Process\AnsiOption;
use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function array_map;
use function count;
use function explode;
use function is_executable;
use function preg_replace;
use function preg_split;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Runs the pinned static-php-cli release, whose self-contained binary StaticPhpCliBinary installs on first use.
 *
 * Its downloads and packages live in the SKERNEL home; sources and build output stay in the caller's job. On Linux it
 * builds statically linked musl binaries for the architecture's baseline CPU with the pinned Zig release, see
 * ZigRelease, which it installs before the first run, so no system toolchain has to be installed with sudo. The same
 * Zig links PHP from parts on every platform, and is installed there when a link needs it. static-php-cli also
 * installs its own pkg-config, as its doctor command would; SKERNEL never runs that command, which may try to install
 * system packages with sudo.
 *
 * @internal
 */
final readonly class StaticPhpCli
{
    private StaticPhpCliBinary $binary;

    private ZigRelease $zig;

    public function __construct(private Home $home, ZigMirrors $zigMirrors)
    {
        $this->binary = new StaticPhpCliBinary($home);
        $this->zig = new ZigRelease($home, $zigMirrors);
    }

    public function version(): string
    {
        return $this->binary->version();
    }

    /** Identifies the releases that build a runtime, which a change of either must rebuild */
    public function toolchain(): string
    {
        return $this->binary->version() . ' zig-' . $this->zig->version();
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
                $this->binary->version(),
                $status,
            ));
        }

        return $dependencies;
    }

    /**
     * Installs static-php-cli and, through it, the pinned Zig, unless both are installed already.
     *
     * Only a build on Linux and a link from parts use Zig, so on another platform it is installed for a link only.
     *
     * @throws RuntimeException When the platform is unsupported, or static-php-cli or Zig cannot be installed
     * @throws StoppedException When SIGINT or SIGTERM stopped the installation of Zig
     */
    public function zig(string $job, OutputInterface $output): Zig
    {
        $home = $this->home->directory();
        $platform = Platform::current();
        $executable = $this->binary->install($output);

        return $this->zig->install($executable, sprintf(
            'static-php-cli %s',
            $this->binary->version(),
        ), $platform, $job, [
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
        $home = $this->home->directory();
        $platform = Platform::current();
        $target = $this->target();
        $description = sprintf('static-php-cli %s', $this->binary->version());
        // static-php-cli downloads the sources with the system's curl, which needs the carried CA certificates where
        // the system has none.
        $environment = [
            ...TrustedCertificates::resolve()->environment(),
            'BUILD_ROOT_PATH' => $job . '/buildroot',
            'DOWNLOAD_PATH'   => $home . '/downloads',
            'PKG_ROOT_PATH'   => $home . '/pkgroot/' . $platform,
            'SOURCE_PATH'     => $job . '/source',
            ...$environment,
        ];

        if (null !== $target) {
            // A Linux build compiles with Zig, which keeps its caches in the home.
            $environment = [
                ...$environment,
                ...$this->zig($job, $output)->environment,
                'SPC_TARGET' => $target,
            ];
        }

        $executable = $this->binary->install($output);

        $pkgConfig = $environment['PKG_ROOT_PATH'] . '/bin/pkg-config';

        if (!str_starts_with($platform, 'windows-') && !is_executable($pkgConfig)) {
            $status = ProcessRunner::run([
                $executable,
                'install-pkg',
                'pkg-config',
                AnsiOption::matching($output),
            ], $job, $output, $description, $environment);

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
        ], $job, $output, $description, $environment);
    }
}
