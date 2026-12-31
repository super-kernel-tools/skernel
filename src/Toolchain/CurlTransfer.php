<?php

declare(strict_types=1);

namespace Src\Toolchain;

use CurlHandle;

/**
 * The state of one file that CurlDownload downloads, which curl's callbacks and the loop of the download share.
 *
 * @internal
 */
final class CurlTransfer
{
    /** The bytes of the body written so far */
    public int $received = 0;

    /** The Content-Length of the last response, or null when it announced none */
    public ?int $length = null;

    /** Whether the headers of the last response arrived, which is not a redirect */
    public bool $answered = false;

    /** When the last header or data arrived, in seconds of hrtime() */
    public float $arrived;

    /** @var list<string> The header lines of every response so far, in order */
    public array $headers = [];

    /** Why a callback stopped the transfer, or null while it was not stopped */
    public ?string $failure = null;

    /**
     * @param array{url: string, target: string, sha256: string, size: int} $file
     * @param resource                                                      $stream The temporary file
     */
    public function __construct(
        public readonly array      $file,
        public readonly string     $temporary,
        public readonly mixed      $stream,
        public readonly CurlHandle $handle,
        float                      $now,
    )
    {
        $this->arrived = $now;
    }
}
