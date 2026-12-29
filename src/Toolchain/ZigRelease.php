<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Process\AnsiOption;
use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Src\Toolchain\Parts\PartsStoreAddress;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\ExecutableFinder;

use function basename;
use function explode;
use function fclose;
use function feof;
use function fopen;
use function fread;
use function fwrite;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_file;
use function preg_replace;
use function sprintf;
use function strlen;
use function unlink;

use const PHP_OS_FAMILY;

/**
 * The pinned Zig release, which builds PHP on Linux and links PHP from parts on every platform.
 *
 * It is downloaded from a Zig community mirror or ziglang.org, verified, and installed through static-php-cli into its
 * package root, which adds the compiler wrappers of a Linux build. Zig keeps its caches in the SKERNEL home.
 *
 * Zig publishes `.tar.xz` archives, which static-php-cli unpacks with the system's tar, and tar on Linux needs xz for
 * them. A Linux machine without xz downloads the same release as `.tar.gz` from the SKERNEL parts store instead, which
 * holds the official tar stream compressed again. SKERNEL decompresses it, checks the tar stream against the digest and
 * the size pinned for the official archive, and gives static-php-cli the plain tar, which needs no compressor. Once the
 * installed Zig works, static-php-cli deletes its copy of that tar from its downloads, where it would take about seven
 * times the space of the `.tar.xz` that a machine with xz keeps there.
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

    /**
     * @var array<string, array{string, string, string, int}> By platform: the official release archive, its SHA-256
     *                                                        digest, and the SHA-256 digest and the bytes of the tar
     *                                                        stream that it compresses
     */
    private const array ASSETS = [
        'linux-aarch64' => [
            'zig-aarch64-linux-0.17.1.tar.xz',
            'a1546d5646eb184437918d6635ca6b762a0e889eac09cef720ee7a1ed3fe7795',
            '69718526af1184ff4aecabe8b9b3da9816d63d8450a44e51344c1994935a3f22',
            376576000,
        ],
        'linux-x86_64' => [
            'zig-x86_64-linux-0.17.1.tar.xz',
            '3581863e3cbcfd0fce0efc682ce7e9e93da96668a977791d356a26d2a7e9b17a',
            'c50d25ac9c482e434e199adbef1fba7a653efee1bea4a15419aff93951db97a6',
            390389760,
        ],
        'macos-aarch64' => [
            'zig-aarch64-macos-0.17.1.tar.xz',
            '75f1bc7a1e9852f17ec9a0c1895f767c4ec56d46bc8a834920eece1d0359dd8d',
            '313810f423a764b9e2d2b6e68c18eaa8df82028fab6379f808198b5c595d43ae',
            404049920,
        ],
        'macos-x86_64' => [
            'zig-x86_64-macos-0.17.1.tar.xz',
            '9af07b20319fbd0c92ee46ad23e81d6a782b1aaea2cfb8dcbff35f1d2c7ddbb7',
            '20002e66eb30a30446ca1c268b50678bd0b0b2fb1d76c9a43dfcc4fb50a8c104',
            414525440,
        ],
    ];

    /** Bytes read from the decompressed tar stream at a time */
    private const int CHUNK = 1048576;

    /**
     * @param string|null                                            $store     The address that the parts store's
     *                                                                          release tags follow, which ends with a
     *                                                                          slash, or null for the one that
     *                                                                          PartsStoreAddress gives when it is
     *                                                                          first needed
     * @param array<string, array{string, string, string, int}>|null $assets    The archives by platform, as ASSETS
     *                                                                          holds them, or null for those
     * @param bool|null                                              $unpacksXz Whether this machine unpacks `.tar.xz`,
     *                                                                          or null to find out
     */
    public function __construct(
        private Home       $home,
        private ZigMirrors $mirrors,
        private ?string    $store = null,
        private ?array     $assets = null,
        private ?bool      $unpacksXz = null,
    )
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
     * @param array<string, string> $environment  The environment of static-php-cli, which names its package root and
     *                                            its downloads
     *
     * @throws RuntimeException When the platform has no release, SKERNEL_PARTS_STORE is not an https:// address, or
     *                          Zig cannot be downloaded, verified, or installed, or does not work once installed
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
        $assets = $this->assets ?? self::ASSETS;
        [$asset, $digest, $stream, $size] = $assets[$platform] ?? throw new RuntimeException(sprintf(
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

        if (ZigCheck::passes($zig, self::VERSION)) {
            return $zig;
        }

        [$system, $architecture] = explode('-', $platform, 2);
        $package = 'zig-' . $architecture . '-' . $system;
        Directory::remove($directory);

        // The official archive is the smaller download, and the community mirrors are where the Zig Software
        // Foundation asks tools to take it from.
        $unpacksXz = $this->unpacksXz ?? ('Darwin' === PHP_OS_FAMILY || null !== new ExecutableFinder()->find('xz'));

        if ($unpacksXz) {
            $archive = $job . '/' . $asset;
            $this->mirrors->download(self::VERSION, $asset, $archive, $digest, $output);
        } else {
            $output->writeln(sprintf(
                '<comment>Without xz this machine cannot unpack the .tar.xz of Zig %s, so SKERNEL downloads it as '
                . '.tar.gz from its parts store.</comment>',
                self::VERSION,
            ));
            $archive = $this->fromStore($asset, $stream, $size, $job, $output);
        }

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

        if (!ZigCheck::passes($zig, self::VERSION)) {
            throw new RuntimeException(sprintf(
                'Zig %s does not work after static-php-cli installed it in %s.',
                self::VERSION,
                $directory,
            ));
        }

        if (!$unpacksXz) {
            // static-php-cli keeps a copy of what it installs in its downloads and records it in its lock file, and its
            // own command deletes both. SKERNEL hands it a checked archive for every install, so the copy only takes
            // space.
            $copy = $environment['DOWNLOAD_PATH'] . '/' . basename($archive);
            $log = new BufferedOutput($output->getVerbosity(), $output->isDecorated());
            $status = ProcessRunner::run([
                $staticPhpCli,
                'del-download',
                $package,
                '--no-motd',
                AnsiOption::matching($output),
            ], $job, $log, $description, $environment);

            if (0 !== $status || is_file($copy)) {
                $output->write($log->fetch(), false, OutputInterface::OUTPUT_RAW);
                $output->writeln(sprintf(
                    '<comment>static-php-cli could not delete %s (exit status %d), a copy of Zig %s that Zig no '
                    . 'longer needs; it may be deleted by hand.</comment>',
                    $copy,
                    $status,
                    self::VERSION,
                ));
            }
        }

        return $zig;
    }

    /**
     * Downloads the release from the parts store as `.tar.gz` and writes its tar stream to a plain tar beside it, once
     * the stream has the digest and the size pinned for the official archive.
     *
     * @return string The plain tar, for static-php-cli to unpack
     *
     * @throws RuntimeException When SKERNEL_PARTS_STORE is not an https:// address, the archive cannot be downloaded
     *                          or decompressed, or its tar stream is not the official one
     */
    private function fromStore(string $asset, string $stream, int $size, string $job, OutputInterface $output): string
    {
        $base = (string) preg_replace('/\.tar\.xz\z/', '', $asset);
        $url = ($this->store ?? new PartsStoreAddress()->releases()) . 'zig-' . self::VERSION . '/' . $base . '.tar.gz';
        $compressed = $job . '/' . $base . '.tar.gz';
        $tar = $job . '/' . $base . '.tar';
        Download::unverified($url, $compressed, 'Zig ' . self::VERSION, $output);

        try {
            $source = @fopen('compress.zlib://' . $compressed, 'rb');

            if (false === $source) {
                throw new RuntimeException(sprintf('Unable to decompress %s.', $compressed));
            }

            $target = @fopen($tar, 'wb');

            if (false === $target) {
                fclose($source);

                throw new RuntimeException(sprintf('Unable to write %s.', $tar));
            }

            $context = hash_init('sha256');
            $read = 0;

            try {
                // A stream longer than the official one is refused before it fills the disk.
                while ($read <= $size && !feof($source)) {
                    $data = fread($source, self::CHUNK);

                    if (false === $data) {
                        throw new RuntimeException(sprintf('Unable to decompress %s.', $compressed));
                    }

                    hash_update($context, $data);
                    $read += strlen($data);

                    if (strlen($data) !== fwrite($target, $data)) {
                        throw new RuntimeException(sprintf('Unable to write %s.', $tar));
                    }
                }
            } finally {
                fclose($source);
                fclose($target);
            }

            if ($size !== $read || !hash_equals($stream, hash_final($context))) {
                @unlink($tar);

                throw new RuntimeException(sprintf(
                    'The download of %s does not hold the tar stream of the official archive %s.',
                    $url,
                    $asset,
                ));
            }
        } finally {
            @unlink($compressed);
        }

        return $tar;
    }
}
