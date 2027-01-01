<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use Composer\CaBundle\CaBundle;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Src\Filesystem\Directory;
use Src\Tests\Support\TlsFileServer;
use Src\Toolchain\Download;
use Src\Toolchain\TrustedCertificates;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function hash;
use function hash_file;
use function implode;
use function is_array;
use function json_decode;
use function mkdir;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

use const GLOB_BRACE;
use const PATH_SEPARATOR;
use const PHP_BINARY;

/**
 * Resolves the trusted CA certificates in PHP processes of their own, whose php.ini settings and environment only the
 * test sets, against a TLS server with a certificate of a CA that the test writes. An open_basedir that leaves out
 * the system's directories stands in for a system without CA certificates.
 */
final class TrustedCertificatesTest extends TestCase
{
    /**
     * Resolves the certificates, downloads the URL of its first argument through the stream wrappers and, given a
     * target, through curl, and reports both. curl refuses its options under an open_basedir.
     */
    private const string SCRIPT = <<<'PHP'
        <?php
        require %s;
        $certificates = %s::resolve();
        $report = [
            'file'        => $certificates->file,
            'directory'   => $certificates->directory,
            'carried'     => $certificates->carried,
            'environment' => $certificates->environment(),
            'downloads'   => [],
        ];

        if (isset($argv[1])) {
            try {
                %s::contents($argv[1], new %s());
                $report['downloads'][] = 'downloaded';
            } catch (%s $exception) {
                $report['downloads'][] = $exception->getMessage();
            }
        }

        if (isset($argv[2])) {
            try {
                %s::files([['url' => $argv[1], 'target' => $argv[2], 'sha256' => hash('sha256', 'runtime'), 'size' => 7]],
                    'the file', new %s());
                $report['downloads'][] = 'downloaded';
            } catch (%s $exception) {
                $report['downloads'][] = $exception->getMessage();
            }
        }

        echo json_encode($report);
        PHP;

    private string $directory;

    private Process $server;

    private string $url;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-trust-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory . '/root', 0o700, true));
        $this->directory = $directory;
        self::assertNotFalse(file_put_contents($directory . '/root/file', 'runtime'));
        [$this->server, $port] = TlsFileServer::start($directory . '/tls', $directory . '/root');
        $this->url = 'https://localhost:' . $port . '/file';
        self::assertNotFalse(file_put_contents($directory . '/resolve.php', sprintf(
            self::SCRIPT,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            TrustedCertificates::class,
            Download::class,
            NullOutput::class,
            RuntimeException::class,
            Download::class,
            NullOutput::class,
            RuntimeException::class,
        )));
    }

    protected function tearDown(): void
    {
        $this->server->stop(0);
        Directory::remove($this->directory);
    }

    public function testTrustsTheVariableInsteadOfTheCarriedRoots(): void
    {
        $report = $this->resolve([
            'SSL_CERT_FILE' => $this->directory . '/tls/ca.pem',
        ], true);

        self::assertSame($this->directory . '/tls/ca.pem', $report['file']);
        self::assertFalse($report['carried']);
        self::assertSame([], $report['environment']);
        self::assertSame([
            'downloaded',
        ], $report['downloads']);
    }

    public function testTrustsTheCarriedRootsOnASystemWithoutCaCertificates(): void
    {
        $carried = dirname((string) new ReflectionClass(CaBundle::class)->getFileName(), 2) . '/res/cacert.pem';
        $message = 'Unable to download ' . $this->url . ': its certificate cannot be verified with the Mozilla roots '
            . 'that SKERNEL carries. Set SSL_CERT_FILE to a file of the CA certificates to trust.';

        $report = $this->resolve([], true);

        self::assertSame($carried, $report['file']);
        self::assertNull($report['directory']);
        self::assertTrue($report['carried']);
        self::assertSame([
            'SSL_CERT_FILE' => $carried,
        ], $report['environment']);
        self::assertSame([
            $message,
        ], $report['downloads']);
    }

    public function testPassesOverAVariableThatNamesNoFile(): void
    {
        $report = $this->resolve([
            'SSL_CERT_FILE' => $this->directory . '/missing.pem',
        ], true, false);

        self::assertTrue($report['carried']);
    }

    public function testTrustsTheSystemsCaCertificatesBeforeTheCarriedRoots(): void
    {
        $report = $this->resolve([], false, false);

        self::assertFalse($report['carried']);
        self::assertSame([], $report['environment']);
        self::assertTrue(null !== $report['file'] || null !== $report['directory']);
    }

    /**
     * As PHP's stream wrappers do, a CA file that php.ini names outranks SSL_CERT_FILE.
     */
    public function testTrustsTheCaFileOfPhpIniInsteadOfTheVariable(): void
    {
        $report = $this->resolve([
            'SSL_CERT_FILE' => $this->directory . '/missing.pem',
        ], false, true, $this->directory . '/tls/ca.pem');

        self::assertSame($this->directory . '/tls/ca.pem', $report['file']);
        self::assertSame([
            'downloaded',
            'downloaded',
        ], $report['downloads']);
    }

    /**
     * A PHAR's roots, which no other process can read, are written once into the home, named by their digest.
     */
    public function testWritesTheCarriedRootsOfAPharOnceIntoTheHome(): void
    {
        $vendor = dirname((string) new ReflectionClass(CaBundle::class)->getFileName(), 2);
        $build = new Process([
            PHP_BINARY,
            '-d',
            'phar.readonly=0',
            '-r',
            sprintf(
                '$phar = new Phar(%s); $phar->addFile(%s, "src/CaBundle.php"); $phar->addFile(%s, "res/cacert.pem");'
                . ' $phar->setStub("<?php __HALT_COMPILER();");',
                var_export($this->directory . '/roots.phar', true),
                var_export($vendor . '/src/CaBundle.php', true),
                var_export($vendor . '/res/cacert.pem', true),
            ),
        ]);
        self::assertSame(0, $build->run(), $build->getErrorOutput());
        self::assertNotFalse(file_put_contents(
            $this->directory . '/phar.php',
            "<?php\nrequire 'phar://' . __DIR__ . '/roots.phar/src/CaBundle.php';\nrequire __DIR__ . '/resolve.php';\n",
        ));
        $written = $this->directory . '/home/certificates/' . hash_file('sha256', $vendor . '/res/cacert.pem')
            . '.pem';

        $first = $this->resolve([
            'SKERNEL_HOME' => $this->directory . '/home',
        ], true, false, '', 'phar.php');
        $second = $this->resolve([
            'SKERNEL_HOME' => $this->directory . '/home',
        ], true, false, '', 'phar.php');

        self::assertSame($written, $first['file']);
        self::assertSame($first, $second);
        self::assertTrue($first['carried']);
        self::assertSame([
            'SSL_CERT_FILE' => $written,
        ], $first['environment']);
        self::assertSame(
            hash('sha256', (string) file_get_contents($vendor . '/res/cacert.pem')),
            hash_file('sha256', $written),
        );
        self::assertSame([
            $written,
        ], glob($this->directory . '/home/certificates/{,.}*[!.]', GLOB_BRACE) ?: []);
    }

    /**
     * @param array<string, string> $environment Variables of the process besides its own, in which SSL_CERT_FILE and
     *                                           SSL_CERT_DIR are unset unless given
     * @param bool                  $isolated    Whether an open_basedir leaves the system's CA certificates out
     * @param bool                  $download    Whether the process downloads from the TLS server, through curl too
     *                                           unless it is isolated
     * @param string                $setting     The CA file of openssl.cafile
     * @param string                $script      The script that the process runs, below the test's directory
     *
     * @return array{file: string|null, directory: string|null, carried: bool, environment: array<string, string>,
     *     downloads: list<string>}
     */
    private function resolve(
        array  $environment,
        bool   $isolated,
        bool   $download = true,
        string $setting = '',
        string $script = 'resolve.php',
    ): array
    {
        $process = new Process([
            PHP_BINARY,
            '-d',
            'openssl.cafile=' . $setting,
            '-d',
            'openssl.capath=',
            '-d',
            'display_errors=stderr',
            ...($isolated ? [
                '-d',
                'open_basedir=' . implode(PATH_SEPARATOR, [
                    dirname(__DIR__, 2),
                    $this->directory,
                ]),
            ] : []),
            $this->directory . '/' . $script,
            ...($download ? [
                $this->url,
            ] : []),
            ...($download && !$isolated ? [
                $this->directory . '/target',
            ] : []),
        ], $this->directory, $environment + [
            'SSL_CERT_FILE' => false,
            'SSL_CERT_DIR'  => false,
        ]);

        self::assertSame(0, $process->run(), $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true);
        self::assertTrue(is_array($report), $process->getOutput());

        /* @var array{file: string|null, directory: string|null, carried: bool, environment: array<string, string>, downloads: list<string>} $report */
        return $report;
    }
}
