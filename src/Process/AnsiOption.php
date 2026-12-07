<?php

declare(strict_types=1);

namespace Src\Process;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Chooses the Console option that makes a child Console application, such as Composer or static-php-cli, color its
 * output exactly when SKERNEL colors the output that shows it.
 *
 * The child writes into a pipe and so would never detect a terminal itself; an explicit option also carries
 * SKERNEL's own `--ansi` and `--no-ansi` over to it.
 *
 * @internal
 */
final class AnsiOption
{
    /** @return '--ansi'|'--no-ansi' */
    public static function matching(OutputInterface $output): string
    {
        return $output->isDecorated() ? '--ansi' : '--no-ansi';
    }
}
