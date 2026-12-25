<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function array_slice;
use function count;
use function implode;
use function preg_split;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function trim;

use const PHP_OS_FAMILY;

/**
 * Reads the global symbols that object files and static libraries define and leave undefined, with the system's nm.
 *
 * nm comes with the C compiler that a build from source needs: binutils on Linux, the command line tools on a Mac.
 *
 * @internal
 */
final class Symbols
{
    /** Files that one call of nm reads, few enough for the command line of every platform */
    private const int BATCH = 256;

    /**
     * @param list<string> $files
     * @param bool         $defined Whether to read the symbols that the files define, or those that they leave
     *                              undefined
     *
     * @return array<string, true> The global symbols
     *
     * @throws RuntimeException When nm cannot read a file
     */
    public static function read(array $files, bool $defined): array
    {
        $options = match (true) {
            !$defined => [
                '-u',
            ],
            'Darwin' === PHP_OS_FAMILY => [
                '-g',
                '-U',
            ],
            default => [
                '-g',
                '--defined-only',
            ],
        };
        $symbols = [];

        for ($offset = 0; $offset < count($files); $offset += self::BATCH) {
            $batch = array_slice($files, $offset, self::BATCH);
            $process = new Process([
                'nm',
                ...$options,
                ...$batch,
            ], null, null, null, null);
            $process->run();

            if (!$process->isSuccessful()) {
                throw new RuntimeException(sprintf(
                    'nm could not read %s: %s',
                    implode(', ', array_slice($batch, 0, 3)),
                    trim($process->getErrorOutput()),
                ));
            }

            foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
                $words = preg_split('/\s+/', trim($line)) ?: [];

                // A line that names a file or an archive member ends with a colon; an empty line separates them.
                if ('' === trim($line) || str_ends_with(rtrim($line), ':') || ($defined && 3 > count($words))) {
                    continue;
                }

                $symbols[$words[count($words) - 1]] = true;
            }
        }

        return $symbols;
    }
}
