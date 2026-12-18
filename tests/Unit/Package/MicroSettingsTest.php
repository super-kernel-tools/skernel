<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Package;

use PHPUnit\Framework\TestCase;
use Src\Package\MicroSettings;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_keys;
use function explode;
use function pack;
use function strlen;
use function substr;

use const PHP_BINARY;

final class MicroSettingsTest extends TestCase
{
    /** @var array<string, string> Values that start with a letter, a digit, a quote, or something else, or are empty */
    private const array SETTINGS = [
        'error_reporting'      => 'E_ALL & ~E_DEPRECATED',
        'memory_limit'         => '-1',
        'date.timezone'        => 'Asia/Shanghai',
        'include_path'         => '.:/usr/share/php',
        'arg_separator.output' => '&amp;',
        'user_agent'           => '',
        'error_log'            => '"/var/log/app.log"',
        'highlight.comment'    => '#FF8000; a comment',
    ];

    public function testWritesTheMagicTheLengthAndTheSettings(): void
    {
        $block = MicroSettings::block([
            'memory_limit' => '512M',
            'memory'       => '-1',
        ]);
        $ini = "memory_limit=512M\nmemory=\"-1\"\n";

        self::assertSame("\xfd\xf6\x69\xe6" . pack('N', strlen($ini)) . $ini, $block);
        self::assertSame("\xfd\xf6\x69\xe6" . pack('N', 0), MicroSettings::block([]));
    }

    public function testABinaryReadsEachValueAsTheManagedPhpDoes(): void
    {
        $lines = array_filter(explode("\n", substr(MicroSettings::block(self::SETTINGS), 8)));

        // Each line goes in unchanged as -d, because every line's value starts with a letter, a digit, or a quote.
        self::assertSame($this->read(self::SETTINGS, false), $this->read($lines, true));
    }

    /**
     * @param array<array-key, string> $settings
     *
     * @return string The values that PHP reads, one per line
     */
    private function read(array $settings, bool $lines): string
    {
        $command = [
            PHP_BINARY,
            '-n',
        ];

        foreach ($settings as $name => $value) {
            $command[] = '-d';
            $command[] = $lines ? $value : $name . '=' . $value;
        }

        $process = new Process([
            ...$command,
            '-r',
            'foreach (array_slice($argv, 1) as $name) { echo $name, "=", var_export(ini_get($name), true), "\n"; }',
            '--',
            ...array_keys(self::SETTINGS),
        ]);
        $process->mustRun();

        return $process->getOutput();
    }
}
