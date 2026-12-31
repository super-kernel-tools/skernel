<?php

declare(strict_types=1);

namespace Src\Tests\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use SKERNEL\Generator\Attribute\AttributeScanner;
use SKERNEL\Generator\Attribute\PackageAttributes;
use SKERNEL\Generator\Attribute\ScanProgress;
use SKERNEL\Generator\ClassMap\ClassMap;
use SKERNEL\Generator\Model\PackageDeclaration;
use SKERNEL\Generator\Model\PackageRecord;
use SKERNEL\Generator\Publish\AttributeMetadataFactory;
use SKERNEL\Generator\Publish\PackageManagerFactory;
use Src\Filesystem\Directory;
use SuperKernel\Annotator\Cache\AnnotationCache;
use SuperKernel\Annotator\Cache\AnnotationPublisher;
use SuperKernel\Annotator\Model\AttributeMetadata;
use SuperKernel\Annotator\Model\PackageAnnotations;
use SuperKernel\Contract\AnnotationCollectorInterface;
use SuperKernel\Contract\AttributeMetadataInterface;
use SuperKernel\Contract\PackageAnnotationsInterface;
use SuperKernel\Metadata\Path\VendorDir;
use SuperKernel\Testing\TestContainer;
use Throwable;

use function array_keys;
use function array_map;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Keeps `super-kernel/testing`'s collector equal to what `skernel build` records: for one set of classes, the
 * generator's scan and `TestContainer::collector()` must hold the same Attributes, with the same captured types, for
 * the same classes and members, and a published and restored build must hold the classes in the same order.
 *
 * The fixtures are written to a temporary file, so that SKERNEL's own build never collects them; an Integration test,
 * because it checks the generator against another package and through the annotator's published files.
 */
final class TestingConformanceTest extends TestCase
{
    private const string NAMESPACE = 'Src\Tests\Integration\ConformanceFixture\\';

    /** A derived Attribute, a repeatable one, members of every kind, and a class with no Attribute */
    private const string FIXTURES = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Src\Tests\Integration\ConformanceFixture;

        use Attribute;
        use Closure;

        interface Described
        {
        }

        interface Labeled extends Described
        {
        }

        abstract class Mark implements Labeled
        {
        }

        #[Attribute(Attribute::TARGET_ALL)]
        class Endpoint extends Mark
        {
        }

        #[Attribute(Attribute::TARGET_ALL)]
        final class Route extends Endpoint
        {
            public function __construct(public string $path = '/')
            {
            }
        }

        #[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
        final class Tag
        {
            public function __construct(public string $name)
            {
            }
        }

        #[Attribute(Attribute::TARGET_CLASS)]
        final class Unserializable
        {
            public Closure $callback;

            public function __construct()
            {
                $this->callback = static fn(): null => null;
            }
        }

        #[Route('/base')]
        class BaseController
        {
            #[Tag('base property')]
            public string $baseProperty = '';

            #[Tag('inherited')]
            public function inherited(): void
            {
            }
        }

        #[Tag('first'), Route('/child'), Tag('second')]
        final class ChildController extends BaseController
        {
            #[Tag('static property')]
            private static int $count = 0;

            #[Route]
            public string $name = '';

            public string $unmarked = '';

            #[Tag('static')]
            public static function zeta(): void
            {
            }

            #[Route('/private'), Tag('private')]
            private function alpha(): int
            {
                return self::$count;
            }

            public function plain(): int
            {
                return $this->alpha();
            }
        }

        final class MethodsOnly
        {
            #[Tag('only')]
            public function run(): void
            {
            }
        }

        final class Plain
        {
            public function run(): void
            {
            }
        }

        #[Unserializable]
        final class Unrestorable
        {
        }
        PHP;

    /** The classes that both sides collect, deliberately not in name order */
    private const array CLASSES = [
        'Plain',
        'MethodsOnly',
        'ChildController',
        'BaseController',
        'Route',
    ];

    private static ?string $fixtures = null;

    private string $directory;

    public static function setUpBeforeClass(): void
    {
        if (null === self::$fixtures) {
            $file = tempnam(sys_get_temp_dir(), 'skernel-conformance-');
            self::assertIsString($file);
            self::assertNotFalse(file_put_contents($file, self::FIXTURES));
            self::$fixtures = $file;

            require $file;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$fixtures) {
            @unlink(self::$fixtures);
        }
    }

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-conformance-build-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory . '/vendor', 0o700, true));
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        Directory::remove($this->directory);
    }

    /** @throws ReflectionException When a fixture cannot be reflected */
    public function testTheCollectorHoldsWhatTheBuildRecordsClassByClass(): void
    {
        $build = $this->scan(self::CLASSES);
        $testing = $this->package(TestContainer::collector(self::classes(self::CLASSES)));

        self::assertSame([], $build->diagnostics);

        foreach ([
            'classes' => [
                $build->classes,
                $testing->classAttributes(),
            ],
            'methods' => [
                $build->methods,
                $testing->methodAttributes(),
            ],
            'properties' => [
                $build->properties,
                $testing->propertyAttributes(),
            ],
        ] as $kind => [$recorded, $collected]) {
            self::assertEqualsCanonicalizing(array_keys($recorded), array_keys($collected), $kind);

            foreach ($recorded as $class => $attributes) {
                self::assertEquals(
                    'classes' === $kind ? self::described($attributes) : array_map(self::described(...), $attributes),
                    'classes' === $kind
                        ? self::described($collected[$class])
                        : array_map(self::described(...), $collected[$class]),
                    $kind . ' of ' . $class,
                );

                if ('classes' !== $kind) {
                    self::assertSame(array_keys($attributes), array_keys($collected[$class]), $kind . ' of ' . $class);
                }
            }
        }
    }

    /** @throws ReflectionException When a fixture cannot be reflected */
    public function testBothSidesFollowTheBuildsRulesForTheFixtures(): void
    {
        $testing = $this->package(TestContainer::collector(self::classes(self::CLASSES)));
        $child = self::NAMESPACE . 'ChildController';

        // A class without an Attribute of a kind is absent from that kind's map; an Attribute class carries #[Attribute].
        self::assertSame([
            self::NAMESPACE . 'BaseController',
            $child,
            self::NAMESPACE . 'Route',
        ], array_keys($testing->classAttributes()));
        self::assertArrayNotHasKey(self::NAMESPACE . 'Plain', $testing->methodAttributes());
        self::assertArrayNotHasKey(self::NAMESPACE . 'Route', $testing->propertyAttributes());
        // Members in name order, inherited and unmarked members absent, private and static members present.
        self::assertSame([
            'alpha',
            'zeta',
        ], array_keys($testing->methodAttributes()[$child]));
        self::assertSame([
            'count',
            'name',
        ], array_keys($testing->propertyAttributes()[$child]));
        // A repeatable Attribute in declaration order, and a derived one with its parent classes and interfaces.
        self::assertSame([
            [
                self::NAMESPACE . 'Tag',
            ],
            [
                self::NAMESPACE . 'Route',
                self::NAMESPACE . 'Endpoint',
                self::NAMESPACE . 'Mark',
                self::NAMESPACE . 'Labeled',
                self::NAMESPACE . 'Described',
            ],
            [
                self::NAMESPACE . 'Tag',
            ],
        ], array_map(
            static fn(AttributeMetadataInterface $attribute): array => $attribute->types(),
            $testing->classAttributes()[$child],
        ));
    }

    /** @throws Throwable When the build cannot be published, restored, or a fixture reflected */
    public function testARestoredBuildHoldsTheClassesInTheCollectorsOrder(): void
    {
        $classes = self::classes(self::CLASSES);
        $record = $this->record($classes);
        $build = $this->scan(self::CLASSES);
        $manager = PackageManagerFactory::create([
            $record,
        ]);
        $vendorDir = new VendorDir($this->directory . '/vendor');
        // The scan publishes each Attribute as AttributeMetadataFactory makes it.
        /** @var array<class-string, list<AttributeMetadata<object>>> $classAttributes */
        $classAttributes = $build->classes;
        /** @var array<class-string, array<non-empty-string, list<AttributeMetadata<object>>>> $methodAttributes */
        $methodAttributes = $build->methods;
        /** @var array<class-string, array<non-empty-string, list<AttributeMetadata<object>>>> $propertyAttributes */
        $propertyAttributes = $build->properties;
        new AnnotationPublisher($vendorDir)->publish($manager, [
            new PackageAnnotations(
                $build->package,
                $build->reference,
                $classAttributes,
                $methodAttributes,
                $propertyAttributes,
            ),
        ]);
        $restored = $this->package(new AnnotationCache($vendorDir)->read($manager));
        $testing = $this->package(TestContainer::collector($classes));

        self::assertSame(array_keys($testing->classAttributes()), array_keys($restored->classAttributes()));
        self::assertSame(array_keys($testing->methodAttributes()), array_keys($restored->methodAttributes()));
        self::assertSame(array_keys($testing->propertyAttributes()), array_keys($restored->propertyAttributes()));
    }

    /**
     * The one intended difference: the build records a class whose Attribute cannot be restored as a diagnostic and
     * goes on, while the collector of a test refuses it.
     *
     * @throws ReflectionException When a fixture cannot be reflected
     */
    public function testAnUnrestorableAttributeIsADiagnosticOfTheBuildAndAnErrorOfTheCollector(): void
    {
        $build = $this->scan([
            'Plain',
            'Unrestorable',
        ]);

        self::assertCount(1, $build->diagnostics);
        self::assertSame(self::NAMESPACE . 'Unrestorable', $build->diagnostics[0]->class);
        self::assertSame(InvalidArgumentException::class, $build->diagnostics[0]->type);
        self::assertSame([], $build->classes);

        $this->expectException(InvalidArgumentException::class);

        TestContainer::collector(self::classes([
            'Plain',
            'Unrestorable',
        ]));
    }

    /**
     * @param list<string> $names
     *
     * @return list<class-string>
     */
    private static function classes(array $names): array
    {
        /* @var list<class-string> */
        return array_map(static fn(string $name): string => self::NAMESPACE . $name, $names);
    }

    /**
     * @param list<AttributeMetadataInterface<object>> $attributes
     *
     * @return list<array{object, list<class-string>}> Each instance with its captured types
     */
    private static function described(array $attributes): array
    {
        return array_map(static fn(AttributeMetadataInterface $attribute): array => [
            $attribute->attribute(),
            $attribute->types(),
        ], $attributes);
    }

    /** The one package that a collector of these tests holds */
    private function package(AnnotationCollectorInterface $collector): PackageAnnotationsInterface
    {
        $packages = $collector->getPackages();
        self::assertCount(1, $packages);

        return $packages[array_keys($packages)[0]];
    }

    /** Scans the given fixtures as `skernel build` does, with the published model of each Attribute */
    private function scan(array $names): PackageAttributes
    {
        $packages = AttributeScanner::scan([
            $this->record(self::classes($names)),
        ], [], new ScanProgress(), AttributeMetadataFactory::create(...));
        self::assertCount(1, $packages);

        return $packages[0];
    }

    /**
     * A record of the project that declares the given classes, all in the one fixture file that holds Attributes.
     *
     * @param list<class-string> $classes
     */
    private function record(array $classes): PackageRecord
    {
        $map = [];

        foreach ($classes as $class) {
            $map[$class] = (string) self::$fixtures;
        }

        return new PackageRecord(
            new PackageDeclaration('test/classes', 'dev-main', null, 'project', true, true, null, null, []),
            $this->directory,
            new ClassMap($map, [
                (string) self::$fixtures => true,
            ]),
        );
    }
}
