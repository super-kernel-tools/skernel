<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\DailyCache;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsExporter;
use Src\Toolchain\Parts\PartsRuntime;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Src\Toolchain\StaticPhpCli;
use Symfony\Component\Console\Output\BufferedOutput;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;

/**
 * Links runtimes from sets of parts that the test writes, with a Zig that writes a PHP which reports the version of
 * swoole that the set names.
 */
final class PartsRuntimeTest extends ToolchainTestCase
{
    private const string RECIPE = '0123456789abcdef';

    private StaticPhpCli $staticPhpCli;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staticPhpCli = $this->staticPhpCli('exit 0');
        $this->zigWritingPhp();
    }

    public function testLinksTheRuntimeFromASetThatServesIt(): void
    {
        $this->set('swoole', [
            'phar'      => '8.4.29',
            'sockets'   => '8.4.29',
            'swoole'    => '6.2.4',
            'tokenizer' => '8.4.29',
        ]);
        $runtime = $this->runtime();
        $output = new BufferedOutput();

        self::assertTrue($this->parts()->install($runtime, self::RECIPE, $this->swoole(), [
            'swoole' => '6.2.4',
        ], $output));
        self::assertSame(
            'Linking PHP 8.4.29 for ' . Platform::current() . ' with the extensions phar, swoole, tokenizer, and with '
            . "sockets, which they need, from the parts that a build on this machine kept.\n"
            . "Zig prepares itself for this machine once, which takes up to a minute.\n",
            $output->fetch(),
        );
        self::assertFileExists($runtime->php);
        self::assertFileExists($runtime->micro);
        $manifest = json_decode((string) file_get_contents(dirname($runtime->php) . '/manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame([
            'swoole' => '6.2.4',
        ], $manifest['extension-versions']);
        self::assertSame(self::RECIPE . '/swoole', $manifest['parts']);
        self::assertSame([
            'phar',
            'sockets',
            'swoole',
            'tokenizer',
        ], $manifest['linked-extensions']);
        self::assertDirectoryDoesNotExist($this->home . '/work/' . 'parts');
    }

    public function testLinksFromTheServingSetWithTheFewestExtensions(): void
    {
        $this->set('large', [
            'curl'      => '8.4.29',
            'phar'      => '8.4.29',
            'sockets'   => '8.4.29',
            'swoole'    => '6.2.4',
            'tokenizer' => '8.4.29',
        ]);
        $this->set('small', [
            'phar'      => '8.4.29',
            'sockets'   => '8.4.29',
            'swoole'    => '6.2.4',
            'tokenizer' => '8.4.29',
        ]);
        $runtime = $this->runtime();

        self::assertTrue($this->parts()->install($runtime, self::RECIPE, $this->swoole(), [
            'swoole' => '6.2.4',
        ], new BufferedOutput()));
        $manifest = json_decode((string) file_get_contents(dirname($runtime->php) . '/manifest.json'), true);
        self::assertSame(self::RECIPE . '/small', is_array($manifest) ? $manifest['parts'] : null);
    }

    public function testLinksNothingWhenNoSetServesTheRuntime(): void
    {
        // A set without the extension, one with another version than the selected, and one of another format.
        $this->set('without-swoole', [
            'phar'      => '8.4.29',
            'tokenizer' => '8.4.29',
        ]);
        $this->set('other-version', [
            'phar'      => '8.4.29',
            'swoole'    => '6.2.3',
            'tokenizer' => '8.4.29',
        ]);
        $this->set('other-format', [
            'phar'      => '8.4.29',
            'swoole'    => '6.2.4',
            'tokenizer' => '8.4.29',
        ], PartsExporter::FORMAT + 1);
        $output = new BufferedOutput();

        self::assertFalse($this->parts()->install($this->runtime(), self::RECIPE, $this->swoole(), [
            'swoole' => '6.2.4',
        ], $output));
        self::assertSame('', $output->fetch());
        self::assertFileDoesNotExist($this->runtime()->php);
    }

    public function testAcceptsAVersionThatTheInstallationAllowsWhenNoneIsSelected(): void
    {
        $this->set('swoole', [
            'phar'      => '8.4.29',
            'sockets'   => '8.4.29',
            'swoole'    => '6.2.4',
            'tokenizer' => '8.4.29',
        ]);

        self::assertTrue(
            $this->parts()->install($this->runtime(), self::RECIPE, $this->swoole(), [], new BufferedOutput()),
        );
        $rejecting = new ExtensionRequirements([
            'phar',
            'swoole',
            'tokenizer',
        ], [
            'swoole' => [
                '>=6.3',
            ],
        ]);

        self::assertFalse(
            $this->parts()->install($this->runtime('other'), self::RECIPE, $rejecting, [], new BufferedOutput()),
        );
    }

    private function parts(): PartsRuntime
    {
        return new PartsRuntime(
            new Home(),
            $this->staticPhpCli,
            new ExtensionVersions(new DailyCache(new Home())),
            new PartsExporter(new Home(), $this->staticPhpCli),
        );
    }

    private function swoole(): ExtensionRequirements
    {
        return new ExtensionRequirements([
            'phar',
            'swoole',
            'tokenizer',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]);
    }

    private function runtime(string $key = 'key'): Runtime
    {
        $directory = $this->home . '/runtimes/' . Platform::current() . '/php-8.4.29/' . $key;

        return new Runtime('8.4.29', $directory . '/php', $directory . '/micro.sfx');
    }

    /**
     * Writes a set whose core needs nothing, and whose swoole needs sockets.
     *
     * @param array<string, string> $extensions The version of each extension, by extension
     */
    private function set(string $name, array $extensions, int $format = PartsExporter::FORMAT): void
    {
        $directory = new PartsExporter(
            new Home(),
            $this->staticPhpCli,
        )->directory('8.4.29', self::RECIPE) . '/' . $name;
        self::assertTrue(mkdir($directory, 0o700, true));
        $needs = [
            'core' => [
                'extensions' => [],
                'libraries'  => [],
                'system'     => [],
            ],
        ];
        $objects = [];

        foreach ($extensions as $extension => $version) {
            $needs[$extension] = [
                'extensions' => 'swoole' === $extension ? [
                    'sockets',
                ] : [],
                'libraries' => [],
                'system'    => [],
            ];
            $objects[] = [
                'file'     => 'ext/' . $extension . '/0000-' . $extension . '.o',
                'group'    => $extension,
                'programs' => [
                    'cli',
                    'micro',
                ],
            ];
        }

        file_put_contents($directory . '/index.json', (string) json_encode([
            'format'   => $format,
            'php'      => '8.4.29',
            'platform' => Platform::current(),
            'target'   => 'x86_64-linux-musl',
            'programs' => [
                'cli' => [
                    'flags'     => [],
                    'libraries' => [],
                ],
                'micro' => [
                    'flags'     => [],
                    'libraries' => [],
                ],
            ],
            'objects'       => $objects,
            'table'         => [],
            'loader'        => false,
            'stubs'         => [],
            'extensions'    => $extensions,
            'needs'         => $needs,
            'library-needs' => [],
        ]));
    }

    /** A Zig whose link writes a PHP that reports swoole 6.2.4, no configuration, and every function */
    private function zigWritingPhp(): void
    {
        $this->executable($this->home . '/pkgroot/' . Platform::current() . '/zig/zig', 'case "$1" in '
            . 'version) echo 0.17.1;; '
            . 'cc) for last in "$@"; do :; done; '
            . 'printf \'#!/bin/sh\ncase "$3" in *PHP_CONFIG_FILE_PATH*) echo \047["",""]\047;; '
            . '*function_exists*) echo \047[]\047;; *) echo \047["6.2.4"]\047;; esac\n\' > "$last";; esac');
    }
}
