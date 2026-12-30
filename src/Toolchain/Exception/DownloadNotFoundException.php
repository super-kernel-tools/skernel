<?php

declare(strict_types=1);

namespace Src\Toolchain\Exception;

/**
 * Reports a download that the server answers does not exist, as opposed to one that cannot be reached.
 *
 * @internal
 */
final class DownloadNotFoundException extends DownloadFailedException
{
}
