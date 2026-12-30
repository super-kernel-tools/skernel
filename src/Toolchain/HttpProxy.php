<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;

use function base64_encode;
use function explode;
use function getenv;
use function is_string;
use function ltrim;
use function parse_url;
use function rawurldecode;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strtolower;
use function strtoupper;
use function trim;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Reads the proxy for a URL from the environment as curl does: `https_proxy` or `HTTPS_PROXY` for HTTPS,
 * `http_proxy` or `HTTP_PROXY` for HTTP, and `no_proxy` or `NO_PROXY` for the hosts that bypass it.
 *
 * A proxy URL without a scheme is an HTTP proxy. A `no_proxy` entry matches its host and every subdomain, and `*`
 * matches every host.
 *
 * @internal
 */
final class HttpProxy
{
    /**
     * @return array<string, mixed> The HTTP stream context options that route the URL through its proxy, if any
     *
     * @throws RuntimeException When the proxy variable does not hold a valid proxy URL
     */
    public static function options(string $url): array
    {
        $proxy = self::of($url);

        if (null === $proxy) {
            return [];
        }

        $options = [
            'proxy' => sprintf(
                '%s://%s:%d',
                'https' === $proxy['scheme'] ? 'ssl' : 'tcp',
                $proxy['host'],
                $proxy['port'],
            ),
            'request_fulluri' => 'http' === strtolower((string) parse_url($url, PHP_URL_SCHEME)),
        ];

        if (null !== $proxy['user']) {
            $options['header'] = 'Proxy-Authorization: Basic ' . base64_encode(
                $proxy['user'] . ':' . $proxy['password'],
            );
        }

        return $options;
    }

    /**
     * Chooses the proxy of a URL, with its decoded credentials, for a client other than PHP's stream wrappers, such as
     * curl.
     *
     * @return array{scheme: string, host: string, port: int, user: string|null, password: string}|null
     *
     * @throws RuntimeException When the proxy variable does not hold a valid proxy URL
     */
    public static function of(string $url): ?array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $variable = $scheme . '_proxy';
        $proxy = trim((string) getenv($variable));

        if ('' === $proxy) {
            $variable = strtoupper($variable);
            $proxy = trim((string) getenv($variable));
        }

        if ('' === $proxy || '' === $host || self::bypasses($host)) {
            return null;
        }

        $parts = parse_url(str_contains($proxy, '://') ? $proxy : '//' . $proxy);
        $proxyScheme = false === $parts ? '' : strtolower($parts['scheme'] ?? 'http');

        if (!isset($parts['host']) || ('http' !== $proxyScheme && 'https' !== $proxyScheme)) {
            throw new RuntimeException(sprintf('The %s environment variable is not a valid proxy URL.', $variable));
        }

        return [
            'scheme'   => $proxyScheme,
            'host'     => $parts['host'],
            'port'     => $parts['port'] ?? ('https' === $proxyScheme ? 443 : 80),
            'user'     => isset($parts['user']) ? rawurldecode($parts['user']) : null,
            'password' => rawurldecode($parts['pass'] ?? ''),
        ];
    }

    /**
     * Names the proxy of a URL for a message about a server that cannot be reached, whose cause may be the proxy.
     *
     * @return string A phrase such as " through the proxy proxy.example:3128", which never holds the proxy's
     *                credentials, or an empty string when the URL has no proxy
     *
     * @throws RuntimeException When the proxy variable does not hold a valid proxy URL
     */
    public static function through(string $url): string
    {
        $proxy = self::options($url)['proxy'] ?? null;

        return is_string($proxy) ? ' through the proxy ' . explode('://', $proxy, 2)[1] : '';
    }

    private static function bypasses(string $host): bool
    {
        $patterns = (string) (getenv('no_proxy') ?: getenv('NO_PROXY'));

        foreach (explode(',', $patterns) as $pattern) {
            $pattern = strtolower(ltrim(trim($pattern), '.'));

            if ('*' === $pattern || ('' !== $pattern && ($host === $pattern || str_ends_with($host, '.' . $pattern)))) {
                return true;
            }
        }

        return false;
    }
}
