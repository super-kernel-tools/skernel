<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;

use function hrtime;
use function max;
use function sprintf;

/**
 * Shows how much of a download has arrived, and for how long nothing has.
 *
 * Output that can redraw a line, as on a terminal, shows a progress bar until the download ends. Any other output, such
 * as a log, gets a line every few seconds.
 *
 * @internal
 */
final class DownloadProgress
{
    /** Seconds without data after which the progress says so instead of naming the speed */
    private const int SILENCE = 3;

    /** Seconds over which the progress bar measures the speed */
    private const int WINDOW = 2;

    /** Seconds between redraws of the progress bar */
    private const float REDRAW = 0.1;

    /** The length in the amount shown, or nothing when the server announced none */
    private readonly string $total;

    private readonly ?ProgressBar $bar;

    /** When the measurement of the speed began */
    private float $since;

    /** The bytes received when it began */
    private int $base = 0;

    /** The bytes per second of the last measurement, so that a network that slows down does not hide in an average */
    private float $speed = 0.0;

    /**
     * @param int|null $length       The length of the download in bytes, or null when the server announced none
     * @param int      $lineInterval The seconds between the lines of output that cannot redraw one
     */
    public function __construct(
        private readonly OutputInterface $output,
        ?int                             $length,
        private readonly int             $lineInterval = 10,
    )
    {
        $this->total = null === $length ? '' : sprintf(' of %.1f MB', $length / 1e6);
        $this->since = hrtime(true) / 1e9;
        $this->bar = $output->isDecorated() ? new ProgressBar($output, $length ?? 0, self::REDRAW) : null;
        $this->bar?->maxSecondsBetweenRedraws(self::REDRAW);
        $this->bar?->setFormat(
            null === $length ? '  %amount%  %state%' : '  %amount% [%bar%] %percent:3s%%  %state%',
        );
        $this->bar?->setMessage('0.0 MB' . $this->total, 'amount');
        $this->bar?->setMessage('', 'state');
        $this->bar?->start();
    }

    /**
     * @param int   $received The bytes received so far
     * @param float $silence  The seconds since the last of them arrived
     */
    public function advance(int $received, float $silence): void
    {
        $now = hrtime(true) / 1e9;
        $amount = sprintf('%.1f MB%s', $received / 1e6, $this->total);
        $elapsed = $now - $this->since;
        $measured = (null === $this->bar ? $this->lineInterval : self::WINDOW) <= $elapsed;

        if ($measured || 0 === $this->base) {
            $this->speed = ($received - $this->base) / max(0.001, $elapsed);
        }

        if ($measured) {
            $this->since = $now;
            $this->base = $received;
        }

        $state = self::SILENCE <= $silence
            ? sprintf('<comment>no data for %d s</comment>', $silence)
            : (1e6 <= $this->speed
                ? sprintf('%.1f MB/s', $this->speed / 1e6)
                : sprintf('%d kB/s', $this->speed / 1e3));

        if (null !== $this->bar) {
            $this->bar->setMessage($amount, 'amount');
            $this->bar->setMessage($state, 'state');
            $this->bar->setProgress($received);

            return;
        }

        if ($measured) {
            $this->output->writeln(sprintf('  %s, %s', $amount, $state));
        }
    }

    /** Removes the progress bar, so that what is written next takes its line */
    public function finish(): void
    {
        $this->bar?->clear();
    }
}
