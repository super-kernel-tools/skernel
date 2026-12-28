<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_find_key;
use function array_shift;
use function count;
use function curl_init;
use function curl_multi_add_handle;
use function curl_multi_close;
use function curl_multi_exec;
use function curl_multi_info_read;
use function curl_multi_init;
use function curl_multi_remove_handle;
use function curl_multi_select;
use function curl_multi_setopt;
use function curl_setopt;
use function curl_version;
use function dirname;
use function fclose;
use function filesize;
use function fopen;
use function fwrite;
use function get_defined_constants;
use function getenv;
use function hash_equals;
use function hash_file;
use function hrtime;
use function ini_get;
use function is_dir;
use function is_file;
use function max;
use function min;
use function openssl_get_cert_locations;
use function parse_url;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function preg_match;
use function rename;
use function spl_object_id;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strtolower;
use function tempnam;
use function unlink;
use function usleep;

use const CURL_HTTP_VERSION_2TLS;
use const CURL_VERSION_HTTP2;
use const CURLAUTH_BASIC;
use const CURLE_OK;
use const CURLMOPT_PIPELINING;
use const CURLOPT_CAINFO;
use const CURLOPT_CAPATH;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_FAILONERROR;
use const CURLOPT_FOLLOWLOCATION;
use const CURLOPT_HEADERFUNCTION;
use const CURLOPT_HTTP_VERSION;
use const CURLOPT_MAXREDIRS;
use const CURLOPT_NOPROXY;
use const CURLOPT_NOSIGNAL;
use const CURLOPT_PIPEWAIT;
use const CURLOPT_PROTOCOLS_STR;
use const CURLOPT_PROXY;
use const CURLOPT_PROXYAUTH;
use const CURLOPT_PROXYPASSWORD;
use const CURLOPT_PROXYUSERNAME;
use const CURLOPT_REDIR_PROTOCOLS_STR;
use const CURLOPT_SSL_VERIFYHOST;
use const CURLOPT_SSL_VERIFYPEER;
use const CURLOPT_SUPPRESS_CONNECT_HEADERS;
use const CURLOPT_USERAGENT;
use const CURLOPT_WRITEFUNCTION;
use const CURLPIPE_MULTIPLEX;
use const PHP_URL_SCHEME;
use const SIGINT;
use const SIGTERM;

/**
 * Downloads several files at once through curl, at most BOUND at a time, and publishes each as Download::file() does,
 * once it has the expected length and SHA-256 digest.
 *
 * curl takes nothing from the environment by itself: the proxy is the one that HttpProxy chooses for each file, and
 * the certificates are those that PHP's stream wrappers trust, so a download through curl and one through the
 * wrappers reach the same servers through the same proxy and accept the same certificates.
 *
 * Every option is checked as it is set, because curl keeps its default for an option that it refuses, and its default
 * writes the answer to the output. HTTP/2 is asked for only where the linked libcurl speaks it.
 *
 * @internal
 */
final class CurlDownload
{
    /** The files that download at once */
    private const int BOUND = 8;

    /** The seconds that a server has to accept a connection and to begin its answer, as Download gives it */
    private const int TIMEOUT = 20;

    /** The most redirects that a download follows, as PHP's http wrapper does */
    private const int REDIRECTS = 20;

    /**
     * @param list<array{url: string, target: string, sha256: string, size: int}> $files
     * @param int                                                                 $stallSeconds The seconds without
     *                                                                                          data after which a
     *                                                                                          download is given up
     *
     * @throws RuntimeException When libcurl refuses an option, a URL cannot be read, the proxy variable is invalid, a
     *                          download stalls, ends early, or has another length or digest than expected, or a file
     *                          cannot be published
     */
    public static function files(array $files, DownloadProgress $progress, int $stallSeconds): void
    {
        $locations = openssl_get_cert_locations();
        $certificates = (string) ini_get('openssl.cafile');
        $directory = (string) ini_get('openssl.capath');

        // As OpenSSL does for the wrappers without either setting, the variables come first, and what is missing is
        // left out rather than refused.
        if ('' === $certificates && '' === $directory) {
            $certificates = (string) (getenv($locations['default_cert_file_env']) ?: $locations['default_cert_file']);
            $directory = (string) (getenv($locations['default_cert_dir_env']) ?: $locations['default_cert_dir']);
        }

        // The keys are curl's numeric options, which a spread would renumber, so the arrays are joined with +.
        $trust = (is_file($certificates) ? [
            CURLOPT_CAINFO => $certificates,
        ] : []) + (is_dir($directory) ? [
            CURLOPT_CAPATH => $directory,
        ] : []);
        $version = curl_version();
        // A libcurl without HTTP/2 refuses to be asked for it, and multiplexes nothing.
        $http2 = false !== $version && 0 !== ($version['features'] & CURL_VERSION_HTTP2);
        $multi = curl_multi_init();

        if ($http2 && !curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX)) {
            curl_multi_close($multi);

            throw new RuntimeException('Unable to set the curl option CURLMOPT_PIPELINING.');
        }

        $queue = $files;
        /** @var array<int, CurlTransfer> $active */
        $active = [];
        $published = 0;
        $failure = null;
        $handlers = [];
        pcntl_async_signals(true);

        foreach ([
            SIGINT,
            SIGTERM,
        ] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use ($progress, &$active): never {
                $progress->finish();

                foreach ($active as $transfer) {
                    @unlink($transfer->temporary);
                }

                exit(128 + $signal);
            });
        }

        try {
            while (null === $failure && ([] !== $queue || [] !== $active)) {
                while ([] !== $queue && self::BOUND > count($active)) {
                    $file = array_shift($queue);
                    $proxy = HttpProxy::of($file['url']);
                    $temporary = @tempnam(dirname($file['target']), '.download-');

                    if (false === $temporary) {
                        $failure = new RuntimeException(sprintf(
                            'Unable to create a temporary file beside %s.',
                            $file['target'],
                        ));

                        break;
                    }

                    $stream = @fopen($temporary, 'wb');
                    $handle = curl_init($file['url']);

                    if (false === $stream || false === $handle) {
                        @unlink($temporary);
                        $failure = new RuntimeException(sprintf('Unable to write %s.', $temporary));

                        break;
                    }

                    $transfer = new CurlTransfer($file, $temporary, $stream, $handle, hrtime(true) / 1e9);
                    $options = $trust + (null === $proxy || null === $proxy['user'] ? [] : [
                        CURLOPT_PROXYAUTH     => CURLAUTH_BASIC,
                        CURLOPT_PROXYUSERNAME => $proxy['user'],
                        CURLOPT_PROXYPASSWORD => $proxy['password'],
                    ]) + [
                        CURLOPT_PROTOCOLS_STR       => 'http,https,file',
                        CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
                        CURLOPT_FOLLOWLOCATION      => true,
                        CURLOPT_MAXREDIRS           => self::REDIRECTS,
                        CURLOPT_FAILONERROR         => true,
                        CURLOPT_CONNECTTIMEOUT      => self::TIMEOUT,
                        CURLOPT_NOSIGNAL            => true,
                        CURLOPT_USERAGENT           => 'skernel',
                        CURLOPT_SSL_VERIFYPEER      => true,
                        CURLOPT_SSL_VERIFYHOST      => 2,
                        // An empty proxy and an empty list of exceptions keep curl from reading the variables itself.
                        CURLOPT_PROXY => null === $proxy ? '' : sprintf(
                            '%s://%s:%d',
                            $proxy['scheme'],
                            $proxy['host'],
                            $proxy['port'],
                        ),
                        CURLOPT_NOPROXY => '',
                        // The answer of a proxy to CONNECT is not the server's.
                        CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
                        CURLOPT_HEADERFUNCTION           => static function (mixed $handle, string $header) use (
                            $transfer,
                        ): int {
                            $transfer->arrived = hrtime(true) / 1e9;

                            if (1 === preg_match('~\AHTTP/\S+\s+(\d{3})~', $header, $match)) {
                                $status = (int) $match[1];
                                $transfer->length = null;
                                // Only a success has a body to receive; curl fails at once on an error.
                                $transfer->answered = 200 <= $status && 300 > $status;
                            } elseif (1 === preg_match('~\AContent-Length:\s*(\d+)\s*\z~i', $header, $match)) {
                                $transfer->length = (int) $match[1];
                            }

                            return strlen($header);
                        },
                        CURLOPT_WRITEFUNCTION => static function (mixed $handle, string $data) use (
                            $transfer,
                        ): int {
                            $size = $transfer->file['size'];
                            $announced = $transfer->length;
                            $transfer->arrived = hrtime(true) / 1e9;
                            $transfer->answered = true;

                            if (0 === $transfer->received && null !== $announced && $size !== $announced) {
                                $transfer->failure = sprintf(
                                    'The download of %s has %d bytes instead of the expected %d.',
                                    $transfer->file['url'],
                                    $transfer->length,
                                    $size,
                                );

                                return 0;
                            }

                            if (strlen($data) !== @fwrite($transfer->stream, $data)) {
                                $transfer->failure = sprintf('Unable to write %s.', $transfer->temporary);

                                return 0;
                            }

                            $transfer->received += strlen($data);

                            return strlen($data);
                        },
                    ] + ($http2 ? [
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
                        // Only TLS tells at its handshake whether a connection multiplexes, so only HTTPS waits for
                        // one; over plain HTTP the wait would last until the first answer.
                        CURLOPT_PIPEWAIT => 'https' === strtolower((string) parse_url(
                            $file['url'],
                            PHP_URL_SCHEME,
                        )),
                    ] : []);
                    // The first option that libcurl refuses, which curl_setopt_array() would leave unnamed and skip
                    // every option after it.
                    $refused = array_find_key(
                        $options,
                        static fn(mixed $value, int $option): bool => !curl_setopt($handle, $option, $value),
                    );

                    if (null !== $refused) {
                        fclose($stream);
                        @unlink($temporary);
                        $failure = new RuntimeException(sprintf(
                            'Unable to set the curl option %s for %s.',
                            array_find_key(
                                get_defined_constants(true)['curl'],
                                static fn(mixed $value, string $name): bool => $refused === $value
                                    && str_starts_with($name, 'CURLOPT_'),
                            ) ?? $refused,
                            $file['url'],
                        ));

                        break;
                    }

                    curl_multi_add_handle($multi, $handle);
                    $active[spl_object_id($handle)] = $transfer;
                }

                curl_multi_exec($multi, $running);

                while (null === $failure && false !== ($done = curl_multi_info_read($multi))) {
                    $transfer = $active[spl_object_id($done['handle'])];
                    $url = $transfer->file['url'];
                    $size = $transfer->file['size'];
                    curl_multi_remove_handle($multi, $transfer->handle);
                    fclose($transfer->stream);
                    unset($active[spl_object_id($done['handle'])]);

                    if (null !== $transfer->failure) {
                        $failure = new RuntimeException($transfer->failure);
                    } elseif (CURLE_OK !== $done['result'] && !$transfer->answered) {
                        $failure = new RuntimeException(sprintf(
                            'Unable to download %s%s.',
                            $url,
                            HttpProxy::through($url),
                        ));
                    } elseif (CURLE_OK !== $done['result']) {
                        $failure = new RuntimeException(null === $transfer->length ? sprintf(
                            'The download of %s was interrupted after %.1f MB.',
                            $url,
                            $transfer->received / 1e6,
                        ) : sprintf(
                            'The download of %s was interrupted after %.1f MB of %.1f MB.',
                            $url,
                            $transfer->received / 1e6,
                            $transfer->length / 1e6,
                        ));
                    } elseif ($size !== filesize($transfer->temporary)) {
                        $failure = new RuntimeException(sprintf(
                            'The download of %s has %d bytes instead of the expected %d.',
                            $url,
                            (int) filesize($transfer->temporary),
                            $size,
                        ));
                    } elseif (!hash_equals(
                        $transfer->file['sha256'],
                        (string) hash_file('sha256', $transfer->temporary),
                    )) {
                        $failure = new RuntimeException(sprintf(
                            'The download of %s does not match its expected checksum.',
                            $url,
                        ));
                    } elseif (!@rename($transfer->temporary, $transfer->file['target'])) {
                        $failure = new RuntimeException(sprintf('Unable to write %s.', $transfer->file['target']));
                    } else {
                        $published += $size;
                    }

                    if (is_file($transfer->temporary)) {
                        @unlink($transfer->temporary);
                    }
                }

                $now = hrtime(true) / 1e9;
                $received = $published;
                $silence = null;

                foreach ($active as $transfer) {
                    $received += $transfer->received;
                    $quiet = $now - $transfer->arrived;
                    $silence = null === $silence ? $quiet : min($silence, $quiet);

                    if (null !== $failure) {
                        continue;
                    }

                    if (!$transfer->answered && self::TIMEOUT <= $quiet) {
                        $failure = new RuntimeException(sprintf(
                            'Unable to download %s%s.',
                            $transfer->file['url'],
                            HttpProxy::through($transfer->file['url']),
                        ));
                    } elseif ($transfer->answered && $stallSeconds <= $quiet) {
                        $failure = new RuntimeException(sprintf(
                            'The download of %s received nothing for %d seconds after %.1f MB.',
                            $transfer->file['url'],
                            $stallSeconds,
                            $transfer->received / 1e6,
                        ));
                    }
                }

                $progress->advance($received, max(0.0, $silence ?? 0.0));

                // curl returns at once when it has nothing to wait on, such as while it resolves a name.
                if (null === $failure && [] !== $active && 0 >= curl_multi_select($multi)) {
                    usleep(10_000);
                }
            }
        } finally {
            foreach ($active as $transfer) {
                curl_multi_remove_handle($multi, $transfer->handle);
                fclose($transfer->stream);
                @unlink($transfer->temporary);
            }

            curl_multi_close($multi);

            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }
}
