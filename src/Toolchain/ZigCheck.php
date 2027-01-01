<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function strtok;
use function trim;

/**
 * Checks that an installed Zig is the pinned release: it runs as a process of its own with an argument list, so that
 * the check needs no shell, and reports the version.
 *
 * @internal
 */
final class ZigCheck
{
    /** Seconds that Zig has to report its version */
    private const int TIMEOUT = 60;

    /**
     * Whether the Zig reports the version.
     */
    public static function passes(Zig $zig, string $version): bool
    {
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
