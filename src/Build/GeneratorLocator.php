<?php

declare(strict_types=1);

namespace Src\Build;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Src\Filesystem\Directory;
use Src\Process\EntryScript;
use Src\Toolchain\Home;
use Symfony\Component\Console\Exception\RuntimeException;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_file;
use function ksort;
use function rename;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function uniqid;
use function var_export;

use const SORT_STRING;

/**
 * Locates the entry of the generator that a project's child process runs: generated code beside SKERNEL's own
 * `src/Generator/` from source, or a copy extracted to the SKERNEL home from a PHAR, because another process cannot
 * read a standalone binary's PHAR.
 *
 * @internal
 */
final readonly class GeneratorLocator
{
    /**
     * The child process's entry, generated like every other entry of SKERNEL's; `%s` is the PHP expression of the
     * directory that holds the generator's classes. It loads every generator class from there before the project's
     * autoloader could offer another copy of them, so a target that is itself SKERNEL cannot substitute its own.
     */
    private const string ENTRY = <<<'PHP'
        <?php

        declare(strict_types=1);

        $directory = %s;

        spl_autoload_register(static function (string $class) use ($directory): void {
            if (str_starts_with($class, 'SKERNEL\\Generator\\')) {
                require $directory . '/' . str_replace('\\', '/', substr($class, 18)) . '.php';
            }
        }, true, true);

        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            ) as $file
        ) {
            $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
            class_exists('SKERNEL\\Generator\\' . str_replace('/', '\\', $relative));
        }

        exit(SKERNEL\Generator\Entry\ChildProcess::run($argv));

        PHP;

    public function __construct(private Home $home)
    {
    }

    /**
     * From source, the entry is written to a temporary file that the caller removes once the child has ended; from a
     * PHAR, it is the `generate.php` of the extracted copy, which stays.
     *
     * @throws RuntimeException When the entry cannot be written, or the generator cannot be extracted from the PHAR
     */
    public function entry(): EntryScript
    {
        $source = dirname(__DIR__) . '/Generator';

        if (str_starts_with($source, 'phar://')) {
            return new EntryScript($this->extract($source) . '/generate.php');
        }

        return EntryScript::write(sprintf(self::ENTRY, var_export($source, true)));
    }

    /**
     * Copies the generator's classes to `src/` of `generator/<sha256>/` below the SKERNEL home, beside the entry
     * `generate.php` written for that directory, assembled in a job below `work/` and published by atomic rename. The
     * digest covers the paths and contents of the classes and of the entry, and a copy with the same digest is reused.
     *
     * @return string The extracted directory
     *
     * @throws RuntimeException When the generator cannot be read, or the copy cannot be written or published
     */
    public function extract(string $source): string
    {
        $files = [
            'generate.php' => sprintf(self::ENTRY, "__DIR__ . '/src'"),
        ];

        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        ) as $entry) {
            if ($entry->isFile()) {
                $contents = file_get_contents($entry->getPathname());

                if (false === $contents) {
                    throw new RuntimeException(sprintf('Unable to read %s.', $entry->getPathname()));
                }

                $files['src/' . substr($entry->getPathname(), strlen($source) + 1)] = $contents;
            }
        }

        ksort($files, SORT_STRING);
        $context = hash_init('sha256');

        foreach ($files as $path => $contents) {
            hash_update($context, $path . "\0" . strlen($contents) . "\0" . $contents);
        }

        $home = $this->home->directory();
        $directory = $home . '/generator/' . hash_final($context);

        if (is_file($directory . '/generate.php')) {
            return $directory;
        }

        $job = $home . '/work/' . uniqid('generator-', true);

        try {
            foreach ($files as $path => $contents) {
                Directory::create(dirname($job . '/' . $path));

                if (false === file_put_contents($job . '/' . $path, $contents)) {
                    throw new RuntimeException(sprintf('Unable to write %s/%s.', $job, $path));
                }
            }

            Directory::create(dirname($directory));

            if (!@rename($job, $directory) && !is_file($directory . '/generate.php')) {
                throw new RuntimeException(sprintf('Unable to publish the generator to %s.', $directory));
            }
        } finally {
            Directory::remove($job);
        }

        return $directory;
    }
}
