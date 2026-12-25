<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;
use function array_map;
use function file_get_contents;
use function ord;
use function sort;
use function sprintf;
use function strlen;
use function strpos;
use function substr;
use function unpack;

/**
 * Reads what a 64-bit Mach-O file of a build asks of the system: the libraries that a program loads and the symbols
 * that it binds to each of them, and the system version that a program or an object is built for.
 *
 * A program binds its imports either through chained fixups or through the opcodes of its dyld information; both are
 * read. A symbol bound by a lookup through every image is listed under `weak-lookup`.
 *
 * @internal
 */
final readonly class MachO
{
    private const int LC_REQ_DYLD = 0x80000000;

    private const int LC_LOAD_DYLIB = 0xC;

    private const int LC_LOAD_WEAK_DYLIB = 0x18 | self::LC_REQ_DYLD;

    private const int LC_REEXPORT_DYLIB = 0x1F | self::LC_REQ_DYLD;

    private const int LC_DYLD_INFO_ONLY = 0x22 | self::LC_REQ_DYLD;

    private const int LC_BUILD_VERSION = 0x32;

    private const int LC_VERSION_MIN_MACOSX = 0x24;

    private const int LC_DYLD_CHAINED_FIXUPS = 0x34 | self::LC_REQ_DYLD;

    /** @var array<int, string> The names of the special library ordinals of a bind */
    private const array SPECIAL = [
        0xFF => 'main-executable',
        0xFE => 'flat-lookup',
        0xFD => 'weak-lookup',
    ];

    /**
     * @param string                                                            $architecture `arm64` or `x86_64`
     * @param string|null                                                       $minimum      The system version that
     *                                                                                        the file is built for
     * @param list<array{name: string, current: string, compatibility: string}> $libraries    The libraries loaded
     * @param array<string, list<string>>                                       $imports      The symbols bound, by
     *                                                                                        library
     */
    public function __construct(
        public string  $architecture,
        public ?string $minimum,
        public array   $libraries,
        public array   $imports,
    )
    {
    }

    /**
     * @throws RuntimeException When the file cannot be read, is no 64-bit little-endian Mach-O file, or ends inside a
     *                          record
     */
    public static function read(string $path): self
    {
        $data = @file_get_contents($path);

        if (false === $data) {
            throw new RuntimeException(sprintf('Unable to read %s.', $path));
        }

        $read = static function (string $format, int $offset) use ($data, $path): array {
            $record = 0 <= $offset && $offset < strlen($data) ? @unpack($format, $data, $offset) : false;

            if (false === $record) {
                throw new RuntimeException(sprintf('%s ends inside a record of its load commands.', $path));
            }

            return $record;
        };
        $string = static function (int $offset) use ($data, $path): string {
            if (0 > $offset || $offset >= strlen($data)) {
                throw new RuntimeException(sprintf('%s names a symbol after its end.', $path));
            }

            $end = strpos($data, "\0", $offset);

            return false === $end ? substr($data, $offset) : substr($data, $offset, $end - $offset);
        };
        $version = static fn(int $value): string => sprintf(
            '%d.%d.%d',
            $value >> 16,
            ($value >> 8) & 0xFF,
            $value & 0xFF,
        );
        $header = $read('Vmagic/Vcpu/Vsubtype/Vtype/Vcount', 0);

        if (0xFEEDFACF !== $header['magic']) {
            throw new RuntimeException(sprintf('%s is no 64-bit little-endian Mach-O file.', $path));
        }

        $architecture = match ($header['cpu']) {
            0x0100000C => 'arm64',
            0x01000007 => 'x86_64',
            default    => throw new RuntimeException(sprintf('%s is built for an unknown CPU.', $path)),
        };
        $minimum = null;
        $libraries = [];
        $fixups = null;
        $dyldInfo = null;
        $offset = 32;

        for ($index = 0; $index < $header['count']; ++$index) {
            ['command' => $command, 'size' => $size] = $read('Vcommand/Vsize', $offset);

            if (
                self::LC_LOAD_DYLIB === $command
                || self::LC_LOAD_WEAK_DYLIB === $command
                || self::LC_REEXPORT_DYLIB === $command
            ) {
                $dylib = $read('Vname/Vstamp/Vcurrent/Vcompatibility', $offset + 8);
                $libraries[] = [
                    'name'          => $string($offset + $dylib['name']),
                    'current'       => $version($dylib['current']),
                    'compatibility' => $version($dylib['compatibility']),
                ];
            } elseif (self::LC_BUILD_VERSION === $command) {
                $minimum = $version($read('Vplatform/Vminimum', $offset + 8)['minimum']);
            } elseif (self::LC_VERSION_MIN_MACOSX === $command) {
                $minimum = $version($read('Vminimum', $offset + 8)['minimum']);
            } elseif (self::LC_DYLD_CHAINED_FIXUPS === $command) {
                $fixups = $read('Voffset', $offset + 8)['offset'];
            } elseif (self::LC_DYLD_INFO_ONLY === $command) {
                $dyldInfo = $read('V10', $offset + 8);
            }

            $offset += $size;
        }

        $names = [
            'self',
        ];

        foreach ($libraries as $library) {
            $names[] = $library['name'];
        }

        /** @var array<string, array<string, true>> $imports */
        $imports = [];
        $bind = static function (int $ordinal, string $symbol) use ($names, &$imports): void {
            $library = 0xF0 <= $ordinal
                ? self::SPECIAL[$ordinal & 0xFF] ?? (string) $ordinal
                : $names[$ordinal] ?? (string) $ordinal;
            $imports[$library][$symbol] = true;
        };

        if (null !== $fixups) {
            $table = $read('Vversion/Vstarts/Vimports/Vsymbols/Vcount/Vformat', $fixups);

            for ($index = 0; $index < $table['count']; ++$index) {
                // An import is 4 bytes, 8 with an addend, or 16 with a 64-bit addend and a 16-bit library ordinal.
                if (3 === $table['format']) {
                    $entry = $read('Pentry', $fixups + $table['imports'] + 16 * $index)['entry'];
                    $bind($entry & 0xFFFF, $string($fixups + $table['symbols'] + ($entry >> 32)));
                } else {
                    $width = 1 === $table['format'] ? 4 : 8;
                    $entry = $read('Ventry', $fixups + $table['imports'] + $width * $index)['entry'];
                    $bind($entry & 0xFF, $string($fixups + $table['symbols'] + ($entry >> 9)));
                }
            }
        } elseif (null !== $dyldInfo) {
            // The binds, the weak binds, and the lazy binds, whose opcodes continue after a DONE.
            foreach ([
                [
                    $dyldInfo[3],
                    $dyldInfo[4],
                    false,
                ],
                [
                    $dyldInfo[5],
                    $dyldInfo[6],
                    false,
                ],
                [
                    $dyldInfo[7],
                    $dyldInfo[8],
                    true,
                ],
            ] as [$position, $length, $lazy]) {
                $end = $position + $length;
                $ordinal = 0;
                $symbol = '';
                $byteAt = static function (int $at) use ($data, $path): int {
                    if (0 > $at || $at >= strlen($data)) {
                        throw new RuntimeException(sprintf('%s ends inside its binding information.', $path));
                    }

                    return ord($data[$at]);
                };
                $uleb = static function () use ($byteAt, &$position): int {
                    $result = 0;
                    $shift = 0;

                    do {
                        $byte = $byteAt($position++);
                        $result |= ($byte & 0x7F) << $shift;
                        $shift += 7;
                    } while (0 !== ($byte & 0x80));

                    return $result;
                };

                while ($position < $end) {
                    $byte = $byteAt($position++);
                    $opcode = $byte & 0xF0;
                    $immediate = $byte & 0x0F;

                    if (0x00 === $opcode && !$lazy) {
                        break;
                    }

                    if (0x10 === $opcode) {
                        $ordinal = $immediate;
                    } elseif (0x20 === $opcode) {
                        $ordinal = $uleb();
                    } elseif (0x30 === $opcode) {
                        $ordinal = 0 === $immediate ? 0 : 0xF0 | $immediate;
                    } elseif (0x40 === $opcode) {
                        $symbol = $string($position);
                        $position += strlen($symbol) + 1;
                    } elseif (0x60 === $opcode || 0x70 === $opcode || 0x80 === $opcode) {
                        $uleb();
                    } elseif (0x90 === $opcode || 0xB0 === $opcode) {
                        $bind($ordinal, $symbol);
                    } elseif (0xA0 === $opcode) {
                        $bind($ordinal, $symbol);
                        $uleb();
                    } elseif (0xC0 === $opcode) {
                        $bind($ordinal, $symbol);
                        $uleb();
                        $uleb();
                    } elseif (0xD0 === $opcode && 0 === $immediate) {
                        $uleb();
                    }
                }
            }
        }

        $sorted = [];

        foreach ($imports as $library => $symbols) {
            $list = array_map('strval', array_keys($symbols));
            sort($list);
            $sorted[$library] = $list;
        }

        return new self($architecture, $minimum, $libraries, $sorted);
    }
}
