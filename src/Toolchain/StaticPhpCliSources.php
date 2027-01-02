<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Src\Toolchain\Sources\SourceStore;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff;
use function array_values;
use function copy;
use function file_put_contents;
use function implode;
use function json_encode;
use function link;
use function sha1_file;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Gives static-php-cli 2.8.5 the sources of a build as if it had downloaded them itself, so that it downloads none of
 * them: each source that SKERNEL checked and keeps in its home, see SourceStore, is linked into the job's downloads,
 * and a lock file in static-php-cli's format names it.
 *
 * Each entry of the lock is what static-php-cli's Downloader::downloadFile() records for an archive, with the SHA-1
 * that its SourceManager compares an unpacked source with. static-php-cli unpacks an archive by the extension of its
 * name, so a link keeps the archive's name. micro, swoole, and redis unpack into PHP's sources, as static-php-cli's
 * source configuration places them. This lock file is static-php-cli's own, internal format, and this class leaves with
 * static-php-cli.
 *
 * @internal
 */
final readonly class StaticPhpCliSources
{
    /** static-php-cli's SPC_DOWNLOAD_SOURCE, with which a source is locked */
    private const int LOCK_AS_SOURCE = 1;

    /** The sources that static-php-cli 2.8.5 unpacks into PHP's sources, by source */
    private const array MOVE_PATHS = [
        'micro'  => 'php-src/sapi/micro',
        'redis'  => 'php-src/ext/redis',
        'swoole' => 'php-src/ext/swoole',
    ];

    public function __construct(private StaticPhpCli $staticPhpCli, private SourceStore $store)
    {
    }

    /**
     * Lays out the sources of a build in a job, with static-php-cli's pkg-config, and says which extensions need
     * sources that the manifest does not pin.
     *
     * @param array<string, string> $selected The PECL release of each extension that the build needs, by extension
     *
     * @return bool Whether static-php-cli has to download the sources of extensions that SKERNEL's source manifest does
     *              not pin for this platform, after a line that names those extensions
     *
     * @throws RuntimeException When a source cannot be provided, checked, or laid out, or pkg-config cannot be
     *                          installed
     */
    public function prepare(
        string                $job,
        string                $version,
        ExtensionRequirements $extensions,
        array                 $selected,
        OutputInterface       $output,
    ): bool
    {
        $sources = $this->store->fetch($version, $selected, $this->staticPhpCli->packageRoot(), $output);
        $downloads = $this->staticPhpCli->downloads($job);
        Directory::create($downloads);
        $lock = [];

        foreach ($sources as $source) {
            $path = $downloads . '/' . $source['file'];

            // A copy takes the place of a link where the job lies on another file system than the home.
            $hash = @link($source['path'], $path) || @copy($source['path'], $path) ? sha1_file($path) : false;

            if (false === $hash) {
                throw new RuntimeException(sprintf(
                    'Unable to give static-php-cli the source %s in %s.',
                    $source['file'],
                    $downloads,
                ));
            }

            $lock[$source['name']] = [
                'source_type' => 'archive',
                'filename'    => $source['file'],
                'move_path'   => self::MOVE_PATHS[$source['name']] ?? null,
                'lock_as'     => self::LOCK_AS_SOURCE,
                'hash'        => $hash,
            ];
        }

        $encoded = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (false === $encoded || false === file_put_contents($downloads . '/.lock.json', $encoded)) {
            throw new RuntimeException(sprintf('Unable to write %s/.lock.json.', $downloads));
        }

        $unpinned = array_values(array_diff(
            $extensions->names,
            $this->store->manifest->extensions[Platform::current()] ?? [],
        ));

        if ([] === $unpinned) {
            return false;
        }

        $output->writeln(sprintf(
            '<comment>static-php-cli downloads the sources of %s, which SKERNEL\'s source manifest does not '
            . 'pin.</comment>',
            OutputFormatter::escape(implode(', ', $unpinned)),
        ));

        return true;
    }
}
