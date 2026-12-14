<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Composer\Semver\Semver;
use Src\Project\JsonFile;
use Symfony\Component\Console\Exception\RuntimeException;
use UnexpectedValueException;

use function dirname;
use function glob;
use function is_array;
use function is_file;
use function is_string;
use function str_starts_with;
use function version_compare;

/**
 * Finds a managed runtime that is installed already, without resolving a version, downloading, or building anything.
 *
 * Shell completion uses it, because a completion must answer at once and change nothing.
 *
 * @internal
 */
final readonly class InstalledRuntimes
{
    public function __construct(private Home $home)
    {
    }

    /**
     * @param string|null $php A Composer constraint on the PHP version, or null for any version
     *
     * @return Runtime|null The installed runtime with the latest PHP version that has exactly the extensions and
     *                      versions that the requirements accept, or null when none is installed
     *
     * @throws RuntimeException When the home directory cannot be located
     */
    public function find(ExtensionRequirements $extensions, ?string $php): ?Runtime
    {
        $platform = Platform::current();
        $executable = str_starts_with($platform, 'windows-') ? 'php.exe' : 'php';
        $found = null;

        foreach (glob($this->home->directory() . '/runtimes/' . $platform . '/php-*/*/manifest.json') ?: [] as $file) {
            try {
                $manifest = JsonFile::decode($file);
            } catch (RuntimeException) {
                continue;
            }

            $version = is_array($manifest) ? $manifest['php'] ?? null : null;
            $versions = is_array($manifest) && is_array($manifest['extension-versions'] ?? null)
                ? $manifest['extension-versions']
                : [];

            if (
                !is_string($version)
                || $platform !== ($manifest['platform'] ?? null)
                || $extensions->names !== ($manifest['extensions'] ?? null)
                || !is_file(dirname($file) . '/' . $executable)
                || (null !== $found && version_compare($version, $found->version, '<='))
            ) {
                continue;
            }

            try {
                if (null !== $php && !Semver::satisfies($version, $php)) {
                    continue;
                }

                foreach ($versions as $name => $installed) {
                    if (is_string($name) && is_string($installed) && !$extensions->allows($name, $installed)) {
                        continue 2;
                    }
                }
            } catch (UnexpectedValueException) {
                continue;
            }

            $found = new Runtime($version, dirname($file) . '/' . $executable, dirname($file) . '/micro.sfx');
        }

        return $found;
    }
}
