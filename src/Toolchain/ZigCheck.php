<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function array_any;
use function dirname;
use function is_file;
use function strtok;
use function trim;

/**
 * Checks that an installed Zig is the pinned release and holds every file that static-php-cli requires of it.
 *
 * Zig runs as a process of its own with an argument list, so that the check needs no shell.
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

    /** Seconds that Zig has to report its version */
    private const int TIMEOUT = 60;

    /**
     * Whether static-php-cli finds the Zig installed and the Zig reports the version.
     */
    public static function passes(Zig $zig, string $version): bool
    {
        $directory = dirname($zig->executable);

        if (array_any(self::FILES, static fn(string $file): bool => !is_file($directory . '/' . $file))) {
            return false;
        }

        $process = new Process([
            $zig->executable,
            'version',
        ], null, null, null, self::TIMEOUT);

        try {
            $process->run();
        } catch (ExceptionInterface) {
            return false;
        }

        return $process->isSuccessful() && $version === trim((string) strtok($process->getOutput(), "\n"));
    }
}
