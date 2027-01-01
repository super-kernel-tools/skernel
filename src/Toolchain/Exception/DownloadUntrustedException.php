<?php

declare(strict_types=1);

namespace Src\Toolchain\Exception;

use Src\Toolchain\HttpProxy;
use Src\Toolchain\TrustedCertificates;

use function sprintf;

/**
 * Reports a download whose server presented a certificate that the trusted CA certificates do not verify, so that the
 * message says which certificates were trusted and how to name others.
 *
 * @internal
 */
final class DownloadUntrustedException extends DownloadFailedException
{
    public function __construct(string $url, TrustedCertificates $certificates)
    {
        parent::__construct($url, null);
        $this->message = sprintf(
            'Unable to download %s%s: its certificate cannot be verified with %s. Set SSL_CERT_FILE to a file of the '
            . 'CA certificates to trust.',
            $url,
            HttpProxy::through($url),
            $certificates->description,
        );
    }
}
