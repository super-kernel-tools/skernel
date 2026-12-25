<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\Symbols;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;
use function getenv;
use function is_string;
use function putenv;

use const PATH_SEPARATOR;

/**
 * Reads symbols with an nm that prints what GNU's and Apple's print for an object and a library.
 */
final class SymbolsTest extends ToolchainTestCase
{
    private string|false $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = getenv('PATH');
        putenv('PATH=' . $this->home . '/bin' . PATH_SEPARATOR . (is_string($this->path) ? $this->path : ''));
        $this->executable($this->home . '/bin/nm', 'case "$1" in '
            . '-u) printf "\nmain.o:\n                 U php_register_extensions\n_zend_register_extension\n\n'
            . 'libz.a(inflate.o):\n                 U memcpy\n";; '
            . '*) printf "\nmain.o:\n0000000000000010 T php_module_startup\n0000000000000000 D sapi_module\n\n'
            . 'libz.a(inflate.o):\n0000000000000020 W inflate\n";; esac');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->path) ? 'PATH=' . $this->path : 'PATH');
        parent::tearDown();
    }

    public function testReadsTheSymbolsThatTheFilesDefine(): void
    {
        self::assertSame([
            'php_module_startup',
            'sapi_module',
            'inflate',
        ], array_keys(Symbols::read([
            'main.o',
            'libz.a',
        ], true)));
    }

    public function testReadsTheSymbolsThatTheFilesLeaveUndefined(): void
    {
        self::assertSame([
            'php_register_extensions',
            '_zend_register_extension',
            'memcpy',
        ], array_keys(Symbols::read([
            'main.o',
            'libz.a',
        ], false)));
    }

    public function testFailsWhenNmCannotReadAFile(): void
    {
        $this->executable($this->home . '/bin/nm', 'echo "nm: broken.o: file format not recognized" >&2; exit 1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('nm could not read broken.o: nm: broken.o: file format not recognized');

        Symbols::read([
            'broken.o',
        ], true);
    }
}
