<?php

declare(strict_types=1);

namespace Src\Update;

use Src\Toolchain\Download;
use Src\Toolchain\Exception\DownloadFailedException;
use Src\Toolchain\HttpAnswer;
use Src\Toolchain\Platform;
use Src\Update\Exception\PackagedBinaryException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function ceil;
use function chmod;
use function dirname;
use function fileperms;
use function gmdate;
use function is_array;
use function is_file;
use function is_string;
use function is_writable;
use function json_decode;
use function max;
use function preg_match;
use function rename;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function unlink;

/**
 * Replaces the running SKERNEL binary with the one of the latest GitHub Release.
 *
 * A release has one asset per platform, named `skernel-<platform>`, or `skernel-<platform>.exe` on Windows, and the
 * digest that GitHub reports for the asset verifies the download. Any version other than the latest release's is
 * replaced. A micro runtime reads only the appended PHAR of its own file, so the binary cannot hash itself to compare.
 * The file that a link names is replaced, and a binary that a package manager installed is refused before anything is
 * read from GitHub.
 *
 * @internal
 */
final class SelfUpdater
{
    private const string LATEST_RELEASE = 'https://api.github.com/repos/super-kernel-tools/skernel/releases/latest';

    private const string DIGEST_PREFIX = 'sha256:';

    /** @param string|null $latestRelease The API address of the latest release, which only tests change */
    public function __construct(private readonly ?string $latestRelease = null)
    {
    }

    /**
     * @param string $version The version of the running binary
     *
     * @return string|null The tag of the installed release, or null when the binary is up to date already
     *
     * @throws PackagedBinaryException When a package manager installed the binary
     * @throws RuntimeException        When the latest release cannot be read or has no verified binary for this
     *                                 platform, or the binary cannot be replaced
     */
    public function update(string $binary, string $version, OutputInterface $output): ?string
    {
        $binary = StandaloneBinary::path($binary);

        $output->writeln('Checking for the latest SKERNEL release.');

        try {
            $release = json_decode(Download::contents($this->latestRelease ?? self::LATEST_RELEASE, $output), true);
        } catch (RuntimeException $exception) {
            $limit = $exception instanceof DownloadFailedException && null !== $exception->answer
                ? self::limit($exception->answer)
                : null;

            throw new RuntimeException(
                'Unable to read the latest SKERNEL release from GitHub' . (null === $limit ? '.' : ': ' . $limit),
                0,
                $exception,
            );
        }

        return $this->install($binary, $version, is_array($release) ? $release : [], $output);
    }

    /**
     * @param string                  $version The version of the running binary
     * @param array<array-key, mixed> $release A release as the GitHub API describes it
     *
     * @return string|null The tag of the installed release, or null when the binary is up to date already
     *
     * @throws PackagedBinaryException When a package manager installed the binary
     * @throws RuntimeException        When the release has no verified binary for this platform, or the binary cannot
     *                                 be replaced
     */
    public function install(string $binary, string $version, array $release, OutputInterface $output): ?string
    {
        $binary = StandaloneBinary::path($binary);
        $platform = Platform::current();
        $name = 'skernel-' . $platform . (str_starts_with($platform, 'windows-') ? '.exe' : '');
        $tag = is_string($release['tag_name'] ?? null) ? $release['tag_name'] : 'unknown';

        if ($tag === $version) {
            return null;
        }

        $asset = null;

        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $candidate) {
            if (is_array($candidate) && $name === ($candidate['name'] ?? null)) {
                $asset = $candidate;
            }
        }

        if (null === $asset) {
            throw new RuntimeException(sprintf('The SKERNEL release %s has no binary named %s.', $tag, $name));
        }

        $digest = $asset['digest'] ?? null;
        $url = $asset['browser_download_url'] ?? null;

        if (!is_string($url) || !is_string($digest) || !str_starts_with($digest, self::DIGEST_PREFIX)) {
            throw new RuntimeException(
                sprintf('The SKERNEL release %s reports no SHA-256 digest for %s.', $tag, $name),
            );
        }

        if (!is_writable(dirname($binary))) {
            throw new RuntimeException(sprintf('Unable to replace %s.', $binary));
        }

        $staged = $binary . '.update';

        try {
            Download::file(
                $url,
                $staged,
                substr($digest, strlen(self::DIGEST_PREFIX)),
                sprintf('SKERNEL %s for %s', $tag, $platform),
                $output,
            );

            if (!@chmod($staged, fileperms($binary) & 0o777) || !@rename($staged, $binary)) {
                throw new RuntimeException(sprintf('Unable to replace %s.', $binary));
            }
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }

        return $tag;
    }

    /**
     * Explains a rate limit of GitHub's API from the headers of its answer: the primary limit, which says how many
     * requests an hour it allows and when they are available again, or a secondary one, which says how long to wait.
     *
     * @return string|null The explanation, or null for an answer that is no rate limit
     */
    private static function limit(HttpAnswer $answer): ?string
    {
        if (403 !== $answer->status && 429 !== $answer->status) {
            return null;
        }

        $limit = $answer->header('x-ratelimit-limit');
        $reset = $answer->header('x-ratelimit-reset');

        if (
            '0' === $answer->header('x-ratelimit-remaining')
            && 1 === preg_match('~\A\d+\z~', (string) $limit)
            && 1 === preg_match('~\A\d+\z~', (string) $reset)
        ) {
            $minutes = max(1, (int) ceil(((int) $reset - time()) / 60));

            return sprintf(
                'its API allows %d requests an hour from this address, and they are used up until %s UTC, in %s; try'
                . ' again then.',
                (int) $limit,
                gmdate('H:i', (int) $reset),
                1 === $minutes ? '1 minute' : $minutes . ' minutes',
            );
        }

        $wait = $answer->header('retry-after');

        if (1 === preg_match('~\A\d+\z~', (string) $wait)) {
            return sprintf(
                'its API asks to wait %s before the next request.',
                '1' === $wait ? '1 second' : (int) $wait . ' seconds',
            );
        }

        return null;
    }
}
