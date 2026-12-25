<?php

declare(strict_types=1);

namespace Src\Toolchain;

/**
 * An installed Zig that SKERNEL manages: its executable, and the environment that keeps its caches in the SKERNEL home.
 *
 * @internal
 */
final readonly class Zig
{
    /** @param array<string, string> $environment */
    public function __construct(public string $executable, public array $environment)
    {
    }
}
