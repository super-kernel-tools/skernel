<?php

declare(strict_types=1);

namespace Src\Contract;

/**
 * A command that passes its arguments on to another program, such as the application, Composer, or a program of the
 * project's dependencies.
 *
 * Shell completion offers nothing for those arguments: they belong to the other program, and completion never starts
 * a program or reads a file.
 *
 * @internal
 */
interface PassesOnArgumentsInterface
{
}
