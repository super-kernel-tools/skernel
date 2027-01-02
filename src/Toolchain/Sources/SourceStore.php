<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources;

use JsonException;
use Src\Filesystem\Directory;
use Src\Toolchain\DailyCache;
use Src\Toolchain\Download;
use Src\Toolchain\Exception\DownloadNotFoundException;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsStoreAddress;
use Src\Toolchain\PhpReleases;
use Src\Toolchain\Platform;
use Src\Toolchain\ReleaseIndex;
use Src\Toolchain\Sources\Exception\SourcesUnavailableException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function array_column;
use function count;
use function dirname;
use function is_executable;
use function is_file;
use function json_decode;
use function rename;
use function sprintf;
use function uniqid;

use const JSON_THROW_ON_ERROR;

/**
 * Keeps the sources of the builds of this machine in the home, each checked before it is kept, and takes those that
 * the home lacks from the parts store or the mirror that SKERNEL_PARTS_STORE names.
 *
 * The sources of the manifest come from the release `sources-<digest>` and are accepted only with the tar stream that
 * the manifest pins, which no store or mirror can change. The source of PHP comes from the append-only release
 * `sources-php-src`, or from php.net where the store lacks it, and is accepted from either only with the SHA-256 that
 * php.net's release index publishes for it. The PECL extensions come from the append-only release `sources-pecl`,
 * whose index is the only record of their digests, since PECL publishes none. The home keeps each source as
 * `sources/<digest>.tar.gz`, named by the digest it was checked against and published by rename, so a later manifest
 * or build that keeps a source downloads nothing for it. When the store cannot give the sources, the build stops.
 *
 * @internal
 */
final readonly class SourceStore
{
    /** Where php.net publishes the source archives of its releases */
    private const string DISTRIBUTIONS = 'https://www.php.net/distributions/';

    public SourceManifest $manifest;

    private DailyCache $cache;

    private PhpReleases $releases;

    /**
     * @param string|null         $store    The address that the parts store's release tags follow, which ends with a
     *                                      slash, or null for the one that PartsStoreAddress gives when it is first
     *                                      needed
     * @param SourceManifest|null $manifest The manifest, or the one that SKERNEL carries
     */
    public function __construct(private Home $home, private ?string $store = null, ?SourceManifest $manifest = null)
    {
        $this->manifest = $manifest ?? new SourceManifest();
        $this->cache = new DailyCache($home);
        $this->releases = new PhpReleases(new ReleaseIndex($this->cache));
    }

    /**
     * Lists the releases of PECL extensions that the store holds, from its index, which is cached in the home for a day
     * and read again from there when the store cannot be reached.
     *
     * @return list<array{name: string, version: string, file: string, sha256: string, size: int}>
     *
     * @throws RuntimeException When SKERNEL_PARTS_STORE is not an https:// address, or the store cannot give the index
     *                          and none is cached
     */
    public function pecl(OutputInterface $output): array
    {
        $url = ($this->store ?? new PartsStoreAddress()->releases()) . 'sources-pecl/index.json';
        $mirror = null === $this->store && new PartsStoreAddress()->mirror();
        $index = $this->cache->get('source-releases', $url, static function () use ($url, $mirror, $output): mixed {
            try {
                return json_decode(Download::contents($url, $output), true, 512, JSON_THROW_ON_ERROR);
            } catch (RuntimeException|JsonException $exception) {
                throw new SourcesUnavailableException('the extensions on PECL', $mirror, $exception);
            }
        });

        return SourceIndex::releases($index, $url);
    }

    /**
     * Provides the sources of a build of a PHP version in the home, downloading in one go those that the home lacks.
     *
     * @param array<string, string> $selected    The PECL release of each extension that the build needs, by
     *                                           extension, among those that the store holds
     * @param string|null           $packageRoot The package root of static-php-cli, into whose `bin/` the manifest's
     *                                           pkg-config for this platform is installed unless one is there, or null
     *
     * @return list<array{name: string, file: string, path: string}> Each source by its name as static-php-cli names
     *                                                               it, the file name of its archive, and where the
     *                                                               home keeps that archive
     *
     * @throws RuntimeException When SKERNEL_PARTS_STORE is not an https:// address, the store cannot give a source, a
     *                          source does not hold what the manifest pins or has another digest than php.net or the
     *                          store's index names, php.net names no digest of the source of PHP, or a source cannot
     *                          be kept in the home
     */
    public function fetch(string $version, array $selected, ?string $packageRoot, OutputInterface $output): array
    {
        $platform = Platform::current();
        $home = $this->home->directory();
        // The address is read only when the home lacks a source, as a build whose sources it keeps needs no store.
        $address = null;
        $mirror = null === $this->store && new PartsStoreAddress()->mirror();
        $what = 'PHP ' . $version;
        $sources = [];
        $pinned = [];

        foreach ($this->manifest->sources as $source) {
            $path = $home . '/sources/' . $source->tarSha256 . '.tar.gz';
            $sources[] = [
                'name' => $source->name,
                'file' => $source->file,
                'path' => $path,
            ];

            if (!is_file($path)) {
                $pinned[] = [
                    $source,
                    $path,
                ];
            }
        }

        $tool = null === $packageRoot ? null : $this->manifest->tools['pkg-config'][$platform] ?? null;

        if (null !== $tool && is_executable($packageRoot . '/bin/pkg-config')) {
            $tool = null;
        }

        // The source of PHP is checked against php.net's digest, from whichever host it comes.
        $file = 'php-' . $version . '.tar.gz';
        $sha256 = $this->releases->digest($version, $file, $output) ?? throw new RuntimeException(sprintf(
            "php.net's release index publishes no SHA-256 of %s, against which SKERNEL checks the source of PHP %s.",
            $file,
            $version,
        ));
        $path = $home . '/sources/' . $sha256 . '.tar.gz';
        $sources[] = [
            'name' => 'php-src',
            'file' => $file,
            'path' => $path,
        ];
        $versioned = [];
        $php = null;

        if (!is_file($path)) {
            $address ??= $this->store ?? new PartsStoreAddress()->releases();
            $url = $address . 'sources-php-src/index.json';
            $held = null;

            try {
                $index = json_decode(Download::contents($url, $output), true, 512, JSON_THROW_ON_ERROR);

                foreach (SourceIndex::releases($index, $url) as $release) {
                    $held = $file === $release['file'] ? $release : $held;
                }
            } catch (DownloadNotFoundException) {
                // A store without the release holds no source of PHP, which php.net then gives.
            } catch (RuntimeException|JsonException $exception) {
                throw new SourcesUnavailableException($what, $mirror, $exception);
            }

            if (null === $held) {
                $php = $path;
            } elseif ($sha256 !== $held['sha256']) {
                throw new RuntimeException(sprintf(
                    'The parts store holds %s with the SHA-256 %s, not the one that php.net publishes, %s.',
                    $file,
                    $held['sha256'],
                    $sha256,
                ));
            } else {
                $versioned[] = [
                    'url'    => $address . 'sources-php-src/' . $file,
                    'file'   => $file,
                    'sha256' => $sha256,
                    'size'   => $held['size'],
                    'path'   => $path,
                ];
            }
        }

        $releases = [] === $selected ? [] : $this->pecl($output);

        foreach ($selected as $name => $release) {
            $held = null;

            foreach ($releases as $candidate) {
                $held = $name === $candidate['name'] && $release === $candidate['version'] ? $candidate : $held;
            }

            if (null === $held) {
                throw new SourcesUnavailableException($what, $mirror, new RuntimeException(sprintf(
                    'sources-pecl/index.json of the store lists no %s %s.',
                    $name,
                    $release,
                )));
            }

            $path = $home . '/sources/' . $held['sha256'] . '.tar.gz';
            $sources[] = [
                'name' => $name,
                'file' => $held['file'],
                'path' => $path,
            ];

            if (!is_file($path)) {
                $address ??= $this->store ?? new PartsStoreAddress()->releases();
                $versioned[] = [
                    'url'    => $address . 'sources-pecl/' . $held['file'],
                    'file'   => $held['file'],
                    'sha256' => $held['sha256'],
                    'size'   => $held['size'],
                    'path'   => $path,
                ];
            }
        }

        if ([] === $pinned && null === $tool && [] === $versioned && null === $php) {
            return $sources;
        }

        $job = $home . '/work/' . uniqid('sources-', true);
        Directory::create($job);

        try {
            $release = '';
            $archives = [];

            if ([] !== $pinned || null !== $tool) {
                $release = ($address ?? $this->store ?? new PartsStoreAddress()->releases()) . 'sources-'
                    . $this->manifest->digest . '/';

                try {
                    $archives = SourceIndex::archives(
                        Download::contents($release . 'index.json', $output),
                        $release . 'index.json',
                        $this->manifest->digest,
                    );
                } catch (RuntimeException $exception) {
                    throw new SourcesUnavailableException($what, $mirror, $exception);
                }
            }

            $files = [];
            $size = 0;

            foreach ([
                ...array_column($pinned, 0),
                ...(null === $tool ? [] : [
                    $tool,
                ]),
            ] as $archive) {
                $entry = $archives[$archive->file] ?? throw new SourcesUnavailableException(
                    $what,
                    $mirror,
                    new RuntimeException(sprintf('%sindex.json names no archive %s.', $release, $archive->file)),
                );
                $files[] = [
                    'url'    => $release . $archive->file,
                    'target' => $job . '/' . $archive->file,
                    'sha256' => $entry['sha256'],
                    'size'   => $entry['size'],
                ];
                $size += $entry['size'];
            }

            foreach ($versioned as $source) {
                $files[] = [
                    'url'    => $source['url'],
                    'target' => $job . '/' . $source['file'],
                    'sha256' => $source['sha256'],
                    'size'   => $source['size'],
                ];
                $size += $source['size'];
            }

            if ([] !== $files) {
                $count = count($pinned) + count($versioned);

                try {
                    Download::files($files, sprintf(
                        '%d %s of PHP %s for %s%s (%.1f MB)',
                        $count,
                        1 === $count ? 'source' : 'sources',
                        $version,
                        $platform,
                        null === $tool ? '' : ' and pkg-config',
                        $size / 1e6,
                    ), $output);
                } catch (RuntimeException $exception) {
                    throw new SourcesUnavailableException($what, $mirror, $exception);
                }
            }

            Directory::create($home . '/sources');

            foreach ($pinned as [$source, $path]) {
                PinnedStream::check($job . '/' . $source->file, $source, $release . $source->file, null);

                if (!@rename($job . '/' . $source->file, $path)) {
                    throw new RuntimeException(sprintf('Unable to keep the source %s in %s.', $source->file, $path));
                }
            }

            if (null !== $tool) {
                PinnedStream::check($job . '/' . $tool->file, $tool, $release . $tool->file, $job . '/' . $tool->name);

                foreach ($tool->extract as $member => $target) {
                    Directory::create(dirname($packageRoot . '/' . $target));

                    if (
                        !is_file($job . '/' . $tool->name . '/' . $member)
                        || !@rename($job . '/' . $tool->name . '/' . $member, $packageRoot . '/' . $target)
                    ) {
                        throw new RuntimeException(sprintf(
                            'Unable to install %s of %s%s as %s/%s.',
                            $member,
                            $release,
                            $tool->file,
                            $packageRoot,
                            $target,
                        ));
                    }
                }
            }

            foreach ($versioned as $source) {
                if (!@rename($job . '/' . $source['file'], $source['path'])) {
                    throw new RuntimeException(sprintf(
                        'Unable to keep the source %s in %s.',
                        $source['file'],
                        $source['path'],
                    ));
                }
            }

            if (null !== $php) {
                Download::file(
                    self::DISTRIBUTIONS . $file,
                    $php,
                    $sha256,
                    sprintf('1 source of PHP %s for %s', $version, $platform),
                    $output,
                );
            }
        } finally {
            Directory::remove($job);
        }

        return $sources;
    }
}
