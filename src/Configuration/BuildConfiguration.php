<?php

declare(strict_types=1);

namespace Src\Configuration;

/**
 * The `build` settings of a project's SKERNEL configuration file: the steps that run around every build of the project.
 *
 * @internal
 */
final readonly class BuildConfiguration
{
    /**
     * @param list<Step> $before The steps that run before Composer regenerates the autoloader
     * @param list<Step> $after  The steps that run after the build artifacts are written
     */
    public function __construct(public array $before = [], public array $after = [])
    {
    }
}
