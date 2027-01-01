<?php

declare(strict_types=1);

namespace Src\Toolchain\Sources\Exception;

use Symfony\Component\Console\Exception\RuntimeException;
use Throwable;

use function sprintf;

/**
 * Reports that the parts store, or the mirror that SKERNEL_PARTS_STORE names, cannot give the sources of a build, which
 * stops the build: it takes its sources from there alone.
 *
 * @internal
 */
final class SourcesUnavailableException extends RuntimeException
{
    /**
     * @param string $what   What the sources are of, such as "PHP 8.4.29"
     * @param bool   $mirror Whether the store is the mirror that SKERNEL_PARTS_STORE names
     */
    public function __construct(string $what, bool $mirror, Throwable $previous)
    {
        parent::__construct($mirror ? sprintf(
            'The mirror that SKERNEL_PARTS_STORE names cannot give the sources of %s: %s',
            $what,
            $previous->getMessage(),
        ) : sprintf(
            'The parts store cannot give the sources of %s: %s A build takes its sources from the parts store or the '
            . 'mirror that SKERNEL_PARTS_STORE names.',
            $what,
            $previous->getMessage(),
        ), 0, $previous);
    }
}
