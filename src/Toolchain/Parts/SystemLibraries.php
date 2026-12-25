<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;
use function array_slice;
use function basename;
use function implode;
use function ksort;
use function sort;
use function sprintf;
use function str_starts_with;

/**
 * What the programs of a build on macOS take from the system: the library that gives each such symbol, and a text
 * stub of each library besides libSystem, which Zig knows already.
 *
 * A stub names only the symbols that the build's programs take from its library, so a library of the build machine
 * that gives no symbol stays out of every link. A symbol that a program binds by a lookup through every image and no
 * part defines is one that a system library defines weakly, such as operator new; it goes to the C++ library.
 *
 * @internal
 */
final readonly class SystemLibraries
{
    public const string SYSTEM = '/usr/lib/libSystem.B.dylib';

    /**
     * @param array<string, string> $owners The system library that gives each symbol, by symbol
     * @param array<string, string> $stubs  The text stub of each system library besides libSystem, by install name
     * @param list<string>          $weak   The symbols that the C++ library defines weakly
     */
    public function __construct(public array $owners, public array $stubs, public array $weak)
    {
    }

    /**
     * @param list<MachO>         $programs The programs of the build
     * @param array<string, true> $defined  The symbols that the parts define
     *
     * @throws RuntimeException When symbols are bound weakly but no program loads a C++ library of the system
     */
    public static function read(array $programs, array $defined): self
    {
        /** @var array<string, array<string, true>> $wanted */
        $wanted = [];
        /** @var array<string, MachO> $loaders */
        $loaders = [];
        $weak = [];

        foreach ($programs as $program) {
            foreach ($program->imports as $library => $symbols) {
                if (str_starts_with($library, '/')) {
                    $loaders[$library] ??= $program;

                    foreach ($symbols as $symbol) {
                        $wanted[$library][$symbol] = true;
                    }
                }
            }

            foreach ($program->imports['weak-lookup'] ?? [] as $symbol) {
                if (!isset($defined[$symbol])) {
                    $weak[$symbol] = true;
                }
            }
        }

        ksort($wanted);
        $runtime = null;

        foreach (array_keys($wanted) as $library) {
            $runtime ??= str_starts_with(basename($library), 'libc++') ? $library : null;
        }

        $weak = array_keys($weak);
        sort($weak);

        if ([] !== $weak && null === $runtime) {
            throw new RuntimeException(sprintf(
                'The programs of the build bind %s weakly, but load no C++ library of the system.',
                implode(', ', array_slice($weak, 0, 5)),
            ));
        }

        $owners = [];
        $stubs = [];

        foreach ($wanted as $library => $symbols) {
            $symbols = array_keys($symbols);

            foreach ($library === $runtime ? [
                ...$symbols,
                ...$weak,
            ] : $symbols as $symbol) {
                $owners[$symbol] = $library;
            }

            if (self::SYSTEM !== $library) {
                $stubs[$library] = TextStub::write(
                    $loaders[$library],
                    $library,
                    $symbols,
                    $library === $runtime ? $weak : [],
                );
            }
        }

        return new self($owners, $stubs, $weak);
    }
}
