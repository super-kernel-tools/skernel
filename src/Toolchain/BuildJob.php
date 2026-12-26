<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;

use function fclose;
use function flock;
use function fopen;
use function fstat;
use function stat;
use function uniqid;
use function unlink;

use const LOCK_EX;
use const LOCK_NB;

/**
 * The directory below `work/` in which a build runs, named after what it builds.
 *
 * A build records the paths of its job in its objects, so every build of the same runtime runs in the same directory
 * and a rebuild of the same set of parts is identical. A lock beside the directory keeps the name for one build at a
 * time: a build that finds it taken by another SKERNEL runs in a directory of its own name instead. A job that failed
 * stays for inspection until the next build of its runtime.
 *
 * @internal
 */
final class BuildJob
{
    public readonly string $directory;

    /** @var resource|null The lock that keeps the name while the build runs */
    private $lock = null;

    /**
     * @param string $work The directory of the jobs
     * @param string $name What the job builds, such as runtime-8.4.27-<key>
     *
     * @throws RuntimeException When the job directory cannot be removed from an earlier failure or be created
     */
    public function __construct(string $work, string $name)
    {
        Directory::create($work);
        $directory = $work . '/' . $name;
        $lock = @fopen($directory . '.lock', 'c');

        // The lock counts only while its file is still the one at the path: a build that finished removed the file
        // before releasing it, and another one may have created the next.
        if (
            false !== $lock
            && flock($lock, LOCK_EX | LOCK_NB)
            && false !== ($held = fstat($lock))
            && false !== ($current = @stat($directory . '.lock'))
            && $held['dev'] === $current['dev']
            && $held['ino'] === $current['ino']
        ) {
            $this->lock = $lock;
            Directory::remove($directory);
        } else {
            if (false !== $lock) {
                fclose($lock);
            }

            $directory = $work . '/' . uniqid($name . '-', true);
        }

        Directory::create($directory);
        $this->directory = $directory;
    }

    /** Releases the name, leaving the directory of a build that did not finish for inspection */
    public function __destruct()
    {
        if (null !== $this->lock) {
            fclose($this->lock);
        }
    }

    /**
     * Removes the job after its build succeeded, and then the lock file before the lock is released, so that no other
     * build takes the name while this one still uses the directory.
     *
     * @throws RuntimeException When an entry of the job cannot be removed
     */
    public function remove(): void
    {
        Directory::remove($this->directory);

        if (null !== $this->lock) {
            @unlink($this->directory . '.lock');
            fclose($this->lock);
            $this->lock = null;
        }
    }
}
