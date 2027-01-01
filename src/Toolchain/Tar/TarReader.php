<?php

declare(strict_types=1);

namespace Src\Toolchain\Tar;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_slice;
use function chmod;
use function count;
use function explode;
use function fclose;
use function file_exists;
use function fopen;
use function implode;
use function in_array;
use function is_dir;
use function is_link;
use function mkdir;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function symlink;
use function unlink;
use function var_export;

/**
 * Unpacks a tar stream into a directory as it reads it, in constant memory: ustar entries, with the path, link target,
 * and size of a pax extended header before them and the long name or link target of a GNU entry, and of them regular
 * files, directories, and symbolic links with their permission bits.
 *
 * It refuses what could write outside the directory: an absolute path or one with `..`, a path through a symbolic link
 * that the archive made, and a symbolic link whose target is absolute, goes up more directories than it is deep, or
 * goes up after it went down, since a link that it went down through could lead anywhere. A file, a directory, or a
 * link replaces a file or link of the same name that an earlier entry made. Any other type of entry is refused, as are
 * a header whose checksum differs and a stream that ends before the end-of-archive entry.
 *
 * @internal
 */
final class TarReader
{
    private const int BLOCK = 512;

    /** The most bytes of a pax extended header or a GNU long name, which are read whole */
    private const int RECORD_LIMIT = 1048576;

    /** @var list<string> The types of a file: ustar's, the old one of a NUL byte, and contiguous files */
    private const array FILES = [
        '0',
        "\0",
        '7',
    ];

    /**
     * @param string $target The directory, which exists, to unpack into
     * @param int    $strip  The leading directories of each path that are left out, such as the one directory that
     *                       holds everything; an entry with no more than those is passed over
     *
     * @throws RuntimeException When the stream cannot be read, ends early, grows past its limit, holds an invalid or
     *                          refused entry, or an entry cannot be written
     */
    public static function extract(TarInput $input, string $target, int $strip): void
    {
        $description = $input->stream->description;
        $end = str_repeat("\0", self::BLOCK);
        /** @var array<string, string> $extended The path, link target, and size that a pax entry gives the next entry */
        $extended = [];
        /** @var array<string, string> $long The name and link target that GNU entries give the next entry */
        $long = [];

        while (true) {
            $block = $input->read(self::BLOCK);

            // The first of the two blocks of zeros that end an archive; the stream's owner reads the rest.
            if ($end === $block) {
                return;
            }

            $header = TarHeader::read($block, $description);

            if (in_array($header->type, [
                'x',
                'g',
                'L',
                'K',
            ], true)) {
                if (self::RECORD_LIMIT < $header->size) {
                    throw new RuntimeException(sprintf(
                        '%s holds an extended header of more than %d bytes.',
                        $description,
                        self::RECORD_LIMIT,
                    ));
                }

                $record = substr(
                    $input->read($header->size + (self::BLOCK - $header->size % self::BLOCK) % self::BLOCK),
                    0,
                    $header->size,
                );

                if ('L' === $header->type || 'K' === $header->type) {
                    $nul = strpos($record, "\0");
                    $long['L' === $header->type ? 'path' : 'linkpath'] = false === $nul
                        ? $record
                        : substr($record, 0, $nul);

                    continue;
                }

                // A pax record is "<length> <key>=<value>\n", its length counting the whole record; a global header
                // holds nothing that SKERNEL needs.
                $offset = 0;

                while ('x' === $header->type && $offset < strlen($record)) {
                    if (
                        1 !== preg_match('/\G(\d{1,7}) ([^=]*)=/', $record, $match, 0, $offset)
                        || (int) $match[1] <= strlen($match[0])
                        || "\n" !== substr($record, $offset + (int) $match[1] - 1, 1)
                    ) {
                        throw new RuntimeException(sprintf('%s holds an invalid pax extended header.', $description));
                    }

                    $extended[$match[2]] = substr(
                        $record,
                        $offset + strlen($match[0]),
                        (int) $match[1] - strlen($match[0]) - 1,
                    );
                    $offset += (int) $match[1];
                }

                continue;
            }

            $path = $extended['path'] ?? $long['path'] ?? $header->name;
            $link = $extended['linkpath'] ?? $long['linkpath'] ?? $header->link;
            $size = $header->size;

            if (isset($extended['size'])) {
                if (1 !== preg_match('/\A\d{1,18}\z/', $extended['size'])) {
                    throw new RuntimeException(sprintf('%s holds a pax size that is not a number.', $description));
                }

                $size = (int) $extended['size'];
            }

            $extended = [];
            $long = [];
            $padding = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
            $destination = self::destination($path, $target, $strip, $description);

            if (null === $destination) {
                $input->copy($size + $padding, null, $path);

                continue;
            }

            if (in_array($header->type, self::FILES, true)) {
                if (is_link($destination) || (file_exists($destination) && !is_dir($destination))) {
                    @unlink($destination);
                }

                $file = @fopen($destination, 'xb');

                if (false === $file) {
                    throw new RuntimeException(sprintf('Unable to write %s.', $destination));
                }

                try {
                    $input->copy($size, $file, $destination);
                } finally {
                    fclose($file);
                }

                $input->copy($padding, null, $destination);

                if (!@chmod($destination, $header->mode & 0o777)) {
                    throw new RuntimeException(sprintf('Unable to change the mode of %s.', $destination));
                }
            } elseif ('5' === $header->type) {
                if (is_link($destination) || (file_exists($destination) && !is_dir($destination))) {
                    @unlink($destination);
                }

                // The owner keeps the right to write into a directory, or its later entries could not be written.
                if (
                    (!is_dir($destination) && !@mkdir($destination) && !is_dir($destination))
                    || !@chmod($destination, ($header->mode & 0o777) | 0o700)
                ) {
                    throw new RuntimeException(sprintf('Unable to create the directory %s.', $destination));
                }

                $input->copy($size + $padding, null, $destination);
            } elseif ('2' === $header->type) {
                $depth = count(explode('/', substr($destination, strlen($target) + 1))) - 1;
                $up = 0;
                $down = false;

                foreach (explode('/', $link) as $segment) {
                    if ('..' === $segment && !$down) {
                        ++$up;
                    } elseif ('..' === $segment) {
                        $up = $depth + 1;
                    } elseif ('' !== $segment && '.' !== $segment) {
                        $down = true;
                    }
                }

                if ('' === $link || str_starts_with($link, '/') || $depth < $up) {
                    throw new RuntimeException(sprintf(
                        '%s holds the symbolic link %s to %s, which leads out of the directory it is unpacked into.',
                        $description,
                        $path,
                        $link,
                    ));
                }

                if (is_link($destination) || (file_exists($destination) && !is_dir($destination))) {
                    @unlink($destination);
                }

                if (!@symlink($link, $destination)) {
                    throw new RuntimeException(sprintf('Unable to create the symbolic link %s.', $destination));
                }

                $input->copy($size + $padding, null, $destination);
            } else {
                throw new RuntimeException(sprintf(
                    '%s holds %s of the type %s, which SKERNEL does not unpack.',
                    $description,
                    $path,
                    '1' === $header->type ? 'a hard link' : var_export($header->type, true),
                ));
            }
        }
    }

    /**
     * Names where an entry goes, once its path is safe, and creates the directories it needs.
     *
     * @return string|null The entry's place in the directory, or null for an entry that the stripped directories hold
     *
     * @throws RuntimeException When the path is absolute, goes up, or passes through a symbolic link or a file, or a
     *                          directory cannot be created
     */
    private static function destination(string $path, string $target, int $strip, string $description): ?string
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment || str_contains($segment, "\0")) {
                $segments = null;

                break;
            }

            if ('' !== $segment && '.' !== $segment) {
                $segments[] = $segment;
            }
        }

        if (null === $segments || str_starts_with($path, '/')) {
            throw new RuntimeException(sprintf(
                '%s holds %s, which leads out of the directory it is unpacked into.',
                $description,
                $path,
            ));
        }

        $segments = array_slice($segments, $strip);

        if ([] === $segments) {
            return null;
        }

        $directory = $target;

        foreach (array_slice($segments, 0, -1) as $segment) {
            $directory .= '/' . $segment;

            if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
                throw new RuntimeException(sprintf(
                    '%s holds %s, which passes through %s, a symbolic link or a file that it holds.',
                    $description,
                    $path,
                    $directory,
                ));
            }

            if (!is_dir($directory) && !@mkdir($directory, 0o755) && !is_dir($directory)) {
                throw new RuntimeException(sprintf('Unable to create the directory %s.', $directory));
            }
        }

        return $target . '/' . implode('/', $segments);
    }
}
