<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Composer\CaBundle\CaBundle;
use ReflectionClass;
use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_filter;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function hash;
use function implode;
use function ini_get;
use function is_dir;
use function is_file;
use function rename;
use function sprintf;
use function str_starts_with;
use function strlen;
use function tempnam;
use function unlink;

/**
 * Chooses the CA certificates that SKERNEL's downloads trust, as Composer does: php.ini's `openssl.cafile` and
 * `openssl.capath`, else those that `SSL_CERT_FILE` and `SSL_CERT_DIR` name, else the system's, where
 * composer/ca-bundle finds them, and only on a system without any the Mozilla roots that composer/ca-bundle carries.
 *
 * A setting counts when it names a file or directory that exists. The carried roots are a file of SKERNEL's own
 * dependencies, which OpenSSL and other processes cannot read inside a PHAR or a standalone binary, so a PHAR writes
 * them once into `certificates/<sha256>.pem` of the SKERNEL home, named by their digest, so that a release with other
 * roots writes another file and no process ever sees one half written.
 *
 * @internal
 */
final readonly class TrustedCertificates
{
    /**
     * @param string|null $file        A file of CA certificates, or null for none
     * @param string|null $directory   A directory of hashed CA certificates, or null for none
     * @param string      $description Where the certificates come from, for messages
     * @param bool        $carried     Whether they are the Mozilla roots that SKERNEL carries
     */
    public function __construct(
        public ?string $file,
        public ?string $directory,
        public string  $description,
        public bool    $carried,
    )
    {
    }

    /**
     * @throws RuntimeException When the carried roots are needed but cannot be read, or written into the SKERNEL home
     */
    public static function resolve(): self
    {
        foreach ([
            [
                (string) ini_get('openssl.cafile'),
                (string) ini_get('openssl.capath'),
            ],
            [
                (string) getenv('SSL_CERT_FILE'),
                (string) getenv('SSL_CERT_DIR'),
            ],
        ] as [$file, $directory]) {
            $file = is_file($file) ? $file : null;
            $directory = is_dir($directory) ? $directory : null;

            if (null !== $file || null !== $directory) {
                return new self($file, $directory, sprintf(
                    'the CA certificates in %s',
                    implode(' and ', array_filter([
                        $file,
                        $directory,
                    ], static fn(?string $path): bool => null !== $path)),
                ), false);
            }
        }

        $system = SystemCertificates::getSystemCaRootBundlePath();

        if ('' !== $system) {
            $directory = is_dir($system);

            return new self($directory ? null : $system, $directory ? $system : null, sprintf(
                'the CA certificates in %s',
                $system,
            ), false);
        }

        $carried = dirname((string) new ReflectionClass(CaBundle::class)->getFileName(), 2) . '/res/cacert.pem';
        $description = 'the Mozilla roots that SKERNEL carries';

        if (!str_starts_with($carried, 'phar://')) {
            return new self($carried, null, $description, true);
        }

        $roots = @file_get_contents($carried);

        if (false === $roots || '' === $roots) {
            throw new RuntimeException(sprintf('Unable to read %s.', $carried));
        }

        $written = new Home()->directory() . '/certificates/' . hash('sha256', $roots) . '.pem';

        if (!is_file($written)) {
            Directory::create(dirname($written));
            $temporary = @tempnam(dirname($written), '.certificates-');

            if (
                false === $temporary
                || strlen($roots) !== @file_put_contents($temporary, $roots)
                || !@chmod($temporary, 0o644)
                || !@rename($temporary, $written)
            ) {
                if (false !== $temporary) {
                    @unlink($temporary);
                }

                throw new RuntimeException(sprintf('Unable to write %s.', $written));
            }
        }

        return new self($written, null, $description, true);
    }

    /**
     * The options of PHP's ssl stream context that trust these certificates.
     *
     * @return array{cafile?: string, capath?: string}
     */
    public function context(): array
    {
        return (null === $this->file ? [] : [
            'cafile' => $this->file,
        ]) + (null === $this->directory ? [] : [
            'capath' => $this->directory,
        ]);
    }

    /**
     * The variable that a toolchain process that SKERNEL starts for its own purposes, such as static-php-cli or
     * Composer for a build, needs to trust the same certificates: only the carried roots, because a system that has
     * its own certificates gives them to every process, and never for a developer's program.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        return $this->carried && null !== $this->file ? [
            'SSL_CERT_FILE' => $this->file,
        ] : [];
    }
}
