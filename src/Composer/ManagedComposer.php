<?php

declare(strict_types=1);

namespace Src\Composer;

use Src\Filesystem\Directory;
use Src\Toolchain\Download;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\Home;
use Src\Toolchain\PhpReleases;
use Src\Toolchain\RuntimeProvider;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

use function dirname;
use function is_file;
use function sprintf;

/**
 * Provides SKERNEL's own Composer: a pinned, verified composer.phar in the SKERNEL home, run with a managed PHP.
 *
 * The PHP is provided on first use, because a standalone SKERNEL cannot run a PHAR other than itself.
 *
 * @internal
 */
final readonly class ManagedComposer
{
    private const string VERSION = '2.11.4';

    private const string RELEASES = 'https://getcomposer.org/download/%s/composer.phar';

    private const string SHA256 = '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de';

    /** The PHP branch that runs Composer, which is the one SuperKernel requires */
    private const string PHP = '8.4';

    /**
     * The extensions that Composer needs to download and unpack packages. zip unpacks package archives on a machine
     * that has neither unzip nor 7z.
     *
     * @var list<string>
     */
    private const array EXTENSIONS = [
        'curl',
        'filter',
        'iconv',
        'openssl',
        'phar',
        'tokenizer',
        'zip',
        'zlib',
    ];

    public function __construct(
        private Home            $home,
        private PhpReleases     $releases,
        private RuntimeProvider $runtimes,
    )
    {
    }

    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * @param bool $prebuilt Whether a missing PHP may be installed prebuilt instead of being built here
     *
     * @return non-empty-list<string> The command that runs Composer
     *
     * @throws RuntimeException When Composer cannot be downloaded and verified, or its PHP cannot be provided
     */
    public function command(bool $prebuilt, OutputInterface $output): array
    {
        $composer = $this->home->directory() . '/tools/composer/' . self::VERSION . '/composer.phar';

        if (!is_file($composer)) {
            Directory::create(dirname($composer));
            Download::file(
                sprintf(self::RELEASES, self::VERSION),
                $composer,
                self::SHA256,
                'Composer ' . self::VERSION,
                $output,
            );
        }

        return [
            ...$this->runtimes->provide(
                $this->releases->resolve(self::PHP, null, $output),
                new ExtensionRequirements(self::EXTENSIONS),
                $prebuilt,
                $output,
            )->command(),
            $composer,
        ];
    }
}
