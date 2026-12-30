<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Src\Filesystem\Directory;
use Src\Toolchain\Download;
use Src\Toolchain\Exception\DownloadFailedException;
use Src\Toolchain\Exception\DownloadNotFoundException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function clearstatcache;
use function count;
use function dirname;
use function fclose;
use function file;
use function file_put_contents;
use function filesize;
use function fsockopen;
use function getenv;
use function glob;
use function hash;
use function hrtime;
use function is_string;
use function mkdir;
use function putenv;
use function sprintf;
use function stream_socket_get_name;
use function stream_socket_server;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;
use function var_export;

use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use const SIGINT;

/**
 * Downloads from a local PHP server that answers each path with a failure SKERNEL must tell apart.
 */
final class DownloadServerTest extends TestCase
{
    private const array VARIABLES = [
        'http_proxy',
        'HTTP_PROXY',
        'no_proxy',
        'NO_PROXY',
    ];

    private const string ROUTER = <<<'PHP'
        <?php
        file_put_contents(__DIR__ . '/requests', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

        switch ($_SERVER['REQUEST_URI']) {
            case '/recovering':
                $first = !is_file(__DIR__ . '/recovered');
                touch(__DIR__ . '/recovered');
                http_response_code($first ? 503 : 200);
                echo $first ? 'unavailable' : 'digest';
                break;
            case '/missing':
                http_response_code(404);
                break;
            case '/forbidden':
                header('X-RateLimit-Remaining: 0');
                http_response_code(403);
                break;
            case '/moved':
                header('Location: http://localhost:' . $_SERVER['SERVER_PORT'] . '/forbidden');
                http_response_code(302);
                break;
            case '/interrupted':
                header('Content-Length: 1000000');
                echo 'runtime';
                break;
            case '/stalling':
                header('Content-Length: 1000000');
                echo str_repeat('x', 500000);
                flush();
                sleep(30);
                break;
            default:
                echo 'runtime';
        }
        PHP;

    private string $directory;

    private string $address;

    private Process $server;

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-server-test-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = $directory;
        self::assertNotFalse(file_put_contents($directory . '/router.php', self::ROUTER));
        $this->address = $this->freeAddress();
        $this->server = new Process([
            PHP_BINARY,
            '-S',
            $this->address,
            $directory . '/router.php',
        ], $directory);
        $this->server->start();

        for ($attempt = 0; 100 > $attempt && false === @fsockopen('tcp://' . $this->address); ++$attempt) {
            usleep(20_000);
        }

        foreach (self::VARIABLES as $variable) {
            $this->previous[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $variable => $value) {
            putenv(is_string($value) ? $variable . '=' . $value : $variable);
        }

        $this->server->stop();
        Directory::remove($this->directory);
    }

    public function testRetriesAServerErrorUntilTheServerAnswers(): void
    {
        $output = new BufferedOutput();

        self::assertSame('digest', Download::contents('http://' . $this->address . '/recovering', $output));
        self::assertSame("127.0.0.1 answered with status 503; trying again (2 of 3).\n", $output->fetch());
        self::assertSame([
            '/recovering',
            '/recovering',
        ], $this->requests());
    }

    public function testReportsAMissingFileWithoutRetrying(): void
    {
        try {
            Download::contents('http://' . $this->address . '/missing', new NullOutput());
            self::fail('A missing file must be reported as not found.');
        } catch (DownloadNotFoundException $exception) {
            self::assertSame(
                'Unable to download http://' . $this->address . '/missing: 127.0.0.1 answered with status 404.',
                $exception->getMessage(),
            );
            self::assertSame(404, $exception->answer?->status);
        }

        self::assertSame([
            '/missing',
        ], $this->requests());
    }

    public function testDoesNotRetryAnotherClientError(): void
    {
        try {
            Download::contents('http://' . $this->address . '/forbidden', new NullOutput());
            self::fail('A refused request must fail.');
        } catch (RuntimeException $exception) {
            self::assertNotInstanceOf(DownloadNotFoundException::class, $exception);
            self::assertSame(
                'Unable to download http://' . $this->address . '/forbidden: 127.0.0.1 answered with status 403.',
                $exception->getMessage(),
            );
        }

        self::assertSame([
            '/forbidden',
        ], $this->requests());
    }

    public function testCarriesTheHeadersOfTheLastAnswer(): void
    {
        try {
            Download::contents('http://' . $this->address . '/forbidden', new NullOutput());
            self::fail('A refused request must fail.');
        } catch (DownloadFailedException $exception) {
            self::assertSame(403, $exception->answer?->status);
            self::assertSame('0', $exception->answer->header('x-ratelimit-remaining'));
            self::assertNull($exception->answer->header('retry-after'));
        }
    }

    public function testNamesTheHostThatAnsweredAfterARedirect(): void
    {
        try {
            Download::contents('http://' . $this->address . '/moved', new NullOutput());
            self::fail('A refused request must fail.');
        } catch (DownloadFailedException $exception) {
            self::assertSame(
                'Unable to download http://' . $this->address . '/moved: localhost answered with status 403.',
                $exception->getMessage(),
            );
        }
    }

    public function testNamesTheStatusThatEndedAFileDownload(): void
    {
        try {
            Download::file(
                'http://' . $this->address . '/forbidden',
                $this->directory . '/target',
                hash('sha256', 'runtime'),
                'the runtime',
                new NullOutput(),
            );
            self::fail('A refused request must fail.');
        } catch (DownloadFailedException $exception) {
            self::assertSame(
                'Unable to download http://' . $this->address . '/forbidden: 127.0.0.1 answered with status 403.',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->directory . '/target');
    }

    public function testGivesUpAfterThreeAttemptsWithoutAResponse(): void
    {
        $address = $this->freeAddress();
        $output = new BufferedOutput();
        $started = hrtime(true);

        try {
            Download::contents('http://' . $address . '/runtime', $output);
            self::fail('A server that never answers must fail the download.');
        } catch (RuntimeException $exception) {
            self::assertNotInstanceOf(DownloadNotFoundException::class, $exception);
            self::assertSame('Unable to download http://' . $address . '/runtime.', $exception->getMessage());
            self::assertInstanceOf(DownloadFailedException::class, $exception);
            self::assertNull($exception->answer);
        }

        self::assertGreaterThanOrEqual(3.0, (hrtime(true) - $started) / 1e9);
        self::assertSame(
            "127.0.0.1 did not answer; trying again (2 of 3).\n127.0.0.1 did not answer; trying again (3 of 3).\n",
            $output->fetch(),
        );
    }

    public function testPublishesAFileWhoseDownloadIsComplete(): void
    {
        $output = new BufferedOutput();

        Download::file(
            'http://' . $this->address . '/runtime',
            $this->directory . '/target',
            hash('sha256', 'runtime'),
            'the runtime',
            $output,
        );

        self::assertStringEqualsFile($this->directory . '/target', 'runtime');
        self::assertSame("Downloading the runtime from 127.0.0.1.\n", $output->fetch());
    }

    public function testDownloadsSeveralFilesWithOneLine(): void
    {
        $output = new BufferedOutput();

        Download::files([
            [
                'url'    => 'http://' . $this->address . '/runtime',
                'target' => $this->directory . '/first',
                'sha256' => hash('sha256', 'runtime'),
                'size'   => 7,
            ],
            [
                'url'    => 'http://' . $this->address . '/runtime?second',
                'target' => $this->directory . '/second',
                'sha256' => hash('sha256', 'runtime'),
                'size'   => 7,
            ],
        ], '2 parts', $output);

        self::assertStringEqualsFile($this->directory . '/first', 'runtime');
        self::assertStringEqualsFile($this->directory . '/second', 'runtime');
        self::assertSame("Downloading 2 parts from 127.0.0.1.\n", $output->fetch());
    }

    public function testRefusesAFileWhoseAnnouncedLengthIsNotTheExpectedOne(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf(
            'The download of http://%s/interrupted has 1000000 bytes instead of the expected 7.',
            $this->address,
        ));

        try {
            Download::files([
                [
                    'url'    => 'http://' . $this->address . '/interrupted',
                    'target' => $this->directory . '/target',
                    'sha256' => hash('sha256', 'runtime'),
                    'size'   => 7,
                ],
            ], 'a part', new NullOutput());
        } finally {
            self::assertSame([], glob($this->directory . '/.download-*') ?: []);
            self::assertFileDoesNotExist($this->directory . '/target');
        }
    }

    public function testGivesUpADownloadThatStalls(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);

        try {
            Download::file(
                'http://' . $this->address . '/stalling',
                $this->directory . '/target',
                hash('sha256', 'runtime'),
                'the runtime',
                $output,
                stallSeconds: 4,
            );
            self::fail('A download that receives nothing more must be given up.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of http://' . $this->address . '/stalling received nothing for 4 seconds after 0.5 MB.',
                $exception->getMessage(),
            );
        }

        $shown = $output->fetch();
        self::assertStringContainsString('  0.5 MB of 1.0 MB [', $shown);
        self::assertStringContainsString('no data for 3 s', $shown);
        self::assertSame([], glob($this->directory . '/.download-*'));
        self::assertFileDoesNotExist($this->directory . '/target');
    }

    public function testRemovesTheTemporaryFileWhenASignalStopsTheDownload(): void
    {
        $script = $this->directory . '/download.php';
        self::assertNotFalse(file_put_contents($script, sprintf(
            '<?php require %s; %s::file(%s, %s, %s, %s, new %s());',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            Download::class,
            var_export('http://' . $this->address . '/stalling', true),
            var_export($this->directory . '/target', true),
            var_export(hash('sha256', 'runtime'), true),
            var_export('the runtime', true),
            NullOutput::class,
        )));
        $process = new Process([
            PHP_BINARY,
            $script,
        ]);
        $process->start();

        for ($attempt = 0; 200 > $attempt; ++$attempt) {
            $files = glob($this->directory . '/.download-*');

            if ([] !== $files && false !== $files && 500_000 === filesize($files[0])) {
                break;
            }

            clearstatcache();
            usleep(20_000);
        }

        self::assertCount(1, (array) glob($this->directory . '/.download-*'));
        $process->signal(SIGINT);

        self::assertSame(128 + SIGINT, $process->wait());
        self::assertSame('', $process->getOutput() . $process->getErrorOutput());
        self::assertSame([], glob($this->directory . '/.download-*'));
        self::assertFileDoesNotExist($this->directory . '/target');
    }

    public function testReportsAnInterruptedDownloadInsteadOfItsChecksum(): void
    {
        try {
            Download::file(
                'http://' . $this->address . '/interrupted',
                $this->directory . '/target',
                hash('sha256', 'runtime'),
                'the runtime',
                new NullOutput(),
            );
            self::fail('A download shorter than its announced length must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'The download of http://' . $this->address . '/interrupted was interrupted after 0.0 MB of 1.0 MB.',
                $exception->getMessage(),
            );
        }

        self::assertSame([], glob($this->directory . '/.download-*'));
        self::assertFileDoesNotExist($this->directory . '/target');
    }

    /** @return list<string> The paths the server received, in order */
    private function requests(): array
    {
        $requests = file($this->directory . '/requests', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($requests);
        self::assertGreaterThan(0, count($requests));

        return $requests;
    }

    private function freeAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return $address;
    }
}
