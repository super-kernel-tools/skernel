<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Toolchain\Parts\Exception\PartsStoreAddressException;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function getenv;
use function is_string;
use function parse_url;
use function sprintf;
use function str_ends_with;
use function strtolower;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Locates the parts store: the mirror that SKERNEL_PARTS_STORE names, or else the releases of the SKERNEL parts
 * repository.
 *
 * A mirror holds one directory per release tag with all of that release's files, as the releases do. Only an https://
 * address is accepted, because the index that the store serves decides every digest that SKERNEL checks the parts
 * against. The address is read when it is first needed: for an index, for Zig, or for a source of a build that the
 * home lacks, so a build whose sources the home keeps never reads it.
 *
 * @internal
 */
final readonly class PartsStoreAddress
{
    /** The address that the release tags of the parts store follow */
    private const string RELEASES = 'https://github.com/super-kernel-tools/parts/releases/download/';

    /**
     * @return string The address that the release tags follow, which ends with a slash, added when the variable lacks
     *                it
     *
     * @throws PartsStoreAddressException When SKERNEL_PARTS_STORE is set to anything but an https:// address
     */
    public function releases(): string
    {
        $address = getenv('SKERNEL_PARTS_STORE');

        if (!is_string($address) || '' === $address) {
            return self::RELEASES;
        }

        if (
            'https' !== strtolower((string) parse_url($address, PHP_URL_SCHEME))
            || '' === (string) parse_url($address, PHP_URL_HOST)
        ) {
            throw new PartsStoreAddressException(sprintf(
                "SKERNEL_PARTS_STORE must be an https:// address, not '%s'.",
                OutputFormatter::escape($address),
            ));
        }

        return str_ends_with($address, '/') ? $address : $address . '/';
    }

    /** Whether SKERNEL_PARTS_STORE names a mirror in place of the releases of the parts repository */
    public function mirror(): bool
    {
        return '' !== (string) getenv('SKERNEL_PARTS_STORE');
    }
}
