<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Toolchain;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Src\Toolchain\ExtensionFeatures;
use Src\Toolchain\ExtensionRequirements;
use Symfony\Component\Console\Exception\RuntimeException;

use function file_get_contents;

final class ExtensionFeaturesTest extends ToolchainTestCase
{
    public function testCompletesMbstringWithItsRegexSwitchAndGdWithItsLibraries(): void
    {
        $features = new ExtensionFeatures(new ExtensionRequirements([
            'gd',
            'mbstring',
            'phar',
        ]));

        self::assertSame('gd,mbstring,phar,mbregex', $features->extensions());
        self::assertSame([
            'mbregex',
        ], $features->switches);
        self::assertSame([
            'freetype',
            'libjpeg',
            'libwebp',
        ], $features->libraries);
        self::assertSame([
            'mbregex',
            'freetype',
            'libjpeg',
            'libwebp',
        ], $features->identity());
    }

    public function testAddsNothingToExtensionsThatAreBuiltWholeAnyway(): void
    {
        $features = new ExtensionFeatures(new ExtensionRequirements([
            'phar',
            'swoole',
        ]));

        self::assertSame('phar,swoole', $features->extensions());
        self::assertSame([], $features->libraries);
        self::assertSame([], $features->identity());
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAcceptsAPhpThatHasTheFeatures(): void
    {
        $this->executable($this->home . '/php', 'echo "$3" > ' . $this->home . '/asked; echo \'[]\'');

        new ExtensionFeatures(new ExtensionRequirements([
            'gd',
            'mbstring',
        ]))->assertBuilt($this->home . '/php');

        self::assertSame(
            'echo json_encode(array_values(array_filter(["imagejpeg","imagettftext","imagewebp","mb_ereg"]'
            . ", static fn(string \$name): bool => !function_exists(\$name))));\n",
            file_get_contents($this->home . '/asked'),
        );
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAsksNothingOfAPhpWithoutCompletedExtensions(): void
    {
        $this->executable($this->home . '/php', 'exit 1');

        new ExtensionFeatures(new ExtensionRequirements([
            'phar',
        ]))->assertBuilt($this->home . '/php');

        $this->addToAssertionCount(1);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testRejectsAPhpWhoseExtensionLacksAFeature(): void
    {
        $this->executable($this->home . '/php', 'echo \'["imagejpeg","imagewebp","mb_ereg"]\'');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('static-php-cli built gd and mbstring without imagejpeg, imagewebp, mb_ereg.');

        new ExtensionFeatures(new ExtensionRequirements([
            'gd',
            'mbstring',
        ]))->assertBuilt($this->home . '/php');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testRejectsAPhpThatCannotReportItsFunctions(): void
    {
        $this->executable($this->home . '/php', 'exit 1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to read the functions of ' . $this->home . '/php.');

        new ExtensionFeatures(new ExtensionRequirements([
            'gd',
        ]))->assertBuilt($this->home . '/php');
    }
}
