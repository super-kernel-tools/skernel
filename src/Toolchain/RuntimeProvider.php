<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Process\Exception\StoppedException;
use Src\Toolchain\Parts\Exception\PartsStoreAddressException;
use Src\Toolchain\Parts\MakeRecorder;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Parts\PartsRuntime;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\Sources\SourceStore;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_diff_key;
use function array_slice;
use function basename;
use function explode;
use function getenv;
use function hash;
use function implode;
use function is_file;
use function json_encode;
use function php_uname;
use function rename;
use function sprintf;
use function str_starts_with;
use function substr;

use const PATH_SEPARATOR;

/**
 * Provides the managed static PHP CLI and micro runtime of a PHP version and extension set.
 *
 * A missing runtime is linked from a set of parts on this machine, when one serves it, see PartsRuntime; a link that
 * fails is reported and passed over. Otherwise, when the project allows prebuilt parts and the parts store offers them,
 * it is linked from those parts, of which the machine downloads the ones it lacks, see PartsStore; or else it is built
 * with static-php-cli in a job below `work/` named after the runtime, see BuildJob, from the sources that SKERNEL takes
 * from the parts store and checks, see SourceStore and StaticPhpCliSources, and published to
 * `runtimes/<platform>/php-<version>/<extension-hash>/` by atomic rename; the job is removed after success and kept
 * for inspection after a failure. A rebuild records what the first build recorded:
 * the same paths, the day of the PHP release as its time, and the system instead of the machine's name. The build
 * completes the extensions that static-php-cli would otherwise build bare, see ExtensionFeatures, and its objects are
 * kept as a set of parts, see PartsExporter.
 *
 * @internal
 */
final readonly class RuntimeProvider
{
    /**
     * Every runtime has both binaries. micro reports `cli` as its SAPI, so that a standalone binary starts what
     * requires the CLI, such as a Swoole main process.
     *
     * The CLI reads no php.ini and scans no directory, so that a runtime behaves alike on every machine. static-php-cli
     * leaves out an empty path and joins the others into a shell command, where `''` becomes the empty path that PHP's
     * configure needs for that; each build checks the result.
     */
    private const array BUILD_OPTIONS = [
        '--build-cli',
        '--build-micro',
        '--with-micro-fake-cli',
        "--with-config-file-path=''",
        "--with-config-file-scan-dir=''",
    ];

    private PartsExporter $exporter;

    private PartsRuntime $parts;

    private PhpReleases $releases;

    private StaticPhpCliSources $staticPhpCliSources;

    public function __construct(
        private Home              $home,
        private StaticPhpCli      $staticPhpCli,
        ZigRelease                $zig,
        private ExtensionVersions $extensionVersions,
        private PartsStore        $store,
        private SourceStore       $sources,
    )
    {
        $this->exporter = new PartsExporter($home, $staticPhpCli, $zig);
        $this->parts = new PartsRuntime($home, $zig, $staticPhpCli, $extensionVersions, $this->exporter);
        $this->releases = new PhpReleases(new ReleaseIndex(new DailyCache($home)));
        $this->staticPhpCliSources = new StaticPhpCliSources($staticPhpCli, $sources);
    }

    /**
     * @param string $version  An exact PHP version
     * @param bool   $prebuilt Whether a missing runtime may be linked from prebuilt parts instead of being built here
     *
     * @throws RuntimeException When no accepted extension version can be selected, the prebuilt parts that the store
     *                          offers cannot be downloaded or do not link the runtime, the parts store cannot give the
     *                          sources of a build or a source is not the one that SKERNEL pins, static-php-cli cannot
     *                          download or build the runtime, it has an extension version the project does not accept,
     *                          reads a php.ini, or lacks a feature of an extension, or it cannot be published
     * @throws StoppedException When SIGINT or SIGTERM stopped a tool that provides the runtime
     */
    public function provide(
        string                $version,
        ExtensionRequirements $extensions,
        bool                  $prebuilt,
        OutputInterface       $output,
    ): Runtime
    {
        $home = $this->home->directory();
        $platform = Platform::current();
        $list = implode(',', $extensions->names);
        $directory = $this->directory($version, $extensions, $output);
        $php = str_starts_with($platform, 'windows-') ? 'php.exe' : 'php';
        $runtime = new Runtime($version, $directory . '/' . $php, $directory . '/micro.sfx');

        if (is_file($directory . '/manifest.json')) {
            return $runtime;
        }

        $recipe = $this->recipe();
        $selected = $this->extensionVersions->select($extensions, $output);

        // The parts are a cache of this machine: when they cannot link the runtime, whatever the failure, it comes as
        // if there were none. Only a stop ends the command.
        try {
            if ($this->parts->install($runtime, $recipe, $extensions, $selected, $output)) {
                return $runtime;
            }
        } catch (StoppedException $stopped) {
            throw $stopped;
        } catch (PartsStoreAddressException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $output->writeln(sprintf(
                '<comment>The parts of this machine could not link PHP %s: %s</comment>',
                OutputFormatter::escape($version),
                OutputFormatter::escape($exception->getMessage()),
            ));
        }

        // Once the store offers the parts, a failure to download or link them stops the command, as building instead
        // would hide a damaged download or a fault of the parts.
        try {
            $set = $prebuilt ? $this->store->fetch(
                $runtime,
                $recipe,
                $extensions,
                $selected,
                $this->exporter->directory($version, $recipe),
                $output,
            ) : null;

            if (null !== $set) {
                $this->parts->link($set, $runtime, $extensions, $output);

                return $runtime;
            }
        } catch (PartsStoreAddressException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            throw new RuntimeException(sprintf(
                'The prebuilt parts cannot provide PHP %s: %s Set "prebuilt" to false in skernel.json to build it on '
                . 'this machine.',
                $version,
                $exception->getMessage(),
            ), 0, $exception);
        }

        $this->extensionVersions->newer($extensions, $selected, $output);
        $features = new ExtensionFeatures($extensions);
        $libraries = implode(',', $features->libraries);
        $claim = new BuildJob($home . '/work', 'runtime-' . $version . '-' . basename($directory));
        $job = $claim->directory;

        $status = 0;

        // Every source that the manifest pins is locked already, so static-php-cli downloads only the others.
        if ($this->staticPhpCliSources->prepare($job, $version, $extensions, $selected, $output)) {
            $status = $this->staticPhpCli->run([
                'download',
                '--with-php=' . implode('.', array_slice(explode('.', $version), 0, 2)),
                '--for-extensions=' . $features->extensions(),
                ...('' === $libraries ? [] : [
                    '--for-libs=' . $libraries,
                ]),
                '--without-suggestions',
                '--retry=2',
            ], $job, $output);
        }

        if (0 !== $status) {
            throw new RuntimeException(sprintf(
                'static-php-cli could not download PHP %s and its libraries (exit status %d); the job is kept in %s.',
                $version,
                $status,
                $job,
            ));
        }

        // A make of its own keeps the objects of the CLI build, from which the parts of this build are made.
        $make = MakeRecorder::write($job);
        $status = $this->staticPhpCli->run([
            'build',
            $features->extensions(),
            ...('' === $libraries ? [] : [
                '--with-libs=' . $libraries,
            ]),
            ...self::BUILD_OPTIONS,
            '--with-added-patch=' . MicroOffsetPatch::write($job),
            '--with-added-patch=' . OpcacheTablePatch::write($job),
        ], $job, $output, [
            ...(null === $make ? [] : [
                'PATH' => $make . PATH_SEPARATOR . getenv('PATH'),
            ]),
            ...$this->reproducible($version, $output),
        ]);

        if (0 !== $status) {
            throw new RuntimeException(sprintf(
                'static-php-cli could not build PHP %s with %s (exit status %d); install the build tools it reports. '
                . 'The job is kept in %s.',
                $version,
                $list,
                $status,
                $job,
            ));
        }

        $extensionVersions = $this->extensionVersions->verify($job . '/buildroot/bin/' . $php, $extensions);
        IniPaths::assertNone($job . '/buildroot/bin/' . $php);
        $features->assertBuilt($job . '/buildroot/bin/' . $php);
        $staged = $job . '/runtime';
        Directory::create($staged);

        if (
            !@rename($job . '/buildroot/bin/' . $php, $staged . '/' . $php)
            || !@rename($job . '/buildroot/bin/micro.sfx', $staged . '/micro.sfx')
        ) {
            throw new RuntimeException(sprintf('static-php-cli left no PHP binaries in %s/buildroot/bin.', $job));
        }

        RuntimeDirectory::publish($runtime, $staged, [
            'php'                => $version,
            'extensions'         => $extensions->names,
            'extension-versions' => $extensionVersions,
            'static-php-cli'     => $this->staticPhpCli->version(),
            'sources'            => 'sources-' . $this->sources->manifest->digest,
            'platform'           => $platform,
        ]);

        try {
            $parts = $this->exporter->export($job, $recipe, $runtime, $output);
            $output->writeln(sprintf(
                'The objects of this build are kept as parts in %s, from which a project whose extensions are among '
                . 'them links its PHP.',
                OutputFormatter::escape($parts),
            ));
        } catch (StoppedException $stopped) {
            throw $stopped;
        } catch (Throwable $exception) {
            // Keeping the parts must never fail a build that succeeded.
            $output->writeln(sprintf(
                '<comment>The objects of this build are not kept as parts: %s</comment>',
                OutputFormatter::escape($exception->getMessage()),
            ));
        }

        $claim->remove();

        return $runtime;
    }

    /**
     * The environment in which a rebuild records what the first build recorded. The time of the build is the day of
     * the PHP release, the system that built it is the operating system and the architecture instead of the machine's
     * `uname -a`, and on macOS an archive takes no times of its members.
     *
     * @return array<string, string>
     */
    private function reproducible(string $version, OutputInterface $output): array
    {
        $system = php_uname('s') . ' ' . php_uname('m');
        $environment = [
            'PHP_BUILD_SYSTEM' => $system,
            'PHP_UNAME'        => $system,
            'ZERO_AR_DATE'     => '1',
        ];
        $date = $this->releases->date($version, $output);

        if (null === $date) {
            $output->writeln(sprintf(
                '<comment>php.net lists no release date of PHP %s, so this build records the time it runs.</comment>',
                OutputFormatter::escape($version),
            ));

            return $environment;
        }

        return [
            ...$environment,
            'SOURCE_DATE_EPOCH' => (string) $date,
        ];
    }

    /**
     * Names the directory of a runtime: its platform, PHP version, and a hash of what else its binaries depend on,
     * namely its extensions and their selected versions, the toolchain that builds it, the manifest of its sources, and
     * the options, features of extensions, and patches it is built with. The versions accepted of an extension with no
     * selected version count too, so that a new requirement checks a new build.
     *
     * @throws RuntimeException When the home directory cannot be located, the platform is unsupported, or no accepted
     *                          extension version can be selected
     */
    public function directory(string $version, ExtensionRequirements $extensions, OutputInterface $output): string
    {
        $selected = $this->extensionVersions->select($extensions, $output);
        $key = substr(hash('sha256', implode("\0", [
            implode(',', $extensions->names),
            $this->staticPhpCli->toolchain(),
            'sources-' . $this->sources->manifest->digest,
            ...self::BUILD_OPTIONS,
            ...new ExtensionFeatures($extensions)->identity(),
            MicroOffsetPatch::identity(),
            OpcacheTablePatch::identity(),
            (string) json_encode([
                $selected,
                array_diff_key($extensions->constraints, $selected),
                array_diff_key($extensions->conflicts, $selected),
            ]),
        ])), 0, 16);

        return sprintf('%s/runtimes/%s/php-%s/%s', $this->home->directory(), Platform::current(), $version, $key);
    }

    /**
     * Names what the objects of a build depend on besides its extensions and their versions: the toolchain, the
     * manifest of the sources, the options, the patches, the features of every extension, and the format of a set of
     * parts. Sets of parts with another recipe are never linked.
     */
    public function recipe(): string
    {
        return substr(hash('sha256', implode("\0", [
            'parts-' . PartsExporter::FORMAT,
            $this->staticPhpCli->toolchain(),
            'sources-' . $this->sources->manifest->digest,
            ...self::BUILD_OPTIONS,
            ExtensionFeatures::recipe(),
            MicroOffsetPatch::identity(),
            OpcacheTablePatch::identity(),
        ])), 0, 16);
    }
}
