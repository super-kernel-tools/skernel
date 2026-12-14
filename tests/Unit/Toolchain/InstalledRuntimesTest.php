<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Home;
use Src\Toolchain\InstalledRuntimes;
use Src\Toolchain\Platform;

use function file_put_contents;
use function json_encode;
use function mkdir;
use function touch;

final class InstalledRuntimesTest extends ToolchainTestCase
{
    public function testFindsTheLatestInstalledVersionThatTheConstraintAllows(): void
    {
        $this->install('8.4.27', 'a', [
            'phar',
        ]);
        $this->install('8.4.28', 'b', [
            'phar',
        ]);
        $this->install('8.5.1', 'c', [
            'phar',
        ]);

        $runtime = $this->runtimes()->find(new ExtensionRequirements([
            'phar',
        ]), '8.4.*');

        self::assertSame('8.4.28', $runtime?->version);
        self::assertSame($this->home . '/runtimes/' . Platform::current() . '/php-8.4.28/b/php', $runtime->php);
        self::assertSame('8.5.1', $this->runtimes()->find(new ExtensionRequirements([
            'phar',
        ]), null)?->version);
    }

    public function testRequiresExactlyTheExtensionsAtAcceptedVersions(): void
    {
        $this->install('8.4.27', 'a', [
            'phar',
            'swoole',
        ], [
            'swoole' => '6.1.0',
        ]);
        $this->install('8.4.28', 'b', [
            'phar',
            'swoole',
            'tokenizer',
        ], [
            'swoole' => '6.2.4',
        ]);

        $swoole = new ExtensionRequirements([
            'phar',
            'swoole',
        ], [
            'swoole' => [
                '^6.1',
            ],
        ]);

        self::assertSame('8.4.27', $this->runtimes()->find($swoole, null)?->version);
        self::assertNull($this->runtimes()->find(new ExtensionRequirements([
            'phar',
            'swoole',
        ], [
            'swoole' => [
                '>=6.2',
            ],
        ]), null));
    }

    public function testIgnoresARuntimeWithoutAReadableManifestOrPhp(): void
    {
        $this->install('8.4.27', 'a', [
            'phar',
        ]);
        $directory = $this->home . '/runtimes/' . Platform::current() . '/php-8.4.28/b';
        self::assertTrue(mkdir($directory, 0o700, true));
        self::assertTrue(touch($directory . '/php') && touch($directory . '/manifest.json'));
        $this->install('8.4.29', 'c', [
            'phar',
        ], [], false);

        self::assertSame('8.4.27', $this->runtimes()->find(new ExtensionRequirements([
            'phar',
        ]), null)?->version);
    }

    public function testFindsNothingInAnEmptyHome(): void
    {
        self::assertNull($this->runtimes()->find(new ExtensionRequirements([
            'phar',
        ]), null));
    }

    private function runtimes(): InstalledRuntimes
    {
        return new InstalledRuntimes(new Home());
    }

    /**
     * @param list<string>          $extensions
     * @param array<string, string> $versions   The versions of the versioned extensions
     */
    private function install(
        string $php,
        string $key,
        array  $extensions,
        array  $versions = [],
        bool   $binary = true,
    ): void
    {
        $directory = $this->home . '/runtimes/' . Platform::current() . '/php-' . $php . '/' . $key;
        self::assertTrue(mkdir($directory, 0o700, true));
        self::assertNotFalse(file_put_contents($directory . '/manifest.json', (string) json_encode([
            'php'                => $php,
            'extensions'         => $extensions,
            'extension-versions' => $versions,
            'platform'           => Platform::current(),
        ])));

        if ($binary) {
            self::assertTrue(touch($directory . '/php'));
        }
    }
}
