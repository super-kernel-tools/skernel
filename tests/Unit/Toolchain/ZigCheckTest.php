<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\Zig;
use Src\Toolchain\ZigCheck;

use function chmod;

/**
 * Checks Zig stand-ins, one of them with a name that a shell would take apart.
 */
final class ZigCheckTest extends ToolchainTestCase
{
    public function testPassesAZigThatReportsThePinnedVersion(): void
    {
        self::assertTrue(ZigCheck::passes($this->zig('zig', 'echo 0.17.1'), '0.17.1'));
    }

    public function testRunsZigWithoutAShell(): void
    {
        self::assertTrue(ZigCheck::passes($this->zig("it's \$(exit 1); a \"zig\"", 'echo 0.17.1'), '0.17.1'));
    }

    public function testRefusesAZigOfAnotherVersion(): void
    {
        self::assertFalse(ZigCheck::passes($this->zig('zig', 'echo 0.16.0'), '0.17.1'));
    }

    public function testRefusesAZigThatFails(): void
    {
        self::assertFalse(ZigCheck::passes($this->zig('zig', 'echo 0.17.1; exit 1'), '0.17.1'));
    }

    public function testRefusesAZigThatCannotStart(): void
    {
        $zig = $this->zig('zig', 'echo 0.17.1');
        self::assertTrue(chmod($zig->executable, 0o644));

        self::assertFalse(ZigCheck::passes($zig, '0.17.1'));
    }

    /** Installs a Zig stand-in below the home */
    private function zig(string $name, string $script): Zig
    {
        $this->executable($this->home . '/zig/' . $name, $script);

        return new Zig($this->home . '/zig/' . $name, []);
    }
}
