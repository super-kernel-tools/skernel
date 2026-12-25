<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function count;
use function explode;
use function file_get_contents;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function sprintf;
use function str_contains;
use function trim;

/**
 * PHP's table of built-in extensions as a build wrote it: the module entry of each extension in the order of
 * registration, and the Zend extensions that the table's own file registers beside it.
 *
 * The entries are read after the preprocessor has expanded the macros that name them, because the name of an entry
 * need not follow from the name of its extension, as `basic_functions_module` of standard shows.
 *
 * @internal
 */
final readonly class ExtensionTable
{
    /**
     * @param list<array{extension: string, symbol: string}> $entries    The extension and the symbol of its module
     *                                                                   entry
     * @param bool                                           $loader     Whether the table defines the function that
     *                                                                   registers the static Zend extensions, which
     *                                                                   OpcacheTablePatch moved there
     * @param list<string>                                   $registered The Zend extensions that function registers
     */
    public function __construct(public array $entries, public bool $loader, public array $registered)
    {
    }

    /**
     * @param list<string>          $compiler    The compiler and the flags that compile the table
     * @param array<string, string> $environment The environment of the build's tools
     *
     * @throws RuntimeException When the table cannot be read or preprocessed
     */
    public static function read(string $sources, array $compiler, array $environment): self
    {
        $file = 'main/internal_functions_cli.c';
        $source = @file_get_contents($sources . '/' . $file);
        $process = new Process([
            ...$compiler,
            '-E',
            $file,
        ], $sources, $environment, null, null);
        $process->run();

        if (
            false === $source
            || !$process->isSuccessful()
            || 1 !== preg_match('/php_builtin_extensions\[]\s*=\s*\{(.*?)};/s', $process->getOutput(), $expanded)
        ) {
            throw new RuntimeException(sprintf(
                'Unable to read the table of extensions of the build: %s',
                trim($process->getErrorOutput()),
            ));
        }

        $symbols = [];

        foreach (explode(',', $expanded[1]) as $entry) {
            $symbol = (string) preg_replace('/[&()\s]/', '', $entry);

            if ('' !== $symbol) {
                $symbols[] = $symbol;
            }
        }

        preg_match_all('/^\s*phpext_(\w+)_ptr,/m', $source, $pointers);

        if (count($symbols) !== count($pointers[1])) {
            throw new RuntimeException(sprintf(
                'The table of extensions of the build names %d extensions and %d entries.',
                count($pointers[1]),
                count($symbols),
            ));
        }

        $entries = [];

        foreach ($pointers[1] as $position => $extension) {
            $entries[] = [
                'extension' => $extension,
                'symbol'    => $symbols[$position],
            ];
        }

        preg_match_all('/zend_register_extension\(&(\w+),/', $source, $registered);

        return new self($entries, str_contains($source, 'zend_load_static_extensions'), $registered[1]);
    }
}
