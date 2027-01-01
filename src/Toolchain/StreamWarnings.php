<?php

declare(strict_types=1);

namespace Src\Toolchain;

use function restore_error_handler;
use function set_error_handler;
use function str_contains;

/**
 * Runs an operation on PHP's stream wrappers with their warnings kept off the console, and tells whether one of them
 * reported a certificate that the trusted CA certificates do not verify, which the wrappers' result alone does not.
 *
 * @internal
 */
final class StreamWarnings
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return array{T, bool} What the operation returned, and whether a certificate failed its verification
     */
    public static function watch(callable $operation): array
    {
        $untrusted = false;
        set_error_handler(static function (int $level, string $message) use (&$untrusted): bool {
            $untrusted = $untrusted || str_contains($message, 'certificate verify failed');

            return true;
        });

        try {
            return [
                $operation(),
                $untrusted,
            ];
        } finally {
            restore_error_handler();
        }
    }
}
