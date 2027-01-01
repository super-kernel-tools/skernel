<?php

declare(strict_types=1);

namespace Src\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_diff;
use function array_keys;
use function array_values;
use function dirname;
use function file_get_contents;
use function is_array;
use function ltrim;
use function preg_match;
use function sort;
use function stripcslashes;
use function substr;
use function token_get_all;

use const T_CONSTANT_ENCAPSED_STRING;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;

/**
 * Keeps the generator apart from the rest of SKERNEL: it runs in the target project's process, beside the project's
 * own `Src\` classes, so it names nothing of SKERNEL's `Src\`, of Symfony, or of SuperKernel beyond the metadata and
 * annotator publish API, and `Src\` → `SKERNEL\Generator\` stays one-way.
 */
final class GeneratorBoundaryTest extends TestCase
{
    /** The symbols of SuperKernel that the generator publishes through, in the target project's installed copy */
    private const array PUBLISH_API = [
        'SuperKernel\\Annotator\\Cache\\AnnotationPublisher',
        'SuperKernel\\Annotator\\Model\\AttributeMetadata',
        'SuperKernel\\Annotator\\Model\\PackageAnnotations',
        'SuperKernel\\Metadata\\Build\\MetadataPublisher',
        'SuperKernel\\Metadata\\Constants\\Protocol',
        'SuperKernel\\Metadata\\Manager\\PackageManager',
        'SuperKernel\\Metadata\\Model\\EnvironmentRequirement',
        'SuperKernel\\Metadata\\Model\\Package',
        'SuperKernel\\Metadata\\Path\\BasePath',
        'SuperKernel\\Metadata\\Path\\VendorDir',
    ];

    private const string FOREIGN = '/\A(?:Src|Symfony|SuperKernel)\\\\/i';

    public function testGeneratorNamesNoSymbolOfSkernelSymfonyOrSuperKernelBeyondThePublishApi(): void
    {
        $names = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Generator', FilesystemIterator::SKIP_DOTS),
        ) as $file) {
            self::assertSame('php', $file->getExtension(), $file->getPathname());

            foreach (self::foreignNames((string) file_get_contents($file->getPathname())) as $name) {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        sort($names);

        self::assertContains('SuperKernel\\Metadata\\Constants\\Protocol', $names);
        self::assertSame([], array_values(array_diff($names, self::PUBLISH_API)));
    }

    public function testScanFindsQualifiedNamesAndClassNamesInStrings(): void
    {
        self::assertSame([
            'Src\\Build\\ProjectBuilder',
            'Symfony\\Component\\Console\\Command\\Command',
            'SuperKernel\\Di\\Container',
            'src\\Project\\Project',
        ], self::foreignNames(<<<'PHP'
            <?php

            namespace SKERNEL\Generator\Example;

            use Src\Build\ProjectBuilder;
            use SKERNEL\Generator\Model\Package;

            new \Symfony\Component\Console\Command\Command();
            class_exists('SuperKernel\\Di\\Container');
            class_exists("\\src\\Project\\Project");
            echo 'SuperKernel does not support it', Package::class;
            PHP));
    }

    /** @return list<string> The names in the code that reach into `Src\`, Symfony, or SuperKernel, in order */
    private static function foreignNames(string $code): array
    {
        $names = [];

        foreach (token_get_all($code) as $token) {
            if (!is_array($token)) {
                continue;
            }

            $name = match ($token[0]) {
                T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED => ltrim($token[1], '\\'),
                // A class name in a string, such as one handed to class_exists(), crosses the boundary too.
                T_CONSTANT_ENCAPSED_STRING => ltrim(stripcslashes(substr($token[1], 1, -1)), '\\'),
                default                    => null,
            };

            if (null !== $name && 1 === preg_match(self::FOREIGN, $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
