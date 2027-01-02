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
 * Its packages live in the SKERNEL home. The sources, which SKERNEL gives it in the job's downloads, see
 * StaticPhpCliSources, and the build output stay in the caller's job. On Linux it builds statically linked musl
 * binaries for the architecture's baseline CPU with the pinned Zig release that SKERNEL installs, see ZigRelease, laid
 * out in its package root as it expects, see StaticPhpCliZig, so no system toolchain has to be installed with sudo.
 * SKERNEL installs static-php-cli's own pkg-config from the parts store into that package root; where none is there,
 * static-php-cli installs it itself, as its doctor command would. SKERNEL never runs that command, which may try to
 * install system packages with sudo.
 *
 * @internal
 */
final readonly class StaticPhpCli
{
    private StaticPhpCliBinary $binary;

    public function __construct(private Home $home, private ZigRelease $zig)
    {
        $this->binary = new StaticPhpCliBinary($home);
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

    /** The package root of static-php-cli for this platform, which holds its pkg-config and its layout of Zig */
    public function packageRoot(): string
    {
        return $this->home->directory() . '/pkgroot/' . Platform::current();
    }

    /** The directory that static-php-cli takes the sources of a job from, with their lock file */
    public function downloads(string $job): string
    {
        return $job . '/downloads';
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
        $platform = Platform::current();
        $target = $this->target();
        $description = sprintf('static-php-cli %s', $this->binary->version());
        // static-php-cli downloads what SKERNEL does not give it with the system's curl, which needs the carried CA
        // certificates where the system has none.
        $environment = [
            ...TrustedCertificates::resolve()->environment(),
            'BUILD_ROOT_PATH' => $job . '/buildroot',
            'DOWNLOAD_PATH'   => $this->downloads($job),
            'PKG_ROOT_PATH'   => $this->packageRoot(),
            'SOURCE_PATH'     => $job . '/source',
            ...$environment,
        ];

        if (null !== $target) {
            // A Linux build compiles with Zig, which keeps its caches in the home.
            $zig = $this->zig->install($output);
            StaticPhpCliZig::write($zig, $environment['PKG_ROOT_PATH'] . '/zig');
            $environment = [
                ...$environment,
                ...$zig->environment,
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
