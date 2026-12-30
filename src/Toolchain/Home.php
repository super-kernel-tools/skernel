<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Project\AbsolutePath;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_key_exists;
use function getcwd;
use function getenv;
use function is_string;
use function putenv;
use function rtrim;

/**
 * Locates the SKERNEL home that holds the managed PHP toolchain: SKERNEL_HOME, a relative one against the working
 * directory, or .skernel in the user's home.
 *
 * @internal
 */
final readonly class Home
{
    private const string VARIABLE = 'SKERNEL_HOME';

    /** @throws RuntimeException When neither SKERNEL_HOME nor the user's home directory is set */
    public function directory(): string
    {
        $override = self::override();

        if (null !== $override) {
            return $override;
        }

        $home = getenv('HOME');

        if (!is_string($home) || '' === $home) {
            $home = getenv('USERPROFILE');
        }

        if (!is_string($home) || '' === $home) {
            throw new RuntimeException('Unable to locate the home directory; set SKERNEL_HOME.');
        }

        return rtrim($home, '/\\') . '/.skernel';
    }

    /**
     * Replaces a relative SKERNEL_HOME in the environment of this process with its absolute path, so that every
     * process that SKERNEL starts, in whatever directory, uses the same home.
     */
    public function anchor(): void
    {
        $override = self::override();

        if (null === $override || getenv(self::VARIABLE) === $override) {
            return;
        }

        putenv(self::VARIABLE . '=' . $override);
        // Symfony's Process hands on the variables of $_SERVER and $_ENV, so they get the same value.
        $_SERVER[self::VARIABLE] = $override;

        if (array_key_exists(self::VARIABLE, $_ENV)) {
            $_ENV[self::VARIABLE] = $override;
        }
    }

    /** The absolute path that SKERNEL_HOME names, or null when it is not set */
    private static function override(): ?string
    {
        $override = getenv(self::VARIABLE);

        if (!is_string($override) || '' === $override) {
            return null;
        }

        return rtrim(AbsolutePath::resolve($override, (string) getcwd()), '/\\');
    }
}
