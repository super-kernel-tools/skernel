<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\MachO;
use Symfony\Component\Console\Exception\RuntimeException;

use function ceil;
use function count;
use function file_put_contents;
use function implode;
use function pack;
use function str_pad;
use function strlen;
use function substr;
use function unpack;

/**
 * Reads Mach-O files that the test writes byte by byte: a program that binds through chained fixups, one that binds
 * through the opcodes of its dyld information, and an object.
 */
final class MachOTest extends ToolchainTestCase
{
    private const int ARM64 = 0x0100000C;

    private const int X86_64 = 0x01000007;

    public function testReadsTheLibrariesAndTheChainedImportsOfAProgram(): void
    {
        $symbols = "\0_malloc\0_res_query\0__Znwm\0";
        $imports = pack('V3', 1 | (1 << 9), 2 | (9 << 9), 0xFD | (20 << 9));
        // The header of the chained fixups, then its imports and their names.
        $fixups = pack('V7', 0, 28, 28, 28 + strlen($imports), 3, 1, 0) . $imports . $symbols;
        $file = $this->program(self::ARM64, [
            $this->buildVersion(0x0C0000),
            $this->dylib('/usr/lib/libSystem.B.dylib', 0x05470000),
            $this->dylib('/usr/lib/libresolv.9.dylib', 0x10000),
            pack('V4', 0x80000034, 16, 0, strlen($fixups)),
        ], $fixups);

        $program = MachO::read($file);

        self::assertSame('arm64', $program->architecture);
        self::assertSame('12.0.0', $program->minimum);
        self::assertSame([
            [
                'name'          => '/usr/lib/libSystem.B.dylib',
                'current'       => '1351.0.0',
                'compatibility' => '1.0.0',
            ],
            [
                'name'          => '/usr/lib/libresolv.9.dylib',
                'current'       => '1.0.0',
                'compatibility' => '1.0.0',
            ],
        ], $program->libraries);
        self::assertSame([
            '/usr/lib/libSystem.B.dylib' => [
                '_malloc',
            ],
            '/usr/lib/libresolv.9.dylib' => [
                '_res_query',
            ],
            'weak-lookup' => [
                '__Znwm',
            ],
        ], $program->imports);
    }

    public function testReadsTheImportsOfAProgramThatBindsThroughOpcodes(): void
    {
        // Set the library ordinal 1, name a symbol, bind; then a lazy bind after a DONE, by a lookup through every
        // image, with a segment offset in between.
        $binds = "\x11" . "\x40_free\0" . "\x90" . "\x00";
        $lazy = "\x72\x08" . "\x11" . "\x40_open\0" . "\x90" . "\x00" . "\x3D" . "\x40__ZdlPv\0" . "\x90" . "\x00";
        $info = $binds . $lazy;
        $file = $this->program(self::X86_64, [
            $this->dylib('/usr/lib/libSystem.B.dylib', 0x05470000),
            pack('V12', 0x80000022, 48, 0, 0, 0, strlen($binds), 0, 0, strlen($binds), strlen($lazy), 0, 0),
        ], $info, true);

        $program = MachO::read($file);

        self::assertSame('x86_64', $program->architecture);
        self::assertNull($program->minimum);
        self::assertSame([
            '/usr/lib/libSystem.B.dylib' => [
                '_free',
                '_open',
            ],
            'weak-lookup' => [
                '__ZdlPv',
            ],
        ], $program->imports);
    }

    public function testRefusesBindingInformationThatRunsPastTheEnd(): void
    {
        // A bind range that the file does not hold.
        $binds = "\x11" . "\x40_free\0" . "\x90" . "\x00";
        $file = $this->program(self::X86_64, [
            $this->dylib('/usr/lib/libSystem.B.dylib', 0x05470000),
            pack('V12', 0x80000022, 48, 0, 0, 0, strlen($binds) + 64, 0, 0, strlen($binds), 0, 0, 0),
        ], substr($binds, 0, -1) . "\x20", true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($file . ' ends inside its binding information.');

        MachO::read($file);
    }

    public function testReadsTheSystemVersionOfAnObject(): void
    {
        $file = $this->program(self::X86_64, [
            $this->buildVersion(0x0B0300),
        ]);

        self::assertSame('11.3.0', MachO::read($file)->minimum);
    }

    public function testRefusesAFileOfAnotherFormat(): void
    {
        file_put_contents($this->home . '/elf', "\x7fELF" . str_pad('', 60, "\0"));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($this->home . '/elf is no 64-bit little-endian Mach-O file.');

        MachO::read($this->home . '/elf');
    }

    /**
     * Writes a 64-bit Mach-O file of the load commands and, after them, the given data, whose offsets a command
     * names relative to the start of that data.
     *
     * @param list<string> $commands
     * @param bool         $dyldInfo Whether the last command is dyld information, whose offsets are filled in
     */
    private function program(int $cpu, array $commands, string $data = '', bool $dyldInfo = false): string
    {
        $size = 0;

        foreach ($commands as $command) {
            $size += strlen($command);
        }

        $start = 32 + $size;
        $last = count($commands) - 1;

        if ($dyldInfo) {
            // bind at the start of the data, lazy bind after the binds
            $fields = unpack('V12', $commands[$last]);
            $commands[$last] = pack(
                'V12',
                $fields[1],
                $fields[2],
                0,
                0,
                $start,
                $fields[6],
                0,
                0,
                $start + $fields[9],
                $fields[10],
                0,
                0,
            );
        } elseif ('' !== $data) {
            $fields = unpack('V4', $commands[$last]);
            $commands[$last] = pack('V4', $fields[1], $fields[2], $start, $fields[4]);
        }

        $path = $this->home . '/program';
        file_put_contents($path, pack('V8', 0xFEEDFACF, $cpu, 0, 2, count($commands), $size, 0, 0)
            . implode('', $commands) . $data);

        return $path;
    }

    private function buildVersion(int $minimum): string
    {
        return pack('V6', 0x32, 24, 1, $minimum, $minimum, 0);
    }

    /** A library of compatibility version 1.0.0 */
    private function dylib(string $name, int $current): string
    {
        $padded = str_pad($name . "\0", (int) (ceil((strlen($name) + 1) / 8) * 8), "\0");

        return pack('V6', 0xC, 24 + strlen($padded), 24, 0, $current, 0x10000) . $padded;
    }
}
