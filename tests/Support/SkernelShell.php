<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use Src\Process\Skernel;

use function array_map;
use function implode;

/**
 * Writes the command that starts SKERNEL, as its steps start it, for the shell line of a test that runs SKERNEL as a
 * program; from source that is PHP with SKERNEL's generated source entry.
 */
final class SkernelShell
{
    public static function line(Skernel $skernel): string
    {
        return implode(' ', array_map(escapeshellarg(...), $skernel->command));
    }
}
