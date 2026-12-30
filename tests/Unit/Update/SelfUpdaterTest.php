<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Tests\Support\TlsFileServer;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Platform;
use Src\Update\SelfUpdater;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

use function chmod;
use function clearstatcache;
use function dirname;
use function file_put_contents;
use function fileperms;
use function gmdate;
use function hash;
use function implode;
use function is_file;
use function is_link;
use function mkdir;
use function preg_match;
use function sprintf;
use function str_replace;
use function substr;
use function symlink;
use function time;
use function var_export;

use const PHP_BINARY;

/**
 * Installs releases whose assets are local files, so that nothing is downloaded.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class SelfUpdaterTest extends ToolchainTestCase
{
    private string $binary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->binary = $this->home . '/skernel';
        self::assertNotFalse(file_put_contents($this->binary, 'old'));
        self::assertTrue(chmod($this->binary, 0o750));
    }

    public function testReplacesTheBinaryAndKeepsItsPermissions(): void
    {
        self::assertSame(
            'v2.0.0',
            new SelfUpdater()->install($this->binary, '1.0.0', $this->release(), new NullOutput()),
        );

        self::assertStringEqualsFile($this->binary, 'new');
        clearstatcache();
        self::assertSame(0o750, fileperms($this->binary) & 0o777);
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testNamesTheBinaryItDownloads(): void
    {
        $output = new BufferedOutput();

        new SelfUpdater()->install($this->binary, '1.0.0', $this->release(), $output);

        self::assertSame('Downloading SKERNEL v2.0.0 for ' . Platform::current() . ".\n", $output->fetch());
    }

    public function testLeavesABinaryOfTheLatestVersion(): void
    {
        self::assertNull(new SelfUpdater()->install($this->binary, 'v2.0.0', $this->release(), new NullOutput()));
        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testReplacesAnyOtherVersionEvenAHigherOne(): void
    {
        self::assertSame(
            'v2.0.0',
            new SelfUpdater()->install($this->binary, 'v3.0.0', $this->release(), new NullOutput()),
        );
        self::assertStringEqualsFile($this->binary, 'new');
    }

    public function testRefusesBeforeDownloadingWhenTheDirectoryCannotBeWritten(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'tampered'));
        self::assertTrue(chmod($this->home, 0o555));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A binary in a directory that cannot be written must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertSame('Unable to replace ' . $this->binary . '.', $exception->getMessage());
        } finally {
            self::assertTrue(chmod($this->home, 0o700));
        }

        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testKeepsTheBinaryWhenTheDownloadDoesNotMatchItsDigest(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'tampered'));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A download that does not match its digest must not be installed.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('does not match its expected checksum', $exception->getMessage());
        }

        self::assertStringEqualsFile($this->binary, 'old');
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testReplacesTheFileThatALinkNames(): void
    {
        self::assertTrue(mkdir($this->home . '/bin'));
        self::assertTrue(symlink($this->binary, $this->home . '/bin/skernel'));

        new SelfUpdater()->install($this->home . '/bin/skernel', '1.0.0', $this->release(), new NullOutput());

        self::assertStringEqualsFile($this->binary, 'new');
        self::assertTrue(is_link($this->home . '/bin/skernel'));
    }

    public function testRefusesAPackagedBinaryBeforeReadingTheLatestRelease(): void
    {
        self::assertNotFalse(file_put_contents($this->home . '/INSTALLER', "deb\n"));
        $output = new BufferedOutput();

        try {
            new SelfUpdater()->update($this->binary, '1.0.0', $output);
            self::fail('A binary that a package installed must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'SKERNEL was installed from its .deb package, so self-update replaces nothing.',
                $exception->getMessage(),
            );
        }

        self::assertSame('', $output->fetch());
        self::assertStringEqualsFile($this->binary, 'old');
    }

    public function testRefusesToInstallOverAPackagedBinary(): void
    {
        $release = $this->release();
        self::assertNotFalse(file_put_contents($this->home . '/INSTALLER', "rpm\n"));

        try {
            new SelfUpdater()->install($this->binary, '1.0.0', $release, new NullOutput());
            self::fail('A binary that a package installed must not be replaced.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith(
                'SKERNEL was installed from its .rpm package, so self-update replaces nothing.',
                $exception->getMessage(),
            );
        }

        self::assertStringEqualsFile($this->binary, 'old');
        self::assertFalse(is_file($this->binary . '.update'));
    }

    public function testRejectsAReleaseWithoutABinaryForThisPlatform(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The SKERNEL release v2.0.0 has no binary named skernel-' . Platform::current() . '.',
        );

        new SelfUpdater()->install($this->binary, '1.0.0', [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name' => 'skernel-other',
                ],
            ],
        ], new NullOutput());
    }

    public function testRejectsABinaryWithoutADigest(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'The SKERNEL release v2.0.0 reports no SHA-256 digest for skernel-' . Platform::current() . '.',
        );

        new SelfUpdater()->install($this->binary, '1.0.0', [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name'                 => 'skernel-' . Platform::current(),
                    'browser_download_url' => 'file://' . $this->home . '/asset',
                    'digest'               => null,
                ],
            ],
        ], new NullOutput());
    }

    /** @return iterable<string, array{list<string>, string|null}> */
    public static function limitedAnswers(): iterable
    {
        yield 'the primary limit' => [
            [
                'HTTP/1.1 403 Forbidden',
                'X-RateLimit-Limit: 60',
                'X-RateLimit-Remaining: 0',
                'X-RateLimit-Used: 60',
                'X-RateLimit-Reset: {reset+1370}',
                'X-RateLimit-Resource: core',
            ],
            'its API allows 60 requests an hour from this address, and they are used up until {clock} UTC, in 23'
            . ' minutes; try again then.',
        ];
        yield 'the primary limit as 429, about to reset' => [
            [
                'HTTP/1.1 429 Too Many Requests',
                'x-ratelimit-limit: 60',
                'x-ratelimit-remaining: 0',
                'x-ratelimit-reset: {reset+20}',
            ],
            'its API allows 60 requests an hour from this address, and they are used up until {clock} UTC, in 1'
            . ' minute; try again then.',
        ];
        yield 'a secondary limit' => [
            [
                'HTTP/1.1 429 Too Many Requests',
                'Retry-After: 120',
                'X-RateLimit-Remaining: 12',
            ],
            'its API asks to wait 120 seconds before the next request.',
        ];
        yield 'a secondary limit of a second' => [
            [
                'HTTP/1.1 403 Forbidden',
                'Retry-After: 1',
            ],
            'its API asks to wait 1 second before the next request.',
        ];
        yield 'a used-up limit without a reset' => [
            [
                'HTTP/1.1 403 Forbidden',
                'X-RateLimit-Limit: 60',
                'X-RateLimit-Remaining: 0',
            ],
            null,
        ];
        yield 'another refusal' => [
            [
                'HTTP/1.1 403 Forbidden',
            ],
            null,
        ];
        yield 'another answer with a wait' => [
            [
                'HTTP/1.1 401 Unauthorized',
                'Retry-After: 60',
            ],
            null,
        ];
    }

    /**
     * Reads the latest release from a local TLS server that answers as GitHub's API does when it limits requests; the
     * read runs in a PHP of its own that trusts the server's CA.
     *
     * The reset is set when the test runs: `{reset+<seconds>}` in a header is that many seconds from then, and
     * `{clock}` in the message is its time of day in UTC.
     *
     * @param list<string> $head  The status line and headers of the answer
     * @param string|null  $limit What the message says of the limit, or null for none
     */
    #[DataProvider('limitedAnswers')]
    public function testNamesTheStatusAndWhatTheApiSaysOfItsLimit(array $head, ?string $limit): void
    {
        $clock = null;

        foreach ($head as $index => $line) {
            if (1 === preg_match('~\{reset\+(\d+)}~', $line, $match)) {
                $reset = time() + (int) $match[1];
                $clock = gmdate('H:i', $reset);
                $head[$index] = str_replace($match[0], (string) $reset, $line);
            }
        }

        $limit = null === $limit || null === $clock ? $limit : str_replace('{clock}', $clock, $limit);
        $root = $this->home . '/api';
        self::assertTrue(mkdir($root, 0o700));
        self::assertNotFalse(file_put_contents($root . '/latest.head', implode("\r\n", $head)));
        [$server, $port] = TlsFileServer::start($this->home . '/tls', $root);
        $url = 'https://localhost:' . $port . '/latest';
        $script = $this->home . '/update.php';
        self::assertNotFalse(file_put_contents($script, sprintf(
            '<?php require %s; try { new %s(%s)->update(%s, %s, new %s()); } catch (%s $exception) { '
            . 'echo $exception->getMessage(), "\n", $exception->getPrevious()?->getMessage(); }',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            SelfUpdater::class,
            var_export($url, true),
            var_export($this->binary, true),
            var_export('1.0.0', true),
            NullOutput::class,
            RuntimeException::class,
        )));
        $process = new Process([
            PHP_BINARY,
            '-d',
            'openssl.cafile=' . $this->home . '/tls/ca.pem',
            '-d',
            'openssl.capath=',
            $script,
        ]);

        try {
            self::assertSame(0, $process->run(), $process->getErrorOutput());
        } finally {
            $server->stop();
        }

        self::assertSame(
            'Unable to read the latest SKERNEL release from GitHub' . (null === $limit ? '.' : ': ' . $limit) . "\n"
            . 'Unable to download ' . $url . ': localhost answered with status ' . (int) substr($head[0], 9, 3) . '.',
            $process->getOutput(),
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertStringEqualsFile($this->binary, 'old');
    }

    /** @return array<string, mixed> A release as the GitHub API describes it, whose asset holds "new" */
    private function release(): array
    {
        self::assertNotFalse(file_put_contents($this->home . '/asset', 'new'));

        return [
            'tag_name' => 'v2.0.0',
            'assets'   => [
                [
                    'name'                 => 'skernel-' . Platform::current(),
                    'browser_download_url' => 'file://' . $this->home . '/asset',
                    'digest'               => 'sha256:' . hash('sha256', 'new'),
                ],
            ],
        ];
    }
}
