<?php

declare(strict_types=1);

namespace Src\Process;

use Phar;
use Symfony\Component\Console\Exception\RuntimeException;

use function dirname;
use function realpath;
use function sprintf;
use function var_export;

use const PHP_BINARY;

/**
 * The command that starts the running SKERNEL again, as a standalone binary, a PHAR, or from source.
 *
 * From source, SKERNEL starts with a generated entry, as a project does, written to a temporary file that the starter
 * removes once every process it started with the command has ended.
 *
 * @internal
 */
final readonly class Skernel
{
    /**
     * SKERNEL's source entry: it generates the build artifacts that its container restores, holding the build lock so
     * that another start from the same tree waits until they are restored, and then runs the standard entry sequence.
     * The first `%s` is the autoloader and the second SKERNEL's project directory, each as a PHP literal.
     */
    private const string ENTRY = <<<'PHP'
        <?php

        declare(strict_types=1);

        require %s;

        $lock = SKERNEL\Generator\Entry\SelfBuild::run(%s);
        $container = SuperKernel\Context\ApplicationContext::getContainer();
        $lock->release();

        (static fn(): never => $container->get(SuperKernel\Contract\ApplicationInterface::class)->run())();

        PHP;

    /**
     * @param non-empty-list<string> $command
     */
    private function __construct(public array $command, private ?EntryScript $entry)
    {
    }

    /**
     * @throws RuntimeException When the source entry cannot be written
     */
    public static function prepare(): self
    {
        $phar = Phar::running(false);

        if ('' === $phar) {
            $root = dirname(__DIR__, 2);
            $entry = EntryScript::write(sprintf(
                self::ENTRY,
                var_export($root . '/vendor/autoload.php', true),
                var_export($root, true),
            ));

            return new self([
                PHP_BINARY,
                $entry->path,
            ], $entry);
        }

        // A standalone binary is its own PHP: the micro runtime runs the PHAR that it carries.
        if ('' === PHP_BINARY || realpath(PHP_BINARY) === realpath($phar)) {
            return new self([
                $phar,
            ], null);
        }

        return new self([
            PHP_BINARY,
            $phar,
        ], null);
    }

    /** Removes the source entry once every process started with the command has ended */
    public function remove(): void
    {
        $this->entry?->remove();
    }
}
