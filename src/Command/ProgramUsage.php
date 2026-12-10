<?php

declare(strict_types=1);

namespace Src\Command;

/**
 * Opens a command's usage with the program's name, in its help of every format and after a usage error.
 *
 * @internal
 */
trait ProgramUsage
{
    public function getSynopsis(bool $short = false): string
    {
        return 'skernel ' . parent::getSynopsis($short);
    }
}
