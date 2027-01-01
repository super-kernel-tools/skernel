<?php

declare(strict_types=1);

namespace Src\Package;

use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Src\Filesystem\Directory;
use Src\Process\AnsiOption;
use Src\Process\Exception\StoppedException;
use Src\Process\ProcessRunner;
use Src\Toolchain\TrustedCertificates;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

use function count;
use function glob;
use function in_array;
use function rmdir;
use function sprintf;
use function strlen;
use function substr;
use function unlink;

/**
 * Keeps of a packaged copy only the files that `composer archive` puts into the project's archive, so that the root
 * `.gitattributes`' `export-ignore`, with its macros, and `composer.json`'s `archive.exclude` select them exactly as
 * Composer does.
 *
 * Composer writes the archive outside the copy, and its entries decide which copied files stay, so that they keep their
 * contents and modes. `composer.json` and `composer.lock` stay even when the archive leaves them out, because the
 * installation and the stamp's lock check need them.
 *
 * @internal
 */
final class ArchiveSelection
{
    /** The files that stay in the copy whatever the archive holds */
    private const array KEPT = [
        'composer.json',
        'composer.lock',
    ];

    /**
     * @param string                 $directory        The packaged copy
     * @param string                 $archiveDirectory A directory outside the copy that it creates for Composer's
     *                                                 archive alone
     * @param non-empty-list<string> $composer         The command that runs Composer
     *
     * @return int The exit status of Composer, whose output is written only when it fails
     *
     * @throws RuntimeException When the directory cannot be created, Composer cannot be started, its one archive cannot
     *                          be read, or a file cannot be removed
     * @throws StoppedException When SIGINT or SIGTERM stopped Composer
     */
    public static function apply(
        string          $directory,
        string          $archiveDirectory,
        array           $composer,
        OutputInterface $output,
    ): int
    {
        Directory::create($archiveDirectory);
        $written = '';
        $environment = TrustedCertificates::resolve()->environment();
        // The archive keeps Composer's own name: a name given with --file would join the excludes, unanchored, where a
        // developer's own composer archive excludes only its default names. Plugins load as for the installation, but
        // the project's archive scripts do not run: packaging only reads which files the archive holds.
        $status = ProcessRunner::wait(new Process([
            ...$composer,
            'archive',
            '--format=tar',
            '--dir=' . $archiveDirectory,
            '--no-scripts',
            '--no-interaction',
            AnsiOption::matching($output),
        ], $directory, $environment, null, null), static function (string $type, string $buffer) use (&$written): void {
            $written .= $buffer;
        }, sprintf('the Composer binary %s', $composer[0]));

        if (0 !== $status) {
            $output->write($written, false, OutputInterface::OUTPUT_RAW);

            return $status;
        }

        $archives = glob($archiveDirectory . '/*') ?: [];

        if (1 !== count($archives)) {
            throw new RuntimeException(sprintf('Unable to read %s.', $archiveDirectory));
        }

        $archive = $archives[0];
        $prefix = 'phar://' . $archive . '/';
        $selected = [];

        try {
            /** @var SplFileInfo $entry */
            foreach (new RecursiveIteratorIterator(
                new PharData($archive),
                RecursiveIteratorIterator::SELF_FIRST,
            ) as $entry) {
                $selected[substr($entry->getPathname(), strlen($prefix))] = true;
            }
        } catch (UnexpectedValueException $exception) {
            throw new RuntimeException(sprintf('Unable to read %s.', $archive), 0, $exception);
        }

        // Children come before their directory, so a directory that the archive leaves out is removed once it is empty;
        // one that holds a kept file stays.
        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $path = substr($entry->getPathname(), strlen($directory) + 1);

            if (isset($selected[$path]) || in_array($path, self::KEPT, true)) {
                continue;
            }

            if (!$entry->isDir()) {
                if (!@unlink($entry->getPathname())) {
                    throw new RuntimeException(sprintf('Unable to remove %s.', $entry->getPathname()));
                }
            } elseif (!new FilesystemIterator($entry->getPathname())->valid() && !@rmdir($entry->getPathname())) {
                throw new RuntimeException(sprintf('Unable to remove %s.', $entry->getPathname()));
            }
        }

        return 0;
    }
}
