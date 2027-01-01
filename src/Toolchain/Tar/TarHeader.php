<?php

declare(strict_types=1);

namespace Src\Toolchain\Tar;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_sum;
use function octdec;
use function ord;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function unpack;

/**
 * Reads the header block of a tar entry in the ustar layout, which GNU tar and pax archives share: the name, with
 * ustar's prefix, the mode, the size in octal or in GNU's base-256, the type, and the link's target, once the block's
 * checksum matches.
 *
 * @internal
 */
final readonly class TarHeader
{
    /**
     * @param string $name The name that the header holds, which a pax or GNU entry before it may replace
     * @param int    $mode The permission bits
     * @param int    $size The bytes of the contents that follow the header, which a pax entry may replace
     * @param string $type The type flag, such as `0` for a file or `x` for a pax entry
     * @param string $link The target of a link, which a pax or GNU entry before it may replace
     */
    public function __construct(
        public string $name,
        public int    $mode,
        public int    $size,
        public string $type,
        public string $link,
    )
    {
    }

    /**
     * @param string $block       A block of 512 bytes that is not the end of the archive
     * @param string $description The archive in messages
     *
     * @throws RuntimeException When the block's checksum differs, or a number is invalid
     */
    public static function read(string $block, string $description): self
    {
        // The checksum is the sum of the block's bytes with its own eight bytes counted as spaces; old tars summed
        // them as signed bytes.
        $counted = substr($block, 0, 148) . '        ' . substr($block, 156);
        $stored = trim(substr($block, 148, 8), " \0");

        if (
            1 !== preg_match('/\A[0-7]+\z/', $stored)
            || (
                (int) octdec($stored) !== array_sum((array) unpack('C*', $counted))
                && (int) octdec($stored) !== array_sum((array) unpack('c*', $counted))
            )
        ) {
            throw new RuntimeException(sprintf('%s holds a header whose checksum does not match.', $description));
        }

        $numbers = [];

        foreach ([
            'mode' => [
                100,
                8,
            ],
            'size' => [
                124,
                12,
            ],
        ] as $field => [$offset, $length]) {
            $value = substr($block, $offset, $length);

            // GNU tar writes a number too large for its octal digits in base 256, marked by the first byte's high bit.
            if (0 !== (ord($value[0]) & 0x80)) {
                $number = ord($value[0]) & 0x7F;

                for ($index = 1; $index < $length; ++$index) {
                    $number = $number * 256 + ord($value[$index]);
                }
            } else {
                $digits = trim($value, " \0");

                if (1 !== preg_match('/\A[0-7]*\z/', $digits) || 11 < strlen($digits)) {
                    throw new RuntimeException(sprintf('%s holds a header with an invalid %s.', $description, $field));
                }

                $number = (int) octdec('0' . $digits);
            }

            $numbers[$field] = $number;
        }

        // A text field ends at its first NUL byte when it is shorter than its bytes.
        $text = static function (string $field): string {
            $end = strpos($field, "\0");

            return false === $end ? $field : substr($field, 0, $end);
        };
        $name = $text(substr($block, 0, 100));
        $prefix = $text(substr($block, 345, 155));

        return new self(
            // Only ustar has a prefix there: GNU tar, whose magic is "ustar  ", keeps other fields in those bytes.
            str_starts_with(substr($block, 257, 8), "ustar\0") && '' !== $prefix ? $prefix . '/' . $name : $name,
            $numbers['mode'],
            $numbers['size'],
            $block[156],
            $text(substr($block, 157, 100)),
        );
    }

}
