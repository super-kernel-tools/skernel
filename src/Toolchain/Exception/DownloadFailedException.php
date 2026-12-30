<?php

declare(strict_types=1);

namespace Src\Toolchain\Exception;

use Src\Toolchain\HttpAnswer;
use Src\Toolchain\HttpProxy;
use Symfony\Component\Console\Exception\RuntimeException;

use function sprintf;

/**
 * Reports a download that did not succeed, with the last answer it received, so that its message names the status
 * that ended it and a caller that knows the host can read the answer's headers.
 *
 * @internal
 */
class DownloadFailedException extends RuntimeException
{
    /**
     * @param HttpAnswer|null $answer The last answer, or null when no answer arrived, as for a server that is down, a
     *                                refused connection, or a local file
     */
    public function __construct(public readonly string $url, public readonly ?HttpAnswer $answer)
    {
        parent::__construct(null === $answer ? sprintf(
            'Unable to download %s%s.',
            $url,
            HttpProxy::through($url),
        ) : sprintf(
            'Unable to download %s%s: %s answered with status %d.',
            $url,
            HttpProxy::through($url),
            $answer->host,
            $answer->status,
        ));
    }
}
