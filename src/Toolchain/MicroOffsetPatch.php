<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;

use function file_put_contents;
use function hash;
use function sprintf;

/**
 * The static-php-cli patch script that keeps micro reading the PHAR behind its runtime when an extension replaces PHP's
 * plain files wrapper.
 *
 * micro adds the offset of the PHAR through a stream opener that it puts into that wrapper. Swoole's file hook copies
 * its own wrapper over it, so that phar, which opens the runtime again whenever it reads after its archive was closed,
 * read the wrong bytes, and a packaged application failed once a coroutine with that hook loaded a class. The patch
 * hands every stream that the plain files wrapper opened to micro, which adds the offset whatever opened it.
 *
 * @internal
 */
final class MicroOffsetPatch
{
    private const string SCRIPT = <<<'PHP'
        <?php

        // SKERNEL runs this script through static-php-cli's --with-added-patch at each patch point, and it patches
        // the sources once, before buildconf. micro reads the PHAR behind its runtime through a stream opener that it
        // puts into php_plain_files_wrapper to add the offset of the PHAR. An extension that replaces that wrapper, as
        // Swoole's file hook does, drops the opener, so that a stream that phar opens on the runtime reads the wrong
        // bytes. PHP therefore hands each stream that the plain files wrapper opened to micro, which adds the offset.

        if ('before-php-buildconf' !== patch_point()) {
            return;
        }

        $sources = SOURCE_PATH . '/php-src';
        $declaration = 'PHPAPI php_stream *_php_stream_open_wrapper_ex(const char *path, const char *mode, int options,'
            . ' zend_string **opened_path, php_stream_context *context STREAMS_DC);' . "\n";
        $opener = 'PHPAPI php_stream *_php_stream_open_wrapper_ex(const char *path, const char *mode,'
            . " int options,\n";
        $edits = [
            $sources . '/main/php_streams.h'           => [
                [
                    $declaration,
                    $declaration
                    . '/* Receives each stream that the plain files wrapper opened, whatever its opener;'
                    . " micro sets it. */\n"
                    . "extern PHPAPI void (*php_stream_plain_open_hook)(php_stream *stream, const char *path);\n",
                ],
            ],
            $sources . '/main/streams/streams.c'       => [
                [
                    $opener,
                    "PHPAPI void (*php_stream_plain_open_hook)(php_stream *stream, const char *path) = NULL;\n\n"
                    . $opener,
                ],
                [
                    "\t\tif (stream) {\n\t\t\tstream->wrapper = wrapper;\n\t\t}\n",
                    "\t\tif (stream) {\n\t\t\tstream->wrapper = wrapper;\n"
                    . "\t\t\tif (php_stream_plain_open_hook && wrapper == &php_plain_files_wrapper) {\n"
                    . "\t\t\t\tphp_stream_plain_open_hook(stream, path_to_open);\n"
                    . "\t\t\t}\n"
                    . "\t\t}\n",
                ],
            ],
            $sources . '/sapi/micro/php_micro_hooks.c' => [
                [
                    "// with-offset wrapper ops to replace php_plain_files_wrapper.wops\n",
                    "/*\n"
                    . " *   micro_plain_files_open_hook - adds the offset to a stream on the self file that the plain\n"
                    . " *   files wrapper opened, also when another opener replaced micro_plain_files_opener\n"
                    . " */\n"
                    . "static void micro_plain_files_open_hook(php_stream *ps, const char *filename) {\n"
                    . "    static const char *self_filename_slashed = NULL;\n"
                    . "    if (NULL == self_filename_slashed) {\n"
                    . "        self_filename_slashed = micro_slashize(micro_get_filename());\n"
                    . "    }\n"
                    . "    const char *filename_slashed = micro_slashize(filename);\n"
                    . "    if (0 == strcmp(filename_slashed, self_filename_slashed)\n"
                    . "        && SUCCESS == micro_modify_ops_with_offset(ps, 1)) {\n"
                    . "        initial_seek(ps);\n"
                    . "    }\n"
                    . "    free((void *)filename_slashed);\n"
                    . "}\n"
                    . "\n"
                    . "// with-offset wrapper ops to replace php_plain_files_wrapper.wops\n",
                ],
                [
                    "    php_plain_files_wrapper.wops = &micro_plain_files_wops_with_offset;\n    return SUCCESS;\n",
                    "    php_plain_files_wrapper.wops = &micro_plain_files_wops_with_offset;\n"
                    . "    php_stream_plain_open_hook = micro_plain_files_open_hook;\n"
                    . "    return SUCCESS;\n",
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
                    throw new RuntimeException('The micro offset patch of SKERNEL no longer fits ' . $file . '.');
                }

                $code = str_replace($anchor, $replacement, $code);
            }

            if (false === file_put_contents($file, $code)) {
                throw new RuntimeException('SKERNEL cannot write the patched ' . $file . '.');
            }
        }

        PHP;

    /** @return non-empty-string What distinguishes runtimes built with this patch, for their directory name */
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
        $path = $job . '/micro-offset-patch.php';

        if (false === file_put_contents($path, self::SCRIPT)) {
            throw new RuntimeException(sprintf('Unable to write %s.', $path));
        }

        return $path;
    }
}
