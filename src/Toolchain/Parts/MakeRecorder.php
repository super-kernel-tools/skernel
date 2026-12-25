<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

use function chmod;
use function escapeshellarg;
use function file_put_contents;
use function sprintf;
use function strtr;

/**
 * Writes the `make` that a build puts first in PATH, so that the objects of PHP's CLI build survive the micro build.
 *
 * static-php-cli builds the CLI and then micro in one source tree and changes some sources in between, so the micro
 * build compiles their objects again. Before PHP's make for micro starts, this make copies every object of the tree;
 * it also records the arguments of PHP's make for each program, from which the commands of the links are read. Every
 * call runs the system's make unchanged, also when the copy or the record fails, which only leaves the build without
 * parts.
 *
 * @internal
 */
final class MakeRecorder
{
    private const string SCRIPT = <<<'SH'
        #!/bin/sh
        # Written by SKERNEL for one build: keeps the objects of PHP's CLI build before static-php-cli builds micro in
        # the same tree, and records the arguments of PHP's make for each program. Neither may fail the build: what
        # cannot be kept is left out, and SKERNEL keeps no parts then.
        for last in "$@"; do :; done
        if [ -f main/php.h ] && [ -f Makefile ]; then
            case "$last" in
                cli | micro)
                    printf '%s\0' "$@" > @CALLS@/"$last" || rm -f @CALLS@/"$last"
                    ;;
            esac
            if [ "$last" = micro ] && [ -f sapi/cli/php ] && [ ! -d @OBJECTS@ ]; then
                rm -rf @OBJECTS@.part
                if mkdir -p @OBJECTS@.part \
                    && find . -name '*.o' | tar -cf - -T - | tar -xf - -C @OBJECTS@.part; then
                    mv @OBJECTS@.part @OBJECTS@ || rm -rf @OBJECTS@.part
                else
                    rm -rf @OBJECTS@.part
                fi
            fi
        fi
        exec @MAKE@ "$@"

        SH;

    /** Where the objects of the CLI build are kept in a job */
    public static function objects(string $job): string
    {
        return $job . '/objects/cli';
    }

    /** Where the arguments of PHP's make for a program, `cli` or `micro`, are recorded in a job, separated by NUL */
    public static function call(string $job, string $program): string
    {
        return $job . '/make/calls/' . $program;
    }

    /**
     * @return string|null The directory to put first in PATH, or null when no make is installed, which leaves the
     *                     build without parts
     *
     * @throws RuntimeException When the script cannot be written
     */
    public static function write(string $job): ?string
    {
        $make = new ExecutableFinder()->find('make');

        if (null === $make) {
            return null;
        }

        $directory = $job . '/make';
        Directory::create($directory . '/calls');
        $script = strtr(self::SCRIPT, [
            '@CALLS@'   => escapeshellarg($directory . '/calls'),
            '@OBJECTS@' => escapeshellarg(self::objects($job)),
            '@MAKE@'    => escapeshellarg($make),
        ]);

        if (false === file_put_contents($directory . '/make', $script) || !chmod($directory . '/make', 0o755)) {
            throw new RuntimeException(sprintf('Unable to write %s/make.', $directory));
        }

        return $directory;
    }
}
