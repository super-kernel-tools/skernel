<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Toolchain\OpcacheTablePatch;
use Symfony\Component\Process\Process;

use function file_get_contents;
use function file_put_contents;
use function hash_file;
use function mkdir;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const PHP_BINARY;

final class OpcacheTablePatchTest extends TestCase
{
    /** main.c as micro's own patch leaves it */
    private const string MAIN = "#include \"php.h\"\n"
        . "int zend_load_static_extensions(void)\n{\n"
        . "\tzend_register_extension(&opcache_zend_extension_entry, NULL /*opcache cannot be unloaded*/);\n"
        . "\treturn 0;\n}\n"
        . "int php_module_startup(void)\n{\n\tzend_load_static_extensions();\n\treturn 0;\n}\n";

    private const string TABLE = "@EXT_INCLUDE_CODE@\n"
        . "static zend_module_entry * const php_builtin_extensions[] = {\n@EXT_MODULE_PTRS@\n};\n\n"
        . "#define EXTCOUNT (sizeof(php_builtin_extensions)/sizeof(zend_module_entry *))\n\n"
        . "PHPAPI int php_register_internal_extensions(void)\n{\n"
        . "\treturn php_register_extensions(php_builtin_extensions, EXTCOUNT);\n}\n";

    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-opcache-patch-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory . '/php-src/main', 0o700, true));
        $this->directory = $directory;
        file_put_contents($directory . '/php-src/main/main.c', self::MAIN);
        file_put_contents($directory . '/php-src/main/internal_functions.c.in', self::TABLE);
    }

    protected function tearDown(): void
    {
        Directory::remove($this->directory);
    }

    public function testMovesTheRegistrationOfOpcacheBesideTheTableOnceBeforeConfigure(): void
    {
        $this->patchAt('before-php-buildconf')->mustRun();

        self::assertSame(self::MAIN, file_get_contents($this->directory . '/php-src/main/main.c'));

        $this->patchAt('before-php-configure')->mustRun();
        $main = file_get_contents($this->directory . '/php-src/main/main.c');
        $table = file_get_contents($this->directory . '/php-src/main/internal_functions.c.in');

        self::assertStringNotContainsString('opcache_zend_extension_entry', (string) $main);
        self::assertStringContainsString("int zend_load_static_extensions(void);\n", (string) $main);
        self::assertStringContainsString("\tzend_load_static_extensions();\n", (string) $main);
        self::assertStringContainsString(
            "\n#if defined(HAVE_OPCACHE) && !defined(COMPILE_DL_OPCACHE)\n"
            . "#include \"zend_extensions.h\"\n\n"
            . "extern zend_extension opcache_zend_extension_entry;\n\n",
            (string) $table,
        );
        self::assertStringContainsString(
            "int zend_load_static_extensions(void)\n{\n"
            . "\tzend_register_extension(&opcache_zend_extension_entry, NULL);\n"
            . "\treturn 0;\n}\n#endif\n",
            (string) $table,
        );

        $this->patchAt('before-php-configure')->mustRun();

        self::assertSame($main, file_get_contents($this->directory . '/php-src/main/main.c'));
        self::assertSame($table, file_get_contents($this->directory . '/php-src/main/internal_functions.c.in'));
    }

    public function testLeavesABuildWithoutOpcacheAsItIs(): void
    {
        file_put_contents($this->directory . '/php-src/main/main.c', "int php_module_startup(void);\n");

        $this->patchAt('before-php-configure')->mustRun();

        self::assertSame(
            "int php_module_startup(void);\n",
            file_get_contents($this->directory . '/php-src/main/main.c'),
        );
        self::assertSame(self::TABLE, file_get_contents($this->directory . '/php-src/main/internal_functions.c.in'));
    }

    public function testStopsTheBuildWhenTheSourcesNoLongerFit(): void
    {
        file_put_contents(
            $this->directory . '/php-src/main/internal_functions.c.in',
            str_replace('EXTCOUNT);', 'EXTCOUNT) ;', self::TABLE),
        );
        $process = $this->patchAt('before-php-configure');

        self::assertSame(255, $process->run());
        self::assertStringContainsString(
            'The opcache table patch of SKERNEL no longer fits ' . $this->directory
            . '/php-src/main/internal_functions.c.in.',
            $process->getErrorOutput() . $process->getOutput(),
        );
    }

    public function testTheWrittenScriptIsTheOneThatNamesTheRuntimes(): void
    {
        self::assertSame(
            OpcacheTablePatch::identity(),
            hash_file('sha256', OpcacheTablePatch::write($this->directory)),
        );
    }

    /** Runs the patch script as static-php-cli does at a patch point, with the sources in the test directory */
    private function patchAt(string $point): Process
    {
        return new Process([
            PHP_BINARY,
            '-n',
            '-r',
            'function patch_point(): string { return $GLOBALS["argv"][3]; }'
            . ' define("SOURCE_PATH", $argv[2]); require $argv[1];',
            '--',
            OpcacheTablePatch::write($this->directory),
            $this->directory,
            $point,
        ]);
    }
}
