<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;

use function file_put_contents;
use function hash;
use function sprintf;

/**
 * The static-php-cli patch script that keeps opcache a choice of the programs linked from the parts of a build.
 *
 * micro's own patch registers the statically built opcache in a function of main.c, so that PHP's core referenced
 * opcache and every program linked from the core had it. The patch moves that function to the table of extensions,
 * the one source that is written anew for every set of extensions, which registers opcache only when it is chosen.
 *
 * @internal
 */
final class OpcacheTablePatch
{
    private const string SCRIPT = <<<'PHP'
        <?php

        // SKERNEL runs this script through static-php-cli's --with-added-patch at each patch point, and it patches
        // the sources once, before configure, which follows micro's own patch. That patch registers the statically
        // built opcache in zend_load_static_extensions() of main.c, so that PHP's core referenced opcache. The
        // function moves beside the table of extensions, which a program linked from the parts writes anew for its
        // own extensions, so that a program without opcache no longer references it.

        if ('before-php-configure' !== patch_point()) {
            return;
        }

        $sources = SOURCE_PATH . '/php-src';

        // Without opcache among the extensions micro's patch is not applied, and there is nothing to move.
        if (!str_contains((string) @file_get_contents($sources . '/main/main.c'), 'zend_load_static_extensions')) {
            return;
        }

        $function = "int zend_load_static_extensions(void)\n{\n"
            . "\tzend_register_extension(&opcache_zend_extension_entry, NULL /*opcache cannot be unloaded*/);\n"
            . "\treturn 0;\n}\n";
        $register = "PHPAPI int php_register_internal_extensions(void)\n{\n"
            . "\treturn php_register_extensions(php_builtin_extensions, EXTCOUNT);\n}\n";
        $edits = [
            $sources . '/main/main.c'                  => [
                [
                    $function,
                    "/* Defined beside the table of extensions, so that a program without opcache does not"
                    . " reference it. */\n"
                    . "int zend_load_static_extensions(void);\n",
                ],
            ],
            $sources . '/main/internal_functions.c.in' => [
                [
                    $register,
                    $register
                    . "\n#if defined(HAVE_OPCACHE) && !defined(COMPILE_DL_OPCACHE)\n"
                    . "#include \"zend_extensions.h\"\n\n"
                    . "extern zend_extension opcache_zend_extension_entry;\n\n"
                    . "/* Registers the statically built opcache; main.c calls it before the modules start. */\n"
                    . "int zend_load_static_extensions(void)\n{\n"
                    . "\tzend_register_extension(&opcache_zend_extension_entry, NULL);\n"
                    . "\treturn 0;\n}\n"
                    . "#endif\n",
                ],
            ],
        ];

        foreach ($edits as $file => $replacements) {
            $code = @file_get_contents($file);

            if (false === $code) {
                throw new RuntimeException('SKERNEL cannot read ' . $file . ' to patch it.');
            }

            foreach ($replacements as [$anchor, $replacement]) {
                if (str_contains($code, $replacement)) {
                    continue;
                }

                if (1 !== substr_count($code, $anchor)) {
                    throw new RuntimeException('The opcache table patch of SKERNEL no longer fits ' . $file . '.');
                }

                $code = str_replace($anchor, $replacement, $code);
            }

            if (false === file_put_contents($file, $code)) {
                throw new RuntimeException('SKERNEL cannot write the patched ' . $file . '.');
            }
        }

        PHP;

    /** @return non-empty-string What distinguishes runtimes and parts built with this patch, for their names */
    public static function identity(): string
    {
        return hash('sha256', self::SCRIPT);
    }

    /**
     * @return non-empty-string The path of the script, written into the job for static-php-cli's --with-added-patch
     *
     * @throws RuntimeException When the script cannot be written
     */
    public static function write(string $job): string
    {
        $path = $job . '/opcache-table-patch.php';

        if (false === file_put_contents($path, self::SCRIPT)) {
            throw new RuntimeException(sprintf('Unable to write %s.', $path));
        }

        return $path;
    }
}
