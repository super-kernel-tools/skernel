<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

use function explode;
use function fclose;
use function file_put_contents;
use function fsockopen;
use function mkdir;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function stream_socket_get_name;
use function stream_socket_server;
use function usleep;

use const PHP_BINARY;

/**
 * Serves the files below a directory over HTTPS on 127.0.0.1, under the name `localhost`, with a certificate of a CA
 * that it writes, as a mirror of the parts store or another HTTPS host stands in for the network.
 *
 * It answers one request per connection, with the file below its root that the path names or 404, and logs each path.
 * A file `<path>.head` beside it gives the answer's status line and headers instead, with the file, if any, as its body.
 */
final class TlsFileServer
{
    private const string SERVER = <<<'PHP'
        <?php
        [, $address, $pem, $root, $log] = $argv;
        $server = stream_socket_server('tls://' . $address, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $pem]]));

        while (true) {
            $client = @stream_socket_accept($server, 60);

            if (false === $client) {
                continue;
            }

            $request = '';

            while (!str_contains($request, "\r\n\r\n") && false !== ($line = fgets($client))) {
                $request .= $line;
            }

            $path = rawurldecode((string) parse_url(explode(' ', $request)[1] ?? '/', PHP_URL_PATH));
            file_put_contents($log, $path . "\n", FILE_APPEND);
            $file = $root . $path;

            if (!str_contains($path, '..') && is_file($file . '.head')) {
                $body = is_file($file) ? (string) file_get_contents($file) : '';
                fwrite($client, rtrim((string) file_get_contents($file . '.head')) . "\r\nContent-Length: " . strlen($body)
                    . "\r\nConnection: close\r\n\r\n" . $body);
            } elseif (!str_contains($path, '..') && is_file($file)) {
                $headers = "HTTP/1.1 200 OK\r\nContent-Length: " . filesize($file) . "\r\nConnection: close\r\n\r\n";
                fwrite($client, $headers);
                fwrite($client, (string) file_get_contents($file));
            } else {
                fwrite($client, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            }

            fclose($client);
        }
        PHP;

    /**
     * Writes `ca.pem`, the CA that signed the server's certificate, and `requests.log`, the paths it was asked for,
     * to a directory of its own, and starts the server once it accepts connections.
     *
     * @return array{Process, int} The server, which the caller stops, and its port
     */
    public static function start(string $directory, string $root): array
    {
        Assert::assertTrue(mkdir($directory, 0o700, true));
        // A configuration of its own keeps the system's openssl.cnf out of the certificates.
        Assert::assertNotFalse(file_put_contents(
            $directory . '/openssl.cnf',
            "[req]\ndistinguished_name = dn\n[dn]\n[ca]\nbasicConstraints = critical, CA:true\n"
            . "[server]\nsubjectAltName = DNS:localhost\n",
        ));
        $config = [
            'config'           => $directory . '/openssl.cnf',
            'digest_alg'       => 'sha256',
            'private_key_bits' => 2048,
        ];
        $caKey = openssl_pkey_new($config);
        Assert::assertNotFalse($caKey);
        $caRequest = openssl_csr_new([
            'commonName' => 'ca',
        ], $caKey, $config);
        Assert::assertNotFalse($caRequest);
        $ca = openssl_csr_sign($caRequest, null, $caKey, 1, $config + [
            'x509_extensions' => 'ca',
        ]);
        Assert::assertNotFalse($ca);
        Assert::assertTrue(openssl_x509_export($ca, $caPem));
        Assert::assertNotFalse(file_put_contents($directory . '/ca.pem', $caPem));
        $key = openssl_pkey_new($config);
        Assert::assertNotFalse($key);
        $request = openssl_csr_new([
            'commonName' => 'localhost',
        ], $key, $config);
        Assert::assertNotFalse($request);
        $certificate = openssl_csr_sign($request, $ca, $caKey, 1, $config + [
            'x509_extensions' => 'server',
        ], 2);
        Assert::assertNotFalse($certificate);
        Assert::assertTrue(openssl_x509_export($certificate, $pem));
        Assert::assertTrue(openssl_pkey_export($key, $private));
        Assert::assertNotFalse(file_put_contents($directory . '/server.pem', $pem . $private));
        Assert::assertNotFalse(file_put_contents($directory . '/server.php', self::SERVER));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([
            PHP_BINARY,
            $directory . '/server.php',
            $address,
            $directory . '/server.pem',
            $root,
            $directory . '/requests.log',
        ]);
        $server->start();

        for ($attempt = 0; 100 > $attempt && false === @fsockopen('tcp://' . $address); ++$attempt) {
            usleep(20_000);
        }

        Assert::assertTrue($server->isRunning(), $server->getErrorOutput());

        return [
            $server,
            (int) explode(':', $address)[1],
        ];
    }
}
