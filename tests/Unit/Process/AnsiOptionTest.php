<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Process;

use PHPUnit\Framework\TestCase;
use Src\Process\AnsiOption;
use Symfony\Component\Console\Output\BufferedOutput;

final class AnsiOptionTest extends TestCase
{
    public function testAsksForColorsWhenTheOutputIsDecorated(): void
    {
        self::assertSame('--ansi', AnsiOption::matching(new BufferedOutput(decorated: true)));
    }

    public function testTurnsColorsOffWhenTheOutputIsNotDecorated(): void
    {
        self::assertSame('--no-ansi', AnsiOption::matching(new BufferedOutput()));
    }
}
