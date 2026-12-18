<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\Runtime;

final class RuntimeTest extends TestCase
{
    public function testStartsTheCliWithoutConfigurationButTheGivenSettings(): void
    {
        $runtime = new Runtime('8.4.27', '/home/runtimes/php', '/home/runtimes/micro.sfx');

        self::assertSame([
            '/home/runtimes/php',
            '-n',
        ], $runtime->command());
        self::assertSame([
            '/home/runtimes/php',
            '-n',
            '-d',
            'memory_limit=512M',
            '-d',
            'error_reporting=E_ALL & ~E_DEPRECATED',
        ], $runtime->command([
            'memory_limit'    => '512M',
            'error_reporting' => 'E_ALL & ~E_DEPRECATED',
        ]));
    }
}
