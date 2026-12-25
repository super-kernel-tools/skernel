<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_merge;
use function array_values;
use function hash;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;
use function sprintf;

/**
 * Names what static-php-cli is asked for besides a required extension so that the extension has what a developer
 * expects of it: mbstring its regular expression functions, and gd JPEG, WebP, and FreeType.
 *
 * static-php-cli builds mbstring without those functions unless its mbregex switch is among the extensions, and gd
 * with PNG alone unless the libraries of the other formats are named.
 *
 * @internal
 */
final readonly class ExtensionFeatures
{
    /** @var array<string, list<string>> static-php-cli's switches that are no extensions of their own, by extension */
    private const array SWITCHES = [
        'mbstring' => [
            'mbregex',
        ],
    ];

    /** @var array<string, list<string>> The libraries that static-php-cli only suggests, by extension */
    private const array LIBRARIES = [
        'gd' => [
            'freetype',
            'libjpeg',
            'libwebp',
        ],
    ];

    /** @var array<string, list<string>> A function of each feature, which a PHP built with it has, by extension */
    private const array FUNCTIONS = [
        'gd' => [
            'imagejpeg',
            'imagettftext',
            'imagewebp',
        ],
        'mbstring' => [
            'mb_ereg',
        ],
    ];

    /** @var list<string> The switches of the required extensions */
    public array $switches;

    /** @var list<string> The libraries of the required extensions, which static-php-cli builds only when named */
    public array $libraries;

    /** @var array<string, list<string>> The functions to find in a built PHP, by required extension */
    private array $functions;

    public function __construct(private ExtensionRequirements $extensions)
    {
        $required = array_flip($extensions->names);
        $this->switches = array_merge(...array_values(array_intersect_key(self::SWITCHES, $required)));
        $this->libraries = array_merge(...array_values(array_intersect_key(self::LIBRARIES, $required)));
        $this->functions = array_intersect_key(self::FUNCTIONS, $required);
    }

    /**
     * @return non-empty-string What distinguishes the parts of builds that complete every extension in this way, for
     *                          the recipe of a set of parts
     */
    public static function recipe(): string
    {
        return hash('sha256', (string) json_encode([
            self::SWITCHES,
            self::LIBRARIES,
            self::FUNCTIONS,
        ]));
    }

    /** @return non-empty-string The extensions and the switches that complete them, as static-php-cli lists them */
    public function extensions(): string
    {
        return implode(',', [
            ...$this->extensions->names,
            ...$this->switches,
        ]);
    }

    /**
     * @return list<string> What distinguishes a runtime with completed extensions, for its directory name; nothing
     *                      for a runtime without one, whose name therefore stays as it was
     */
    public function identity(): array
    {
        return [
            ...$this->switches,
            ...$this->libraries,
        ];
    }

    /**
     * Checks that a built PHP has the features of its extensions.
     *
     * @throws RuntimeException When the PHP cannot report its functions, or an extension lacks a feature
     */
    public function assertBuilt(string $php): void
    {
        if ([] === $this->functions) {
            return;
        }

        $process = new Process([
            $php,
            '-n',
            '-r',
            'echo json_encode(array_values(array_filter('
            . json_encode(array_merge(...array_values($this->functions)))
            . ', static fn(string $name): bool => !function_exists($name))));',
        ]);
        $process->run();
        $missing = $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;

        if (!is_array($missing)) {
            throw new RuntimeException(sprintf('Unable to read the functions of %s.', $php));
        }

        if ([] !== $missing) {
            throw new RuntimeException(sprintf(
                'static-php-cli built %s without %s.',
                implode(' and ', array_keys(array_filter(
                    $this->functions,
                    static fn(array $names): bool => [] !== array_intersect($names, $missing),
                ))),
                implode(', ', $missing),
            ));
        }
    }
}
