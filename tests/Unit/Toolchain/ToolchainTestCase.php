<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Tests\Support\PartsSetStandIn;
use Src\Tests\Support\PartsStoreStandIn;
use Src\Toolchain\DailyCache;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\Platform;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigMirrors;

use function chmod;
use function dirname;
use function file_put_contents;
use function getenv;
use function is_string;
use function mkdir;
use function putenv;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

/**
 * Points SKERNEL_HOME at a temporary directory for each test so that no test reads or writes the user's home, and
 * unsets SKERNEL_PARTS_STORE so that no test reads the user's mirror.
 */
abstract class ToolchainTestCase extends TestCase
{
    protected string $home;

    private string|false $previousHome;

    private string|false $previousStore;

    protected function setUp(): void
    {
        $home = tempnam(sys_get_temp_dir(), 'skernel-home-');
        self::assertIsString($home);
        self::assertTrue(unlink($home) && mkdir($home, 0o700));
        $this->home = $home;
        $this->previousHome = getenv('SKERNEL_HOME');
        putenv('SKERNEL_HOME=' . $home);
        $this->previousStore = getenv('SKERNEL_PARTS_STORE');
        putenv('SKERNEL_PARTS_STORE');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->previousHome) ? 'SKERNEL_HOME=' . $this->previousHome : 'SKERNEL_HOME');
        putenv(is_string($this->previousStore) ? 'SKERNEL_PARTS_STORE=' . $this->previousStore : 'SKERNEL_PARTS_STORE');
        Directory::remove($this->home);
    }

    /** Installs a static-php-cli script and a Zig that needs no download */
    protected function staticPhpCli(string $script): StaticPhpCli
    {
        $staticPhpCli = new StaticPhpCli(new Home(), new ZigMirrors(new DailyCache(new Home())));
        $packages = $this->home . '/pkgroot/' . Platform::current();
        $this->executable($this->home . '/tools/spc/' . $staticPhpCli->version() . '/spc', $script);
        $this->executable($packages . '/zig/zig', 'echo 0.17.1');

        foreach ([
            'zig-cc',
            'zig-c++',
            'zig-ar',
            'zig-ld.lld',
            'zig-ranlib',
            'zig-objcopy',
        ] as $wrapper) {
            $this->executable($packages . '/zig/' . $wrapper, 'exit 0');
        }

        return $staticPhpCli;
    }

    /**
     * Publishes a set of parts below `store/` in the home, where a PartsStore built by partsStore() reads the release
     * of its PHP version and recipe, as the parts store publishes it. The set also has a license.
     *
     * @param array<string, mixed> $index The entries of the set's index, as PartsSetStandIn takes them
     *
     * @return array<string, mixed> The published index
     */
    protected function publishParts(string $recipe, array $index): array
    {
        $set = $this->home . '/store-source/' . uniqid('set-', true);
        PartsSetStandIn::write($set, [
            'recipe' => $recipe,
            ...$index,
        ]);
        @mkdir($set . '/license', 0o700);
        self::assertNotFalse(file_put_contents($set . '/license/php_0.txt', 'The PHP License'));
        $published = PartsStoreStandIn::publish($set, $this->store($recipe, $index['php'] ?? '8.4.29'));
        Directory::remove($set);

        return $published;
    }

    /** The directory of the release of the parts of a PHP version and recipe, which publishParts() writes */
    protected function store(string $recipe, string $version = '8.4.29'): string
    {
        return $this->home . '/store/php-' . $version . '-' . $recipe;
    }

    /** Reads the parts store below `store/` in the home instead of on the network */
    protected function partsStore(): PartsStore
    {
        return new PartsStore(new Home(), 'file://' . $this->home . '/store/');
    }

    protected function executable(string $path, string $script): void
    {
        @mkdir(dirname($path), 0o700, true);
        self::assertNotFalse(file_put_contents($path, "#!/bin/sh\n" . $script . "\n"));
        self::assertTrue(chmod($path, 0o755));
    }
}
