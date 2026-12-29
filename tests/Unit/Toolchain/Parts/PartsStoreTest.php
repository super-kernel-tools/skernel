<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain\Parts;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Filesystem\Directory;
use Src\Tests\Support\PartsStoreStandIn;
use Src\Tests\Support\TlsFileServer;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Home;
use Src\Toolchain\Parts\PartsSet;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;

use function array_filter;
use function array_keys;
use function basename;
use function dirname;
use function file;
use function file_get_contents;
use function file_put_contents;
use function fileinode;
use function fileperms;
use function glob;
use function hash;
use function hash_file;
use function is_dir;
use function is_file;
use function is_writable;
use function json_decode;
use function json_encode;
use function serialize;
use function sort;
use function sprintf;
use function stat;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function symlink;
use function uniqid;
use function var_export;

use const FILE_IGNORE_NEW_LINES;
use const GLOB_BRACE;
use const PHP_BINARY;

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

    /**
     * The mirror serves the store's releases over HTTPS with a certificate of a CA that the test writes, which a PHP
     * process of its own trusts through openssl.cafile, whatever php.ini this machine has.
     */
    public function testDownloadsTheIndexAndThePartsFromTheMirrorThatTheVariableNames(): void
    {
        $index = $this->publishParts(self::RECIPE, $this->set());
        [$server, $port] = TlsFileServer::start($this->home . '/tls', $this->home);
        $runtime = new Runtime('8.4.29', $this->home . '/runtimes/key/php', $this->home . '/runtimes/key/micro.sfx');
        $script = $this->home . '/fetch.php';
        self::assertNotFalse(file_put_contents($script, sprintf(
            '<?php require %s; $set = new %s(new %s())->fetch(...unserialize(%s), output: new %s(STDOUT)); '
            . 'echo null === $set ? "no set" : $set->directory;',
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            PartsStore::class,
            Home::class,
            var_export(serialize([
                $runtime,
                self::RECIPE,
                $this->swoole(),
                [
                    'swoole' => '6.2.8',
                ],
                $this->sets(),
            ]), true),
            StreamOutput::class,
        )));
        $process = new Process([
            PHP_BINARY,
            '-d',
            'openssl.cafile=' . $this->home . '/tls/ca.pem',
            '-d',
            'openssl.capath=',
            $script,
        ], null, [
            'SKERNEL_HOME'        => $this->home,
            'SKERNEL_PARTS_STORE' => 'https://localhost:' . $port . '/store',
            'http_proxy'          => false,
            'HTTP_PROXY'          => false,
            'https_proxy'         => false,
            'HTTPS_PROXY'         => false,
            'all_proxy'           => false,
            'ALL_PROXY'           => false,
        ]);

        try {
            $process->run();
        } finally {
            $server->stop(0);
        }

        self::assertSame('', $process->getErrorOutput());
        self::assertSame(
            'Downloading 7 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . " (0.0 MB) from localhost.\n"
            . $this->sets() . '/' . $this->setName($index),
            $process->getOutput(),
        );
        $requests = file($this->home . '/tls/requests.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(8, $requests);
        self::assertSame('/store/php-8.4.29-' . self::RECIPE . '/' . Platform::current() . '.json', $requests[0]);
        self::assertSame([], array_filter(
            $requests,
            static fn(string $path): bool => !str_starts_with($path, '/store/php-8.4.29-' . self::RECIPE . '/'),
        ));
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

    public function testTakesTheFilesThatAnotherSetHoldsAndDownloadsOnlyTheRest(): void
    {
        $this->publishParts(self::RECIPE, $this->set());
        $first = $this->fetch($this->swoole(), [], new BufferedOutput());
        self::assertInstanceOf(PartsSet::class, $first);
        $this->publishParts(self::RECIPE, $this->republished());
        $output = new BufferedOutput();

        $second = $this->fetch($this->swoole(), [
            'swoole' => '6.2.9',
        ], $output);

        self::assertInstanceOf(PartsSet::class, $second);
        self::assertNotSame($first->directory, $second->directory);
        self::assertSame(
            'Taking 6 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . ' (0.0 MB) from the other sets of '
            . "parts on this machine.\n"
            . 'Downloading 1 prebuilt part of PHP 8.4.29 for ' . Platform::current() . " (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertSame([
            'core/0000-main.o',
            'ext/phar/0002-phar.o',
            'ext/sockets/0004-sockets.o',
            'ext/swoole/0003-swoole-6.2.9.o',
            'ext/tokenizer/0005-tokenizer.o',
            'lib/libssl.a',
            'license/php_0.txt',
        ], $this->files($second->directory));
        self::assertSame(
            fileinode($first->directory . '/lib/libssl.a'),
            fileinode($second->directory . '/lib/libssl.a'),
        );
        self::assertSame([], glob($this->home . '/work/*') ?: []);

        Directory::remove($first->directory);

        $kept = PartsSet::read($second->directory);
        self::assertInstanceOf(PartsSet::class, $kept);
        self::assertTrue($kept->holds($this->swoole()->names));

        foreach ($kept->index['sha256'] as $file => $sha256) {
            if (is_file($kept->directory . '/' . $file)) {
                self::assertSame($sha256, hash_file('sha256', $kept->directory . '/' . $file), $file);
            }
        }
    }

    public function testDownloadsAGroupWhoseFileInAnotherSetHasAnotherContent(): void
    {
        $this->publishParts(self::RECIPE, $this->set());
        $first = $this->fetch($this->swoole(), [], new BufferedOutput());
        self::assertInstanceOf(PartsSet::class, $first);
        // The first set's index still names the digest that the file had.
        self::assertNotFalse(file_put_contents($first->directory . '/core/0000-main.o', 'changed'));
        $this->publishParts(self::RECIPE, $this->republished());
        $output = new BufferedOutput();

        $second = $this->fetch($this->swoole(), [
            'swoole' => '6.2.9',
        ], $output);

        self::assertInstanceOf(PartsSet::class, $second);
        self::assertSame(
            'Taking 5 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . ' (0.0 MB) from the other sets of '
            . "parts on this machine.\n"
            . 'Downloading 2 prebuilt parts of PHP 8.4.29 for ' . Platform::current() . " (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertStringEqualsFile($second->directory . '/core/0000-main.o', 'core/0000-main.o');
        self::assertStringEqualsFile($first->directory . '/core/0000-main.o', 'changed');
    }

    public function testLeavesTheSetWithoutItsIndexWhenAPartFailsAfterOthersWereTaken(): void
    {
        $this->publishParts(self::RECIPE, $this->set());
        $first = $this->fetch($this->swoole(), [], new BufferedOutput());
        self::assertInstanceOf(PartsSet::class, $first);
        $index = $this->publishParts(self::RECIPE, $this->republished());
        $index['archives']['ext/swoole']['sha256'] = str_repeat('0', 64);
        PartsStoreStandIn::write($this->store(self::RECIPE), $index);

        try {
            $this->fetch($this->swoole(), [
                'swoole' => '6.2.9',
            ], new BufferedOutput());
            self::fail('A part whose digest differs from the index was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringEndsWith(' does not match its expected checksum.', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->sets() . '/' . $this->setName($index) . '/index.json');
        self::assertSame([], glob($this->home . '/work/*') ?: []);
        self::assertTrue($first->holds($this->swoole()->names));
        self::assertStringEqualsFile($first->directory . '/lib/libssl.a', 'lib/libssl.a');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testCopiesTheFilesOfASetOnAnotherFileSystem(): void
    {
        $shared = '/dev/shm';

        if (!is_dir($shared) || !is_writable($shared) || stat($shared)['dev'] === stat($this->home)['dev']) {
            self::markTestSkipped('No writable /dev/shm on another file system than the temporary home.');
        }

        $this->publishParts(self::RECIPE, $this->set());
        $first = $this->fetch($this->swoole(), [], new BufferedOutput());
        self::assertInstanceOf(PartsSet::class, $first);
        $elsewhere = $shared . '/' . uniqid('skernel-parts-test-', true);
        self::assertTrue($this->moved($first->directory, $elsewhere));
        self::assertTrue(symlink($elsewhere, $first->directory));

        try {
            $this->publishParts(self::RECIPE, $this->republished());
            $second = $this->fetch($this->swoole(), [
                'swoole' => '6.2.9',
            ], new BufferedOutput());

            self::assertInstanceOf(PartsSet::class, $second);
            self::assertNotSame(
                fileinode($elsewhere . '/lib/libssl.a'),
                fileinode($second->directory . '/lib/libssl.a'),
            );
            self::assertSame(1, stat($second->directory . '/lib/libssl.a')['nlink']);
            self::assertSame(0o644, fileperms($second->directory . '/lib/libssl.a') & 0o777);
            self::assertStringEqualsFile($second->directory . '/lib/libssl.a', 'lib/libssl.a');
        } finally {
            Directory::remove($elsewhere);
        }
    }

    /**
     * @param array<string, string> $selected
     */
    private function fetch(ExtensionRequirements $extensions, array $selected, BufferedOutput $output): ?PartsSet
    {
        $runtime = new Runtime('8.4.29', $this->home . '/runtimes/key/php', $this->home . '/runtimes/key/micro.sfx');

        return $this->partsStore()->fetch($runtime, self::RECIPE, $extensions, $selected, $this->sets(), $output);
    }

    /**
     * The set as a republish with swoole 6.2.9 gives it: swoole's object has another content, the other files stay.
     *
     * @return array<string, mixed>
     */
    private function republished(): array
    {
        $set = $this->set();
        $set['extensions']['swoole'] = '6.2.9';

        foreach ($set['objects'] as $position => $object) {
            if ('swoole' === $object['group']) {
                $set['objects'][$position]['file'] = 'ext/swoole/0003-swoole-6.2.9.o';
            }
        }

        return $set;
    }

    /** Moves a directory to another file system, which rename() cannot */
    private function moved(string $from, string $to): bool
    {
        $copied = new Process([
            'cp',
            '-a',
            $from,
            $to,
        ]);

        if (0 !== $copied->run()) {
            return false;
        }

        Directory::remove($from);

        return true;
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
