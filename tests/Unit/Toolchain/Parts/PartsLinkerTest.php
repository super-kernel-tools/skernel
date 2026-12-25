<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Support\PartsSetStandIn;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Parts\PartsLinker;
use Src\Toolchain\Parts\PartsSet;
use Src\Toolchain\Zig;
use Symfony\Component\Console\Exception\RuntimeException;

use function file;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function json_encode;
use function mkdir;

use const FILE_IGNORE_NEW_LINES;

/**
 * Links from a set of parts that the test writes, with a Zig that records its commands.
 */
final class PartsLinkerTest extends ToolchainTestCase
{
    public function testTakesWhatTheChosenExtensionsNeedFromTheSet(): void
    {
        $set = $this->set('x86_64-linux-musl');

        self::assertSame([
            'extensions' => [
                'curl',
                'openssl',
                'swoole',
            ],
            'libraries' => [
                'libcrypto.a',
                'libcurl.a',
                'libssl.a',
                'libz.a',
            ],
            'system' => [],
        ], $set->closure([
            'swoole',
        ]));
        self::assertTrue($set->covers([
            'phar',
            'swoole',
        ]));
        self::assertFalse($set->covers([
            'gd',
        ]));
    }

    public function testLinksTheCliOnLinuxWithATableOfTheChosenExtensions(): void
    {
        $set = $this->set('x86_64-linux-musl');

        PartsLinker::link($set, [
            'phar',
            'swoole',
        ], 'cli', $this->home . '/php', $this->zig(), $this->work());

        $parts = $set->directory;
        self::assertSame([
            '-target x86_64-linux-musl -fPIC -Os -fvisibility=hidden -c ' . $this->home . '/work/table.c -o '
            . $this->home . '/work/table.o',
            '-target x86_64-linux-musl -static -s ' . $parts . '/core/0000-main.o ' . $parts . '/core/0001-php_cli.o '
            . $parts . '/ext/phar/0003-phar.cli.o ' . $parts . '/ext/swoole/0004-swoole.o '
            . $parts . '/ext/curl/0005-interface.o ' . $parts . '/ext/openssl/0006-openssl.o '
            . $this->home . '/work/table.o ' . $parts . '/lib/libcurl.a ' . $parts . '/lib/libssl.a '
            . $parts . '/lib/libcrypto.a ' . $parts . '/lib/libz.a -lpthread -o ' . $this->home . '/php',
        ], $this->commands());
        self::assertSame(
            "typedef struct _zend_module_entry zend_module_entry;\n"
            . "extern zend_module_entry date_module_entry;\n"
            . "extern zend_module_entry openssl_module_entry;\n"
            . "extern zend_module_entry phar_module_entry;\n"
            . "extern zend_module_entry curl_module_entry;\n"
            . "extern zend_module_entry swoole_module_entry;\n"
            . "int php_register_extensions(zend_module_entry * const * ptr, int count);\n"
            . "static zend_module_entry * const php_builtin_extensions[] = {\n"
            . "\t&date_module_entry,\n\t&openssl_module_entry,\n\t&phar_module_entry,\n\t&curl_module_entry,\n"
            . "\t&swoole_module_entry,\n"
            . "};\n"
            . "__attribute__((visibility(\"default\"))) int php_register_internal_extensions(void)\n{\n"
            . "\treturn php_register_extensions(php_builtin_extensions, 5);\n}\n"
            . "typedef struct _zend_extension zend_extension;\n"
            . "extern void zend_register_extension(zend_extension *new_extension, void *handle);\n"
            . "int zend_load_static_extensions(void)\n{\n\treturn 0;\n}\n",
            file_get_contents($this->home . '/work/table.c'),
        );
    }

    public function testLinksMicroOnMacosWithItsVariantsAndTheStubsOfTheSystem(): void
    {
        $set = $this->set('aarch64-macos.12.0-none');

        PartsLinker::link($set, [
            'opcache',
            'phar',
        ], 'micro', $this->home . '/micro.sfx', $this->zig(), $this->work());

        $parts = $set->directory;
        self::assertSame(
            '-target aarch64-macos.12.0-none -static ' . $parts . '/core/0000-main.o '
            . $parts . '/core/0002-php_micro.o '
            . $parts . '/ext/phar/0003-phar.micro.o ' . $parts . '/ext/opcache/0007-ZendAccelerator.o '
            . $this->home . '/work/table.o ' . $parts . '/lib/libz.a -lpthread ' . $parts . '/stubs/libresolv.9.tbd -o '
            . $this->home . '/micro.sfx',
            $this->commands()[1],
        );
        self::assertStringContainsString(
            "extern zend_extension opcache_zend_extension_entry;\n"
            . "int zend_load_static_extensions(void)\n{\n"
            . "\tzend_register_extension(&opcache_zend_extension_entry, 0);\n\treturn 0;\n}\n",
            (string) file_get_contents($this->home . '/work/table.c'),
        );
    }

    public function testReportsWhatZigSaysWhenTheLinkFails(): void
    {
        $this->executable(
            $this->home . '/zig',
            'case "$*" in *" -c "*) : > "${10}";; *) echo "error: undefined symbol: _foo" >&2; exit 1;; esac',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'Zig could not link the CLI of PHP 8.4.29 from its parts (exit status 1): error: undefined symbol: _foo',
        );

        PartsLinker::link($this->set('x86_64-linux-musl'), [
            'phar',
        ], 'cli', $this->home . '/php', $this->zig(), $this->work());
    }

    public function testLinksNoPartThatDoesNotMatchItsDigest(): void
    {
        $set = $this->set('x86_64-linux-musl');
        file_put_contents($set->directory . '/ext/swoole/0004-swoole.o', 'changed');

        try {
            PartsLinker::link($set, [
                'swoole',
            ], 'cli', $this->home . '/php', $this->zig(), $this->work());
            self::fail('A part that does not match its digest was linked.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The part ext/swoole/0004-swoole.o in ' . $set->directory . ' does not match its digest.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/zig.log');
    }

    public function testReadsNoSetWhoseIndexLacksWhatALinkReads(): void
    {
        $set = $this->set('x86_64-linux-musl');
        $index = $set->index;
        unset($index['target']);
        file_put_contents($set->directory . '/index.json', (string) json_encode($index));

        self::assertNull(PartsSet::read($set->directory));

        $index = $set->index;
        $index['objects'][0]['programs'] = 'cli';
        file_put_contents($set->directory . '/index.json', (string) json_encode($index));

        self::assertNull(PartsSet::read($set->directory));
    }

    /** Writes a set whose index names a core, five extensions, and the libraries that they need */
    private function set(string $target): PartsSet
    {
        $directory = $this->home . '/parts/set';
        $objects = [
            [
                'core/0000-main.o',
                'core',
                [
                    'cli',
                    'micro',
                ],
            ],
            [
                'core/0001-php_cli.o',
                'core',
                [
                    'cli',
                ],
            ],
            [
                'core/0002-php_micro.o',
                'core',
                [
                    'micro',
                ],
            ],
            [
                'ext/phar/0003-phar.o',
                'phar',
                [
                    'cli',
                    'micro',
                ],
                [
                    'cli',
                    'micro',
                ],
            ],
            [
                'ext/swoole/0004-swoole.o',
                'swoole',
                [
                    'cli',
                    'micro',
                ],
            ],
            [
                'ext/curl/0005-interface.o',
                'curl',
                [
                    'cli',
                    'micro',
                ],
            ],
            [
                'ext/openssl/0006-openssl.o',
                'openssl',
                [
                    'cli',
                    'micro',
                ],
            ],
            [
                'ext/opcache/0007-ZendAccelerator.o',
                'opcache',
                [
                    'cli',
                    'micro',
                ],
            ],
        ];
        $index = [
            'format'   => PartsExporter::FORMAT,
            'php'      => '8.4.29',
            'platform' => 'linux-x86_64',
            'target'   => $target,
            'programs' => [
                'cli' => [
                    'flags' => [
                        '-static',
                        '-lpthread',
                    ],
                    'libraries' => [
                        'libcurl.a',
                        'libssl.a',
                        'libcrypto.a',
                        'libz.a',
                    ],
                ],
                'micro' => [
                    'flags' => [
                        '-static',
                        '-lpthread',
                    ],
                    'libraries' => [
                        'libcurl.a',
                        'libssl.a',
                        'libcrypto.a',
                        'libz.a',
                    ],
                ],
            ],
            'objects' => [],
            'table'   => [
                [
                    'extension' => 'date',
                    'symbol'    => 'date_module_entry',
                    'always'    => true,
                ],
                [
                    'extension' => 'openssl',
                    'symbol'    => 'openssl_module_entry',
                    'always'    => false,
                ],
                [
                    'extension' => 'phar',
                    'symbol'    => 'phar_module_entry',
                    'always'    => false,
                ],
                [
                    'extension' => 'curl',
                    'symbol'    => 'curl_module_entry',
                    'always'    => false,
                ],
                [
                    'extension' => 'swoole',
                    'symbol'    => 'swoole_module_entry',
                    'always'    => false,
                ],
            ],
            'loader'          => true,
            'zend-extensions' => [
                [
                    'extension' => 'opcache',
                    'symbol'    => 'opcache_zend_extension_entry',
                ],
            ],
            'stubs' => [
                '/usr/lib/libresolv.9.dylib' => 'stubs/libresolv.9.tbd',
            ],
            'extensions' => [
                'curl'    => '8.4.29',
                'opcache' => '8.4.29',
                'openssl' => '8.4.29',
                'phar'    => '8.4.29',
                'swoole'  => '6.2.7',
            ],
            'needs' => [
                'core' => [
                    'extensions' => [],
                    'libraries'  => [
                        'libz.a',
                    ],
                    'system' => [],
                ],
                'phar' => [
                    'extensions' => [],
                    'libraries'  => [],
                    'system'     => [],
                ],
                'opcache' => [
                    'extensions' => [],
                    'libraries'  => [],
                    'system'     => [
                        '/usr/lib/libresolv.9.dylib',
                    ],
                ],
                'swoole' => [
                    'extensions' => [
                        'curl',
                        'openssl',
                    ],
                    'libraries' => [
                        'libssl.a',
                    ],
                    'system' => [],
                ],
                'curl' => [
                    'extensions' => [],
                    'libraries'  => [
                        'libcurl.a',
                    ],
                    'system' => [],
                ],
                'openssl' => [
                    'extensions' => [],
                    'libraries'  => [
                        'libssl.a',
                    ],
                    'system' => [],
                ],
            ],
            'library-needs' => [
                'libcurl.a' => [
                    'libraries' => [
                        'libssl.a',
                        'libz.a',
                    ],
                    'system' => [],
                ],
                'libssl.a' => [
                    'libraries' => [
                        'libcrypto.a',
                    ],
                    'system' => [],
                ],
                'libcrypto.a' => [
                    'libraries' => [],
                    'system'    => [],
                ],
                'libz.a' => [
                    'libraries' => [],
                    'system'    => [],
                ],
            ],
        ];

        foreach ($objects as $object) {
            $index['objects'][] = [
                'file'     => $object[0],
                'group'    => $object[1],
                'programs' => $object[2],
                ...isset($object[3]) ? [
                    'variants' => $object[3],
                ] : [],
            ];
        }

        PartsSetStandIn::write($directory, $index);
        $set = PartsSet::read($directory);
        self::assertNotNull($set);

        return $set;
    }

    /** A Zig that records the arguments after `cc` of each call and writes the file that it is asked for */
    private function zig(): Zig
    {
        if (!is_file($this->home . '/zig')) {
            $this->executable($this->home . '/zig', 'shift; echo "$*" >> ' . $this->home . '/zig.log; '
                . 'for last in "$@"; do :; done; : > "$last"');
        }

        return new Zig($this->home . '/zig', []);
    }

    private function work(): string
    {
        @mkdir($this->home . '/work', 0o700, true);

        return $this->home . '/work';
    }

    /** @return list<string> */
    private function commands(): array
    {
        return file($this->home . '/zig.log', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
