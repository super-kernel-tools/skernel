<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use PharData;
use Src\Filesystem\Directory;
use Src\Toolchain\Download;
use Src\Toolchain\Exception\DownloadNotFoundException;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_all;
use function array_column;
use function array_diff;
use function array_diff_key;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function chmod;
use function copy;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function hash;
use function hash_file;
use function implode;
use function is_array;
use function is_file;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function link;
use function preg_match;
use function rename;
use function sprintf;
use function substr;
use function ucfirst;
use function uniqid;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Downloads the parts that a link lacks from the parts store, the releases of the SKERNEL parts repository, into a set
 * of this machine, from which PartsRuntime links the runtime.
 *
 * The store publishes the parts of a PHP version and recipe in the release `php-<version>-<recipe>`: for each platform
 * the index `<platform>.json`, which is the index of a set that a build kept with the archive of each group of parts,
 * and one `.tar.gz` archive for each group. The index is read whenever a runtime is missing, so the extensions and
 * versions that the store offers are its own, never a list of SKERNEL. A runtime is linked from the store only when the
 * index offers every required extension at a version that the runtime takes; otherwise it is built. Only the archives
 * of the groups that the link reads and that the set of this machine lacks are downloaded; each has to have the size
 * and the digest that the index names, and each file that it unpacks the digest of the index, before it joins the set.
 * The set is named as a build names its own, so a later runtime of its extensions links without the network.
 *
 * @internal
 */
final readonly class PartsStore
{
    /** The files that the archive of a group may hold, by their paths in the set */
    private const string FILE = '~\A(?:core|ext/[A-Za-z0-9_]+|lib|license|stubs)/[A-Za-z0-9._+-]+\z~';

    /**
     * @param string|null $releases The address that the release tags follow, which ends with a slash, or null for the
     *                              one that PartsStoreAddress gives when it is first needed
     */
    public function __construct(private Home $home, private ?string $releases = null)
    {
    }

    /**
     * @param string                $recipe   What the parts depend on besides their extensions
     * @param array<string, string> $selected The version selected for an extension, by extension
     * @param string                $sets     The directory of the sets of parts of this PHP version and recipe
     *
     * @return PartsSet|null The set of this machine that now holds every part of the link, or null when the store
     *                       publishes no parts of this PHP version and recipe for this platform, cannot be reached, or
     *                       lacks a required extension or version, after a line that says which and that PHP is built
     *                       instead
     *
     * @throws RuntimeException When SKERNEL_PARTS_STORE is not an https:// address, the index is not one that this
     *                          SKERNEL reads or is not of the requested PHP version, platform, and recipe, or a part
     *                          cannot be downloaded, has another size or digest than the index names, or cannot be
     *                          added to the set
     */
    public function fetch(
        Runtime               $runtime,
        string                $recipe,
        ExtensionRequirements $extensions,
        array                 $selected,
        string                $sets,
        OutputInterface       $output,
    ): ?PartsSet
    {
        $platform = Platform::current();
        $url = ($this->releases ?? new PartsStoreAddress()->releases())
            . 'php-' . $runtime->version . '-' . $recipe . '/' . $platform . '.json';
        $building = sprintf(
            'building PHP %s for %s with static-php-cli',
            OutputFormatter::escape($runtime->version),
            OutputFormatter::escape($platform),
        );

        try {
            $published = Download::contents($url, $output);
        } catch (DownloadNotFoundException) {
            $output->writeln(sprintf(
                '<comment>The parts store has no prebuilt parts of PHP %s for %s with the recipe %s; %s.</comment>',
                OutputFormatter::escape($runtime->version),
                OutputFormatter::escape($platform),
                OutputFormatter::escape($recipe),
                $building,
            ));

            return null;
        } catch (RuntimeException $exception) {
            $output->writeln(sprintf(
                '<comment>The parts store could not be reached: %s %s.</comment>',
                OutputFormatter::escape($exception->getMessage()),
                ucfirst($building),
            ));

            return null;
        }

        $index = json_decode($published, true);
        $archives = is_array($index) ? $index['archives'] ?? null : null;
        $set = is_array($index) ? PartsSet::of(
            $sets . '/' . substr(hash('sha256', (string) json_encode($index['extensions'] ?? null)), 0, 16),
            $index,
        ) : null;

        if (null === $set || !is_array($archives) || !array_all($archives, self::archive(...))) {
            throw new RuntimeException(sprintf('%s is not an index of parts that this SKERNEL reads.', $url));
        }

        if (
            $runtime->version !== $set->index['php']
            || $platform !== $set->index['platform']
            || $recipe !== ($set->index['recipe'] ?? null)
        ) {
            throw new RuntimeException(sprintf(
                '%s names the parts of another PHP version, platform, or recipe than PHP %s for %s with the recipe %s.',
                $url,
                $runtime->version,
                $platform,
                $recipe,
            ));
        }

        $missing = array_values(array_diff($extensions->names, array_keys($set->extensions())));

        if ([] !== $missing) {
            $output->writeln(sprintf(
                '<comment>The parts store offers no prebuilt parts of %s for PHP %s on %s; %s.</comment>',
                OutputFormatter::escape(implode(', ', $missing)),
                OutputFormatter::escape($runtime->version),
                OutputFormatter::escape($platform),
                $building,
            ));

            return null;
        }

        $rejected = [];

        foreach ($set->rejected($extensions, $selected) as $name => $version) {
            $rejected[] = sprintf(
                '%s %s, where the project takes %s',
                $name,
                $version ?? 'without a version',
                $selected[$name] ?? $extensions->describe($name),
            );
        }

        if ([] !== $rejected) {
            $output->writeln(sprintf(
                '<comment>The prebuilt parts of PHP %s for %s have %s; %s.</comment>',
                OutputFormatter::escape($runtime->version),
                OutputFormatter::escape($platform),
                OutputFormatter::escape(implode('; ', $rejected)),
                $building,
            ));

            return null;
        }

        $this->complete($set, $archives, $extensions, $url, $output);

        return $set;
    }

    /**
     * Downloads the archives of the groups of the link that the set lacks, checks them, adds their files to the set,
     * and writes the index into it.
     *
     * @param array<string, array{name: string, sha256: string, size: int, files: array<string, string>}> $archives
     *
     * @throws RuntimeException When the index names no archive of a group or another digest of a part than its
     *                          archive, or a part cannot be downloaded, checked, or added to the set
     */
    private function complete(
        PartsSet              $set,
        array                 $archives,
        ExtensionRequirements $extensions,
        string                $url,
        OutputInterface       $output,
    ): void
    {
        $lacking = [];
        // The licenses of the parts belong to the set, as they belong to one that a build kept.
        $groups = [
            ...$set->groups($extensions->names),
            ...isset($archives['license']) ? [
                'license',
            ] : [],
        ];

        foreach ($groups as $group) {
            $archive = $archives[$group] ?? throw new RuntimeException(
                sprintf('%s names no archive of the parts %s.', $url, $group),
            );

            foreach ('license' === $group ? [] : $set->files($group) as $file) {
                if (($set->index['sha256'][$file] ?? null) !== ($archive['files'][$file] ?? false)) {
                    throw new RuntimeException(sprintf('%s names two digests of the part %s.', $url, $file));
                }
            }

            foreach ($archive['files'] as $file => $sha256) {
                $path = $set->directory . '/' . $file;

                if (!is_file($path) || hash_file('sha256', $path) !== $sha256) {
                    $lacking[$group] = $archive;

                    break;
                }
            }
        }

        if ([] !== $lacking) {
            $this->download($set, $lacking, $url, $output);
        }

        $encoded = json_encode($set->index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (false === $encoded) {
            throw new RuntimeException(sprintf('Unable to write the index of %s.', $url));
        }

        $index = $set->directory . '/index.json';

        // Another SKERNEL may read the index meanwhile, so it is replaced by a rename.
        if (!is_file($index) || $encoded . "\n" !== file_get_contents($index)) {
            $temporary = $set->directory . '/.index-' . uniqid('', true) . '.json';

            if (false === file_put_contents($temporary, $encoded . "\n") || !@rename($temporary, $index)) {
                @unlink($temporary);

                throw new RuntimeException(sprintf('Unable to write %s/index.json.', $set->directory));
            }
        }
    }

    /**
     * Adds the files of the groups that the set lacks: those of a group whose every file another set of this machine
     * holds with the index's digest come over from there, and the archives of the other groups are downloaded.
     *
     * Every file is staged in a job and checked against the index's digest before it is renamed into the set. A file
     * comes over as a hard link, or as a copy where a link fails, and a set's files are never rewritten in place, so
     * a set stays whole when the set that it took files from is removed.
     *
     * @param array<string, array{name: string, sha256: string, size: int, files: array<string, string>}> $lacking
     *
     * @throws RuntimeException When a part cannot be downloaded, checked, or added to the set
     */
    private function download(PartsSet $set, array $lacking, string $url, OutputInterface $output): void
    {
        $job = $this->home->directory() . '/work/' . uniqid('parts-download-', true);
        $base = dirname($url) . '/';
        // The other sets of this platform count, whatever their PHP version and recipe: a digest names one content.
        $held = [];

        foreach (glob(dirname($set->directory, 3) . '/php-*/*/*/index.json') ?: [] as $index) {
            $other = PartsSet::read(dirname($index));

            if (null === $other || $other->directory === $set->directory) {
                continue;
            }

            // A set filled from the store names its licenses only among the files of its archives.
            $named = $other->index['sha256'];

            foreach (is_array($other->index['archives'] ?? null) ? $other->index['archives'] : [] as $archive) {
                $named += is_array($archive['files'] ?? null) ? $archive['files'] : [];
            }

            foreach ($named as $file => $sha256) {
                if (
                    is_string($file)
                    && is_string($sha256)
                    && !isset($held[$sha256])
                    && 1 === preg_match(self::FILE, $file)
                    && is_file($other->directory . '/' . $file)
                ) {
                    $held[$sha256] = $other->directory . '/' . $file;
                }
            }
        }

        Directory::create($job . '/unpacked');

        try {
            $taken = [];

            foreach ($lacking as $group => $archive) {
                if (!array_all($archive['files'], static fn(string $sha256): bool => isset($held[$sha256]))) {
                    continue;
                }

                $staged = [];

                foreach ($archive['files'] as $file => $sha256) {
                    $path = $job . '/unpacked/' . $file;
                    $staged[] = $path;
                    Directory::create(dirname($path));
                    // A copy gets the mode of a part; a link keeps the mode of the inode that the other set shares.
                    $added = @link($held[$sha256], $path) || (@copy($held[$sha256], $path) && chmod($path, 0o644));

                    if (!$added || hash_file('sha256', $path) !== $sha256) {
                        // The group is downloaded instead. Its staged files go first, so that unpacking its archive
                        // can never write into a file that another set shares.
                        array_map(static fn(string $path): bool => @unlink($path), $staged);

                        continue 2;
                    }
                }

                $taken[$group] = $archive;
            }

            if ([] !== $taken) {
                $output->writeln(sprintf(
                    'Taking %d prebuilt %s of PHP %s for %s (%.1f MB) from the other sets of parts on this machine.',
                    count($taken),
                    1 === count($taken) ? 'part' : 'parts',
                    $set->index['php'],
                    $set->index['platform'],
                    array_sum(array_column($taken, 'size')) / 1e6,
                ), OutputInterface::OUTPUT_RAW);
            }

            $files = [];
            $size = 0;

            foreach (array_diff_key($lacking, $taken) as $archive) {
                $files[] = [
                    'url'    => $base . $archive['name'],
                    'target' => $job . '/' . $archive['name'],
                    'sha256' => $archive['sha256'],
                    'size'   => $archive['size'],
                ];
                $size += $archive['size'];
            }

            if ([] !== $files) {
                Download::files($files, sprintf(
                    '%d prebuilt %s of PHP %s for %s (%.1f MB)',
                    count($files),
                    1 === count($files) ? 'part' : 'parts',
                    $set->index['php'],
                    $set->index['platform'],
                    $size / 1e6,
                ), $output);
            }

            foreach (array_diff_key($lacking, $taken) as $group => $archive) {
                $this->unpack($job . '/' . $archive['name'], $job . '/unpacked', $group, $archive['files']);
            }

            foreach ($lacking as $archive) {
                foreach (array_keys($archive['files']) as $file) {
                    Directory::create(dirname($set->directory . '/' . $file));

                    if (!@rename($job . '/unpacked/' . $file, $set->directory . '/' . $file)) {
                        throw new RuntimeException(
                            sprintf('Unable to add the part %s to %s.', $file, $set->directory),
                        );
                    }
                }
            }
        } finally {
            Directory::remove($job);
        }
    }

    /**
     * Unpacks the files that the index names of an archive and checks each against its digest.
     *
     * @param array<string, string> $files The digest of each file of the archive, by its path in the set
     *
     * @throws RuntimeException When the archive cannot be unpacked or a file does not match its digest
     */
    private function unpack(string $archive, string $directory, string $group, array $files): void
    {
        try {
            new PharData($archive)->extractTo($directory, array_keys($files), true);
        } catch (Throwable $throwable) {
            throw new RuntimeException(
                sprintf('Unable to unpack the parts %s from %s.', $group, $archive),
                0,
                $throwable,
            );
        }

        foreach ($files as $file => $sha256) {
            $path = $directory . '/' . $file;

            if (!is_file($path) || hash_file('sha256', $path) !== $sha256 || !chmod($path, 0o644)) {
                throw new RuntimeException(sprintf(
                    'The part %s from %s does not match the digest of the index.',
                    $file,
                    $archive,
                ));
            }
        }
    }

    /** Whether an entry of the index's archives names an archive, its digest and size, and the digest of each file */
    private static function archive(mixed $archive): bool
    {
        return is_array($archive)
            && is_string($archive['name'] ?? null)
            && 1 === preg_match('~\A[A-Za-z0-9][A-Za-z0-9._-]*\.tar\.gz\z~', $archive['name'])
            && is_string($archive['sha256'] ?? null)
            && 1 === preg_match('~\A[0-9a-f]{64}\z~', $archive['sha256'])
            && is_int($archive['size'] ?? null)
            && 0 < $archive['size']
            && is_array($archive['files'] ?? null)
            && [] !== $archive['files']
            && array_all(
                $archive['files'],
                static fn(mixed $sha256, int|string $file): bool => is_string($file)
                    && 1 === preg_match(self::FILE, $file)
                    && is_string($sha256)
                    && 1 === preg_match('~\A[0-9a-f]{64}\z~', $sha256),
            );
    }
}
