<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Composer\Semver\Semver;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function array_find;
use function is_array;
use function is_string;
use function preg_match_all;
use function sprintf;

/**
 * Reads the stable releases of an extension from PECL, caching each list in the SKERNEL home for a day.
 *
 * @internal
 */
final readonly class PeclReleases
{
    private const string RELEASES = 'https://pecl.php.net/rest/r/%s/allreleases.xml';

    public function __construct(private DailyCache $cache)
    {
    }

    /**
     * @return string|null The newest stable release on PECL that the project accepts, or null when there is none
     *
     * @throws RuntimeException When PECL cannot be read and nothing is cached, with Download's message
     */
    public function newest(string $name, ExtensionRequirements $extensions, OutputInterface $output): ?string
    {
        $releases = $this->cache->get('pecl-releases', $name, static function () use ($name, $output): array {
            preg_match_all(
                '~<r><v>([^<]+)</v><s>stable</s></r>~',
                Download::contents(sprintf(self::RELEASES, $name), $output),
                $matches,
            );

            return $matches[1];
        });

        $newest = array_find(
            is_array($releases) ? Semver::rsort($releases) : [],
            static fn(mixed $release): bool => is_string($release) && $extensions->allows($name, $release),
        );

        return is_string($newest) ? $newest : null;
    }
}
