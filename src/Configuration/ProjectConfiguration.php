<?php

declare(strict_types=1);

namespace Src\Configuration;

use function array_filter;
use function array_map;

/**
 * The settings of a project's SKERNEL configuration files, with their defaults.
 *
 * @internal
 */
final readonly class ProjectConfiguration
{
    /**
     * @param string|null                       $php      A PHP version, or null for the latest one that the root
     *                                                    package's `require.php` allows
     * @param bool                              $prebuilt Whether a missing managed PHP may be downloaded prebuilt
     *                                                    instead of being built on this machine
     * @param string|null                       $composer An absolute Composer path or a name looked up in PATH, or null
     *                                                    for the first working Composer 2 or else SKERNEL's own
     * @param array<string, CommandDeclaration> $commands The commands that the project declares, by name
     * @param array<string, string>             $ini      The settings of the managed PHP, which reads no php.ini, as the
     *                                                    values that `-d name=value` gives them
     */
    public function __construct(
        public ?string              $php = null,
        public bool                 $prebuilt = true,
        public ?string              $composer = null,
        public array                $commands = [],
        public BuildConfiguration   $build = new BuildConfiguration(),
        public PackageConfiguration $package = new PackageConfiguration(),
        public array                $ini = [],
    )
    {
    }

    /**
     * The settings that the steps of a build need, as a configuration file holds them, for a copy of the project
     * that is built elsewhere: the PHP, its settings, the Composer, and the declared commands. Paths are absolute.
     *
     * @return array<string, mixed>
     */
    public function export(): array
    {
        return array_filter([
            'php'      => $this->php,
            'prebuilt' => $this->prebuilt,
            'composer' => $this->composer,
            'ini'      => $this->ini,
            'commands' => array_map(static fn(CommandDeclaration $command): array => array_filter([
                'steps'       => array_map(static fn(Step $step): array => $step->words, $command->steps),
                'description' => $command->description,
                'watch'       => $command->watch,
                'watch-files' => $command->watchFiles,
            ], static fn(mixed $value): bool => null !== $value), $this->commands),
        ], static fn(mixed $value): bool => null !== $value && [] !== $value);
    }
}
