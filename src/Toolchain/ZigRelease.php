<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Toolchain\Parts\PartsStoreAddress;
use Src\Toolchain\Tar\TarInput;
use Src\Toolchain\Tar\TarReader;
use Src\Toolchain\Tar\TarStream;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function dirname;
use function fclose;
use function fopen;
use function hash_equals;
use function is_dir;
use function rename;
use function sprintf;
use function uniqid;

/**
 * The pinned Zig release, which builds PHP on Linux and links PHP from parts on every platform.
 *
 * SKERNEL installs it itself into `tools/zig/<version>/` of its home: it downloads the `.tar.gz` that the parts store
 * publishes of each official archive, from the store or the mirror that SKERNEL_PARTS_STORE names, unpacks it as it
 * decompresses it, and accepts it only when the tar stream has the digest and the size pinned for the official
 * archive. The installation is published by renaming it into place, so a process never sees one half installed, and a
 * Zig of another version stays for the jobs that use it. A home where static-php-cli installed this release into its
 * package root takes that Zig over by renaming it, without a download. Zig keeps its caches in the home.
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
     * @var array<string, array{string, string, int}> By platform: the name of the official release archive without its
     *                                                `.tar.xz`, and the SHA-256 digest and the bytes of its tar stream
     */
    private const array ASSETS = [
        'linux-aarch64' => [
            'zig-aarch64-linux-0.17.1',
            '69718526af1184ff4aecabe8b9b3da9816d63d8450a44e51344c1994935a3f22',
            376576000,
        ],
        'linux-x86_64' => [
            'zig-x86_64-linux-0.17.1',
            'c50d25ac9c482e434e199adbef1fba7a653efee1bea4a15419aff93951db97a6',
            390389760,
        ],
        'macos-aarch64' => [
            'zig-aarch64-macos-0.17.1',
            '313810f423a764b9e2d2b6e68c18eaa8df82028fab6379f808198b5c595d43ae',
            404049920,
        ],
        'macos-x86_64' => [
            'zig-x86_64-macos-0.17.1',
            '20002e66eb30a30446ca1c268b50678bd0b0b2fb1d76c9a43dfcc4fb50a8c104',
            414525440,
        ],
    ];

    /**
     * @param string|null                                    $store  The address that the parts store's release tags
     *                                                               follow, which ends with a slash, or null for the one
     *                                                               that PartsStoreAddress gives when it is first needed
     * @param array<string, array{string, string, int}>|null $assets The archives by platform, as ASSETS holds them, or
     *                                                               null for those
     */
    public function __construct(private Home $home, private ?string $store = null, private ?array $assets = null)
    {
    }

    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * Installs the release into the home unless it is installed already.
     *
     * @throws RuntimeException When the platform has no release, SKERNEL_PARTS_STORE is not an https:// address, or
     *                          Zig cannot be downloaded, verified, unpacked, or published, or does not work once
     *                          installed
     */
    public function install(OutputInterface $output): Zig
    {
        $platform = Platform::current();
        [$base, $digest, $size] = ($this->assets ?? self::ASSETS)[$platform] ?? throw new RuntimeException(sprintf(
            'Zig %s has no release for %s.',
            self::VERSION,
            $platform,
        ));
        $home = $this->home->directory();
        $directory = $home . '/tools/zig/' . self::VERSION;
        $environment = [
            'ZIG_GLOBAL_CACHE_DIR' => $home . '/cache/zig/global',
            'ZIG_LOCAL_CACHE_DIR'  => $home . '/cache/zig/local',
        ];
        $zig = new Zig($directory . '/zig', $environment);

        if (ZigCheck::passes($zig, self::VERSION)) {
            return $zig;
        }

        $job = $home . '/work/' . uniqid('zig-', true);
        Directory::create($job);

        try {
            // A Zig of this release that static-php-cli installed before SKERNEL installed Zig itself.
            $installed = $home . '/pkgroot/' . $platform . '/zig';
            $staged = $job . '/zig';

            if (!ZigCheck::passes(new Zig($installed . '/zig', $environment), self::VERSION) || !@rename(
                $installed,
                $staged,
            )) {
                $url = ($this->store ?? new PartsStoreAddress()->releases()) . 'zig-' . self::VERSION . '/' . $base
                    . '.tar.gz';
                $archive = $job . '/' . $base . '.tar.gz';
                Download::unverified($url, $archive, 'Zig ' . self::VERSION, $output);
                $source = @fopen('compress.zlib://' . $archive, 'rb');

                if (false === $source) {
                    throw new RuntimeException(sprintf('Unable to decompress %s.', $archive));
                }

                try {
                    Directory::create($staged);
                    $stream = new TarStream($source, 'The download of ' . $url, $size);
                    TarReader::extract(new TarInput($stream), $staged, 1);
                    [$read, $hash] = $stream->finish();
                } finally {
                    fclose($source);
                }

                if ($size !== $read || !hash_equals($digest, $hash)) {
                    throw new RuntimeException(sprintf(
                        'The download of %s does not hold the tar stream of the official archive %s.tar.xz.',
                        $url,
                        $base,
                    ));
                }

                if (!ZigCheck::passes(new Zig($staged . '/zig', $environment), self::VERSION)) {
                    throw new RuntimeException(sprintf(
                        'The Zig of %s does not report the version %s.',
                        $url,
                        self::VERSION,
                    ));
                }
            }

            // A broken installation of this release gives way; another process may have published a working one.
            Directory::create(dirname($directory));

            if (is_dir($directory) && !ZigCheck::passes($zig, self::VERSION)) {
                @rename($directory, $job . '/broken');
            }

            if (!@rename($staged, $directory) && !ZigCheck::passes($zig, self::VERSION)) {
                throw new RuntimeException(sprintf('Unable to publish Zig %s to %s.', self::VERSION, $directory));
            }
        } finally {
            Directory::remove($job);
        }

        return $zig;
    }
}
