<?php

declare(strict_types=1);

namespace Src\Toolchain;

use function array_any;
use function dirname;
use function escapeshellarg;
use function exec;
use function is_file;

/**
 * Checks that an installed Zig is the pinned release and holds every file that static-php-cli requires of it.
 *
 * @internal
 */
final class ZigCheck
{
    /** @var list<string> The files static-php-cli requires of an installed Zig, beside its executable */
    private const array FILES = [
        'zig',
        'zig-cc',
        'zig-c++',
        'zig-ar',
        'zig-ld.lld',
        'zig-ranlib',
        'zig-objcopy',
    ];

    /**
     * Whether static-php-cli finds the Zig installed and the Zig reports the version.
     */
    public static function passes(Zig $zig, string $version): bool
    {
        $directory = dirname($zig->executable);

        if (array_any(self::FILES, static fn(string $file): bool => !is_file($directory . '/' . $file))) {
            return false;
        }

        exec(escapeshellarg($zig->executable) . ' version 2>/dev/null', $output, $status);

        return 0 === $status && $version === ($output[0] ?? null);
    }
}
