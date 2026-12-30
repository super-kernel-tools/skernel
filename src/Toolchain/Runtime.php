<?php

declare(strict_types=1);

namespace Src\Toolchain;

/**
 * A managed static PHP build: its CLI binary and its micro runtime for standalone binaries.
 *
 * Neither reads a php.ini file or scans a directory for one; their settings are only those that SKERNEL gives them.
 *
 * @internal
 */
final readonly class Runtime
{
    public function __construct(public string $version, public string $php, public string $micro)
    {
    }

    /**
     * The command that starts the CLI with no configuration but the given settings: `-n` also keeps out a php.ini
     * that PHPRC or PHP_INI_SCAN_DIR names, and each setting follows as `-d name=value`.
     *
     * @param array<string, string> $settings INI settings by name
     *
     * @return non-empty-list<string>
     */
    public function command(array $settings = []): array
    {
        $command = [
            $this->php,
            '-n',
        ];

        foreach ($settings as $name => $value) {
            $command[] = '-d';
            $command[] = $name . '=' . $value;
        }

        return $command;
    }
}
