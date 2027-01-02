<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Src\Toolchain\Sources\SourceStore;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

use function array_combine;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;

/**
 * Keeps the extensions of a managed runtime within the versions that the project's installation accepts.
 *
 * static-php-cli builds the release of an extension that its source is. For the extensions that are published on PECL
 * under the name static-php-cli uses, SKERNEL selects the newest release that the installation accepts among those that
 * the parts store holds, whose archives it mirrors from PECL with their digests, and builds that one; it says so when
 * PECL already lists a newer accepted release that the store does not hold yet. Every other extension is only verified
 * after the build. The store's index and PECL's release lists are cached in the SKERNEL home for a day.
 *
 * @internal
 */
final readonly class ExtensionVersions
{
    private const array PECL = [
        'redis',
        'swoole',
    ];

    private PeclReleases $pecl;

    public function __construct(DailyCache $cache, private SourceStore $sources)
    {
        $this->pecl = new PeclReleases($cache);
    }

    /**
     * @return array<string, string> The version to build by extension, for the extensions that have one
     *
     * @throws RuntimeException When SKERNEL_PARTS_STORE is not an https:// address, the store's index cannot be read
     *                          and nothing is cached, or the store holds no release that the project accepts
     */
    public function select(ExtensionRequirements $extensions, OutputInterface $output): array
    {
        $versions = [];

        foreach ($extensions->versioned() as $name) {
            if (!in_array($name, self::PECL, true)) {
                continue;
            }

            $held = [];

            foreach ($this->sources->pecl($output) as $release) {
                if ($name === $release['name']) {
                    $held[] = $release['version'];
                }
            }

            foreach (Semver::rsort($held) as $release) {
                if ($extensions->allows($name, $release)) {
                    $versions[$name] = $release;

                    continue 2;
                }
            }

            try {
                $listed = $this->pecl->newest($name, $extensions, $output);
            } catch (RuntimeException $exception) {
                throw new RuntimeException(sprintf(
                    "The parts store holds no release of %s that the project accepts (%s), and PECL's releases could "
                    . 'not be read.',
                    $name,
                    $extensions->describe($name),
                ), 0, $exception);
            }

            throw new RuntimeException(null === $listed ? sprintf(
                'PECL lists no stable release of %s that the project accepts: %s.',
                $name,
                $extensions->describe($name),
            ) : sprintf(
                'The parts store holds no release of %s that the project accepts (%s), though PECL lists %s; the store '
                . "mirrors PECL's releases within hours.",
                $name,
                $extensions->describe($name),
                $listed,
            ));
        }

        return $versions;
    }

    /**
     * Says of each selected release whether PECL lists a newer one that the project accepts, which the store does not
     * hold yet. PECL is asked only for this notice, so a PECL that cannot be read leaves it out.
     *
     * @param array<string, string> $selected The selected release by extension
     */
    public function newer(ExtensionRequirements $extensions, array $selected, OutputInterface $output): void
    {
        foreach ($selected as $name => $release) {
            try {
                $listed = $this->pecl->newest($name, $extensions, $output);
            } catch (RuntimeException) {
                continue;
            }

            if (null !== $listed && Comparator::greaterThan($listed, $release)) {
                $output->writeln(sprintf(
                    '<comment>%s %s is on PECL but not in the parts store yet; building %s.</comment>',
                    $name,
                    OutputFormatter::escape($listed),
                    $release,
                ));
            }
        }
    }

    /**
     * Reads the versions of the versioned extensions from a built PHP and checks them against the installation.
     *
     * An extension that reports no version that Composer can read cannot be checked and is left out.
     *
     * @return array<string, string> The version that the PHP reports by extension
     *
     * @throws RuntimeException When the PHP cannot report its versions, or an extension has a version that the
     *                          installation does not accept
     */
    public function verify(string $php, ExtensionRequirements $extensions): array
    {
        $names = $extensions->versioned();

        if ([] === $names) {
            return [];
        }

        $process = new Process([
            $php,
            '-n',
            '-r',
            'echo json_encode(array_map(phpversion(...), array_slice($argv, 1)));',
            '--',
            ...$names,
        ]);
        $process->run();
        $reported = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;

        if (!is_array($reported) || count($reported) !== count($names)) {
            throw new RuntimeException(sprintf('Unable to read the extension versions of %s.', $php));
        }

        $versions = [];

        foreach (array_combine($names, $reported) as $name => $version) {
            if (!is_string($version)) {
                continue;
            }

            try {
                $accepted = $extensions->allows($name, $version);
            } catch (UnexpectedValueException) {
                continue;
            }

            if (!$accepted) {
                throw new RuntimeException(sprintf(
                    'static-php-cli built %s %s, which the project does not accept: %s.',
                    $name,
                    $version,
                    $extensions->describe($name),
                ));
            }

            $versions[$name] = $version;
        }

        return $versions;
    }
}
