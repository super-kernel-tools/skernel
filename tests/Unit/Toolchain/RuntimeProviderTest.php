<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Filesystem\Directory;
use Src\Tests\Support\PartsSetStandIn;
use Src\Tests\Support\PartsStoreStandIn;
use Src\Tests\Support\SourceStoreStandIn;
use Src\Toolchain\DailyCache;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\MicroOffsetPatch;
use Src\Toolchain\OpcacheTablePatch;
use Src\Toolchain\Parts\PartsStore;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Src\Toolchain\RuntimeProvider;
use Src\Toolchain\Sources\SourceStore;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function array_diff_key;
use function array_keys;
use function basename;
use function dirname;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function glob;
use function hash_file;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function php_uname;
use function preg_quote;
use function preg_replace;
use function putenv;
use function str_repeat;
use function time;
use function touch;

use const FILE_IGNORE_NEW_LINES;
use const LOCK_EX;

final class RuntimeProviderTest extends ToolchainTestCase
{
    public function testNamesRuntimesByPlatformVersionAndExtensions(): void
    {
        $provider = $this->provider();
        $directory = $provider->directory('8.4.27', new ExtensionRequirements([
            'phar',
            'swoole',
        ]), new NullOutput());

        self::assertSame($this->home . '/runtimes/' . Platform::current() . '/php-8.4.27', dirname($directory));
        self::assertMatchesRegularExpression('/\/[0-9a-f]{16}\z/', $directory);
        self::assertNotSame($directory, $provider->directory('8.4.27', new ExtensionRequirements([
            'phar',
        ]), new NullOutput()));
    }

    /**
     * The recipe names the manifest of the sources, `sources-c10d28299c059537`, so the parts store's release of PHP
     * 8.4.29 that a build from those sources yields is `php-8.4.29-f3947991010e8765`.
     */
    public function testKeepsTheRecipeOfTheToolchainAndTheSourcesThatTheStorePublished(): void
    {
        self::assertSame('2.8.5 zig-0.17.1', new StaticPhpCli(new Home(), new ZigRelease(new Home()))->toolchain());
        self::assertSame('f3947991010e8765', $this->provider(sources: new SourceStore(new Home()))->recipe());
    }

    public function testReusesAPublishedRuntimeWithoutRunningStaticPhpCli(): void
    {
        $provider = $this->provider();
        $directory = $provider->directory('8.4.27', new ExtensionRequirements([
            'phar',
        ]), new NullOutput());
        self::assertTrue(mkdir($directory, 0o700, true));
        self::assertTrue(touch($directory . '/manifest.json'));
        $output = new BufferedOutput();

        self::assertEquals(
            new Runtime('8.4.27', $directory . '/php', $directory . '/micro.sfx'),
            $provider->provide('8.4.27', new ExtensionRequirements([
                'phar',
        ]), false, $output),
        );
        self::assertSame('', $output->fetch());
        self::assertDirectoryDoesNotExist($this->home . '/tools');
        self::assertDirectoryDoesNotExist($this->home . '/work');
    }

    public function testLinksARuntimeFromPrebuiltPartsInsteadOfBuildingIt(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $this->publishPartsOfPhar($provider);
        $this->zigWritingPhp();
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), true, $output);

        self::assertSame(
            'Downloading 3 prebuilt parts of PHP 8.4.27 for ' . Platform::current() . " (0.0 MB).\n"
            . 'Linking PHP 8.4.27 for ' . Platform::current() . " with the extensions phar from prebuilt parts.\n"
            . "Zig prepares itself for this machine once, which takes up to a minute.\n",
            $output->fetch(),
        );
        self::assertFileExists($runtime->php);
        self::assertFileExists($runtime->micro);
        self::assertFileDoesNotExist($this->home . '/spc.log');
        $manifest = json_decode((string) file_get_contents(dirname($runtime->php) . '/manifest.json'), true);
        self::assertSame([
            'phar',
        ], is_array($manifest) ? $manifest['linked-extensions'] : null);

        // The parts stay on this machine, so the next runtime of these extensions links without the store.
        Directory::remove(dirname($runtime->php));
        Directory::remove($this->home . '/store');
        $output = new BufferedOutput();

        $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), true, $output);

        self::assertStringStartsWith(
            'Linking PHP 8.4.27 for ' . Platform::current() . " with the extensions phar from prebuilt parts.\n",
            $output->fetch(),
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsARuntimeWhoseRecipeTheStoreHasNoPartsOf(): void
    {
        $this->build('6.2.4');
        $output = new BufferedOutput();
        $provider = $this->provider();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), true, $output);

        self::assertStringStartsWith(
            'The parts store has no prebuilt parts of PHP 8.4.27 for ' . Platform::current() . ' with the recipe '
            . $provider->recipe() . '; building PHP 8.4.27 for ' . Platform::current() . " with static-php-cli.\n",
            $output->fetch(),
        );
        self::assertFileExists($this->home . '/spc.log');
        self::assertFileExists($runtime->micro);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsARuntimeWithAnExtensionThatTheStoreDoesNotOffer(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $this->publishPartsOfPhar($provider);
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
            'snmp',
        ]), true, $output);

        $printed = $output->fetch();
        self::assertStringStartsWith(
            'The parts store offers no prebuilt parts of snmp for PHP 8.4.27 on ' . Platform::current()
            . '; building PHP 8.4.27 for ' . Platform::current() . " with static-php-cli.\n",
            $printed,
        );
        // static-php-cli downloads only the sources that the manifest lacks, since the others are locked.
        self::assertStringContainsString(
            "static-php-cli downloads the sources of snmp, which SKERNEL's source manifest does not pin.\n",
            $printed,
        );
        self::assertSame([
            'download --with-php=8.4 --for-extensions=phar,snmp --without-suggestions --retry=2 --no-ansi',
            "build phar,snmp --build-cli --build-micro --with-micro-fake-cli --with-config-file-path='' "
            . "--with-config-file-scan-dir='' --with-added-patch=<job>/micro-offset-patch.php "
            . '--with-added-patch=<job>/opcache-table-patch.php --no-ansi',
        ], $this->staticPhpCliLog());
        self::assertFileExists($runtime->php);
    }

    public function testStopsWhenAPrebuiltPartDoesNotMatchTheIndex(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $index = $this->publishPartsOfPhar($provider);
        $index['archives']['ext/phar']['sha256'] = str_repeat('0', 64);
        PartsStoreStandIn::write($this->store($provider->recipe(), '8.4.27'), $index);

        try {
            $provider->provide('8.4.27', new ExtensionRequirements([
                'phar',
            ]), true, new BufferedOutput());
            self::fail('A part that does not match the index was linked.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The prebuilt parts cannot provide PHP 8.4.27: The download of file://'
                . $this->store($provider->recipe(), '8.4.27') . '/' . $index['archives']['ext/phar']['name']
                . ' does not match its expected checksum. Set "prebuilt" to false in skernel.json to build it on this '
                . 'machine.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/spc.log');
    }

    public function testLinksARuntimeFromThePartsOfAnEarlierBuildBeforeLookingForAPrebuiltOne(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $this->partsOfPhar($provider);
        $this->executable($this->home . '/tools/zig/0.17.1/zig', 'case "$1" in '
            . 'version) echo 0.17.1;; '
            . 'cc) for last in "$@"; do :; done; printf \'#!/bin/sh\necho \047["",""]\047\n\' > "$last";; esac');
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), true, $output);

        self::assertStringStartsWith(
            'Linking PHP 8.4.27 for ' . Platform::current() . ' with the extensions phar from the parts that a build '
            . "on this machine kept.\n",
            $output->fetch(),
        );
        self::assertFileExists($runtime->php);
        self::assertFileDoesNotExist($this->home . '/spc.log');
        // A link needs Zig alone, not its layout for static-php-cli.
        self::assertDirectoryDoesNotExist($this->home . '/pkgroot/' . Platform::current() . '/zig');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsARuntimeThatThePartsOfThisMachineCannotLink(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $this->partsOfPhar($provider);
        $this->executable($this->home . '/tools/zig/0.17.1/zig', 'case "$1" in '
            . 'version) echo 0.17.1;; '
            . 'cc) echo "error: unable to find a part" >&2; exit 1;; esac');
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), false, $output);

        self::assertStringContainsString(
            'The parts of this machine could not link PHP 8.4.27: Zig could not link the CLI of PHP 8.4.27 from its '
            . "parts (exit status 1): error: unable to find a part\n",
            $output->fetch(),
        );
        self::assertFileExists($this->home . '/spc.log');
        self::assertFileExists($runtime->php);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testSaysWhyTheObjectsOfABuildAreNotKeptAsParts(): void
    {
        $this->build('6.2.4');
        $output = new BufferedOutput();

        $runtime = $this->provider()->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), false, $output);

        self::assertStringStartsWith(
            'Downloading 3 sources of PHP 8.4.27 for ' . Platform::current() . " (0.0 MB).\n"
            . 'The objects of this build are not kept as parts: ',
            $output->fetch(),
        );
        self::assertFileExists($runtime->php);
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsInAJobNamedAfterTheRuntimeOnTheDayOfThePhpRelease(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $extensions = new ExtensionRequirements([
            'phar',
        ]);
        $directory = $provider->directory('8.4.27', $extensions, new NullOutput());

        $provider->provide('8.4.27', $extensions, false, new BufferedOutput());

        $system = php_uname('s') . ' ' . php_uname('m');
        self::assertSame([
            'SOURCE_DATE_EPOCH=1792540800',
            'PHP_UNAME=' . $system,
            'PHP_BUILD_SYSTEM=' . $system,
            'ZERO_AR_DATE=1',
            'BUILD_ROOT_PATH=' . $this->home . '/work/runtime-8.4.27-' . basename($directory) . '/buildroot',
        ], file($this->home . '/build-env.log', FILE_IGNORE_NEW_LINES));
        self::assertSame([], glob($this->home . '/work/*') ?: []);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsInAJobOfItsOwnWhileAnotherBuildHoldsTheNameOfTheRuntime(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $extensions = new ExtensionRequirements([
            'phar',
        ]);
        $directory = $provider->directory('8.4.27', $extensions, new NullOutput());
        $name = $this->home . '/work/runtime-8.4.27-' . basename($directory);
        self::assertTrue(mkdir($this->home . '/work'));
        $lock = fopen($name . '.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $provider->provide('8.4.27', $extensions, false, new BufferedOutput());

        self::assertMatchesRegularExpression(
            '~^BUILD_ROOT_PATH=' . preg_quote($name, '~') . '-[0-9a-f]{14}\.[0-9]{8}/buildroot$~',
            (file($this->home . '/build-env.log', FILE_IGNORE_NEW_LINES) ?: [])[4] ?? '',
        );
        self::assertSame([
            $name . '.lock',
        ], glob($this->home . '/work/*') ?: []);
        fclose($lock);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testRecordsTheTimeOfABuildWhenPhpNetListsNoDateOfTheRelease(): void
    {
        $this->build('6.2.4', date: null);
        $output = new BufferedOutput();

        $runtime = $this->provider()->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), false, $output);

        self::assertStringContainsString(
            "php.net lists no release date of PHP 8.4.27, so this build records the time it runs.\n",
            $output->fetch(),
        );
        $environment = file($this->home . '/build-env.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertSame('SOURCE_DATE_EPOCH=unset', $environment[0] ?? '');
        self::assertFileExists($runtime->php);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testReadsNoMirrorWhenTheProjectForbidsPrebuiltPartsAndTheHomeKeepsTheSources(): void
    {
        $this->build('6.2.4');
        $extensions = new ExtensionRequirements([
            'phar',
        ]);
        Directory::remove(dirname($this->provider()->provide('8.4.27', $extensions, false, new BufferedOutput())->php));
        // An address that SKERNEL refuses proves that it is never read.
        putenv('SKERNEL_PARTS_STORE=http://mirror.example.com/skernel-parts/');
        $provider = $this->provider(
            new PartsStore(new Home()),
            new SourceStore(new Home(), null, $this->sourceStore()->manifest),
        );
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', $extensions, false, $output);

        $printed = $output->fetch();
        self::assertStringNotContainsString('prebuilt', $printed);
        self::assertStringNotContainsString('Downloading', $printed);
        self::assertFileExists(dirname($runtime->php) . '/manifest.json');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testGivesStaticPhpCliTheSourcesOfTheStoreInsteadOfLettingItDownloadThem(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $output = new BufferedOutput();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), false, $output);

        self::assertStringStartsWith(
            'Downloading 3 sources of PHP 8.4.27 for ' . Platform::current() . " (0.0 MB).\n",
            $output->fetch(),
        );
        self::assertSame([
            "build phar --build-cli --build-micro --with-micro-fake-cli --with-config-file-path='' "
            . "--with-config-file-scan-dir='' --with-added-patch=<job>/micro-offset-patch.php "
            . '--with-added-patch=<job>/opcache-table-patch.php --no-ansi',
        ], $this->staticPhpCliLog());
        $lock = json_decode((string) file_get_contents($this->home . '/lock.json'), true);
        self::assertIsArray($lock);
        self::assertSame([
            'libxml2',
            'zlib',
            'php-src',
        ], array_keys($lock));
        self::assertSame([
            'source_type' => 'archive',
            'filename'    => 'php-8.4.27.tar.gz',
            'move_path'   => null,
            'lock_as'     => 1,
        ], array_diff_key($lock['php-src'], [
            'hash' => true,
        ]));
        $manifest = json_decode((string) file_get_contents(dirname($runtime->php) . '/manifest.json'), true);
        self::assertSame(
            'sources-' . $this->sourceStore()->manifest->digest,
            is_array($manifest) ? $manifest['sources'] : null,
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testStopsABuildWhoseSourcesTheStoreCannotGive(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        Directory::remove($this->home . '/store/sources-' . $this->sourceStore()->manifest->digest);

        try {
            $provider->provide('8.4.27', new ExtensionRequirements([
                'phar',
            ]), false, new BufferedOutput());
            self::fail('A build whose sources the store cannot give must stop.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'The parts store cannot give the sources of PHP 8.4.27: ',
                $exception->getMessage(),
            );
            self::assertStringEndsWith(
                ' A build takes its sources from the parts store or the mirror that SKERNEL_PARTS_STORE names.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/spc.log');
        self::assertDirectoryDoesNotExist($this->home . '/runtimes');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testSaysWhenPeclListsANewerAcceptedReleaseThanTheStoreHolds(): void
    {
        $this->build('6.2.4');
        $extensions = $this->swoole([
            '6.3.0',
            '6.2.5',
            '6.2.4',
            '6.2.3',
        ]);
        $output = new BufferedOutput();

        $this->provider()->provide('8.4.27', $extensions, false, $output);

        self::assertStringStartsWith(
            "swoole 6.2.5 is on PECL but not in the parts store yet; building 6.2.4.\n",
            $output->fetch(),
        );
    }

    public function testRefusesAMirrorThatIsNotHttpsWithItsOwnMessage(): void
    {
        $this->build('6.2.4');
        putenv('SKERNEL_PARTS_STORE=http://mirror.example.com/<parts>/');
        $provider = $this->provider(new PartsStore(new Home()));

        try {
            $provider->provide('8.4.27', new ExtensionRequirements([
                'phar',
            ]), true, new BufferedOutput());
            self::fail('A mirror that is not https:// must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                "SKERNEL_PARTS_STORE must be an https:// address, not 'http://mirror.example.com/\\<parts\\>/'.",
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->home . '/spc.log');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsWithoutReadingTheStoreWhenTheProjectForbidsPrebuiltParts(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();
        $extensions = new ExtensionRequirements([
            'phar',
        ]);
        $directory = $provider->directory('8.4.27', $extensions, new NullOutput());
        // An index that could not be read proves that the store is never read.
        self::assertTrue(mkdir($this->store($provider->recipe(), '8.4.27'), 0o700, true));
        self::assertNotFalse(
            file_put_contents($this->store($provider->recipe(), '8.4.27') . '/' . Platform::current() . '.json', '{'),
        );
        $output = new BufferedOutput();

        $provider->provide('8.4.27', $extensions, false, $output);

        self::assertStringNotContainsString('prebuilt', $output->fetch());
        self::assertFileExists($this->home . '/spc.log');
        self::assertFileExists($directory . '/manifest.json');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsAMicroRuntimeThatReportsTheCliSapi(): void
    {
        $this->build('6.2.4');
        $provider = $this->provider();

        $runtime = $provider->provide('8.4.27', new ExtensionRequirements([
            'phar',
        ]), false, new BufferedOutput());

        self::assertSame([
            "build phar --build-cli --build-micro --with-micro-fake-cli --with-config-file-path='' "
            . "--with-config-file-scan-dir='' --with-added-patch=<job>/micro-offset-patch.php "
            . '--with-added-patch=<job>/opcache-table-patch.php --no-ansi',
        ], $this->staticPhpCliLog());
        self::assertFileExists($runtime->micro);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testBuildsTheSelectedExtensionVersionAndRecordsIt(): void
    {
        $this->build('6.2.4');
        $runtime = $this->provider()->provide('8.4.27', $this->swoole(), false, new BufferedOutput());

        self::assertSame([
            "build swoole --build-cli --build-micro --with-micro-fake-cli --with-config-file-path='' "
            . "--with-config-file-scan-dir='' --with-added-patch=<job>/micro-offset-patch.php "
            . '--with-added-patch=<job>/opcache-table-patch.php --no-ansi',
        ], $this->staticPhpCliLog());
        $manifest = json_decode((string) file_get_contents(dirname($runtime->micro) . '/manifest.json'), true);
        self::assertSame([
            'swoole' => '6.2.4',
        ], is_array($manifest) ? $manifest['extension-versions'] : null);
        // The store's archive of the selected release unpacks into PHP's sources, as static-php-cli places swoole.
        $lock = json_decode((string) file_get_contents($this->home . '/lock.json'), true);
        self::assertSame([
            'source_type' => 'archive',
            'filename'    => 'swoole-6.2.4.tgz',
            'move_path'   => 'php-src/ext/swoole',
            'lock_as'     => 1,
        ], is_array($lock) ? array_diff_key($lock['swoole'], [
            'hash' => true,
        ]) : null);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAsksStaticPhpCliForTheFeaturesOfTheExtensions(): void
    {
        $this->build('6.2.4');
        $runtime = $this->provider()->provide('8.4.27', new ExtensionRequirements([
            'gd',
            'mbstring',
            'phar',
        ]), false, new BufferedOutput());

        self::assertSame([
            'build gd,mbstring,phar,mbregex --with-libs=freetype,libjpeg,libwebp --build-cli --build-micro '
            . "--with-micro-fake-cli --with-config-file-path='' --with-config-file-scan-dir='' "
            . '--with-added-patch=<job>/micro-offset-patch.php '
            . '--with-added-patch=<job>/opcache-table-patch.php --no-ansi',
        ], $this->staticPhpCliLog());
        $manifest = json_decode((string) file_get_contents(dirname($runtime->micro) . '/manifest.json'), true);
        self::assertSame([
            'gd',
            'mbstring',
            'phar',
        ], is_array($manifest) ? $manifest['extensions'] : null);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsTheJobWhenAnExtensionLacksAFeature(): void
    {
        $this->build('6.2.4', '["",""]', '["imagejpeg","imagewebp"]');

        try {
            $this->provider()->provide('8.4.27', new ExtensionRequirements([
                'gd',
                'phar',
            ]), false, new BufferedOutput());
            self::fail('A runtime whose extension lacks a feature must not be published.');
        } catch (RuntimeException $exception) {
            self::assertSame('static-php-cli built gd without imagejpeg, imagewebp.', $exception->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->home . '/runtimes');
        self::assertNotSame([], glob($this->home . '/work/runtime-*'));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsTheJobWhenTheBuiltExtensionVersionIsNotAccepted(): void
    {
        $this->build('6.3.0');

        try {
            $this->provider()->provide('8.4.27', $this->swoole(), false, new BufferedOutput());
            self::fail('A runtime with an extension version that the project does not accept must not be published.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'static-php-cli built swoole 6.3.0, which the project does not accept: >=6.2.3 <6.3.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->home . '/runtimes');
        self::assertNotSame([], glob($this->home . '/work/runtime-*'));
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testKeepsTheJobWhenTheBuiltPhpReadsAConfigurationOfTheMachine(): void
    {
        $this->build('6.2.4', '["/usr/local/etc/php",""]');

        try {
            $this->provider()->provide('8.4.27', new ExtensionRequirements([
                'phar',
            ]), false, new BufferedOutput());
            self::fail('A runtime that reads a php.ini of the machine must not be published.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'static-php-cli built a PHP that reads its configuration from /usr/local/etc/php, where a managed PHP'
                . ' reads none.',
                $exception->getMessage(),
            );
        }

        self::assertDirectoryDoesNotExist($this->home . '/runtimes');
        self::assertNotSame([], glob($this->home . '/work/runtime-*'));
    }

    public function testNamesARuntimeByItsSelectedVersionsAndNotTheirConstraints(): void
    {
        $provider = $this->provider();
        $directory = $provider->directory('8.4.27', $this->swoole(), new NullOutput());

        self::assertSame($directory, $provider->directory('8.4.27', new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '^6.2',
                '<6.3',
            ],
        ]), new NullOutput()));
        self::assertNotSame($directory, $provider->directory('8.4.27', new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '<6.2.4',
            ],
        ]), new NullOutput()));
    }

    public function testNamesARuntimeByTheConstraintsOfAnExtensionWithNoSelectedVersion(): void
    {
        $provider = $this->provider();

        self::assertNotSame(
            $provider->directory('8.4.27', new ExtensionRequirements([
                'mongodb',
            ], [
                'mongodb' => [
                    '^1.0',
                ],
            ]), new NullOutput()),
            $provider->directory('8.4.27', new ExtensionRequirements([
                'mongodb',
            ], [
                'mongodb' => [
                    '^2.0',
                ],
            ]), new NullOutput()),
        );
    }

    /**
     * Requires swoole with its PECL releases cached, so that nothing is downloaded, of which the store holds 6.2.4 and
     * 6.2.3.
     *
     * @param list<string> $releases The stable releases that PECL lists
     */
    private function swoole(array $releases = [
        '6.3.0',
        '6.2.4',
        '6.2.3',
    ]): ExtensionRequirements
    {
        @mkdir($this->home . '/cache', 0o700);
        self::assertNotFalse(file_put_contents($this->home . '/cache/pecl-releases.json', (string) json_encode([
            'swoole' => [
                'checked' => time(),
                'data'    => $releases,
            ],
        ])));

        foreach ([
            '6.2.3',
            '6.2.4',
        ] as $release) {
            SourceStoreStandIn::append(
                $this->home . '/store',
                'sources-pecl',
                'swoole',
                $release,
                'swoole-' . $release . '.tgz',
            );
        }

        return new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]);
    }

    /**
     * Installs a static-php-cli that builds a PHP reporting the given extension version, the given configuration
     * paths, and the given functions as missing, and records in build-env.log the environment that its build gets.
     * php.net's answer for PHP 8.4.27 is cached with the given date, or without one.
     */
    private function build(
        string  $version,
        string  $paths = '["",""]',
        string  $missing = '[]',
        ?string $date = '21 Oct 2026',
    ): void
    {
        @mkdir($this->home . '/cache', 0o700);
        self::assertNotFalse(file_put_contents($this->home . '/cache/php-releases.json', (string) json_encode([
            '8.4.27' => [
                'checked' => time(),
                'data'    => [
                    'version' => '8.4.27',
                    ...(null === $date ? [] : [
                        'date' => $date,
                    ]),
                    'source' => [
                        [
                            'filename' => 'php-8.4.27.tar.gz',
                            'name'     => 'PHP 8.4.27 (tar.gz)',
                            'sha256'   => SourceStoreStandIn::append(
                                $this->home . '/store',
                                'sources-php-src',
                                'php',
                                '8.4.27',
                                'php-8.4.27.tar.gz',
                            ),
                        ],
                    ],
                ],
            ],
        ])));
        $this->staticPhpCli(
            'echo "$*" >> ' . $this->home . "/spc.log\n"
            . 'if [ "$1" = build ]; then cp "$DOWNLOAD_PATH/.lock.json" ' . $this->home . '/lock.json; fi' . "\n"
            . 'if [ "$1" = build ]; then printf "%s\n" "SOURCE_DATE_EPOCH=${SOURCE_DATE_EPOCH-unset}" '
            . '"PHP_UNAME=$PHP_UNAME" "PHP_BUILD_SYSTEM=$PHP_BUILD_SYSTEM" "ZERO_AR_DATE=$ZERO_AR_DATE" '
            . '"BUILD_ROOT_PATH=$BUILD_ROOT_PATH" > ' . $this->home . '/build-env.log; fi' . "\n"
            . 'if [ "$1" = build ]; then mkdir -p "$BUILD_ROOT_PATH/bin"; '
            . 'for argument in "$@"; do case "$argument" in --with-added-patch=*) '
            . 'cp "${argument#--with-added-patch=}" ' . $this->home . '/;; esac; done; '
            . ': > "$BUILD_ROOT_PATH/bin/micro.sfx"; '
            . 'printf \'#!/bin/sh\ncase "$3" in *PHP_CONFIG_FILE_PATH*) echo \047' . $paths . '\047;; '
            . '*function_exists*) echo \047' . $missing . '\047;; '
            . '*) echo \047["' . $version . '"]\047;; esac\n\' > "$BUILD_ROOT_PATH/bin/php"; '
            . 'chmod +x "$BUILD_ROOT_PATH/bin/php"; fi',
        );
        $this->executable($this->home . '/pkgroot/' . Platform::current() . '/bin/pkg-config', 'exit 0');
    }

    /**
     * @return list<string> The commands that static-php-cli received, with the job directory of the patch scripts that
     *                      the build received as <job>, after checking that the scripts are SKERNEL's
     */
    private function staticPhpCliLog(): array
    {
        self::assertSame(MicroOffsetPatch::identity(), hash_file('sha256', $this->home . '/micro-offset-patch.php'));
        self::assertSame(OpcacheTablePatch::identity(), hash_file('sha256', $this->home . '/opcache-table-patch.php'));
        $lines = [];

        foreach (file($this->home . '/spc.log', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $lines[] = (string) preg_replace(
                '~--with-added-patch=' . preg_quote($this->home, '~') . '/work/runtime-[^/ ]+/~',
                '--with-added-patch=<job>/',
                $line,
            );
        }

        return $lines;
    }

    /** Writes a set of parts of PHP 8.4.27 with phar and tokenizer, whose recipe is the provider's */
    private function partsOfPhar(RuntimeProvider $provider): void
    {
        PartsSetStandIn::write(
            $this->home . '/parts/' . Platform::current() . '/php-8.4.27/' . $provider->recipe() . '/set',
            [
                'php'        => '8.4.27',
                'extensions' => [
                    'phar'      => '8.4.27',
                    'tokenizer' => '8.4.27',
                ],
                'needs' => [
                    'phar'      => [],
                    'tokenizer' => [],
                ],
            ],
        );
    }

    /**
     * Publishes a set of parts of PHP 8.4.27 with phar and tokenizer, whose recipe is the provider's, in the parts store.
     *
     * @return array<string, mixed> The published index
     */
    private function publishPartsOfPhar(RuntimeProvider $provider): array
    {
        $objects = [];

        foreach ([
            'core'      => 'core/0000-main.o',
            'phar'      => 'ext/phar/0001-phar.o',
            'tokenizer' => 'ext/tokenizer/0002-tokenizer.o',
        ] as $group => $file) {
            $objects[] = [
                'file'     => $file,
                'group'    => $group,
                'programs' => [
                    'cli',
                    'micro',
                ],
            ];
        }

        return $this->publishParts($provider->recipe(), [
            'php'        => '8.4.27',
            'objects'    => $objects,
            'extensions' => [
                'phar'      => '8.4.27',
                'tokenizer' => '8.4.27',
            ],
            'needs' => [
                'phar'      => [],
                'tokenizer' => [],
            ],
        ]);
    }

    /** A Zig whose link writes a PHP that reads no configuration */
    private function zigWritingPhp(): void
    {
        $this->executable($this->home . '/tools/zig/0.17.1/zig', 'case "$1" in '
            . 'version) echo 0.17.1;; '
            . 'cc) for last in "$@"; do :; done; printf \'#!/bin/sh\necho \047["",""]\047\n\' > "$last";; esac');
    }

    /**
     * @param PartsStore|null  $store   The parts store, or null for the one below `store/` in the home
     * @param SourceStore|null $sources The sources, or null for those below `store/` in the home
     */
    private function provider(?PartsStore $store = null, ?SourceStore $sources = null): RuntimeProvider
    {
        $sources ??= $this->sourceStore();

        return new RuntimeProvider(
            new Home(),
            new StaticPhpCli(new Home(), new ZigRelease(new Home())),
            new ZigRelease(new Home()),
            new ExtensionVersions(new DailyCache(new Home()), $sources),
            $store ?? $this->partsStore(),
            $sources,
        );
    }
}
