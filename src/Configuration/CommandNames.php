<?php

declare(strict_types=1);

namespace Src\Configuration;

/**
 * The names of SKERNEL's commands as a project's configuration file sees them.
 *
 * @internal
 */
final class CommandNames
{
    /** The built-in commands whose steps the project declares */
    public const array LIFECYCLE = [
        'start',
        'test',
    ];

    /** The built-in commands that a step may run, besides the project's declared ones */
    public const array STEPS = [
        'build',
        'clean',
        'composer',
        'exec',
        'package',
        'php',
        'run',
        'start',
        'test',
    ];

    /** The built-in commands that build the project, which a hook of the build cannot reach */
    public const array BUILDING = [
        'build',
        'package',
        'run',
    ];

    /** The names that a project cannot declare: SKERNEL's own, and names kept for its later commands */
    public const array RESERVED = [
        'build',
        'clean',
        'completion',
        'composer',
        'deploy',
        'exec',
        'help',
        'install',
        'list',
        'new',
        'package',
        'php',
        'run',
        'self-update',
    ];
}
