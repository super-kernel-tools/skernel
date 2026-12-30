<?php

declare(strict_types=1);

namespace Src\Composer;

use Src\Process\Executable;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function array_filter;
use function getenv;
use function is_executable;
use function is_file;
use function is_string;
use function preg_match;
use function sprintf;
use function version_compare;

/**
 * Finds the Composer that runs a command: the requested one, the first working Composer 2 in the system's PATH or the
 * user's usual locations that runs on PHP 8.4 or later, or else SKERNEL's own.
 *
 * Composer runs a project's scripts, such as the installer of the skeleton, with its own PHP, and SuperKernel supports
 * no PHP before 8.4, so a Composer that reports an older PHP, or none, is passed over.
 *
 * @internal
 */
final readonly class ComposerLocator
{
    /** The oldest PHP that a found Composer may run on */
    private const string MINIMUM_PHP = '8.4';

    /** @var list<string> The user's Composer locations, relative to the home directory */
    private const array USER_LOCATIONS = [
        '.local/bin/composer',
        'bin/composer',
        '.config/composer/vendor/bin/composer',
        '.composer/vendor/bin/composer',
    ];

    /** Seconds that a candidate has to report its version */
    private const int VERSION_TIMEOUT = 30;

    public function __construct(private ManagedComposer $managedComposer)
    {
    }

    /**
     * @param string|null $requested A path or a name looked up in PATH, which is used without further checks
     * @param bool        $prebuilt  Whether the PHP of SKERNEL's own Composer may be installed prebuilt instead of
     *                               being built here
     *
     * @return non-empty-list<string> The command that runs Composer
     *
     * @throws RuntimeException When the requested Composer is not found, or SKERNEL's own cannot be provided
     */
    public function command(?string $requested, bool $prebuilt, OutputInterface $output): array
    {
        if (null !== $requested) {
            return [
                Executable::find($requested, 'Composer'),
            ];
        }

        $finder = new ExecutableFinder();
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $candidates = [
            $finder->find('composer'),
            $finder->find('composer.phar'),
        ];

        foreach ('' === (string) $home ? [] : self::USER_LOCATIONS as $location) {
            $candidates[] = $home . '/' . $location;
        }

        foreach (array_filter($candidates, is_string(...)) as $candidate) {
            if (!is_file($candidate) || !is_executable($candidate)) {
                continue;
            }

            $process = new Process([
                $candidate,
                '--version',
                '--no-ansi',
            ], null, null, null, self::VERSION_TIMEOUT);

            try {
                $process->run();
            } catch (ExceptionInterface) {
                continue;
            }

            // Composer writes its own version to STDOUT and the version of its PHP to STDERR.
            if ($process->isSuccessful() && self::supported(
                $process->getOutput() . "\n" . $process->getErrorOutput(),
            )) {
                return [
                    $candidate,
                ];
            }
        }

        $output->writeln(sprintf(
            '<comment>No working Composer 2 on PHP %s or later was found;'
            . ' using Composer %s in the SKERNEL home.</comment>',
            self::MINIMUM_PHP,
            OutputFormatter::escape($this->managedComposer->version()),
        ));

        return $this->managedComposer->command($prebuilt, $output);
    }

    /** Whether the version output of a candidate names Composer 2 or later, running on PHP 8.4 or later */
    private static function supported(string $version): bool
    {
        return 1 === preg_match('/^Composer(?: version)? [2-9]\./m', $version)
            && 1 === preg_match('/^PHP version (\d+\.\d+)\./m', $version, $php)
            && version_compare($php[1], self::MINIMUM_PHP, '>=');
    }
}
