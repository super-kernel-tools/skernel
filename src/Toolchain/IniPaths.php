<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function array_filter;
use function implode;
use function is_array;
use function json_decode;
use function sprintf;

/**
 * Checks that a built PHP reads no php.ini and scans no directory for one, wherever it runs.
 *
 * @internal
 */
final class IniPaths
{
    /**
     * @throws RuntimeException When the PHP cannot report the paths it was built with, or it has one
     */
    public static function assertNone(string $php): void
    {
        $process = new Process([
            $php,
            '-n',
            '-r',
            'echo json_encode([PHP_CONFIG_FILE_PATH, PHP_CONFIG_FILE_SCAN_DIR]);',
        ]);
        $process->run();
        $paths = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;

        if (!is_array($paths)) {
            throw new RuntimeException(sprintf('Unable to read the configuration paths of %s.', $php));
        }

        if ([
            '',
            '',
        ] !== $paths) {
            throw new RuntimeException(sprintf(
                'static-php-cli built a PHP that reads its configuration from %s, where a managed PHP reads none.',
                implode(' and ', array_filter($paths)),
            ));
        }
    }
}
