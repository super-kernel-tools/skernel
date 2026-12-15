<?php

declare(strict_types=1);

namespace Src\Process;

use Phar;

use function dirname;
use function realpath;

use const PHP_BINARY;

/**
 * The command that starts the running SKERNEL again, as a standalone binary, a PHAR, or from source.
 *
 * @internal
 */
final class Skernel
{
    /** @return non-empty-list<string> */
    public static function command(): array
    {
        $phar = Phar::running(false);

        if ('' === $phar) {
            return [
                PHP_BINARY,
                dirname(__DIR__, 2) . '/bin/bootstrap.php',
            ];
        }

        // A standalone binary is its own PHP: the micro runtime runs the PHAR that it carries.
        if ('' === PHP_BINARY || realpath(PHP_BINARY) === realpath($phar)) {
            return [
                $phar,
            ];
        }

        return [
            PHP_BINARY,
            $phar,
        ];
    }
}
