<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Toolchain\MicroOffsetPatch;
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

final class MicroOffsetPatchTest extends TestCase
{
    private const string HEADER = 'PHPAPI php_stream *_php_stream_open_wrapper_ex(const char *path, const char *mode,'
        . ' int options, zend_string **opened_path, php_stream_context *context STREAMS_DC);' . "\n";

    private const string STREAMS = "/* {{{ php_stream_open_wrapper_ex */\n"
        . "PHPAPI php_stream *_php_stream_open_wrapper_ex(const char *path, const char *mode, int options,\n"
        . "\t\tzend_string **opened_path, php_stream_context *context STREAMS_DC)\n"
        . "{\n"
        . "\tif (wrapper) {\n"
        . "\t\tif (stream) {\n"
        . "\t\t\tstream->wrapper = wrapper;\n"
        . "\t\t}\n"
        . "\t}\n"
        . "}\n";

    private const string HOOKS = "// with-offset wrapper ops to replace php_plain_files_wrapper.wops\n"
        . "static php_stream_wrapper_ops micro_plain_files_wops_with_offset;\n"
        . "\n"
        . "int micro_hook_plain_files_wops(void) {\n"
        . "    php_plain_files_wrapper.wops = &micro_plain_files_wops_with_offset;\n"
        . "    return SUCCESS;\n"
        . "}\n";

    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-micro-patch-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory . '/php-src/main/streams', 0o700, true));
        self::assertTrue(mkdir($directory . '/php-src/sapi/micro', 0o700, true));
        $this->directory = $directory;
        file_put_contents($directory . '/php-src/main/php_streams.h', self::HEADER);
        file_put_contents($directory . '/php-src/main/streams/streams.c', self::STREAMS);
        file_put_contents($directory . '/php-src/sapi/micro/php_micro_hooks.c', self::HOOKS);
    }

    protected function tearDown(): void
    {
        Directory::remove($this->directory);
    }

    public function testPatchesTheSourcesOnceBeforeBuildconf(): void
    {
        $this->patchAt('before-php-configure')->mustRun();

        self::assertSame(self::STREAMS, file_get_contents($this->directory . '/php-src/main/streams/streams.c'));

        $this->patchAt('before-php-buildconf')->mustRun();
        $header = file_get_contents($this->directory . '/php-src/main/php_streams.h');
        $streams = file_get_contents($this->directory . '/php-src/main/streams/streams.c');
        $hooks = file_get_contents($this->directory . '/php-src/sapi/micro/php_micro_hooks.c');

        self::assertStringContainsString(
            "extern PHPAPI void (*php_stream_plain_open_hook)(php_stream *stream, const char *path);\n",
            (string) $header,
        );
        self::assertStringContainsString(
            "PHPAPI void (*php_stream_plain_open_hook)(php_stream *stream, const char *path) = NULL;\n",
            (string) $streams,
        );
        self::assertStringContainsString(
            "\t\t\tstream->wrapper = wrapper;\n"
            . "\t\t\tif (php_stream_plain_open_hook && wrapper == &php_plain_files_wrapper) {\n"
            . "\t\t\t\tphp_stream_plain_open_hook(stream, path_to_open);\n"
            . "\t\t\t}\n",
            (string) $streams,
        );
        self::assertStringContainsString(
            "static void micro_plain_files_open_hook(php_stream *ps, const char *filename) {\n",
            (string) $hooks,
        );
        self::assertStringContainsString(
            "    php_stream_plain_open_hook = micro_plain_files_open_hook;\n    return SUCCESS;\n",
            (string) $hooks,
        );

        $this->patchAt('before-php-buildconf')->mustRun();

        self::assertSame($header, file_get_contents($this->directory . '/php-src/main/php_streams.h'));
        self::assertSame($streams, file_get_contents($this->directory . '/php-src/main/streams/streams.c'));
        self::assertSame($hooks, file_get_contents($this->directory . '/php-src/sapi/micro/php_micro_hooks.c'));
    }

    public function testStopsTheBuildWhenTheSourcesNoLongerFit(): void
    {
        file_put_contents(
            $this->directory . '/php-src/main/streams/streams.c',
            str_replace('stream->wrapper = wrapper;', 'stream->wrapper = (wrapper);', self::STREAMS),
        );
        $process = $this->patchAt('before-php-buildconf');

        self::assertSame(255, $process->run());
        self::assertStringContainsString(
            'The micro offset patch of SKERNEL no longer fits ' . $this->directory . '/php-src/main/streams/streams.c.',
            $process->getErrorOutput() . $process->getOutput(),
        );
    }

    public function testTheWrittenScriptIsTheOneThatNamesTheRuntimes(): void
    {
        self::assertSame(
            MicroOffsetPatch::identity(),
            hash_file('sha256', MicroOffsetPatch::write($this->directory)),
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
            MicroOffsetPatch::write($this->directory),
            $this->directory,
            $point,
        ]);
    }
}
