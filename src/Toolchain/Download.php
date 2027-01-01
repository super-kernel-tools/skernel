<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Toolchain\Exception\DownloadFailedException;
use Src\Toolchain\Exception\DownloadNotFoundException;
use Src\Toolchain\Exception\DownloadUntrustedException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function dirname;
use function fclose;
use function feof;
use function file_exists;
use function file_get_contents;
use function fopen;
use function fread;
use function fwrite;
use function hash_equals;
use function hash_file;
use function hrtime;
use function http_clear_last_response_headers;
use function http_get_last_response_headers;
use function is_array;
use function is_file;
use function is_string;
use function parse_url;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function preg_match;
use function rename;
use function sleep;
use function sprintf;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_set_timeout;
use function strlen;
use function tempnam;
use function unlink;

use const PHP_URL_HOST;
use const PHP_URL_PATH;
use const PHP_URL_SCHEME;
use const SIGINT;
use const SIGTERM;

/**
 * Downloads over HTTPS through the proxy the environment names, following redirects, and publishes verified files by
 * atomic rename. The output shows what it waits for, so that a slow or broken network never looks like a hang. Every
 * request trusts the CA certificates that TrustedCertificates chooses.
 *
 * @internal
 */
final class Download
{
    private const int CHUNK = 65536;

    private const int ATTEMPTS = 3;

    /** The timeout is the seconds that a server has to accept a connection and to begin its answer. */
    private const array HTTP_OPTIONS = [
        'follow_location' => 1,
        'timeout'         => 20,
        'user_agent'      => 'skernel',
    ];

    /**
     * Reads a URL. An HTTP request that receives no response or a server error is tried again, after one second and
     * then after two, up to three attempts in all, and the output says so; an answer such as a missing file is final.
     * A failure names the status of the last answer, and carries the answer for a caller that knows the host.
     *
     * @throws DownloadNotFoundException  When the server answers that the URL does not exist, or a local file is
     *                                    missing
     * @throws DownloadUntrustedException When the trusted CA certificates do not verify the server's certificate
     * @throws DownloadFailedException    When the URL cannot be read
     * @throws RuntimeException           When the proxy variable is invalid, or the carried CA certificates cannot be
     *                                    written into the SKERNEL home
     */
    public static function contents(string $url, OutputInterface $output): string
    {
        $certificates = TrustedCertificates::resolve();
        $context = stream_context_create([
            'http' => self::HTTP_OPTIONS + HttpProxy::options($url),
            'ssl'  => $certificates->context(),
        ]);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $http = 'http' === $scheme || 'https' === $scheme;

        for ($attempt = 1; ; ++$attempt) {
            http_clear_last_response_headers();
            [$contents, $untrusted] = StreamWarnings::watch(static fn(): string|false => file_get_contents(
                $url,
                false,
                $context,
            ));

            if (false !== $contents) {
                return $contents;
            }

            if ($untrusted) {
                throw new DownloadUntrustedException($url, $certificates);
            }

            $answer = $http ? HttpAnswer::from(http_get_last_response_headers() ?? [], $url) : null;
            $status = $answer?->status;
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($http ? 404 === $status || 410 === $status : !file_exists($path)) {
                throw new DownloadNotFoundException($url, $answer);
            }

            if (!$http || self::ATTEMPTS <= $attempt || (null !== $status && 500 > $status)) {
                throw new DownloadFailedException($url, $answer);
            }

            $output->writeln(sprintf(
                '<comment>%s %s%s; trying again (%d of %d).</comment>',
                OutputFormatter::escape($answer?->host ?? (string) parse_url($url, PHP_URL_HOST)),
                null === $status ? 'did not answer' : 'answered with status ' . $status,
                OutputFormatter::escape(HttpProxy::through($url)),
                $attempt + 1,
                self::ATTEMPTS,
            ));
            sleep($attempt);
        }
    }

    /**
     * Writes the download to a temporary file beside the target and renames it once its SHA-256 digest matches. The
     * output names the download and shows its progress; SIGINT and SIGTERM remove the temporary file.
     *
     * @param string $description  What is downloaded, such as "Composer 2.9.0"
     * @param int    $minimumSpeed The bytes per second the download must average once $graceSeconds have passed, or 0
     *                             for no minimum
     * @param int    $stallSeconds The seconds without data after which the download is given up
     *
     * @throws RuntimeException When the URL cannot be read, the proxy variable is invalid, the download is too slow,
     *                          stalls, or ends before the length the server announced, the digest differs, or the file
     *                          cannot be published
     */
    public static function file(
        string          $url,
        string          $target,
        string          $sha256,
        string          $description,
        OutputInterface $output,
        int             $minimumSpeed = 0,
        int             $graceSeconds = 10,
        int             $stallSeconds = 60,
    ): void
    {
        $output->writeln(sprintf('Downloading %s%s.', $description, self::from($url)), OutputInterface::OUTPUT_RAW);
        self::fetch($url, $target, $sha256, $output, $minimumSpeed, $graceSeconds, $stallSeconds);
    }

    /**
     * Downloads a file of which only the content is pinned, not the bytes, such as an archive that another host
     * compressed again. It is published as file() publishes one, but unchecked: the caller verifies it before anything
     * uses it.
     *
     * @param string $description  What is downloaded, such as "Zig 0.17.1"
     * @param int    $stallSeconds The seconds without data after which the download is given up
     *
     * @throws RuntimeException When the URL cannot be read, the proxy variable is invalid, the download stalls or ends
     *                          before the length the server announced, or the file cannot be published
     */
    public static function unverified(
        string          $url,
        string          $target,
        string          $description,
        OutputInterface $output,
        int             $stallSeconds = 60,
    ): void
    {
        $output->writeln(sprintf('Downloading %s%s.', $description, self::from($url)), OutputInterface::OUTPUT_RAW);
        self::fetch($url, $target, null, $output, 0, 0, $stallSeconds);
    }

    /**
     * Downloads several files at once as one download, through curl: a line names them, one progress shows how much of
     * their total length has arrived, and each file is published as file() publishes one, once it has the expected
     * length and SHA-256 digest. The first file that fails stops the others, whose temporary files are removed.
     *
     * @param list<array{url: string, target: string, sha256: string, size: int}> $files
     * @param string                                                              $description  What is downloaded,
     *                                                                                          such as "12 parts of
     *                                                                                          PHP 8.4.29"
     * @param int                                                                 $stallSeconds The seconds without
     *                                                                                          data after which a
     *                                                                                          download is given up
     *
     * @throws RuntimeException When a URL cannot be read, the proxy variable is invalid, a download stalls, ends
     *                          early, or has another length or digest than expected, or a file cannot be published
     */
    public static function files(
        array           $files,
        string          $description,
        OutputInterface $output,
        int             $stallSeconds = 60,
    ): void
    {
        if ([] === $files) {
            return;
        }

        $output->writeln(
            sprintf('Downloading %s%s.', $description, self::from($files[0]['url'])),
            OutputInterface::OUTPUT_RAW,
        );
        $length = 0;

        foreach ($files as $file) {
            $length += $file['size'];
        }

        $progress = new DownloadProgress($output, $length);

        try {
            CurlDownload::files($files, $progress, $stallSeconds);
        } finally {
            $progress->finish();
        }
    }

    /** Names the host of a download for its line, or nothing for a local file */
    private static function from(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return '' === $host ? '' : ' from ' . $host;
    }

    /**
     * Writes one download to a temporary file beside the target and renames it once its digest matches.
     *
     * @param string|null $sha256 The expected SHA-256 digest, or null for a file that the caller verifies
     *
     * @throws RuntimeException When the URL cannot be read, the proxy variable is invalid, the download is too slow,
     *                          stalls, or ends early, the digest differs, or the file cannot be published
     */
    private static function fetch(
        string          $url,
        string          $target,
        ?string         $sha256,
        OutputInterface $output,
        int             $minimumSpeed,
        int             $graceSeconds,
        int             $stallSeconds,
    ): void
    {
        $started = hrtime(true);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        http_clear_last_response_headers();
        $certificates = TrustedCertificates::resolve();
        $context = stream_context_create([
            'http' => self::HTTP_OPTIONS + HttpProxy::options($url),
            'ssl'  => $certificates->context(),
        ]);
        // The connection comes before the temporary file, which a signal could not remove while the server is silent.
        [$source, $untrusted] = StreamWarnings::watch(static fn(): mixed => fopen($url, 'rb', false, $context));

        if (false === $source && $untrusted) {
            throw new DownloadUntrustedException($url, $certificates);
        }

        if (false === $source) {
            throw new DownloadFailedException(
                $url,
                'http' === $scheme || 'https' === $scheme
                    ? HttpAnswer::from(http_get_last_response_headers() ?? [], $url)
                    : null,
            );
        }

        $length = self::length(stream_get_meta_data($source)['wrapper_data'] ?? null);
        $temporary = @tempnam(dirname($target), '.download-');

        if (false === $temporary) {
            fclose($source);

            throw new RuntimeException(sprintf('Unable to create a temporary file beside %s.', $target));
        }

        $progress = new DownloadProgress($output, $length);
        $handlers = [];
        pcntl_async_signals(true);

        foreach ([
            SIGINT,
            SIGTERM,
        ] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use ($progress, $temporary): never {
                $progress->finish();
                @unlink($temporary);

                exit(128 + $signal);
            });
        }

        try {
            try {
                self::receive(
                    $source,
                    $temporary,
                    $url,
                    $length,
                    $progress,
                    $started,
                    $minimumSpeed,
                    $graceSeconds,
                    $stallSeconds,
                );
            } finally {
                $progress->finish();
                fclose($source);
            }

            if (null !== $sha256 && !hash_equals($sha256, (string) hash_file('sha256', $temporary))) {
                throw new RuntimeException(sprintf('The download of %s does not match its expected checksum.', $url));
            }

            if (!@rename($temporary, $target)) {
                throw new RuntimeException(sprintf('Unable to write %s.', $target));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }
    }

    /**
     * Copies an open download into a file, and shows its progress also while nothing arrives.
     *
     * @param resource $source
     * @param int|null $length  The length that the server announced, if any
     * @param int      $started When the download began, in nanoseconds of hrtime()
     *
     * @throws RuntimeException When the download is too slow, stalls, or ends early, or the file cannot be written
     */
    private static function receive(
        mixed            $source,
        string           $file,
        string           $url,
        ?int             $length,
        DownloadProgress $progress,
        int              $started,
        int              $minimumSpeed,
        int              $graceSeconds,
        int              $stallSeconds,
    ): void
    {
        $destination = @fopen($file, 'wb');

        if (false === $destination) {
            throw new RuntimeException(sprintf('Unable to write %s.', $file));
        }

        $received = 0;
        $arrived = hrtime(true);
        // A read returns after a second without data, so that the progress can tell that nothing arrives.
        @stream_set_timeout($source, 1);

        try {
            while (null === $length || $received < $length) {
                $data = @fread($source, self::CHUNK);
                $now = hrtime(true);
                $silence = 0.0;

                if (false !== $data && '' !== $data) {
                    if (strlen($data) !== @fwrite($destination, $data)) {
                        throw new RuntimeException(sprintf('Unable to write %s.', $file));
                    }

                    $received += strlen($data);
                    $arrived = $now;
                } elseif (stream_get_meta_data($source)['timed_out']) {
                    $silence = ($now - $arrived) / 1e9;
                } else {
                    break;
                }

                $progress->advance($received, $silence);
                $elapsed = ($now - $started) / 1e9;

                if (0 < $minimumSpeed && $graceSeconds <= $elapsed && $received < $minimumSpeed * $elapsed) {
                    throw new RuntimeException(sprintf('The download of %s is too slow.', $url));
                }

                if ($stallSeconds <= $silence) {
                    throw new RuntimeException(sprintf(
                        'The download of %s received nothing for %d seconds after %.1f MB.',
                        $url,
                        $stallSeconds,
                        $received / 1e6,
                    ));
                }
            }
        } finally {
            fclose($destination);
        }

        if (null === $length ? !feof($source) : $received < $length) {
            throw new RuntimeException(null === $length ? sprintf(
                'The download of %s was interrupted after %.1f MB.',
                $url,
                $received / 1e6,
            ) : sprintf(
                'The download of %s was interrupted after %.1f MB of %.1f MB.',
                $url,
                $received / 1e6,
                $length / 1e6,
            ));
        }
    }

    /**
     * @param mixed $headers The wrapper data of an open stream, which an HTTP stream fills with the response headers
     *                       of every response it followed
     *
     * @return int|null The Content-Length of the last response, or null when it announced none
     */
    private static function length(mixed $headers): ?int
    {
        $length = null;

        foreach (is_array($headers) ? $headers : [] as $header) {
            if (!is_string($header)) {
                continue;
            }

            if (1 === preg_match('~\AHTTP/~', $header)) {
                $length = null;
            } elseif (1 === preg_match('~\AContent-Length:\s*(\d+)\s*\z~i', $header, $match)) {
                $length = (int) $match[1];
            }
        }

        return $length;
    }
}
