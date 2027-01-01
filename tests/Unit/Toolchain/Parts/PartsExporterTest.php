<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Filesystem\Directory;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\MakeRecorder;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Runtime;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Output\BufferedOutput;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function is_file;
use function is_string;
use function json_decode;
use function ksort;
use function mkdir;
use function putenv;
use function strlen;
use function substr;

use const GLOB_BRACE;
use const PATH_SEPARATOR;

/**
 * Keeps the objects of a build that the test writes as a set of parts, with a make, nm, strip, compiler, and
 * static-php-cli that print what a build's would.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class PartsExporterTest extends ToolchainTestCase
{
    /** @var list<string> The objects of the build, both programs' first, then micro's own */
    private const array OBJECTS = [
        'main/main.o',
        'Zend/zend.o',
        'ext/standard/basic_functions.o',
        'ext/swoole/ext-src/swoole_server.o',
        'ext/swoole/ext-src/php_swoole.o',
        'ext/swoole/src/os/timer.o',
        'ext/swoole/src/network/client.o',
        'ext/swoole/src/core/timer.o',
        'sapi/cli/php_cli.o',
        'sapi/micro/php_micro.o',
    ];

    private string $job;

    private string|false $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = getenv('PATH');
        putenv('PATH=' . $this->home . '/bin' . PATH_SEPARATOR . (is_string($this->path) ? $this->path : ''));
        $this->job = $this->home . '/work/job';
        $sources = $this->job . '/source/php-src';

        foreach ([
            ...self::OBJECTS,
            'main/internal_functions_cli.o',
        ] as $object) {
            @mkdir(dirname($sources . '/' . $object), 0o700, true);
            self::assertNotFalse(file_put_contents($sources . '/' . $object, 'the object ' . $object));
        }

        self::assertTrue(mkdir(MakeRecorder::objects($this->job), 0o700, true));
        @mkdir(dirname(MakeRecorder::call($this->job, 'cli')), 0o700, true);
        file_put_contents(MakeRecorder::call($this->job, 'cli'), "-j3\0cli\0");
        file_put_contents(MakeRecorder::call($this->job, 'micro'), "-j3\0micro\0");
        file_put_contents(
            $sources . '/main/internal_functions_cli.c',
            "\tphpext_standard_ptr,\n\tphpext_swoole_ptr,\n",
        );
        // The links name the objects in the order that the test writes into cli.order and micro.order.
        $this->executable($this->home . '/bin/make', 'for last in "$@"; do :; done; case "$last" in '
            . 'sapi/cli/php) echo "cc -Os $(cat ' . $this->home . '/cli.order) main/internal_functions_cli.o'
            . ' -o sapi/cli/php -lm";; '
            . 'micro) echo "cc -Os $(cat ' . $this->home . '/micro.order) main/internal_functions_cli.o'
            . ' -o sapi/micro/micro.sfx -lm";; '
            . 'main/internal_functions_cli.lo) echo "/bin/sh $PWD/libtool --silent --tag=CC --mode=compile '
            . $this->home . '/bin/table-cc -Imain/ -c main/internal_functions_cli.c -o main/internal_functions_cli.lo";; '
            . 'esac');
        $this->executable($this->home . '/bin/table-cc', 'echo "static zend_module_entry * const'
            . ' php_builtin_extensions[] = { &basic_functions_module, &swoole_module_entry };"');
        $this->executable($this->home . '/bin/nm', 'exit 0');
        $this->executable($this->home . '/bin/strip', 'exit 0');
        $this->executable($this->home . '/bin/php', 'echo \'["standard","8.4.27",[]]\'; '
            . 'echo \'["swoole","6.2.8",{"standard":"Required"}]\'');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->path) ? 'PATH=' . $this->path : 'PATH');
        parent::tearDown();
    }

    public function testListsAndNumbersTheObjectsByTheirPathsWhateverOrderTheBuildLinkedThemIn(): void
    {
        [$index, $files] = $this->export(self::OBJECTS);

        self::assertSame([
            [
                'file'     => 'core/0000-zend.o',
                'group'    => 'core',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'core/0001-basic_functions.o',
                'group'    => 'core',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'ext/swoole/0000-php_swoole.o',
                'group'    => 'swoole',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'ext/swoole/0001-swoole_server.o',
                'group'    => 'swoole',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'ext/swoole/0002-timer.o',
                'group'    => 'swoole',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'ext/swoole/0003-client.o',
                'group'    => 'swoole',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'ext/swoole/0004-timer.o',
                'group'    => 'swoole',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'core/0002-main.o',
                'group'    => 'core',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
            [
                'file'     => 'core/0003-php_cli.o',
                'group'    => 'core',
                'programs' => [
                    'cli',
                ],
            ],
            [
                'file'     => 'core/0004-php_micro.o',
                'group'    => 'core',
                'programs' => [
                    'micro',
                ],
            ],
        ], $index['objects']);
        // Each numbered file holds the object of its path, so two objects of one name keep their own.
        self::assertSame('the object ext/swoole/src/core/timer.o', $files['ext/swoole/0002-timer.o']);
        self::assertSame('the object ext/swoole/src/os/timer.o', $files['ext/swoole/0004-timer.o']);
        self::assertSame('the object Zend/zend.o', $files['core/0000-zend.o']);
        self::assertSame([
            'swoole' => '6.2.8',
        ], $index['extensions']);
        self::assertSame([
            'extensions' => [],
            'libraries'  => [],
            'system'     => [],
        ], $index['needs']['swoole']);
    }

    public function testKeepsTheSamePartsAndIndexWhenTheBuildLinksTheObjectsInAnotherOrder(): void
    {
        $first = $this->export(self::OBJECTS);

        self::assertSame($first, $this->export([
            'ext/swoole/src/core/timer.o',
            'sapi/micro/php_micro.o',
            'ext/swoole/ext-src/php_swoole.o',
            'main/main.o',
            'ext/swoole/src/network/client.o',
            'sapi/cli/php_cli.o',
            'ext/swoole/src/os/timer.o',
            'Zend/zend.o',
            'ext/swoole/ext-src/swoole_server.o',
            'ext/standard/basic_functions.o',
        ]));
    }

    /**
     * Exports the build with its links naming the objects in an order, and removes the set again.
     *
     * @param list<string> $order The objects in the order of the links; the CLI leaves out micro's own, micro the CLI's
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} The index, and the contents of each file of the
     *                                                                  set by its path in the set
     */
    private function export(array $order): array
    {
        $links = [
            'cli'   => 'sapi/micro/php_micro.o',
            'micro' => 'sapi/cli/php_cli.o',
        ];

        foreach ($links as $program => $without) {
            $objects = [];

            foreach ($order as $object) {
                if ($without !== $object) {
                    $objects[] = $object;
                }
            }

            file_put_contents($this->home . '/' . $program . '.order', implode(' ', $objects));
        }

        $directory = new PartsExporter(
            new Home(),
            $this->staticPhpCli('echo "│ swoole │  │"'),
            new ZigRelease(new Home()),
        )->export(
            $this->job,
            'recipe',
            new Runtime('8.4.27', $this->home . '/bin/php', $this->home . '/micro.sfx'),
            new BufferedOutput(),
        );
        $index = json_decode((string) file_get_contents($directory . '/index.json'), true);
        self::assertIsArray($index);
        $files = [];

        foreach (glob($directory . '/{*,*/*,*/*/*}', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                $files[substr($file, strlen($directory) + 1)] = (string) file_get_contents($file);
            }
        }

        ksort($files);
        Directory::remove($directory);

        return [
            $index,
            $files,
        ];
    }
}
