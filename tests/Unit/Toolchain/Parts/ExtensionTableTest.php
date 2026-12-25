<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\ExtensionTable;
use Symfony\Component\Console\Exception\RuntimeException;

use function file_put_contents;
use function mkdir;

/**
 * Reads PHP's table of extensions with a compiler whose preprocessor prints what PHP's macros expand to.
 */
final class ExtensionTableTest extends ToolchainTestCase
{
    private const string TABLE = "static zend_module_entry * const php_builtin_extensions[] = {\n"
        . "\tphpext_date_ptr,\n\tphpext_standard_ptr,\n\tphpext_swoole_ptr,\n};\n";

    private string $sources;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sources = $this->home . '/php-src';
        self::assertTrue(mkdir($this->sources . '/main', 0o700, true));
        file_put_contents($this->sources . '/main/internal_functions_cli.c', self::TABLE);
    }

    public function testReadsTheModuleEntryOfEachExtensionAfterThePreprocessor(): void
    {
        $this->compiler("static zend_module_entry * const php_builtin_extensions[] = {\n"
            . "\t&date_module_entry,\n\t(&basic_functions_module),\n\t&swoole_module_entry,\n};");

        $table = ExtensionTable::read($this->sources, [
            $this->home . '/cc',
            '-Os',
        ], []);

        self::assertSame([
            [
                'extension' => 'date',
                'symbol'    => 'date_module_entry',
            ],
            [
                'extension' => 'standard',
                'symbol'    => 'basic_functions_module',
            ],
            [
                'extension' => 'swoole',
                'symbol'    => 'swoole_module_entry',
            ],
        ], $table->entries);
        self::assertFalse($table->loader);
        self::assertSame([], $table->registered);
    }

    public function testReadsTheZendExtensionsThatTheTableRegisters(): void
    {
        file_put_contents($this->sources . '/main/internal_functions_cli.c', self::TABLE
            . "int zend_load_static_extensions(void)\n{\n"
            . "\tzend_register_extension(&opcache_zend_extension_entry, NULL);\n\treturn 0;\n}\n");
        $this->compiler(
            'php_builtin_extensions[] = { &date_module_entry, &basic_functions_module, &swoole_module_entry };',
        );

        $table = ExtensionTable::read($this->sources, [
            $this->home . '/cc',
        ], []);

        self::assertTrue($table->loader);
        self::assertSame([
            'opcache_zend_extension_entry',
        ], $table->registered);
    }

    public function testFailsWhenTheTableNamesAnotherNumberOfEntries(): void
    {
        $this->compiler('php_builtin_extensions[] = { &date_module_entry, &basic_functions_module };');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The table of extensions of the build names 3 extensions and 2 entries.');

        ExtensionTable::read($this->sources, [
            $this->home . '/cc',
        ], []);
    }

    /** Installs a compiler that prints the given expansion when it is asked to preprocess the table */
    private function compiler(string $expanded): void
    {
        file_put_contents($this->home . '/expanded.c', $expanded . "\n");
        $this->executable($this->home . '/cc', 'case "$*" in *"-E main/internal_functions_cli.c") cat '
            . $this->home . '/expanded.c;; *) exit 1;; esac');
    }
}
