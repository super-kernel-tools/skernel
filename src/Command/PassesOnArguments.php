<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Input\InputInterface;

/**
 * A command that passes its arguments on to another program, which then also completes them.
 *
 * @internal
 */
interface PassesOnArguments
{
    /**
     * Asks the program for the completions of a word that the command would pass on to it, without downloading,
     * building, or changing anything.
     *
     * @param InputInterface $input   The input that is being completed, bound to the command's definition
     * @param list<string>   $words   The words passed on to the program before the one being completed
     * @param string         $current The word being completed, which may be empty
     *
     * @return list<string> The program's suggestions, or none when the program is not available here
     */
    public function completePassedOn(InputInterface $input, array $words, string $current): array;
}
