<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use Src\Tests\Support\SourceStoreStandIn;
use Src\Toolchain\DailyCache;
use Src\Toolchain\Exception\DownloadFailedException;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\Sources\SourceStore;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function fclose;
use function file_put_contents;
use function getenv;
use function is_string;
use function json_encode;
use function mkdir;
use function phpversion;
use function putenv;
use function stream_socket_get_name;
use function stream_socket_server;
use function time;

use const PHP_BINARY;

final class ExtensionVersionsTest extends ToolchainTestCase
{
    /** The variables that choose a proxy for PECL's address, as HttpProxy reads them */
    private const array PROXY_VARIABLES = [
        'https_proxy',
        'HTTPS_PROXY',
        'no_proxy',
        'NO_PROXY',
    ];

    public function testSelectsTheLatestStableReleaseThatTheInstallationAccepts(): void
    {
        $this->releases();

        self::assertSame([
            'swoole' => '6.2.4',
        ], $this->versions()->select(new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]), new NullOutput()));
    }

    public function testASingleConflictExcludesARelease(): void
    {
        $this->releases();

        self::assertSame([
            'swoole' => '6.2.3',
        ], $this->versions()->select(new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '^6.2',
            ],
        ], [
            'swoole' => [
                '>=6.2.4',
            ],
        ]), new NullOutput()));
    }

    public function testEveryConstraintMustHoldEvenWithAlternatives(): void
    {
        $this->releases();

        self::assertSame([
            'swoole' => '6.2.3',
        ], $this->versions()->select(new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '6.1.* || 6.2.*',
                '<6.2.4',
            ],
        ]), new NullOutput()));
    }

    public function testLeavesAnUnconstrainedOrUnpublishedExtensionToStaticPhpCli(): void
    {
        self::assertSame([], $this->versions()->select(new ExtensionRequirements([
            'mongodb',
            'swoole',
        ], [
            'mongodb' => [
                '^1.0',
            ],
        ]), new NullOutput()));
    }

    public function testRejectsAnInstallationThatAcceptsNoStableRelease(): void
    {
        $this->releases();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('PECL lists no stable release of swoole that the project accepts: >=7, not 8.');

        $this->versions()->select(new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=7',
            ],
        ], [
            'swoole' => [
                '8',
            ],
        ]), new NullOutput());
    }

    public function testSelectsOnlyAReleaseThatTheStoreHoldsAndSaysWhenPeclListsANewerOne(): void
    {
        $this->releases([
            '6.2.3',
        ]);
        $extensions = new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]);
        $output = new BufferedOutput();

        $selected = $this->versions()->select($extensions, $output);
        $this->versions()->newer($extensions, $selected, $output);

        self::assertSame([
            'swoole' => '6.2.3',
        ], $selected);
        self::assertSame("swoole 6.2.4 is on PECL but not in the parts store yet; building 6.2.3.\n", $output->fetch());
    }

    public function testSaysNothingWhenTheStoreHoldsTheNewestAcceptedRelease(): void
    {
        $this->releases();
        $extensions = new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=6.2.3 <6.3',
            ],
        ]);
        $output = new BufferedOutput();

        $this->versions()->newer($extensions, $this->versions()->select($extensions, $output), $output);

        self::assertSame('', $output->fetch());
    }

    public function testRejectsAnInstallationWhoseAcceptedReleasesTheStoreDoesNotHoldYet(): void
    {
        $this->releases([
            '6.2.3',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The parts store holds no release of swoole that the project accepts (>=6.2.4 <6.3), though PECL lists '
            . "6.2.4; the store mirrors PECL's releases within hours.",
        );

        $this->versions()->select(new ExtensionRequirements([
            'swoole',
        ], [
            'swoole' => [
                '>=6.2.4 <6.3',
            ],
        ]), new NullOutput());
    }

    public function testRejectsAnInstallationWhoseAcceptedReleasesTheStoreDoesNotHoldWhenPeclCannotBeRead(): void
    {
        SourceStoreStandIn::append($this->home . '/store', 'sources-pecl', 'swoole', '6.2.3', 'swoole-6.2.3.tgz');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $proxy = stream_socket_get_name($server, false);
        self::assertIsString($proxy);
        self::assertTrue(fclose($server));
        $previous = [];

        foreach (self::PROXY_VARIABLES as $variable) {
            $previous[$variable] = getenv($variable);
            putenv($variable);
        }

        // PECL is reached only through an HTTP proxy that refuses every connection, and no release list is cached.
        putenv('https_proxy=' . $proxy);

        try {
            $this->versions()->select(new ExtensionRequirements([
                'swoole',
            ], [
                'swoole' => [
                    '>=6.3',
                ],
            ]), new NullOutput());
            self::fail('A selection that neither the store nor PECL can answer must stop.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                "The parts store holds no release of swoole that the project accepts (>=6.3), and PECL's releases "
                . 'could not be read.',
                $exception->getMessage(),
            );
            $cause = $exception->getPrevious();
            self::assertInstanceOf(DownloadFailedException::class, $cause);
            self::assertSame('https://pecl.php.net/rest/r/swoole/allreleases.xml', $cause->url);
        } finally {
            foreach ($previous as $variable => $value) {
                putenv(is_string($value) ? $variable . '=' . $value : $variable);
            }
        }

        self::assertFileDoesNotExist($this->home . '/cache/pecl-releases.json');
    }

    public function testStopsWhenTheStoreCannotGiveItsIndexOfPeclReleases(): void
    {
        try {
            $this->versions()->select(new ExtensionRequirements([
                'swoole',
            ], [
                'swoole' => [
                    '^6.2',
                ],
            ]), new NullOutput());
            self::fail('A selection without the store\'s index must stop.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The parts store cannot give the sources of the extensions on PECL: Unable to download file://'
                . $this->home . '/store/sources-pecl/index.json. A build takes its sources from the parts store or the '
                . 'mirror that SKERNEL_PARTS_STORE names.',
                $exception->getMessage(),
            );
        }
    }

    public function testReportsTheVersionsOfABuiltPhpThatTheInstallationAccepts(): void
    {
        self::assertSame([
            'tokenizer' => phpversion('tokenizer'),
        ], $this->versions()->verify(PHP_BINARY, new ExtensionRequirements([
            'absent',
            'phar',
            'tokenizer',
        ], [
            'absent' => [
                '^1.0',
            ],
            'tokenizer' => [
                '>=8',
            ],
        ])));
    }

    public function testRejectsABuiltPhpWithAVersionThatTheInstallationDoesNotAccept(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'static-php-cli built tokenizer ' . phpversion('tokenizer') . ', which the project does not accept: <8.',
        );

        $this->versions()->verify(PHP_BINARY, new ExtensionRequirements([
            'tokenizer',
        ], [
            'tokenizer' => [
                '<8',
            ],
        ]));
    }

    public function testDoesNotRunAPhpWhenNoExtensionIsVersioned(): void
    {
        self::assertSame([], $this->versions()->verify($this->home . '/missing', new ExtensionRequirements([
            'phar',
        ])));
    }

    private function versions(): ExtensionVersions
    {
        return new ExtensionVersions(
            new DailyCache(new Home()),
            new SourceStore(new Home(), 'file://' . $this->home . '/store/'),
        );
    }

    /**
     * Caches the stable releases that PECL lists for swoole, 6.2.3, 6.3.0, and 6.2.4, and has the store hold some.
     *
     * @param list<string> $held The releases that the store holds
     */
    private function releases(array $held = [
        '6.2.3',
        '6.3.0',
        '6.2.4',
    ]): void
    {
        foreach ($held as $release) {
            SourceStoreStandIn::append(
                $this->home . '/store',
                'sources-pecl',
                'swoole',
                $release,
                'swoole-' . $release . '.tgz',
            );
        }

        self::assertTrue(mkdir($this->home . '/cache', 0o700));
        self::assertNotFalse(file_put_contents($this->home . '/cache/pecl-releases.json', (string) json_encode([
            'swoole' => [
                'checked' => time(),
                'data'    => [
                    '6.2.3',
                    '6.3.0',
                    '6.2.4',
                ],
            ],
        ])));
    }
}
