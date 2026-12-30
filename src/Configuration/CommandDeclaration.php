<?php

declare(strict_types=1);

namespace Src\Configuration;

/**
 * A command that the project declares in its configuration file: the steps it runs in order, and whether it starts
 * them over when a watched file changes.
 *
 * @internal
 */
final readonly class CommandDeclaration
{
    /** The name patterns that a watching command watches unless it names its own */
    public const array WATCH_FILES = [
        '*.php',
        '.env',
        '.env.*',
        'composer.json',
        'composer.lock',
    ];

    /**
     * @param non-empty-list<Step>   $steps       The steps, in the order they run
     * @param string|null            $description What the command does, which `list` shows
     * @param bool                   $watch       Whether the command starts over from its first step when a watched
     *                                            file changes
     * @param non-empty-list<string> $watchFiles  The name patterns of the watched files, with `*`, `?`, and `[...]`
     */
    public function __construct(
        public string  $name,
        public array   $steps,
        public ?string $description = null,
        public bool    $watch = false,
        public array   $watchFiles = self::WATCH_FILES,
    )
    {
    }
}
