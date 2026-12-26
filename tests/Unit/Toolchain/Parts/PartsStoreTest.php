<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use Src\Tests\Support\PartsStoreStandIn;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Parts\PartsSet;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_keys;
use function basename;
use function file_get_contents;
use function glob;
use function hash;
use function is_file;
use function json_decode;
use function json_encode;
use function sort;
use function sprintf;
use function str_repeat;
use function strlen;
use function substr;

use const GLOB_BRACE;

/**
 * Reads releases of the parts store that the test publishes below the home, and checks what the machine downloads and
 * keeps of them.
 */
final class PartsStoreTest extends ToolchainTestCase
{
    private const string RECIPE = '0123456789abcdef';

    public function testDownloadsOnlyThePartsThatTheLinkReads(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        $output = new BufferedOutput();

        $set = $this->fetch($this->swoole(), [
            'swoole' => '6.2.8',
        ], $output);

        self::assertInstanceOf(PartsSet::class, $set);
        self::assertSame(
            'Downloading 7 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . " (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertSame($this->sets() . '/' . $this->setName($index), $set->directory);
        self::assertSame([
            'core/0000-main.o',
            'ext/phar/0002-phar.o',
            'ext/sockets/0004-sockets.o',
            'ext/swoole/0003-swoole.o',
            'ext/tokenizer/0005-tokenizer.o',
            'lib/libssl.a',
            'license/php_0.txt',
        ], $this->files($set->directory));
        self::assertTrue($set->holds($this->swoole()->names));
        self::assertFalse($set->holds([
            'curl',
        ]));
        $kept = json_decode((string) file_get_contents($set->directory . '/index.json'), true);
        self::assertSame($index, $kept);
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testDownloadsOnlyThePartsThatTheSetOfThisMachineLacks(): void
    {
        $this->publishParts(self::RECIPE, $this->set());
        $this->fetch($this->swoole(), [], new BufferedOutput());
        $output = new BufferedOutput();

        $set = $this->fetch(new ExtensionRequirements([
            'curl',
            'phar',
            'tokenizer',
        ]), [], $output);

        self::assertInstanceOf(PartsSet::class, $set);
        self::assertSame(
            'Downloading 2 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . " (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertContains('ext/curl/0001-curl.o', $this->files($set->directory));
        self::assertContains('lib/libcurl.a', $this->files($set->directory));
        $output = new BufferedOutput();

        self::assertInstanceOf(PartsSet::class, $this->fetch($this->swoole(), [], $output));
        self::assertSame('', $output->fetch());
    }

    public function testDownloadsBothVariantsOfAnObjectThatTheProgramsCompileDifferently(): void
    {
        $set = $this->set();
        $set['objects'][] = [
            'file'     => 'ext/phar/0006-phar_object.o',
            'group'    => 'phar',
            'programs' => [
                'cli',
                'micro',
            ],
            'variants' => [
                'cli',
                'micro',
            ],
        ];
        $this->publishParts(self::RECIPE, $set);

        $fetched = $this->fetch($this->swoole(), [], new BufferedOutput());

        self::assertInstanceOf(PartsSet::class, $fetched);
        self::assertContains('ext/phar/0006-phar_object.cli.o', $this->files($fetched->directory));
        self::assertContains('ext/phar/0006-phar_object.micro.o', $this->files($fetched->directory));
        self::assertTrue($fetched->holds($this->swoole()->names));
    }

    public function testReadsTheIndexEachTimeInsteadOfAListOfItsOwn(): void
    {
        $set = $this->set();
        unset($set['extensions']['curl']);
        $this->publishParts(self::RECIPE, $set);
        $curl = new ExtensionRequirements([
            'curl',
            'phar',
            'tokenizer',
        ]);
        $output = new BufferedOutput();

        self::assertNull($this->fetch($curl, [], $output));
        self::assertSame(
            'The parts store offers no prebuilt parts of curl for PHP 8.4.29 on ' . Platform::current()
            . '; building PHP 8.4.29 for ' . Platform::current() . " with static-php-cli.\n",
            $output->fetch(),
        );

        // The store publishes a new index for the same recipe, which now offers curl.
        $this->publishParts(self::RECIPE, $this->set());

        self::assertInstanceOf(PartsSet::class, $this->fetch($curl, [], new BufferedOutput()));
    }

    public function testBuildsWhenTheStoreHasAnotherVersionThanTheSelected(): void
    {
        $this->publishParts(self::RECIPE, $this->set());
        $output = new BufferedOutput();

        self::assertNull($this->fetch($this->swoole(), [
            'swoole' => '6.2.9',
        ], $output));
        self::assertSame(
            'The prebuilt parts of PHP 8.4.29 for ' . Platform::current() . ' have swoole 6.2.8, where the project '
            . 'takes 6.2.9; building PHP 8.4.29 for ' . Platform::current() . " with static-php-cli.\n",
            $output->fetch(),
        );
        self::assertDirectoryDoesNotExist($this->home . '/parts');
    }

    public function testBuildsWhenTheStorePublishesNoPartsOfTheRecipe(): void
    {
        $this->publishParts('fedcba9876543210', $this->set());
        $output = new BufferedOutput();

        self::assertNull($this->fetch($this->swoole(), [], $output));
        self::assertSame(
            'The parts store has no prebuilt parts of PHP 8.4.29 for ' . Platform::current() . ' with the recipe '
            . self::RECIPE . '; building PHP 8.4.29 for ' . Platform::current() . " with static-php-cli.\n",
            $output->fetch(),
        );
    }

    public function testRefusesAPartWhoseDigestDiffersFromTheIndex(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        $index['archives']['ext/swoole']['sha256'] = str_repeat('0', 64);
        PartsStoreStandIn::write($this->store(self::RECIPE), $index);

        try {
            $this->fetch($this->swoole(), [], new BufferedOutput());
            self::fail('A part whose digest differs from the index was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of file://' . $this->store(self::RECIPE) . '/' . $index['archives']['ext/swoole']['name']
                . ' does not match its expected checksum.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->sets() . '/' . $this->setName($index) . '/ext/swoole');
        self::assertFileDoesNotExist($this->sets() . '/' . $this->setName($index) . '/index.json');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    public function testRefusesAPartWhoseSizeDiffersFromTheIndex(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        $size = $index['archives']['core']['size'];
        $index['archives']['core']['size'] = $size + 1;
        PartsStoreStandIn::write($this->store(self::RECIPE), $index);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf(
            'The download of file://%s/%s has %d bytes instead of the expected %d.',
            $this->store(self::RECIPE),
            $index['archives']['core']['name'],
            $size,
            $size + 1,
        ));

        $this->fetch($this->swoole(), [], new BufferedOutput());
    }

    public function testRefusesAFileOfAnArchiveWhoseDigestDiffersFromTheIndex(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        $wrong = str_repeat('1', 64);
        $index['archives']['ext/phar']['files']['ext/phar/0002-phar.o'] = $wrong;
        $index['sha256']['ext/phar/0002-phar.o'] = $wrong;
        PartsStoreStandIn::write($this->store(self::RECIPE), $index);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The part ext/phar/0002-phar.o from ');

        $this->fetch($this->swoole(), [], new BufferedOutput());
    }

    public function testRefusesAnIndexOfAnotherPhpVersion(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        PartsStoreStandIn::write($this->store(self::RECIPE), [
            ...$index,
            'php' => '8.4.28',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('names the parts of another PHP version, platform, or recipe than PHP 8.4.29');

        $this->fetch($this->swoole(), [], new BufferedOutput());
    }

    public function testRefusesAnIndexThatNamesAFileOutsideTheSet(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        $index['archives']['core']['files']['../escaped.o'] = str_repeat('2', 64);
        PartsStoreStandIn::write($this->store(self::RECIPE), $index);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not an index of parts that this SKERNEL reads.');

        $this->fetch($this->swoole(), [], new BufferedOutput());
    }

    /**
     * @param array<string, string> $selected
     */
    private function fetch(ExtensionRequirements $extensions, array $selected, BufferedOutput $output): ?PartsSet
    {
        $runtime = new Runtime('8.4.29', $this->home . '/runtimes/key/php', $this->home . '/runtimes/key/micro.sfx');

        return $this->partsStore()->fetch($runtime, self::RECIPE, $extensions, $selected, $this->sets(), $output);
    }

    private function sets(): string
    {
        return $this->home . '/parts/' . Platform::current() . '/php-8.4.29/' . self::RECIPE;
    }

    /** @param array<string, mixed> $index */
    private function setName(array $index): string
    {
        return substr(hash('sha256', (string) json_encode($index['extensions'])), 0, 16);
    }

    private function swoole(): ExtensionRequirements
    {
        return new ExtensionRequirements([
            'phar',
            'swoole',
            'tokenizer',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]);
    }

    /** @return list<string> The files of a set besides its index */
    private function files(string $directory): array
    {
        $files = [];

        foreach (glob($directory . '/{*,*/*,*/*/*}', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path) && 'index.json' !== basename($path)) {
                $files[] = substr($path, strlen($directory) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * A set in which swoole needs sockets and libssl, and curl needs libcurl, which needs libssl.
     *
     * @return array<string, mixed>
     */
    private function set(): array
    {
        $extensions = [
            'curl'      => '8.4.29',
            'phar'      => '8.4.29',
            'swoole'    => '6.2.8',
            'sockets'   => '8.4.29',
            'tokenizer' => '8.4.29',
        ];
        $objects = [
            [
                'file'     => 'core/0000-main.o',
                'group'    => 'core',
                'programs' => [
                    'cli',
                    'micro',
                ],
            ],
        ];
        $needs = [];

        foreach (array_keys($extensions) as $position => $extension) {
            $objects[] = [
                'file'     => sprintf('ext/%s/%04d-%s.o', $extension, $position + 1, $extension),
                'group'    => $extension,
                'programs' => [
                    'cli',
                    'micro',
                ],
            ];
            $needs[$extension] = [
                'extensions' => 'swoole' === $extension ? [
                    'sockets',
                ] : [],
                'libraries' => match ($extension) {
                    'curl' => [
                        'libcurl.a',
                    ],
                    'swoole' => [
                        'libssl.a',
                    ],
                    default => [],
                },
                'system' => [],
            ];
        }

        $libraries = [
            'libcurl.a',
            'libssl.a',
        ];

        return [
            'objects'   => $objects,
            'libraries' => $libraries,
            'programs'  => [
                'cli' => [
                    'flags'     => [],
                    'libraries' => $libraries,
                ],
                'micro' => [
                    'flags'     => [],
                    'libraries' => $libraries,
                ],
            ],
            'extensions'    => $extensions,
            'needs'         => $needs,
            'library-needs' => [
                'libcurl.a' => [
                    'libraries' => [
                        'libssl.a',
                    ],
                    'system' => [],
                ],
                'libssl.a' => [
                    'libraries' => [],
                    'system'    => [],
                ],
            ],
        ];
    }
}
