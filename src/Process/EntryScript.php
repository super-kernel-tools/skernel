<?php

declare(strict_types=1);

namespace Src\Process;

use Symfony\Component\Console\Exception\RuntimeException;

use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The PHP script that a process of SKERNEL's starts with: a file that SKERNEL keeps, or generated code in a temporary
 * file that the starter removes once the process has ended.
 *
 * @internal
 */
final readonly class EntryScript
{
    public function __construct(public string $path, private bool $temporary = false)
    {
    }

    /**
     * Writes generated code to a temporary file, which remove() deletes.
     *
     * @throws RuntimeException When the temporary file cannot be created or written
     */
    public static function write(string $code): self
    {
        $path = tempnam(sys_get_temp_dir(), 'skernel-');

        if (false === $path) {
            throw new RuntimeException('Unable to create a temporary PHP script.');
        }

        if (false === file_put_contents($path, $code)) {
            @unlink($path);

            throw new RuntimeException(sprintf('Unable to write the temporary PHP script %s.', $path));
        }

        return new self($path, true);
    }

    /** Deletes a temporary script once the process that it started has ended; a kept file stays */
    public function remove(): void
    {
        if ($this->temporary) {
            @unlink($this->path);
        }
    }
}
