<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PharData;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\DailyCache;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\ZigMirrors;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function fsockopen;
use function getenv;
use function glob;
use function gzencode;
use function hash;
use function hash_file;
use function is_string;
use function json_encode;
use function mkdir;
use function parse_url;
use function putenv;
use function str_repeat;
use function stream_socket_get_name;
use function stream_socket_server;
use function time;
use function usleep;

use const GLOB_BRACE;
use const PHP_BINARY;
use const PHP_URL_PORT;

/**
 * Installs a stand-in for a Zig release, from a local server that stands in for a community mirror or from a parts
 * store below the home, through a static-php-cli that unpacks what it receives with the system's tar.
 */
final class ZigReleaseTest extends ToolchainTestCase
{
    private const array VARIABLES = [
        'http_proxy',
        'HTTP_PROXY',
        'https_proxy',
        'HTTPS_PROXY',
        'no_proxy',
        'NO_PROXY',
    ];

    private const string BASE = 'zig-test-0.17.1';

    private const string OFFICIAL = 'official archive';

    private int $port;

    private Process $server;

    /** @var array<string, string|false> */
    private array $previous = [];

    private string $job;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertNotFalse(file_put_contents(
            $this->home . '/mirror.php',
            "<?php\n"
            . "file_put_contents(__DIR__ . '/requests.log', \$_SERVER['REQUEST_URI'] . \"\\n\", FILE_APPEND);\n"
            . "match (parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH)) {\n"
            . "    '/mirror/" . self::BASE . ".tar.xz' => print '" . self::OFFICIAL . "',\n"
            . "    default => http_response_code(404),\n"
            . "};\n",
        ));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $this->port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);
        $this->server = new Process([
            PHP_BINARY,
            '-S',
            '127.0.0.1:' . $this->port,
            $this->home . '/mirror.php',
        ], $this->home);
        $this->server->start();

        for ($attempt = 0; 100 > $attempt && false === @fsockopen('tcp://127.0.0.1:' . $this->port); ++$attempt) {
            usleep(20_000);
        }

        foreach (self::VARIABLES as $variable) {
            $this->previous[$variable] = getenv($variable);
            putenv($variable);
        }

        self::assertTrue(mkdir($this->home . '/cache', 0o700));
        self::assertNotFalse(file_put_contents($this->home . '/cache/zig-mirrors.json', (string) json_encode([
            'community' => [
                'checked' => time(),
                'data'    => [
                    'http://127.0.0.1:' . $this->port . '/mirror',
                ],
            ],
        ])));
        $this->job = $this->home . '/work/job';
        self::assertTrue(mkdir($this->job, 0o700, true));
        // A static-php-cli that logs its arguments and, as static-php-cli 2.8.5 does, keeps a copy of the archive of
        // its custom URL in its downloads, records it in its lock file, and unpacks it, or else installs a Zig that
        // reports its version, and adds its compiler wrappers; its del-download deletes the copy and the record. A
        // file below the home makes the installation or the deletion fail.
        $this->executable($this->home . '/spc', 'echo "$*" >> ' . $this->home . "/spc.log\n"
            . 'if [ del-download = "$1" ]; then' . "\n"
            . '    [ -f ' . $this->home . '/del-download-fails ] && { echo "Unable to delete."; exit 1; }' . "\n"
            . '    rm -f "$DOWNLOAD_PATH/$(sed -n \'s/.*"filename": "\([^"]*\)".*/\1/p\' "$DOWNLOAD_PATH/.lock.json")"'
            . "\n"
            . '    printf \'[]\' > "$DOWNLOAD_PATH/.lock.json"' . "\n"
            . '    exit 0' . "\n"
            . 'fi' . "\n"
            . 'for argument in "$@"; do case "$argument" in --custom-url=*) archive="${argument#*:file://}";; esac; done'
            . "\n"
            . 'mkdir -p "$DOWNLOAD_PATH" "$PKG_ROOT_PATH/zig"' . "\n"
            . 'cp "$archive" "$DOWNLOAD_PATH/"' . "\n"
            . 'printf \'{"%s": {"source_type": "archive", "filename": "%s"}}\' "$2" "${archive##*/}" '
            . '> "$DOWNLOAD_PATH/.lock.json"' . "\n"
            . '[ -f ' . $this->home . '/install-fails ] && exit 1' . "\n"
            . 'case "$archive" in' . "\n"
            . '    *.tar) tar -xf "$archive" -C "$PKG_ROOT_PATH/zig" --strip-components 1;;' . "\n"
            . '    *) printf \'#!/bin/sh\necho 0.17.1\n\' > "$PKG_ROOT_PATH/zig/zig"; chmod +x "$PKG_ROOT_PATH/zig/zig";;'
            . "\n"
            . 'esac' . "\n"
            . 'for file in zig-cc zig-c++ zig-ar zig-ld.lld zig-ranlib zig-objcopy; do '
            . 'printf \'#!/bin/sh\nexit 0\n\' > "$PKG_ROOT_PATH/zig/$file"; chmod +x "$PKG_ROOT_PATH/zig/$file"; '
            . 'done');
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $variable => $value) {
            putenv(is_string($value) ? $variable . '=' . $value : $variable);
        }

        $this->server->stop();
        parent::tearDown();
    }

    public function testDownloadsTheOfficialArchiveFromAMirrorWhenThisMachineUnpacksXz(): void
    {
        $tar = $this->publishTar();
        $output = new BufferedOutput();

        $zig = $this->release($tar, true)->install(...$this->arguments($output));

        self::assertSame($this->packages() . '/zig/zig', $zig->executable);
        self::assertSame(
            'Downloading Zig 0.17.1 from 127.0.0.1.' . "\n",
            $output->fetch(),
        );
        self::assertStringContainsString(
            ':file://' . $this->job . '/' . self::BASE . '.tar.xz',
            (string) file_get_contents($this->home . '/spc.log'),
        );
        self::assertStringNotContainsString('del-download', (string) file_get_contents($this->home . '/spc.log'));
        self::assertStringEqualsFile($this->home . '/downloads/' . self::BASE . '.tar.xz', self::OFFICIAL);
        self::assertStringContainsString(
            '"filename": "' . self::BASE . '.tar.xz"',
            (string) file_get_contents($this->home . '/downloads/.lock.json'),
        );
        self::assertSame([], glob($this->job . '/*') ?: []);
    }

    public function testUnpacksTheTarStreamOfTheStoreArchiveWhenThisMachineCannotUnpackXz(): void
    {
        $tar = $this->publishTar();
        $output = new BufferedOutput();

        $zig = $this->release($tar, false)->install(...$this->arguments($output));

        self::assertSame(
            'Without xz this machine cannot unpack the .tar.xz of Zig 0.17.1, so SKERNEL downloads it as .tar.gz '
            . "from its parts store.\nDownloading Zig 0.17.1.\n",
            $output->fetch(),
        );
        self::assertStringContainsString(
            ':file://' . $this->job . '/' . self::BASE . '.tar ',
            (string) file_get_contents($this->home . '/spc.log'),
        );
        self::assertFileExists($zig->executable);
        self::assertStringEqualsFile($this->packages() . '/zig/lib/std.zig', 'pub const std = {};');
        self::assertFileDoesNotExist($this->home . '/requests.log');
        self::assertSame([], glob($this->job . '/*') ?: []);
    }

    public function testDeletesTheCopyOfThePlainTarOnceTheInstalledZigWorks(): void
    {
        $tar = $this->publishTar();
        $output = new BufferedOutput();
        $release = $this->release($tar, false);

        $release->install(...$this->arguments($output));
        $release->install(...$this->arguments($output));

        self::assertSame(
            'install-pkg zig-' . $this->package() . ' --custom-url=zig-' . $this->package() . ':file://' . $this->job
            . '/' . self::BASE . ".tar --no-ansi\n"
            . 'del-download zig-' . $this->package() . " --no-motd --no-ansi\n",
            file_get_contents($this->home . '/spc.log'),
        );
        self::assertSame([
            $this->home . '/downloads/.lock.json',
        ], glob($this->home . '/downloads/{,.}[!.]*', GLOB_BRACE) ?: []);
        self::assertStringEqualsFile($this->home . '/downloads/.lock.json', '[]');
        self::assertStringEndsWith("Downloading Zig 0.17.1.\n", $output->fetch());
    }

    public function testKeepsThePlainTarWhenStaticPhpCliCannotInstallZig(): void
    {
        $tar = $this->publishTar();
        self::assertNotFalse(file_put_contents($this->home . '/install-fails', ''));

        try {
            $this->release($tar, false)->install(...$this->arguments(new BufferedOutput()));
            self::fail('A failed installation of Zig was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame('static-php-cli could not install Zig 0.17.1 (exit status 1).', $exception->getMessage());
        }

        self::assertStringNotContainsString('del-download', (string) file_get_contents($this->home . '/spc.log'));
        self::assertFileExists($this->home . '/downloads/' . self::BASE . '.tar');
    }

    public function testKeepsThePlainTarWhenTheInstalledZigDoesNotWork(): void
    {
        $tar = $this->publishTar('0.16.0');

        try {
            $this->release($tar, false)->install(...$this->arguments(new BufferedOutput()));
            self::fail('A Zig of another version was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Zig 0.17.1 does not work after static-php-cli installed it in ' . $this->packages() . '/zig.',
                $exception->getMessage(),
            );
        }

        self::assertStringNotContainsString('del-download', (string) file_get_contents($this->home . '/spc.log'));
        self::assertFileExists($this->home . '/downloads/' . self::BASE . '.tar');
    }

    public function testSaysSoWhenStaticPhpCliCannotDeleteTheCopyOfThePlainTar(): void
    {
        $tar = $this->publishTar();
        $output = new BufferedOutput();
        self::assertNotFalse(file_put_contents($this->home . '/del-download-fails', ''));

        $zig = $this->release($tar, false)->install(...$this->arguments($output));

        self::assertFileExists($zig->executable);
        self::assertStringEndsWith(
            "Downloading Zig 0.17.1.\nUnable to delete.\nstatic-php-cli could not delete " . $this->home
            . '/downloads/' . self::BASE . '.tar (exit status 1), a copy of Zig 0.17.1 that Zig no longer needs; it '
            . "may be deleted by hand.\n",
            $output->fetch(),
        );
        self::assertFileExists($this->home . '/downloads/' . self::BASE . '.tar');
    }

    public function testRefusesAStoreArchiveWhoseTarStreamIsNotTheOfficialOne(): void
    {
        $tar = $this->publishTar();
        $tar['stream'] = str_repeat('0', 64);

        try {
            $this->release($tar, false)->install(...$this->arguments(new BufferedOutput()));
            self::fail('A tar stream with another digest than the official one was unpacked.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz does not hold '
                . 'the tar stream of the official archive ' . self::BASE . '.tar.xz.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/spc.log');
        self::assertSame([], glob($this->job . '/*') ?: []);
    }

    public function testRefusesAStoreArchiveWhoseTarStreamIsLongerThanTheOfficialOne(): void
    {
        $tar = $this->publishTar();
        $tar['size'] -= 1;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not hold the tar stream of the official archive');

        $this->release($tar, false)->install(...$this->arguments(new BufferedOutput()));
    }

    public function testTakesTheStoreArchiveFromTheMirrorThatTheVariableNames(): void
    {
        $output = new BufferedOutput();
        // Nothing listens there, so the download fails and names the address it was given.
        putenv('SKERNEL_PARTS_STORE=https://127.0.0.1:1/skernel-parts');

        try {
            $this->release($this->publishTar(), false, true)->install(...$this->arguments($output));
            self::fail('A mirror that cannot be reached must stop the installation.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to download https://127.0.0.1:1/skernel-parts/zig-0.17.1/' . self::BASE . '.tar.gz.',
                $exception->getMessage(),
            );
        }

        self::assertStringEndsWith("Downloading Zig 0.17.1 from 127.0.0.1.\n", $output->fetch());
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testTakesTheStoreArchiveOnLinuxWithoutXzOnThePath(): void
    {
        $tar = $this->publishTar();
        $path = getenv('PATH');
        $output = new BufferedOutput();
        self::assertTrue(mkdir($this->home . '/empty-path'));
        // The static-php-cli stand-in finds tar and the shell's tools by their own path.
        $this->executable($this->home . '/spc', 'PATH=/usr/bin:/bin; . ' . $this->home . '/spc.sh');
        putenv('PATH=' . $this->home . '/empty-path');

        try {
            $this->release($tar, null)->install(...$this->arguments($output));
        } finally {
            putenv('PATH=' . $path);
        }

        self::assertStringStartsWith('Without xz this machine cannot unpack', $output->fetch());
        self::assertFileDoesNotExist($this->home . '/downloads/' . self::BASE . '.tar');
    }

    /**
     * Writes a Zig release as a tar, and the parts store's `.tar.gz` of it below the home.
     *
     * @param string $version The version that the Zig of the tar reports
     *
     * @return array{stream: string, size: int} The digest and the bytes of the tar stream
     */
    private function publishTar(string $version = '0.17.1'): array
    {
        // The static-php-cli stand-in of the test that empties PATH runs this copy of the one of setUp().
        self::assertNotFalse(file_put_contents(
            $this->home . '/spc.sh',
            (string) file_get_contents($this->home . '/spc'),
        ));
        $tar = $this->home . '/' . self::BASE . '.tar';
        $archive = new PharData($tar);
        $archive->addFromString(self::BASE . '/zig', "#!/bin/sh\necho " . $version . "\n");
        $archive[self::BASE . '/zig']->chmod(0o755);
        $archive->addFromString(self::BASE . '/lib/std.zig', 'pub const std = {};');
        unset($archive);
        self::assertTrue(mkdir($this->home . '/store/zig-0.17.1', 0o700, true));
        self::assertNotFalse(file_put_contents(
            $this->home . '/store/zig-0.17.1/' . self::BASE . '.tar.gz',
            (string) gzencode((string) file_get_contents($tar), 9),
        ));

        return [
            'stream' => (string) hash_file('sha256', $tar),
            'size'   => (int) filesize($tar),
        ];
    }

    /**
     * @param array{stream: string, size: int} $tar
     * @param bool                             $mirror Whether the store is the one that SKERNEL_PARTS_STORE names
     */
    private function release(array $tar, ?bool $unpacksXz, bool $mirror = false): ZigRelease
    {
        return new ZigRelease(new Home(), new ZigMirrors(
            new DailyCache(new Home()),
        ), $mirror ? null : 'file://' . $this->home . '/store/', [
            Platform::current() => [
                self::BASE . '.tar.xz',
                hash('sha256', self::OFFICIAL),
                $tar['stream'],
                $tar['size'],
            ],
        ], $unpacksXz);
    }

    /** @return array{string, string, string, string, array<string, string>, BufferedOutput} */
    private function arguments(BufferedOutput $output): array
    {
        return [
            $this->home . '/spc',
            'static-php-cli 2.8.5',
            Platform::current(),
            $this->job,
            [
                'DOWNLOAD_PATH' => $this->home . '/downloads',
                'PKG_ROOT_PATH' => $this->packages(),
            ],
            $output,
        ];
    }

    private function packages(): string
    {
        return $this->home . '/pkgroot/' . Platform::current();
    }

    /** The architecture and the system of this platform, as static-php-cli names its Zig package after them */
    private function package(): string
    {
        [$system, $architecture] = explode('-', Platform::current(), 2);

        return $architecture . '-' . $system;
    }
}
