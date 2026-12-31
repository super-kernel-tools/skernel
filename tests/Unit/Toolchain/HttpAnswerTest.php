<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\HttpAnswer;

final class HttpAnswerTest extends TestCase
{
    public function testReadsNoAnswerWithoutAStatusLine(): void
    {
        self::assertNull(HttpAnswer::from([], 'https://api.github.com/x'));
    }

    public function testReadsTheStatusAndTheHeadersByLowercaseName(): void
    {
        $answer = HttpAnswer::from([
            "HTTP/2 403\r\n",
            "X-RateLimit-Remaining: 0\r\n",
            "Vary: Accept\r\n",
            "vary: Accept-Encoding\r\n",
            "\r\n",
        ], 'https://api.github.com/x');

        self::assertNotNull($answer);
        self::assertSame(403, $answer->status);
        self::assertSame('api.github.com', $answer->host);
        self::assertSame('0', $answer->header('x-ratelimit-remaining'));
        self::assertSame('0', $answer->header('X-RATELIMIT-REMAINING'));
        self::assertSame('Accept, Accept-Encoding', $answer->header('vary'));
        self::assertNull($answer->header('retry-after'));
    }

    public function testKeepsOnlyTheHeadersOfTheLastAnswerAndTheHostThatSentIt(): void
    {
        $answer = HttpAnswer::from([
            'HTTP/1.1 302 Found',
            'Location: https://objects.example/asset',
            'Retry-After: 5',
            'HTTP/1.1 301 Moved Permanently',
            'Location: /other',
            'HTTP/1.1 429 Too Many Requests',
            'X-Served-By: objects',
        ], 'https://github.com/release');

        self::assertNotNull($answer);
        self::assertSame(429, $answer->status);
        self::assertSame('objects.example', $answer->host);
        self::assertSame('objects', $answer->header('x-served-by'));
        self::assertNull($answer->header('retry-after'));
        self::assertNull($answer->header('location'));
    }

    public function testKeepsTheHostOfARedirectThatWasNotFollowed(): void
    {
        $answer = HttpAnswer::from([
            'HTTP/1.1 302 Found',
            'Location: https://objects.example/asset',
        ], 'https://github.com/release');

        self::assertNotNull($answer);
        self::assertSame(302, $answer->status);
        self::assertSame('github.com', $answer->host);
    }
}
