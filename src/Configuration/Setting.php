<?php

declare(strict_types=1);

namespace Src\Configuration;

use Src\Toolchain\PhpVersion;
use stdClass;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_diff;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function get_object_vars;
use function implode;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_starts_with;
use function trim;

use const PREG_SPLIT_NO_EMPTY;

/**
 * Validates the values of an SKERNEL configuration file and names the offending setting in its messages.
 *
 * A setting that an object leaves out is absent, and its reader returns null; a JSON null is a value, which no
 * setting accepts.
 *
 * @internal
 */
final class Setting
{
    /** The name of an SKERNEL command, built in or declared, such as `start` or `format:check` */
    public const string COMMAND_NAME = '/^[a-z][a-z0-9]*(?:[:_-][a-z0-9]+)*$/';

    /**
     * @param list<string>|null $allowed The setting names that the object may hold, or null for any
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException When the value is not an object or holds a setting outside the allowed ones
     */
    public static function object(mixed $value, string $file, string $key, ?array $allowed): array
    {
        if (!$value instanceof stdClass) {
            throw new RuntimeException('' === $key
                ? sprintf('%s must contain a JSON object.', $file)
                : sprintf('%s: "%s" must be an object.', $file, $key));
        }

        $settings = get_object_vars($value);
        $unknown = null === $allowed ? [] : array_diff(array_keys($settings), $allowed);

        if ([] !== $unknown) {
            throw new RuntimeException(sprintf(
                '%s: unknown setting "%s".',
                $file,
                ('' === $key ? '' : $key . '.') . implode('", "', $unknown),
            ));
        }

        return $settings;
    }

    /**
     * Reads an object that a setting holds, or none when it is absent.
     *
     * @param array<string, mixed> $settings The object that holds the setting
     * @param list<string>|null    $allowed  The setting names that the object may hold, or null for any
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException When the setting is present and not an object or holds a setting outside the allowed
     *                          ones
     */
    public static function section(array $settings, string $name, string $file, string $key, ?array $allowed): array
    {
        return array_key_exists($name, $settings) ? self::object($settings[$name], $file, $key, $allowed) : [];
    }

    /**
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @throws RuntimeException When the setting is present and not a non-empty string
     */
    public static function string(array $settings, string $name, string $file, string $key): ?string
    {
        if (!array_key_exists($name, $settings)) {
            return null;
        }

        $value = $settings[$name];

        if (!is_string($value) || '' === $value) {
            throw new RuntimeException(sprintf('%s: "%s" must be a non-empty string.', $file, $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @return non-empty-list<non-empty-string>|null
     *
     * @throws RuntimeException When the setting is present and not a non-empty list of non-empty strings
     */
    public static function list(array $settings, string $name, string $file, string $key): ?array
    {
        if (!array_key_exists($name, $settings)) {
            return null;
        }

        $value = $settings[$name];

        if (
            !is_array($value)
            || [] === $value
            || !array_is_list($value)
            || [] !== array_filter($value, static fn(mixed $item): bool => !is_string($item) || '' === $item)
        ) {
            throw new RuntimeException(sprintf('%s: "%s" must be a non-empty list of non-empty strings.', $file, $key));
        }

        return $value;
    }

    /**
     * Reads the PHP settings of the managed PHP as the text that `-d name=value` gives each of them: an integer as its
     * digits, and true and false as 1 and 0.
     *
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @return array<string, string>
     *
     * @throws RuntimeException When the setting is present and not an object of settings, a name is not a setting name
     *                          or loads an extension, or a value is not a string on one line, an integer, or a boolean
     */
    public static function ini(array $settings, string $name, string $file, string $key): array
    {
        $ini = [];

        foreach (self::section($settings, $name, $file, $key, null) as $option => $setting) {
            $option = (string) $option;

            if (1 !== preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $option)) {
                throw new RuntimeException(sprintf(
                    '%s: "%s.%s" is not a PHP setting; a name holds letters, digits, _, ., and -.',
                    $file,
                    $key,
                    $option,
                ));
            }

            // A static PHP loads no extension at run time; it has those of the ext-* requirements built in.
            if ('extension' === $option || 'zend_extension' === $option) {
                throw new RuntimeException(sprintf(
                    '%s: "%s.%s" cannot load an extension: the managed PHP has the extensions that the project\'s'
                    . ' ext-* requirements name built in.',
                    $file,
                    $key,
                    $option,
                ));
            }

            $ini[$option] = match (true) {
                is_bool($setting)                                                 => $setting ? '1' : '0',
                is_int($setting)                                                  => (string) $setting,
                is_string($setting) && 1 !== preg_match('/[\x00\r\n]/', $setting) => $setting,
                default                                                           => throw new RuntimeException(sprintf(
                    '%s: "%s.%s" must be a string on one line, an integer, or true or false.',
                    $file,
                    $key,
                    $option,
                )),
            };
        }

        return $ini;
    }

    /**
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @throws RuntimeException When the setting is present and not a boolean
     */
    public static function boolean(array $settings, string $name, string $file, string $key): ?bool
    {
        if (!array_key_exists($name, $settings)) {
            return null;
        }

        $value = $settings[$name];

        if (!is_bool($value)) {
            throw new RuntimeException(sprintf('%s: "%s" must be true or false.', $file, $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @throws RuntimeException When the setting is present and not a PHP version such as 8.4 or 8.4.27
     */
    public static function version(array $settings, string $name, string $file, string $key): ?string
    {
        if (!array_key_exists($name, $settings)) {
            return null;
        }

        $value = $settings[$name];

        if (!PhpVersion::isValid($value)) {
            throw new RuntimeException(sprintf('%s: "%s" must be a PHP version such as 8.4 or 8.4.27.', $file, $key));
        }

        return $value;
    }

    /**
     * Reads the steps that a setting holds, or none when it is absent.
     *
     * @param array<string, mixed> $settings The object that holds the setting
     *
     * @return non-empty-list<Step>|null
     *
     * @throws RuntimeException When the setting is present and neither a step nor a non-empty list of steps
     */
    public static function steps(array $settings, string $name, string $file, string $key): ?array
    {
        return array_key_exists($name, $settings) ? self::stepsOf($settings[$name], $file, $key) : null;
    }

    /**
     * Reads one step, or a list of steps, in the order they run.
     *
     * @return non-empty-list<Step>
     *
     * @throws RuntimeException When the value is neither a step nor a non-empty list of steps
     */
    public static function stepsOf(mixed $value, string $file, string $key): array
    {
        if (is_string($value)) {
            return [
                self::step($value, $file, $key),
            ];
        }

        if (!is_array($value) || [] === $value || !array_is_list($value)) {
            throw new RuntimeException(sprintf(
                '%s: "%s" must be a step, such as "run swoole:start", or a list of steps.',
                $file,
                $key,
            ));
        }

        $steps = [];

        foreach ($value as $index => $step) {
            $steps[] = self::step($step, $file, sprintf('%s[%d]', $key, $index), is_string($step));
        }

        return $steps;
    }

    /**
     * Reads a step: a string of words separated by spaces, or a list of words when a word holds a space.
     *
     * @param bool $listed Whether the step is a string in a list of steps, which a message then explains
     *
     * @throws RuntimeException When the value is not a step, does not start with a command name, or names another
     *                          project directory
     */
    private static function step(mixed $value, string $file, string $key, bool $listed = false): Step
    {
        $words = is_string($value) ? preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) : $value;

        if (
            !is_array($words)
            || [] === $words
            || !array_is_list($words)
            || [] !== array_filter($words, static fn(mixed $word): bool => !is_string($word) || '' === $word)
        ) {
            throw new RuntimeException(sprintf(
                '%s: "%s" must be a step: a string of words, such as "run swoole:start", or a list of words.',
                $file,
                $key,
            ));
        }

        if (1 !== preg_match(self::COMMAND_NAME, $words[0])) {
            throw new RuntimeException(sprintf(
                '%s: "%s" must start with the name of an SKERNEL command, such as run or exec%s.',
                $file,
                $key,
                $listed ? '; a list holds steps; write one step with a word that holds a space as a list inside the'
                    . ' list, such as [["run", "app:greet", "Ada Lovelace"]]' : '',
            ));
        }

        foreach ($words as $word) {
            if ('--' === $word) {
                break;
            }

            if ('-d' === $word || str_starts_with($word, '--working-dir') || 1 === preg_match('/^-[a-z]*d/', $word)) {
                throw new RuntimeException(sprintf(
                    '%s: "%s" runs in the project and cannot name another directory with -d or --working-dir;'
                    . ' words for another program go after --.',
                    $file,
                    $key,
                ));
            }
        }

        return new Step($words);
    }
}
