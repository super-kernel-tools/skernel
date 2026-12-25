<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Process\AnsiOption;
use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function escapeshellarg;
use function exec;
use function explode;
use function is_file;
use function sprintf;
use function unlink;

/**
 * The pinned Zig release, which builds PHP on Linux and links PHP from parts on every platform.
 *
 * It is downloaded from a Zig community mirror or ziglang.org, verified, and installed through static-php-cli into its
 * package root, which adds the compiler wrappers of a Linux build. Zig keeps its caches in the SKERNEL home.
 *
 * @internal
 */
final readonly class ZigRelease
{
    /**
     * The release that static-php-cli 2.8.5 builds with. Zig 0.16 cannot build micro: its memchr reads past the end of
     * a string, which crashes the realpath call that micro makes at startup on the path at the top of its stack.
     */
    private const string VERSION = '0.17.1';

    /** @var array<string, array{string, string}> Release archive and SHA-256 digest by platform */
    private const array ASSETS = [
        'linux-aarch64' => [
            'zig-aarch64-linux-0.17.1.tar.xz',
            'a1546d5646eb184437918d6635ca6b762a0e889eac09cef720ee7a1ed3fe7795',
        ],
        'linux-x86_64' => [
            'zig-x86_64-linux-0.17.1.tar.xz',
            '3581863e3cbcfd0fce0efc682ce7e9e93da96668a977791d356a26d2a7e9b17a',
        ],
        'macos-aarch64' => [
            'zig-aarch64-macos-0.17.1.tar.xz',
            '75f1bc7a1e9852f17ec9a0c1895f767c4ec56d46bc8a834920eece1d0359dd8d',
        ],
        'macos-x86_64' => [
            'zig-x86_64-macos-0.17.1.tar.xz',
            '9af07b20319fbd0c92ee46ad23e81d6a782b1aaea2cfb8dcbff35f1d2c7ddbb7',
        ],
    ];

    /** @var list<string> The files static-php-cli requires of an installed Zig */
    private const array FILES = [
        'zig',
        'zig-cc',
        'zig-c++',
        'zig-ar',
        'zig-ld.lld',
        'zig-ranlib',
        'zig-objcopy',
    ];

    public function __construct(private Home $home, private ZigMirrors $mirrors)
    {
    }

    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * Installs the release into static-php-cli's package root unless it is installed already.
     *
     * @param string                $staticPhpCli The static-php-cli executable that installs it
     * @param string                $description  static-php-cli in messages, with its version
     * @param array<string, string> $environment  The environment of static-php-cli, which names its package root
     *
     * @throws RuntimeException When the platform has no release, or Zig cannot be downloaded, verified, or installed
     * @throws StoppedException When SIGINT or SIGTERM stopped the installation of Zig
     */
    public function install(
        string          $staticPhpCli,
        string          $description,
        string          $platform,
        string          $job,
        array           $environment,
        OutputInterface $output,
    ): Zig
    {
        [$asset, $digest] = self::ASSETS[$platform] ?? throw new RuntimeException(sprintf(
            'Zig %s has no release for %s.',
            self::VERSION,
            $platform,
        ));
        $directory = $environment['PKG_ROOT_PATH'] . '/zig';
        $cache = $this->home->directory() . '/cache/zig';
        $zig = new Zig($directory . '/zig', [
            'ZIG_GLOBAL_CACHE_DIR' => $cache . '/global',
            'ZIG_LOCAL_CACHE_DIR'  => $cache . '/local',
        ]);
        $installed = true;

        foreach (self::FILES as $file) {
            $installed = $installed && is_file($directory . '/' . $file);
        }

        if ($installed) {
            exec(escapeshellarg($zig->executable) . ' version 2>/dev/null', $version, $status);

            if (0 === $status && self::VERSION === ($version[0] ?? null)) {
                return $zig;
            }
        }

        [$system, $architecture] = explode('-', $platform, 2);
        $package = 'zig-' . $architecture . '-' . $system;
        $archive = $job . '/' . $asset;
        Directory::remove($directory);
        $this->mirrors->download(self::VERSION, $asset, $archive, $digest, $output);

        try {
            $status = ProcessRunner::run([
                $staticPhpCli,
                'install-pkg',
                $package,
                '--custom-url=' . $package . ':file://' . $archive,
                AnsiOption::matching($output),
            ], $job, $output, $description, $environment);
        } finally {
            @unlink($archive);
        }

        if (0 !== $status) {
            throw new RuntimeException(sprintf(
                'static-php-cli could not install Zig %s (exit status %d).',
                self::VERSION,
                $status,
            ));
        }

        return $zig;
    }
}
