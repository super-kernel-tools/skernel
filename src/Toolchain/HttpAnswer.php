<?php

declare(strict_types=1);

namespace Src\Toolchain;

use function explode;
use function implode;
use function parse_url;
use function preg_match;
use function str_contains;
use function strtolower;
use function trim;

use const PHP_URL_HOST;

/**
 * The last answer that a download received: its status, the host that sent it after any redirects, and its headers.
 *
 * @internal
 */
final readonly class HttpAnswer
{
    /** @param array<lowercase-string, string> $headers The headers of the answer, by lowercase name */
    private function __construct(public int $status, public string $host, private array $headers)
    {
    }

    /**
     * Reads the header lines of every response that a request followed, in order, as PHP's http wrapper and curl give
     * them, with or without line endings.
     *
     * @param list<string> $lines
     *
     * @return self|null The last answer, or null when no response arrived
     */
    public static function from(array $lines, string $url): ?self
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $location = null;
        $status = null;
        $headers = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if (1 === preg_match('~\AHTTP/\S+\s+(\d{3})~', $line, $match)) {
                if (null !== $location) {
                    // A location without a host stays on the host that sent it.
                    $host = (string) (parse_url($location, PHP_URL_HOST) ?? $host);
                }

                $status = (int) $match[1];
                $headers = [];
                $location = null;
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                $value = trim($value);
                $headers[$name] = isset($headers[$name]) ? implode(', ', [
                    $headers[$name],
                    $value,
                ]) : $value;

                if ('location' === $name) {
                    $location = $value;
                }
            }
        }

        return null === $status ? null : new self($status, $host, $headers);
    }

    /** The value of a header of the answer, or null when the answer has none */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
