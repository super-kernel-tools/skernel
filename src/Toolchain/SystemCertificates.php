<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Composer\CaBundle\CaBundle;

/**
 * Finds the system's CA certificates where composer/ca-bundle looks for them, without its fallback to the roots that it
 * carries, which TrustedCertificates chooses itself.
 *
 * composer/ca-bundle falls back through a late static call, so this class answers that call with nothing: a system
 * without certificates then yields an empty path instead of a temporary copy of the carried roots.
 *
 * @internal
 */
final class SystemCertificates extends CaBundle
{
    /** @return string Nothing, so that getSystemCaRootBundlePath() reports a system without certificates as empty */
    public static function getBundledCaBundlePath(): string
    {
        return '';
    }
}
