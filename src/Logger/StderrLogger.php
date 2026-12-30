<?php

declare(strict_types=1);

namespace Src\Logger;

use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\LogLevel;
use Stringable;
use SuperKernel\Attribute\Provider;
use SuperKernel\Contract\StdoutLoggerInterface;
use SuperKernel\Logger\Factory\LoggerFactory;
use SuperKernel\Logger\Formatter\ConsoleFormatter;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\StreamOutput;

use function defined;
use function is_string;
use function str_starts_with;

use const STDERR;

/**
 * Writes SKERNEL and framework log records of WARNING and above to STDERR, keeping STDOUT for command output.
 *
 * Records are colored exactly when the Console colors STDERR: `--ansi` and `--no-ansi` decide first, as they do for
 * the Console, and otherwise Symfony's detection of the stream, which follows `NO_COLOR` and `FORCE_COLOR`.
 *
 * The framework's report of the classes that a scan of SKERNEL itself skipped is left out, because it says nothing that
 * a SKERNEL user can act on. A scanned project still reports them through its own logger.
 *
 * @internal
 */
#[Provider(StdoutLoggerInterface::class)]
final readonly class StderrLogger implements StdoutLoggerInterface
{
    use LoggerTrait;

    private const string SCAN_DIAGNOSTIC_EVENT = 'annotation_scan.';

    private LoggerInterface $logger;

    public function __construct(LoggerFactory $factory)
    {
        $input = new ArgvInput();
        $decorated = match (true) {
            $input->hasParameterOption('--ansi', true)    => true,
            $input->hasParameterOption('--no-ansi', true) => false,
            !defined('STDERR')                            => false,
            default                                       => new StreamOutput(STDERR)->isDecorated(),
        };
        $this->logger = $factory->create(
            channel: 'skernel',
            stream: 'php://stderr',
            minimumLevel: LogLevel::WARNING,
            formatter: new ConsoleFormatter(decorated: $decorated),
        );
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $event = $context['event'] ?? null;

        if (is_string($event) && str_starts_with($event, self::SCAN_DIAGNOSTIC_EVENT)) {
            return;
        }

        $this->logger->log($level, $message, $context);
    }
}
