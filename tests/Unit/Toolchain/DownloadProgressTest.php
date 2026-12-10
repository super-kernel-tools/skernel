<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\TestCase;
use Src\Toolchain\DownloadProgress;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function usleep;

final class DownloadProgressTest extends TestCase
{
    public function testDrawsAProgressBarOnATerminal(): void
    {
        $output = $this->terminal();
        $progress = new DownloadProgress($output, 20_000_000);

        self::assertStringStartsWith('  0.0 MB of 20.0 MB [>', $output->fetch());
        usleep(150_000);
        $progress->advance(5_000_000, 0.0);

        self::assertMatchesRegularExpression(
            '~  5\.0 MB of 20\.0 MB \[=+>-+\]  25%  \d+\.\d MB/s~',
            $output->fetch(),
        );
    }

    public function testDrawsTheAmountWhenTheServerAnnouncesNoLength(): void
    {
        $output = $this->terminal();
        $progress = new DownloadProgress($output, null);

        usleep(150_000);
        $progress->advance(5_000, 0.0);

        self::assertMatchesRegularExpression('~  0\.0 MB  \d+ kB/s~', $output->fetch());
    }

    public function testSaysForHowLongNothingArrives(): void
    {
        $output = $this->terminal();
        $progress = new DownloadProgress($output, 20_000_000);

        usleep(150_000);
        $progress->advance(5_000_000, 2.9);
        self::assertStringNotContainsString('no data', $output->fetch());
        usleep(150_000);
        $progress->advance(5_000_000, 12.4);

        self::assertStringContainsString('no data for 12 s', $output->fetch());
    }

    public function testRemovesTheProgressBarAtTheEnd(): void
    {
        $output = $this->terminal();
        $progress = new DownloadProgress($output, 20_000_000);
        $output->fetch();

        $progress->finish();

        // The cursor returns to the first column of the cleared line, where the next output begins.
        self::assertStringStartsWith("\x1b[1G\x1b[2K", $output->fetch());
    }

    public function testWritesALineEveryIntervalIntoALog(): void
    {
        $output = new BufferedOutput();
        $progress = new DownloadProgress($output, 20_000_000, 0);

        $progress->advance(5_000_000, 0.0);
        $progress->advance(5_000_000, 12.4);
        $progress->finish();

        self::assertMatchesRegularExpression(
            "~\A  5\.0 MB of 20\.0 MB, \d+\.\d MB/s\n  5\.0 MB of 20\.0 MB, no data for 12 s\n\z~",
            $output->fetch(),
        );
    }

    public function testShowsTheRecentSpeedInsteadOfTheAverage(): void
    {
        $output = new BufferedOutput();
        $progress = new DownloadProgress($output, 20_000_000, 0);

        $progress->advance(10_000_000, 0.0);
        $output->fetch();
        usleep(200_000);
        $progress->advance(10_050_000, 0.0);

        self::assertMatchesRegularExpression('~, \d{1,3} kB/s\n~', $output->fetch());
    }

    public function testKeepsALogOfAShortDownloadEmpty(): void
    {
        $output = new BufferedOutput();
        $progress = new DownloadProgress($output, 20_000_000);

        $progress->advance(20_000_000, 0.0);
        $progress->finish();

        self::assertSame('', $output->fetch());
    }

    private function terminal(): BufferedOutput
    {
        return new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
    }
}
