<?php

declare(strict_types=1);

namespace Src\Constants;

/**
 * The package manager that installed SKERNEL, as the `INSTALLER` mark beside a packaged binary names it.
 *
 * @internal
 */
enum Installer: string
{
    case Deb = 'deb';

    case Rpm = 'rpm';

    case Homebrew = 'homebrew';
}
