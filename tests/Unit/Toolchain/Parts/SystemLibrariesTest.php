<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\Parts\MachO;
use Src\Toolchain\Parts\SystemLibraries;
use Src\Toolchain\Parts\TextStub;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;

final class SystemLibrariesTest extends TestCase
{
    public function testWritesAStubOfALibraryWithTheSymbolsThatTheProgramsTakeFromIt(): void
    {
        self::assertSame(
            "--- !tapi-tbd\n"
            . "tbd-version:     4\n"
            . "targets:         [ arm64-macos ]\n"
            . "install-name:    '/usr/lib/libc++.1.dylib'\n"
            . "current-version: 1700.255.0\n"
            . "compatibility-version: 1.0.0\n"
            . "exports:\n"
            . "  - targets:         [ arm64-macos ]\n"
            . "    symbols:         [ __ZNSt3__14cout, '__ZTVN10__cxxabiv117__class_type_infoE\$x' ]\n"
            . "    objc-classes:    [ NSObject ]\n"
            . "    weak-symbols:    [ __ZdlPv, __Znwm ]\n"
            . "...\n",
            TextStub::write($this->program(), '/usr/lib/libc++.1.dylib', [
                '__ZTVN10__cxxabiv117__class_type_infoE$x',
                '__ZNSt3__14cout',
                '_OBJC_CLASS_$_NSObject',
                '_OBJC_METACLASS_$_NSObject',
            ], [
                '__Znwm',
                '__ZdlPv',
            ]),
        );
    }

    public function testNamesTheLibraryOfEachSymbolAndGivesTheWeakOnesToTheCppLibrary(): void
    {
        $libraries = SystemLibraries::read([
            $this->program(),
        ], [
            '__ZdaPv' => true,
        ]);

        self::assertSame([
            '_malloc'         => '/usr/lib/libSystem.B.dylib',
            '__ZNSt3__14cout' => '/usr/lib/libc++.1.dylib',
            '__ZdlPv'         => '/usr/lib/libc++.1.dylib',
            '__Znwm'          => '/usr/lib/libc++.1.dylib',
        ], $libraries->owners);
        self::assertSame([
            '/usr/lib/libc++.1.dylib',
        ], array_keys($libraries->stubs));
        self::assertStringContainsString(
            'weak-symbols:    [ __ZdlPv, __Znwm ]',
            $libraries->stubs['/usr/lib/libc++.1.dylib'],
        );
        self::assertSame([
            '__ZdlPv',
            '__Znwm',
        ], $libraries->weak);
    }

    public function testFailsWhenTheProgramsBindWeaklyWithoutACppLibrary(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The programs of the build bind __Znwm weakly, but load no C++ library of the system.',
        );

        SystemLibraries::read([
            new MachO('arm64', '12.0.0', [], [
                'weak-lookup' => [
                    '__Znwm',
                ],
            ]),
        ], []);
    }

    private function program(): MachO
    {
        return new MachO('arm64', '12.0.0', [
            [
                'name'          => '/usr/lib/libSystem.B.dylib',
                'current'       => '1351.0.0',
                'compatibility' => '1.0.0',
            ],
            [
                'name'          => '/usr/lib/libc++.1.dylib',
                'current'       => '1700.255.0',
                'compatibility' => '1.0.0',
            ],
        ], [
            '/usr/lib/libSystem.B.dylib' => [
                '_malloc',
            ],
            '/usr/lib/libc++.1.dylib' => [
                '__ZNSt3__14cout',
            ],
            'weak-lookup' => [
                '__ZdaPv',
                '__ZdlPv',
                '__Znwm',
            ],
        ]);
    }
}
