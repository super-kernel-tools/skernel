<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Tests\Unit\Toolchain\ToolchainTestCase;
use Src\Toolchain\Platform;
use Src\Update\Exception\PackagedBinaryException;
use Src\Update\StandaloneBinary;
use Symfony\Component\Console\Exception\RuntimeException;

use function file_put_contents;
use function mkdir;
use function realpath;
use function symlink;

/**
 * Lays out binaries as a package and a standalone installation do, with a link on the PATH to each.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class StandaloneBinaryTest extends ToolchainTestCase
{
    public function testResolvesTheLinkToAStandaloneBinary(): void
    {
        $binary = $this->binary('standalone');

        self::assertSame(realpath($binary), StandaloneBinary::path($this->link($binary)));
    }

    public function testRefusesABinaryThatItsDebPackageInstalled(): void
    {
        $platform = Platform::current();

        self::assertSame(
            'SKERNEL was installed from its .deb package, so self-update replaces nothing. '
            . "Upgrade it with the latest release's package:\n"
            . '  curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/'
            . "skernel-$platform.deb\n"
            . "  sudo apt install ./skernel-$platform.deb",
            $this->refusal($this->link($this->packaged("deb\n"))),
        );
    }

    public function testRefusesABinaryThatItsRpmPackageInstalled(): void
    {
        $platform = Platform::current();

        self::assertSame(
            'SKERNEL was installed from its .rpm package, so self-update replaces nothing. '
            . "Upgrade it with the latest release's package:\n"
            . '  curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/'
            . "skernel-$platform.rpm\n"
            . "  sudo dnf install ./skernel-$platform.rpm",
            $this->refusal($this->link($this->packaged("rpm\n"))),
        );
    }

    public function testRefusesABinaryThatHomebrewInstalled(): void
    {
        self::assertSame(
            'SKERNEL was installed with Homebrew, so self-update replaces nothing. '
            . "Upgrade it with Homebrew:\n"
            . '  brew upgrade skernel',
            $this->refusal($this->link($this->packaged('homebrew'))),
        );
    }

    public function testKeepsTheCommandsApartFromTheSummary(): void
    {
        $platform = Platform::current();

        try {
            StandaloneBinary::path($this->packaged("rpm\n"));
            self::fail('A binary that a package installed must be refused.');
        } catch (PackagedBinaryException $exception) {
            self::assertSame(
                'SKERNEL was installed from its .rpm package, so self-update replaces nothing. '
                . "Upgrade it with the latest release's package:",
                $exception->summary,
            );
            self::assertSame([
                'curl -fsSLO https://github.com/super-kernel-tools/skernel/releases/latest/download/'
                . "skernel-$platform.rpm",
                "sudo dnf install ./skernel-$platform.rpm",
            ], $exception->commands);
        }
    }

    public function testReadsTheMarkBesideTheBinaryNotBesideItsLink(): void
    {
        $binary = $this->binary('standalone');
        $link = $this->link($binary);
        self::assertNotFalse(file_put_contents($this->home . '/bin/INSTALLER', "deb\n"));

        self::assertSame(realpath($binary), StandaloneBinary::path($link));
    }

    public function testKeepsAStandaloneBinaryBesideAMarkOfNoKnownInstaller(): void
    {
        $binary = $this->packaged("pip\n");

        self::assertSame(realpath($binary), StandaloneBinary::path($binary));
    }

    public function testRefusesABinaryThatDoesNotExist(): void
    {
        $binary = $this->home . '/missing/skernel';

        self::assertSame('Unable to read ' . $binary . '.', $this->refusal($binary));
    }

    /** @return string The path of a binary in a directory of its own below the test's home */
    private function binary(string $directory): string
    {
        self::assertTrue(mkdir($this->home . '/' . $directory));
        $binary = $this->home . '/' . $directory . '/skernel';
        self::assertNotFalse(file_put_contents($binary, 'binary'));

        return $binary;
    }

    /** @return string The path of a binary that a package installed, with the mark that it writes beside the binary */
    private function packaged(string $installer): string
    {
        $binary = $this->binary('libexec');
        self::assertNotFalse(file_put_contents($this->home . '/libexec/INSTALLER', $installer));

        return $binary;
    }

    /** @return string The path of a link to the binary in another directory, as a package puts one on the PATH */
    private function link(string $binary): string
    {
        self::assertTrue(mkdir($this->home . '/bin'));
        self::assertTrue(symlink($binary, $this->home . '/bin/skernel'));

        return $this->home . '/bin/skernel';
    }

    /** @return string The message with which the binary is refused */
    private function refusal(string $binary): string
    {
        try {
            StandaloneBinary::path($binary);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        self::fail('The binary at ' . $binary . ' must be refused.');
    }
}
