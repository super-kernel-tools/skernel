<?php

declare(strict_types=1);

namespace Src\Update;

use Src\Constants\Installer;
use Src\Toolchain\Platform;
use Src\Update\Exception\PackagedBinaryException;
use Symfony\Component\Console\Exception\RuntimeException;

use function dirname;
use function file_get_contents;
use function is_file;
use function realpath;
use function sprintf;
use function trim;

/**
 * Resolves the file of a SKERNEL binary that self-update may replace, refusing one that a package manager installed.
 *
 * A package installs the binary in a directory of its own with a file named `INSTALLER` beside it, which names the
 * package manager, and links the binary into a directory on the `PATH`. The mark is read beside the binary's real path,
 * so a standalone SKERNEL elsewhere on the same machine still updates itself.
 *
 * @internal
 */
final class StandaloneBinary
{
    private const string MARK = 'INSTALLER';

    private const string RELEASE_DOWNLOAD = 'https://github.com/super-kernel-tools/skernel/releases/latest/download/';

    /**
     * @return string The real path of the binary, with every link resolved
     *
     * @throws PackagedBinaryException When a package manager installed the binary
     * @throws RuntimeException        When the binary cannot be read
     */
    public static function path(string $binary): string
    {
        $path = realpath($binary);

        if (false === $path) {
            throw new RuntimeException(sprintf('Unable to read %s.', $binary));
        }

        $mark = dirname($path) . '/' . self::MARK;
        $installer = is_file($mark) ? Installer::tryFrom(trim((string) @file_get_contents($mark))) : null;

        if (null === $installer) {
            return $path;
        }

        if (Installer::Homebrew === $installer) {
            throw new PackagedBinaryException(
                'SKERNEL was installed with Homebrew, so self-update replaces nothing. Upgrade it with Homebrew:',
                [
                    'brew upgrade skernel',
                ],
            );
        }

        $package = 'skernel-' . Platform::current() . '.' . $installer->value;

        throw new PackagedBinaryException(
            sprintf(
                'SKERNEL was installed from its .%s package, so self-update replaces nothing. '
                . "Upgrade it with the latest release's package:",
                $installer->value,
            ),
            [
                'curl -fsSLO ' . self::RELEASE_DOWNLOAD . $package,
                sprintf('sudo %s install ./%s', Installer::Deb === $installer ? 'apt' : 'dnf', $package),
            ],
        );
    }
}
