<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts\Exception;

use Symfony\Component\Console\Exception\RuntimeException;

/**
 * Reports a SKERNEL_PARTS_STORE that is not an https:// address, which no link or build can go on without, so that it
 * reaches the console as it is rather than as a failure of the parts.
 *
 * @internal
 */
final class PartsStoreAddressException extends RuntimeException
{
}
