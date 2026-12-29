<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\Parts\Exception\PartsStoreAddressException;
use Src\Toolchain\Parts\PartsStoreAddress;

use function getenv;
use function is_string;
use function putenv;

final class PartsStoreAddressTest extends TestCase
{
    private const string STORE = 'https://github.com/super-kernel-tools/parts/releases/download/';

    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv('SKERNEL_PARTS_STORE');
        putenv('SKERNEL_PARTS_STORE');
    }

    protected function tearDown(): void
    {
        putenv(is_string($this->previous) ? 'SKERNEL_PARTS_STORE=' . $this->previous : 'SKERNEL_PARTS_STORE');
    }

    public function testIsTheReleasesOfThePartsRepositoryWithoutTheVariable(): void
    {
        self::assertSame(self::STORE, new PartsStoreAddress()->releases());
    }

    public function testTakesAnEmptyVariableAsUnset(): void
    {
        putenv('SKERNEL_PARTS_STORE=');

        self::assertSame(self::STORE, new PartsStoreAddress()->releases());
    }

    public function testIsTheMirrorThatTheVariableNames(): void
    {
        putenv('SKERNEL_PARTS_STORE=https://mirror.example.com/skernel-parts/');

        self::assertSame('https://mirror.example.com/skernel-parts/', new PartsStoreAddress()->releases());
    }

    public function testAddsTheSlashThatTheMirrorLacks(): void
    {
        putenv('SKERNEL_PARTS_STORE=https://mirror.example.com/skernel-parts');

        self::assertSame('https://mirror.example.com/skernel-parts/', new PartsStoreAddress()->releases());
    }

    public function testRefusesAPlainHttpAddress(): void
    {
        putenv('SKERNEL_PARTS_STORE=http://mirror.example.com/skernel-parts/');

        self::assertRefused(
            "SKERNEL_PARTS_STORE must be an https:// address, not 'http://mirror.example.com/skernel-parts/'.",
        );
    }

    public function testRefusesAnAddressWithoutAScheme(): void
    {
        putenv('SKERNEL_PARTS_STORE=mirror.example.com/skernel-parts/');

        self::assertRefused(
            "SKERNEL_PARTS_STORE must be an https:// address, not 'mirror.example.com/skernel-parts/'.",
        );
    }

    private static function assertRefused(string $message): void
    {
        try {
            new PartsStoreAddress()->releases();
            self::fail('The address must be refused.');
        } catch (PartsStoreAddressException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
    }
}
