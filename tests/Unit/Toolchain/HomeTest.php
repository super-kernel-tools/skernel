<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Toolchain\Home;
use Symfony\Component\Process\Process;

use function array_key_exists;
use function getcwd;
use function getenv;
use function putenv;
use function sys_get_temp_dir;

final class HomeTest extends ToolchainTestCase
{
    public function testTheSKERNELHomeVariableOverridesTheUsersHome(): void
    {
        self::assertSame($this->home, new Home()->directory());
    }

    public function testDefaultsToADirectoryInTheUsersHome(): void
    {
        putenv('SKERNEL_HOME');
        putenv('HOME=/home/someone/');

        try {
            self::assertSame('/home/someone/.skernel', new Home()->directory());
        } finally {
            putenv('HOME=' . $_SERVER['HOME']);
        }
    }

    public function testResolvesARelativeHomeAgainstTheWorkingDirectory(): void
    {
        putenv('SKERNEL_HOME=homes/./skernel/');

        self::assertSame(getcwd() . '/homes/./skernel', new Home()->directory());
    }

    public function testAnchorsARelativeHomeSoThatAProcessStartedElsewhereUsesTheSameHome(): void
    {
        $server = array_key_exists('SKERNEL_HOME', $_SERVER) ? $_SERVER['SKERNEL_HOME'] : null;
        $expected = getcwd() . '/homes/skernel';
        putenv('SKERNEL_HOME=homes/skernel');
        $_SERVER['SKERNEL_HOME'] = 'homes/skernel';

        try {
            new Home()->anchor();

            self::assertSame($expected, getenv('SKERNEL_HOME'));
            self::assertSame($expected, $_SERVER['SKERNEL_HOME']);

            $process = new Process([
                'sh',
                '-c',
                'printf %s "$SKERNEL_HOME"',
            ], sys_get_temp_dir());
            $process->mustRun();

            self::assertSame($expected, $process->getOutput());
            self::assertSame($expected, new Home()->directory());
        } finally {
            if (null === $server) {
                unset($_SERVER['SKERNEL_HOME']);
            } else {
                $_SERVER['SKERNEL_HOME'] = $server;
            }
        }
    }

    public function testLeavesAnAbsoluteHomeAsItIs(): void
    {
        new Home()->anchor();

        self::assertSame($this->home, getenv('SKERNEL_HOME'));
    }
}
