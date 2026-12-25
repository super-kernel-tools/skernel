<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff_key;
use function array_slice;
use function dirname;
use function explode;
use function file_put_contents;
use function hash;
use function hash_file;
use function implode;
use function is_file;
use function json_encode;
use function rename;
use function sprintf;
use function str_starts_with;
use function substr;
use function uniqid;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Provides the managed static PHP CLI and micro runtime of a PHP version and extension set.
 *
 * A missing runtime is installed prebuilt when the project allows it and one is published. Otherwise it is built with
 * static-php-cli in its own job below `work/` and published to `runtimes/<platform>/php-<version>/<extension-hash>/`
 * by atomic rename; the job is removed after success and kept for inspection after a failure. The build completes the
 * extensions that static-php-cli would otherwise build bare, see ExtensionFeatures.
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

    public function __construct(
        private Home              $home,
        private StaticPhpCli      $staticPhpCli,
        private ExtensionVersions $extensionVersions,
        private PrebuiltRuntime   $prebuiltRuntime,
    )
    {
    }

    /**
     * @param string $version  An exact PHP version
     * @param bool   $prebuilt Whether a missing runtime may be installed prebuilt instead of being built here
     *
     * @throws RuntimeException When no accepted extension version can be selected, a published prebuilt runtime
     *                          cannot be installed, static-php-cli cannot download or build the runtime, it has an
     *                          extension version the project does not accept, reads a php.ini, or lacks a feature
     *                          of an extension, or it cannot be published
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

        if ($prebuilt && $this->prebuiltRuntime->install($runtime, $extensions, $output)) {
            return $runtime;
        }

        $features = new ExtensionFeatures($extensions);
        $libraries = implode(',', $features->libraries);
        $sources = [];

        foreach ($this->extensionVersions->select($extensions, $output) as $name => $selected) {
            $sources[] = '--custom-url=' . $name . ':' . $this->extensionVersions->archive($name, $selected);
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

        $status = $this->staticPhpCli->run([
            'build',
            $features->extensions(),
            ...('' === $libraries ? [] : [
                '--with-libs=' . $libraries,
            ]),
            ...self::BUILD_OPTIONS,
            '--with-added-patch=' . MicroOffsetPatch::write($job),
        ], $job, $output);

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
        $manifest = [
            'php'                => $version,
            'extensions'         => $extensions->names,
            'extension-versions' => $extensionVersions,
            'static-php-cli'     => $this->staticPhpCli->version(),
            'platform'           => $platform,
        ];

        if (
            !@rename($job . '/buildroot/bin/' . $php, $staged . '/' . $php)
            || !@rename($job . '/buildroot/bin/micro.sfx', $staged . '/micro.sfx')
        ) {
            throw new RuntimeException(sprintf('static-php-cli left no PHP binaries in %s/buildroot/bin.', $job));
        }

        $manifest['sha256'] = [
            $php        => hash_file('sha256', $staged . '/' . $php),
            'micro.sfx' => hash_file('sha256', $staged . '/micro.sfx'),
        ];
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (false === $encoded || false === file_put_contents($staged . '/manifest.json', $encoded . "\n")) {
            throw new RuntimeException(sprintf('Unable to write %s/manifest.json.', $staged));
        }

        Directory::create(dirname($directory));

        if (!@rename($staged, $directory) && !is_file($directory . '/manifest.json')) {
            throw new RuntimeException(sprintf('Unable to publish the runtime to %s.', $directory));
        }

        Directory::remove($job);

        return $runtime;
    }

    /**
     * Names the directory of a runtime: its platform, PHP version, and a hash of what else its binaries depend on,
     * namely its extensions and their selected versions, the toolchain that builds it, and the options, features of
     * extensions, and patch it is built with. The versions accepted of an extension with no selected version count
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
            (string) json_encode([
                $selected,
                array_diff_key($extensions->constraints, $selected),
                array_diff_key($extensions->conflicts, $selected),
            ]),
        ])), 0, 16);

        return sprintf('%s/runtimes/%s/php-%s/%s', $this->home->directory(), Platform::current(), $version, $key);
    }
}
