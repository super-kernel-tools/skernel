<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Toolchain\Download;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function array_map;
use function base64_encode;
use function clearstatcache;
use function dirname;
use function explode;
use function fclose;
use function file;
use function file_put_contents;
use function filesize;
use function fsockopen;
use function getenv;
use function glob;
use function hash;
use function hrtime;
use function intval;
use function is_string;
use function max;
use function mkdir;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function putenv;
use function range;
use function sort;
use function sprintf;
use function str_repeat;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;
use function var_export;

use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use const SIGTERM;

/**
 * Downloads several files at once from local servers: PHP's server with several workers for the answers of each path,
 * a server in one process that answers any number of requests at once and counts those in flight, a proxy that echoes
 * what it receives, and a TLS server with certificates of a CA that the test writes.
 */
final class CurlDownloadTest extends TestCase
{
    private const array VARIABLES = [
        'http_proxy',
        'HTTP_PROXY',
        'https_proxy',
        'HTTPS_PROXY',
        'all_proxy',
        'ALL_PROXY',
        'no_proxy',
        'NO_PROXY',
        'SSL_CERT_FILE',
        'SSL_CERT_DIR',
    ];

    private const string ROUTER = <<<'PHP'
        <?php
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        file_put_contents(__DIR__ . '/requests', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

        switch ($path) {
            case '/missing':
                http_response_code(404);
                break;
            case '/unavailable':
                http_response_code(503);
                break;
            case '/redirect':
                header('Location: /runtime');
                http_response_code(302);
                break;
            case '/interrupted':
                header('Content-Length: 1000000');
                echo 'runtime';
                break;
            case '/stalling':
                header('Content-Length: 1000000');
                echo str_repeat('x', 500000);
                flush();
                sleep(30);
                break;
            default:
                echo 'runtime';
        }
        PHP;

    /**
     * A server in one process that answers every request the seconds of its third argument after it arrived, however
     * many there are, and logs how many wait for their answer as each arrives. PHP's own server with workers answers
     * fewer at once and can queue a request behind a busy worker.
     */
    private const string WAITING_SERVER = <<<'PHP'
        <?php
        $server = stream_socket_server('tcp://' . $argv[1]);
        $clients = [];

        while (true) {
            $read = [$server];

            foreach ($clients as $client) {
                $read[] = $client['socket'];
            }

            $write = $except = null;
            stream_select($read, $write, $except, 0, 20_000);

            foreach ($read as $socket) {
                if ($socket === $server) {
                    $client = @stream_socket_accept($server, 0);

                    if (false !== $client) {
                        $clients[(int) $client] = ['socket' => $client, 'request' => '', 'since' => null];
                    }

                    continue;
                }

                $client = &$clients[(int) $socket];
                $client['request'] .= (string) fread($socket, 8192);

                if (null === $client['since'] && str_contains($client['request'], "\r\n\r\n")) {
                    $client['since'] = microtime(true);
                    $waiting = count(array_filter($clients, static fn(array $other): bool => null !== $other['since']));
                    file_put_contents($argv[2], $waiting . "\n", FILE_APPEND);
                }

                unset($client);
            }

            foreach ($clients as $id => $client) {
                if (null !== $client['since'] && (float) $argv[3] <= microtime(true) - $client['since']) {
                    fwrite($client['socket'], "HTTP/1.1 200 OK\r\nContent-Length: 7\r\nConnection: close\r\n\r\nruntime");
                    fclose($client['socket']);
                    unset($clients[$id]);
                }
            }
        }
        PHP;

    private string $directory;

    private string $address;

    /** @var list<Process> */
    private array $servers = [];

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-curl-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = $directory;
        self::assertNotFalse(file_put_contents($directory . '/router.php', self::ROUTER));
        $this->address = $this->serve([
            PHP_BINARY,
            '-S',
            '%s',
            $directory . '/router.php',
        ], [
            'PHP_CLI_SERVER_WORKERS' => '12',
        ]);

        foreach (self::VARIABLES as $variable) {
            $this->previous[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $variable => $value) {
            putenv(is_string($value) ? $variable . '=' . $value : $variable);
        }

        foreach ($this->servers as $server) {
            $server->stop(0);
        }

        Directory::remove($this->directory);
    }

    public function testDownloadsAtMostEightFilesAtOnce(): void
    {
        $files = $this->waiting(0.5, range(1, 12));
        $started = hrtime(true);

        Download::files($files, '12 parts', new NullOutput());

        $seconds = (hrtime(true) - $started) / 1e9;
        $waiting = array_map(intval(...), file($this->directory . '/waiting', FILE_IGNORE_NEW_LINES) ?: []);
        self::assertCount(12, $waiting);
        self::assertSame(8, max($waiting));
        // One after another, the twelve answers would take six seconds; eight at once take two rounds.
        self::assertLessThan(3.0, $seconds);

        foreach (range(1, 12) as $index) {
            self::assertStringEqualsFile($this->directory . '/target-' . $index, 'runtime');
        }
    }

    public function testFollowsARedirect(): void
    {
        Download::files($this->files('/redirect', [
            1,
        ]), 'a part', new NullOutput());

        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
        self::assertSame([
            '/redirect?1',
            '/runtime',
        ], file($this->directory . '/requests', FILE_IGNORE_NEW_LINES));
    }

    public function testStopsTheOtherDownloadsWhenOneFails(): void
    {
        $files = [
            ...$this->waiting(10.0, [
                1,
                2,
            ]),
            ...$this->files('/missing', [
                3,
            ]),
        ];
        $started = hrtime(true);

        try {
            Download::files($files, '3 parts', new NullOutput());
            self::fail('A missing file must stop the download.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to download http://' . $this->address . '/missing?3: 127.0.0.1 answered with status 404.',
                $exception->getMessage(),
            );
        }

        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
        self::assertSame([], glob($this->directory . '/.download-*') ?: []);
        self::assertSame([], glob($this->directory . '/target-*') ?: []);
    }

    public function testDoesNotRetryAServerError(): void
    {
        try {
            Download::files($this->files('/unavailable', [
                1,
            ]), 'a part', new NullOutput());
            self::fail('A server error must stop the download.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to download http://' . $this->address . '/unavailable?1: 127.0.0.1 answered with status'
                . ' 503.',
                $exception->getMessage(),
            );
        }

        self::assertCount(1, file($this->directory . '/requests') ?: []);
    }

    public function testRefusesAFileWhoseDigestDiffers(): void
    {
        $files = $this->files('/runtime', [
            1,
            2,
        ]);
        $files[1]['sha256'] = hash('sha256', 'another runtime');

        try {
            Download::files($files, '2 parts', new NullOutput());
            self::fail('A file with another digest must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of http://' . $this->address . '/runtime?2 does not match its expected checksum.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->directory . '/target-2');
        self::assertSame([], glob($this->directory . '/.download-*') ?: []);
    }

    public function testReportsAnInterruptedDownloadWithTheAmountReceived(): void
    {
        $files = $this->files('/interrupted', [
            1,
        ]);
        $files[0]['size'] = 1000000;
        $files[0]['sha256'] = hash('sha256', str_repeat('x', 1000000));

        try {
            Download::files($files, 'a part', new NullOutput());
            self::fail('An interrupted download must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(sprintf(
                'The download of http://%s/interrupted?1 was interrupted after 0.0 MB of 1.0 MB.',
                $this->address,
            ), $exception->getMessage());
        }
    }

    public function testGivesUpADownloadThatStallsAndShowsOneProgressOverTheTotal(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $files = [
            ...$this->files('/runtime', [
                1,
            ]),
            ...$this->files('/stalling', [
                2,
            ]),
        ];
        $files[1]['size'] = 1000000;
        $files[1]['sha256'] = hash('sha256', str_repeat('x', 1000000));

        try {
            Download::files($files, '2 parts', $output, stallSeconds: 4);
            self::fail('A download that receives nothing more must be given up.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of http://' . $this->address . '/stalling?2 received nothing for 4 seconds after 0.5 MB.',
                $exception->getMessage(),
            );
        }

        $shown = $output->fetch();
        self::assertStringStartsWith('Downloading 2 parts from 127.0.0.1.' . "\n", $shown);
        self::assertStringContainsString('  0.5 MB of 1.0 MB [', $shown);
        self::assertStringContainsString('no data for 3 s', $shown);
        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
        self::assertFileDoesNotExist($this->directory . '/target-2');
        self::assertSame([], glob($this->directory . '/.download-*') ?: []);
    }

    public function testRemovesEveryTemporaryFileWhenASignalStopsTheDownload(): void
    {
        $files = [
            ...$this->files('/stalling', [
                1,
                2,
            ]),
            ...$this->waiting(10.0, [
                3,
            ]),
        ];
        $files[0]['size'] = $files[1]['size'] = 1000000;
        $script = $this->directory . '/download.php';
        self::assertNotFalse(file_put_contents($script, sprintf(
            '<?php require %s; %s::files(%s, %s, new %s());',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            Download::class,
            var_export($files, true),
            var_export('3 parts', true),
            NullOutput::class,
        )));
        $process = new Process([
            PHP_BINARY,
            $script,
        ]);
        $process->start();

        for ($attempt = 0; 250 > $attempt; ++$attempt) {
            clearstatcache();
            $received = array_map(filesize(...), glob($this->directory . '/.download-*') ?: []);
            sort($received);

            if ([
                0,
                500_000,
                500_000,
            ] === $received) {
                break;
            }

            usleep(20_000);
        }

        self::assertCount(3, glob($this->directory . '/.download-*') ?: []);
        $process->signal(SIGTERM);

        self::assertSame(128 + SIGTERM, $process->wait());
        self::assertSame('', $process->getOutput() . $process->getErrorOutput());
        self::assertSame([], glob($this->directory . '/.download-*') ?: []);
        self::assertSame([], glob($this->directory . '/target-*') ?: []);
    }

    public function testTakesTheProxyThatHttpProxyChooses(): void
    {
        $proxy = $this->proxy();
        // curl by itself ignores HTTP_PROXY and reads ALL_PROXY; SKERNEL reads HTTP_PROXY and never ALL_PROXY.
        putenv('HTTP_PROXY=user:secret@' . $proxy);
        putenv('ALL_PROXY=http://127.0.0.1:1');
        $answer = 'http://skernel.invalid/part?1 Basic ' . base64_encode('user:secret');

        Download::files([
            [
                'url'    => 'http://skernel.invalid/part?1',
                'target' => $this->directory . '/target-1',
                'sha256' => hash('sha256', $answer),
                'size'   => strlen($answer),
            ],
        ], 'a part', new NullOutput());

        self::assertStringEqualsFile($this->directory . '/target-1', $answer);
    }

    public function testBypassesTheProxyForAHostOfNoProxy(): void
    {
        putenv('http_proxy=http://127.0.0.1:1');
        putenv('no_proxy=127.0.0.1');

        Download::files($this->files('/runtime', [
            1,
        ]), 'a part', new NullOutput());

        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
    }

    public function testAcceptsACertificateOfTheTrustStoreForItsHost(): void
    {
        $port = $this->tls('localhost');

        self::assertSame('', $this->downloadTrusting([
            $this->part($port, 1),
        ], $this->directory . '/tls/ca.pem'));
        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
    }

    /**
     * As PHP's stream wrappers do, a CA file that php.ini names outranks SSL_CERT_FILE, which then counts for nothing.
     */
    public function testTrustsTheCaFileOfPhpIniInsteadOfTheVariable(): void
    {
        $port = $this->tls('localhost');

        self::assertSame('', $this->downloadTrusting([
            $this->part($port, 1),
        ], $this->directory . '/tls/other-ca.pem', $this->directory . '/tls/ca.pem'));
        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
        self::assertSame(
            'Unable to download https://localhost:' . $port . '/part?2: its certificate cannot be verified with the CA '
            . 'certificates in ' . $this->directory . '/tls/other-ca.pem. Set SSL_CERT_FILE to a file of the CA '
            . 'certificates to trust.',
            $this->downloadTrusting([
                $this->part($port, 2),
            ], $this->directory . '/tls/ca.pem', $this->directory . '/tls/other-ca.pem'),
        );
        self::assertFileDoesNotExist($this->directory . '/target-2');
    }

    /**
     * A libcurl without HTTP/2 refuses to be asked for it. Before every option was checked, that refusal left the
     * options after it unset, so curl wrote each answer to the output and the file stayed empty.
     */
    public function testWritesNoAnswerToTheOutputOverHttpAndHttps(): void
    {
        $port = $this->tls('localhost');

        self::assertSame('', $this->downloadTrusting([
            ...$this->files('/runtime', [
                1,
            ]),
            $this->part($port, 2),
        ], $this->directory . '/tls/ca.pem'));
        self::assertStringEqualsFile($this->directory . '/target-1', 'runtime');
        self::assertStringEqualsFile($this->directory . '/target-2', 'runtime');
    }

    public function testRefusesACertificateThatTheTrustStoreDoesNotHold(): void
    {
        $port = $this->tls('localhost');

        self::assertSame(
            'Unable to download https://localhost:' . $port . '/part?1: its certificate cannot be verified with the CA '
            . 'certificates in ' . $this->directory . '/tls/other-ca.pem. Set SSL_CERT_FILE to a file of the CA '
            . 'certificates to trust.',
            $this->downloadTrusting([
                $this->part($port, 1),
            ], $this->directory . '/tls/other-ca.pem'),
        );
        self::assertFileDoesNotExist($this->directory . '/target-1');
    }

    public function testRefusesACertificateForAnotherHost(): void
    {
        $port = $this->tls('other.example');

        self::assertSame(
            'Unable to download https://localhost:' . $port . '/part?1.',
            $this->downloadTrusting([
                $this->part($port, 1),
            ], $this->directory . '/tls/ca.pem'),
        );
        self::assertFileDoesNotExist($this->directory . '/target-1');
    }

    /**
     * @param list<int> $indexes
     *
     * @return list<array{url: string, target: string, sha256: string, size: int}>
     */
    private function files(string $path, array $indexes): array
    {
        return array_map(fn(int $index): array => [
            'url'    => 'http://' . $this->address . $path . '?' . $index,
            'target' => $this->directory . '/target-' . $index,
            'sha256' => hash('sha256', 'runtime'),
            'size'   => 7,
        ], $indexes);
    }

    /**
     * Starts the server that answers every request after a delay, for files of the given indexes.
     *
     * @param list<int> $indexes
     *
     * @return list<array{url: string, target: string, sha256: string, size: int}>
     */
    private function waiting(float $seconds, array $indexes): array
    {
        self::assertNotFalse(file_put_contents($this->directory . '/waiting.php', self::WAITING_SERVER));
        $address = $this->serve([
            PHP_BINARY,
            $this->directory . '/waiting.php',
            '%s',
            $this->directory . '/waiting',
            (string) $seconds,
        ]);

        return array_map(fn(int $index): array => [
            'url'    => 'http://' . $address . '/part?' . $index,
            'target' => $this->directory . '/target-' . $index,
            'sha256' => hash('sha256', 'runtime'),
            'size'   => 7,
        ], $indexes);
    }

    /** Starts a proxy that answers with the URI that it was asked for and the credentials that it received */
    private function proxy(): string
    {
        self::assertNotFalse(file_put_contents(
            $this->directory . '/proxy.php',
            "<?php\necho \$_SERVER['REQUEST_URI'], ' ', \$_SERVER['HTTP_PROXY_AUTHORIZATION'] ?? '-';\n",
        ));

        return $this->serve([
            PHP_BINARY,
            '-S',
            '%s',
            $this->directory . '/proxy.php',
        ]);
    }

    /**
     * @return array{url: string, target: string, sha256: string, size: int} The part of an index from the TLS server
     */
    private function part(int $port, int $index): array
    {
        return [
            'url'    => 'https://localhost:' . $port . '/part?' . $index,
            'target' => $this->directory . '/target-' . $index,
            'sha256' => hash('sha256', 'runtime'),
            'size'   => 7,
        ];
    }

    /**
     * Downloads files in a PHP process of its own, whose trust store only the test sets: openssl.cafile is the given
     * file or empty and openssl.capath empty, since either in a php.ini of the machine would outrank SSL_CERT_FILE.
     *
     * @param list<array{url: string, target: string, sha256: string, size: int}> $files
     * @param string                                                              $variable The CA file of
     *                                                                                      SSL_CERT_FILE
     * @param string                                                              $setting  The CA file of
     *                                                                                      openssl.cafile
     *
     * @return string What the process wrote: nothing when the download succeeds, else the message of its failure
     */
    private function downloadTrusting(array $files, string $variable, string $setting = ''): string
    {
        $script = $this->directory . '/trusting.php';
        self::assertNotFalse(file_put_contents($script, sprintf(
            '<?php require %s; try { %s::files(%s, %s, new %s()); } catch (%s $exception) { '
            . 'echo $exception->getMessage(); }',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            Download::class,
            var_export($files, true),
            var_export('the parts', true),
            NullOutput::class,
            RuntimeException::class,
        )));
        $process = new Process([
            PHP_BINARY,
            '-d',
            'openssl.cafile=' . $setting,
            '-d',
            'openssl.capath=',
            $script,
        ], $this->directory, [
            'SSL_CERT_FILE' => $variable,
        ]);

        self::assertSame(0, $process->run(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());

        return $process->getOutput();
    }

    /**
     * Starts a TLS server whose certificate for a host name a CA of the test signed, and writes that CA's certificate
     * and another CA's to `tls/` below the test's directory.
     *
     * @return int The port of the server
     */
    private function tls(string $host): int
    {
        $tls = $this->directory . '/tls';
        self::assertTrue(mkdir($tls, 0o700));
        // A configuration of its own keeps the system's openssl.cnf out of the certificates.
        self::assertNotFalse(file_put_contents(
            $tls . '/openssl.cnf',
            "[req]\ndistinguished_name = dn\n[dn]\n[ca]\nbasicConstraints = critical, CA:true\n"
            . "[server]\nsubjectAltName = DNS:" . $host . "\n",
        ));
        $config = [
            'config'           => $tls . '/openssl.cnf',
            'digest_alg'       => 'sha256',
            'private_key_bits' => 2048,
        ];

        $authorities = [];

        foreach ([
            'ca',
            'other-ca',
        ] as $name) {
            $key = openssl_pkey_new($config);
            self::assertNotFalse($key);
            $csr = openssl_csr_new([
                'commonName' => $name,
            ], $key, $config);
            self::assertNotFalse($csr);
            $certificate = openssl_csr_sign($csr, null, $key, 1, $config + [
                'x509_extensions' => 'ca',
            ]);
            self::assertNotFalse($certificate);
            self::assertTrue(openssl_x509_export($certificate, $pem));
            self::assertNotFalse(file_put_contents($tls . '/' . $name . '.pem', $pem));
            $authorities[$name] = [
                $certificate,
                $key,
            ];
        }

        $key = openssl_pkey_new($config);
        self::assertNotFalse($key);
        $csr = openssl_csr_new([
            'commonName' => $host,
        ], $key, $config);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, $authorities['ca'][0], $authorities['ca'][1], 1, $config + [
            'x509_extensions' => 'server',
        ], 2);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_x509_export($certificate, $pem));
        self::assertTrue(openssl_pkey_export($key, $private));
        self::assertNotFalse(file_put_contents($tls . '/server.pem', $pem . $private));
        self::assertNotFalse(file_put_contents(
            $tls . '/server.php',
            '<?php $server = stream_socket_server("tls://" . $argv[1], $code, $message, '
            . 'STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(["ssl" => ['
            . '"local_cert" => $argv[2]]]));' . "\n"
            . 'while (true) { $client = @stream_socket_accept($server, 60); if (false !== $client) { '
            . 'fread($client, 8192); fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 7\r\n'
            . 'Connection: close\r\n\r\nruntime"); fclose($client); } }' . "\n",
        ));
        $address = $this->serve([
            PHP_BINARY,
            $tls . '/server.php',
            '%s',
            $tls . '/server.pem',
        ], [], false);

        return (int) explode(':', $address)[1];
    }

    /**
     * Starts a server on a free port of 127.0.0.1 and waits until it accepts connections.
     *
     * @param list<string>          $command     The command, with `%s` for the address
     * @param array<string, string> $environment
     *
     * @return string The address, such as 127.0.0.1:8080
     */
    private function serve(array $command, array $environment = [], bool $http = true): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process(array_map(
            static fn(string $part): string => '%s' === $part ? $address : $part,
            $command,
        ), $this->directory, $environment);
        $server->start();
        $this->servers[] = $server;

        for ($attempt = 0; 100 > $attempt && false === @fsockopen('tcp://' . $address); ++$attempt) {
            usleep(20_000);
        }

        self::assertTrue($http || $server->isRunning(), trim($server->getErrorOutput()));

        return $address;
    }
}
