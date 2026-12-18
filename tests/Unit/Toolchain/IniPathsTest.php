<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Toolchain\IniPaths;
use Symfony\Component\Console\Exception\RuntimeException;

#[RequiresOperatingSystemFamily('Linux')]
final class IniPathsTest extends ToolchainTestCase
{
    public function testAcceptsAPhpWithoutConfigurationPaths(): void
    {
        $this->executable($this->home . '/php', 'echo \'["",""]\'');

        IniPaths::assertNone($this->home . '/php');

        $this->addToAssertionCount(1);
    }

    public function testRejectsAPhpThatReadsAConfigurationOfTheMachine(): void
    {
        $this->executable($this->home . '/php', 'echo \'["/usr/local/etc/php","/usr/local/etc/php/conf.d"]\'');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'static-php-cli built a PHP that reads its configuration from /usr/local/etc/php and'
            . ' /usr/local/etc/php/conf.d, where a managed PHP reads none.',
        );

        IniPaths::assertNone($this->home . '/php');
    }

    public function testRejectsAPhpThatCannotReportItsPaths(): void
    {
        $this->executable($this->home . '/php', 'exit 1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to read the configuration paths of ' . $this->home . '/php.');

        IniPaths::assertNone($this->home . '/php');
    }
}
