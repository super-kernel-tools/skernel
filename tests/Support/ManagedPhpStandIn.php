<?php

declare(strict_types=1);

namespace Src\Tests\Support;

use PHPUnit\Framework\Assert;

use function chmod;
use function escapeshellarg;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function php_ini_loaded_file;
use function php_ini_scanned_files;
use function trim;

use const PHP_BINARY;

/**
 * Stands in for a managed PHP with the running PHP. A managed PHP has its extensions built in, while the running one
 * may load them from php.ini files, which the -n that SKERNEL passes would skip; its -c file keeps them.
 */
final class ManagedPhpStandIn
{
    public static function install(string $runtimeDirectory): void
    {
        $ini = '';

        foreach ([
            php_ini_loaded_file(),
            ...explode(',', (string) php_ini_scanned_files()),
        ] as $file) {
            $file = trim((string) $file);

            if ('' !== $file) {
                $ini .= file_get_contents($file) . "\n";
            }
        }

        $configuration = $runtimeDirectory . '/stand-in.ini';
        $script = 'exec ' . escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg($configuration) . ' "$@"';
        Assert::assertNotFalse(file_put_contents($configuration, $ini));
        Assert::assertNotFalse(file_put_contents($runtimeDirectory . '/php', "#!/bin/sh\n" . $script . "\n"));
        Assert::assertTrue(chmod($runtimeDirectory . '/php', 0o755));
    }
}
