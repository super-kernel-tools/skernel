<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Process\Exception\StoppedException;
use Src\Toolchain\Parts\MakeRecorder;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Parts\PartsRuntime;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_diff_key;
use function array_slice;
use function explode;
use function getenv;
use function hash;
use function implode;
use function is_file;
use function json_encode;
use function rename;
use function sprintf;
use function str_starts_with;
use function substr;
use function uniqid;

use const PATH_SEPARATOR;

/**
 * Provides the managed static PHP CLI and micro runtime of a PHP version and extension set.
 *
 * A missing runtime is linked from a set of parts that a build on this machine kept, when one serves it, see
 * PartsRuntime; a link that fails is reported and passed over. Otherwise it is installed prebuilt when the project
 * allows it and one is published, or else built with static-php-cli in its own job below `work/` and published to
 * `runtimes/<platform>/php-<version>/<extension-hash>/` by atomic rename; the job is removed after success and kept
 * for inspection after a failure. The build completes the extensions that static-php-cli would otherwise build bare,
 * see ExtensionFeatures, and its objects are kept as a set of parts, see PartsExporter.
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

    public function __construct(
        private Home              $home,
        private StaticPhpCli      $staticPhpCli,
        private ExtensionVersions $extensionVersions,
        private PrebuiltRuntime   $prebuiltRuntime,
    )
    {
        $this->exporter = new PartsExporter($home, $staticPhpCli);
        $this->parts = new PartsRuntime($home, $staticPhpCli, $extensionVersions, $this->exporter);
    }

    /**
     * @param string $version  An exact PHP version
     * @param bool   $prebuilt Whether a missing runtime may be installed prebuilt instead of being built here
     *
     * @throws RuntimeException When no accepted extension version can be selected, a published prebuilt runtime
     *                          cannot be installed, static-php-cli cannot download or build the runtime, it has an
     *                          extension version the project does not accept, reads a php.ini, or lacks a feature
     *                          of an extension, or it cannot be published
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
        } catch (Throwable $exception) {
            $output->writeln(sprintf(
                '<comment>The parts of this machine could not link PHP %s: %s</comment>',
                OutputFormatter::escape($version),
                OutputFormatter::escape($exception->getMessage()),
            ));
        }

        if ($prebuilt && $this->prebuiltRuntime->install($runtime, $extensions, $output)) {
            return $runtime;
        }

        $features = new ExtensionFeatures($extensions);
        $libraries = implode(',', $features->libraries);
        $sources = [];

        foreach ($selected as $name => $release) {
            $sources[] = '--custom-url=' . $name . ':' . $this->extensionVersions->archive($name, $release);
        }

        $job = $home . '/work/' . uniqid('runtime-', true);
        Directory::create($job);
        $status = $this->staticPhpCli->run([
            'download',
            '--with-php=' . implode('.', array_slice(explode('.', $version), 0, 2)),
            '--for-extensions=' . $features->extensions(),
            ...('' === $libraries ? [] : [
                '--for-libs=' . $libraries,
            ]),
            '--custom-url=php-src:https://www.php.net/distributions/php-' . $version . '.tar.xz',
            ...$sources,
            '--without-suggestions',
            '--retry=2',
        ], $job, $output);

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
        ], $job, $output, null === $make ? [] : [
            'PATH' => $make . PATH_SEPARATOR . getenv('PATH'),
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

        Directory::remove($job);

        return $runtime;
    }

    /**
     * Names the directory of a runtime: its platform, PHP version, and a hash of what else its binaries depend on,
     * namely its extensions and their selected versions, the toolchain that builds it, and the options, features of
     * extensions, and patches it is built with. The versions accepted of an extension with no selected version count
     * too, so that a new requirement checks a new build.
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
     * options, the patches, the features of every extension, and the format of a set of parts. Sets of parts with
     * another recipe are never linked.
     */
    public function recipe(): string
    {
        return substr(hash('sha256', implode("\0", [
            'parts-' . PartsExporter::FORMAT,
            $this->staticPhpCli->toolchain(),
            ...self::BUILD_OPTIONS,
            ExtensionFeatures::recipe(),
            MicroOffsetPatch::identity(),
            OpcacheTablePatch::identity(),
        ])), 0, 16);
    }
}
