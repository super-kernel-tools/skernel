<?php

declare(strict_types=1);

namespace Src\Package;

use function pack;
use function preg_match;
use function strlen;

/**
 * Writes the PHP settings that a standalone binary starts with, which reads no php.ini.
 *
 * micro reads them from a block between itself and the PHAR: four magic bytes, the length of the settings as a 32-bit
 * big-endian integer, and the settings as INI lines.
 *
 * @internal
 */
final class MicroSettings
{
    private const string MAGIC = "\xfd\xf6\x69\xe6";

    /** @param array<string, string> $settings INI settings by name, each value as `-d name=value` gives it */
    public static function block(array $settings): string
    {
        $ini = '';

        foreach ($settings as $name => $value) {
            // PHP's CLI writes -d name=value as this line, quoting a value that starts otherwise, so that a binary
            // reads each value as the managed PHP did.
            $ini .= 1 === preg_match('/^(?:[A-Za-z0-9"\']|\z)/', $value)
                ? $name . '=' . $value . "\n"
                : $name . '="' . $value . "\"\n";
        }

        return self::MAGIC . pack('N', strlen($ini)) . $ini;
    }
}
