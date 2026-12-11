<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\Read;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\Exception\LogicException;
use Symfony\Component\JsonStreamer\Exception\RuntimeException;
use Symfony\Component\JsonStreamer\Exception\UnsupportedException;
use Symfony\Component\JsonStreamer\Mapping\GenericTypePropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadata;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoaderInterface;
use Symfony\Component\JsonStreamer\Mapping\Read\AttributePropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Read\StreamReaderGenerator;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Mapping\SyntheticPropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBackedEnumValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDoublingGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDummiesAndDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDummyAndDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGrowingGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableRepeatedDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithOtherDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSyntheticProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnionProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueObjects;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueTransformerAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyIterable;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyList;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithUnion;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\DivideStringAndCastToIntValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\StringToBooleanValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\UnsupportedStreamValueTypeObjectTransformer;
use Symfony\Component\JsonStreamer\Tests\ServiceContainer;
use Symfony\Component\JsonStreamer\Transformer\DateTimeValueObjectTransformer;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

class StreamReaderGeneratorTest extends TestCase
{
    private string $streamReadersDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->streamReadersDir = sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_reader';

        if (is_dir($this->streamReadersDir)) {
            array_map('unlink', glob($this->streamReadersDir.'/*'));
            rmdir($this->streamReadersDir);
        }
    }

    #[DataProvider('generatedStreamReaderDataProvider')]
    public function testGeneratedStreamReader(string $fixture, Type $type, ?PropertyMetadataLoaderInterface $propertyMetadataLoader = null)
    {
        $propertyMetadataLoader ??= new GenericTypePropertyMetadataLoader(
            new AttributePropertyMetadataLoader(
                new PropertyMetadataLoader(TypeResolver::create()),
                new ServiceContainer([
                    DivideStringAndCastToIntValueTransformer::class => new DivideStringAndCastToIntValueTransformer(),
                    StringToBooleanValueTransformer::class => new StringToBooleanValueTransformer(),
                ]),
                TypeResolver::create(),
            ),
            new TypeContextFactory(new StringTypeResolver()),
        );

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer([
            \DateTimeInterface::class => new DateTimeValueObjectTransformer(),
        ]), $this->streamReadersDir);

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            file_put_contents(
                \sprintf('%s/Fixtures/stream_reader/%s.php', \dirname(__DIR__), $fixture),
                file_get_contents($generator->generate($type, false)),
            );

            file_put_contents(
                \sprintf('%s/Fixtures/stream_reader/%s.stream.php', \dirname(__DIR__), $fixture),
                file_get_contents($generator->generate($type, true)),
            );

            $this->markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        $this->assertStringEqualsFile(
            \sprintf('%s/Fixtures/stream_reader/%s.php', \dirname(__DIR__), $fixture),
            file_get_contents($generator->generate($type, false)),
        );

        $this->assertStringEqualsFile(
            \sprintf('%s/Fixtures/stream_reader/%s.stream.php', \dirname(__DIR__), $fixture),
            file_get_contents($generator->generate($type, true)),
        );
    }

    /**
     * @return iterable<array{0: string, 1: Type, 2?: PropertyMetadataLoaderInterface}>
     */
    public static function generatedStreamReaderDataProvider(): iterable
    {
        yield ['scalar', Type::int()];
        yield ['float', Type::float()];
        yield ['mixed', Type::mixed()];
        yield ['null', Type::null()];
        yield ['backed_enum', Type::enum(DummyBackedEnum::class)];
        yield ['nullable_backed_enum', Type::nullable(Type::enum(DummyBackedEnum::class))];

        yield ['list', Type::list()];
        yield ['object_list', Type::list(Type::object(ClassicDummy::class))];
        yield ['nullable_object_list', Type::nullable(Type::list(Type::object(ClassicDummy::class)))];
        yield ['union_list', Type::list(Type::union(Type::object(ClassicDummy::class), Type::list(Type::int()), Type::null()))];
        yield ['float_list', Type::list(Type::float())];

        yield ['array_shape', Type::arrayShape(['id' => Type::int(), 'name' => Type::string()])];

        yield ['dict', Type::dict()];
        yield ['object_dict', Type::dict(Type::object(ClassicDummy::class))];
        yield ['nullable_object_dict', Type::nullable(Type::dict(Type::object(ClassicDummy::class)))];

        yield ['iterable', Type::iterable()];
        yield ['object_iterable', Type::iterable(Type::object(ClassicDummy::class))];

        yield ['object', Type::object(ClassicDummy::class)];
        yield ['nullable_object', Type::nullable(Type::object(ClassicDummy::class))];
        yield ['object_in_object', Type::object(DummyWithOtherDummies::class)];
        yield ['object_with_nullable_repeated_dummies', Type::object(DummyWithNullableRepeatedDummies::class)];
        yield ['object_with_dummies_and_dummy', Type::object(DummyWithDummiesAndDummy::class)];
        yield ['object_with_dummy_and_dummies', Type::object(DummyWithDummyAndDummies::class)];
        yield ['self_referencing_object', Type::object(SelfReferencingDummy::class)];
        yield ['self_referencing_object_iterable', Type::object(SelfReferencingDummyIterable::class)];
        yield ['self_referencing_object_list', Type::object(SelfReferencingDummyList::class)];
        yield ['self_referencing_object_with_union', Type::object(SelfReferencingDummyWithUnion::class)];
        yield ['object_with_nullable_properties', Type::object(DummyWithNullableProperties::class)];
        yield ['object_with_value_transformer', Type::object(DummyWithValueTransformerAttributes::class)];
        yield ['object_with_value_object', Type::object(DummyWithDateTimes::class)];
        yield ['object_with_backed_enum_value_transformer', Type::object(DummyWithBackedEnumValueTransformer::class)];
        yield ['object_with_synthetic_properties', Type::object(DummyWithSyntheticProperties::class), new SyntheticPropertyMetadataLoader()];

        yield ['union', Type::union(Type::int(), Type::list(Type::enum(DummyBackedEnum::class)), Type::object(DummyWithNameAttributes::class))];
        yield ['object_with_union', Type::object(DummyWithUnionProperties::class)];
        yield ['union_with_float', Type::union(Type::float(), Type::object(ClassicDummy::class))];
        yield ['union_with_backed_enum_and_float', Type::union(Type::enum(DummyBackedEnum::class), Type::float())];
    }

    public function testDoNotSupportIntersectionType()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage('Intersection types are not supported ("Stringable&Traversable").');

        $generator->generate(Type::intersection(Type::object(\Traversable::class), Type::object(\Stringable::class)), false);
    }

    public function testDoNotSupportEnumType()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage(\sprintf('"%s" type is not supported.', DummyEnum::class));

        $generator->generate(Type::enum(DummyEnum::class), false);
    }

    public function testDoNotSupportNonScalarValueObjectValueType()
    {
        $generator = new StreamReaderGenerator(
            new PropertyMetadataLoader(TypeResolver::create()),
            new ServiceContainer([DummyWithValueObjects::class => new UnsupportedStreamValueTypeObjectTransformer()]),
            $this->streamReadersDir,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Expected "%s" stream value type to be one of "int", "float", "bool", "true", "false", "string", "null", but got "mixed".', UnsupportedStreamValueTypeObjectTransformer::class));

        $generator->generate(Type::union(Type::object(DummyWithValueObjects::class), Type::int()), false);
    }

    public function testDoNotSupportGrowingGenericTypes()
    {
        $generator = new StreamReaderGenerator(new GenericTypePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new TypeContextFactory(new StringTypeResolver())), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage(\sprintf('"%s" contains itself with generic types that keep growing, which is not supported.', DummyWithGrowingGenerics::class));

        $generator->generate(Type::generic(Type::object(DummyWithGrowingGenerics::class), Type::int()), false);
    }

    public function testDoNotSupportDoublingGenericTypes()
    {
        $generator = new StreamReaderGenerator(new GenericTypePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new TypeContextFactory(new StringTypeResolver())), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage(\sprintf('"%s" contains itself with generic types that keep growing, which is not supported.', DummyWithDoublingGenerics::class));

        $generator->generate(Type::generic(Type::object(DummyWithDoublingGenerics::class), Type::int()), false);
    }

    public function testGenerateRepeatedNullableObjectsOnlyOnce()
    {
        $propertyMetadataLoader = $this->createMock(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->expects($this->exactly(2))
            ->method('load')
            ->willReturnCallback(static fn (string $className): array => DummyWithNullableRepeatedDummies::class === $className ? [
                'first' => new PropertyMetadata('first', Type::nullable(Type::object(ClassicDummy::class))),
                'second' => new PropertyMetadata('second', Type::nullable(Type::object(ClassicDummy::class))),
            ] : []);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);
        $generator->generate(Type::object(DummyWithNullableRepeatedDummies::class), false);
    }

    public function testCallPropertyMetadataLoaderWithProperContext()
    {
        $type = Type::object(self::class);

        $propertyMetadataLoader = $this->createMock(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->expects($this->once())
            ->method('load')
            ->with(self::class, [], [
                'original_type' => $type,
                'generated_classes' => [(string) $type => true],
            ])
            ->willReturn([]);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);
        $generator->generate($type, false);
    }

    public function testStreamedNameIsEscapedInGeneratedReader()
    {
        $type = Type::object(ClassicDummy::class);

        $propertyMetadataLoader = $this->createStub(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->method('load')->willReturn([
            "weird'name" => new PropertyMetadata('id', Type::int()),
        ]);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);

        foreach ([false, true] as $decodeFromStream) {
            $code = file_get_contents($generator->generate($type, $decodeFromStream));

            $this->assertStringNotContainsString("'weird'name'", $code);
            $this->assertStringContainsString("'weird\\'name'", $code);
        }
    }

    public function testStreamedNameWithTrailingBackslashProducesValidPhp()
    {
        $type = Type::object(ClassicDummy::class);

        $propertyMetadataLoader = $this->createStub(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->method('load')->willReturn([
            'name\\' => new PropertyMetadata('id', Type::int()),
        ]);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);

        foreach ([false, true] as $decodeFromStream) {
            $path = $generator->generate($type, $decodeFromStream);
            $callable = require $path;

            $this->assertIsCallable($callable);
        }
    }

    public function testAcceptsClosureFromNamedCallable()
    {
        $type = Type::object(ClassicDummy::class);

        $propertyMetadataLoader = $this->createStub(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->method('load')->willReturn([
            'id' => new PropertyMetadata('id', Type::int(), [\Closure::fromCallable('intval')]),
            'range' => new PropertyMetadata('id', Type::string(), [\Closure::fromCallable(DummyWithValueTransformerAttributes::explodeRange(...))]),
        ]);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);

        foreach ([false, true] as $decodeFromStream) {
            $code = file_get_contents($generator->generate($type, $decodeFromStream));

            $this->assertStringContainsString('intval(', $code);
            $this->assertStringContainsString(DummyWithValueTransformerAttributes::class.'::explodeRange(', $code);
        }
    }

    public function testRejectsAnonymousClosureValueTransformer()
    {
        $type = Type::object(ClassicDummy::class);

        $propertyMetadataLoader = $this->createStub(PropertyMetadataLoaderInterface::class);
        $propertyMetadataLoader->method('load')->willReturn([
            'id' => new PropertyMetadata('id', Type::int(), [static fn (int $v): int => $v + 1]),
        ]);

        $generator = new StreamReaderGenerator($propertyMetadataLoader, new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Cannot generate accessor for anonymous function ".*\{closure[^"]*"\./');

        $generator->generate($type, false);
    }

    public function testCacheVariantOptionProducesDistinctFiles()
    {
        $type = Type::object(ClassicDummy::class);

        $loader = new class implements PropertyMetadataLoaderInterface {
            public function load(string $className, array $options = [], array $context = []): array
            {
                $properties = ['id' => new PropertyMetadata('id', Type::int())];

                if ($options['extra'] ?? false) {
                    $properties['name'] = new PropertyMetadata('name', Type::string());
                }

                return $properties;
            }
        };

        $generator = new StreamReaderGenerator($loader, new ServiceContainer(), $this->streamReadersDir);

        $pathDefault = $generator->generate($type, false);
        $pathVariant = $generator->generate($type, false, ['extra' => true, 'cache_variant' => 'jsonld']);

        $this->assertNotSame($pathDefault, $pathVariant);
        $this->assertStringEndsWith('.json.php', $pathDefault);
        $this->assertStringEndsWith('.jsonld.php', $pathVariant);
        $this->assertFileNotEquals($pathDefault, $pathVariant);
    }

    public function testFilenameIsStableWithoutCacheVariantOption()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);
        $type = Type::object(ClassicDummy::class);

        $this->assertSame($generator->generate($type, false), $generator->generate($type, false, ['include_null_properties' => true]));
        $this->assertStringEndsWith('.json.php', $generator->generate($type, false));
        $this->assertStringEndsWith('.json.stream.php', $generator->generate($type, true));
    }

    public function testCacheVariantOptionCannotShadowTheStreamMarker()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(InvalidArgumentException::class);

        $generator->generate(Type::object(ClassicDummy::class), false, ['cache_variant' => 'json.stream']);
    }

    public function testDumpOncePerPath()
    {
        $dumpedPaths = [];
        $cacheFactory = $this->createMock(ConfigCacheFactoryInterface::class);
        $cacheFactory->expects($this->exactly(3))->method('cache')->willReturnCallback(function (string $file) use (&$dumpedPaths): ConfigCacheInterface {
            $dumpedPaths[] = $file;

            return $this->createStub(ConfigCacheInterface::class);
        });

        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir, $cacheFactory);

        $paths = [];
        foreach ([[false, []], [true, []], [false, ['cache_variant' => 'jsonld']]] as [$decodeFromStream, $options]) {
            $paths[] = $path = $generator->generate(Type::object(ClassicDummy::class), $decodeFromStream, $options);
            $this->assertSame($path, $generator->generate(Type::object(ClassicDummy::class), $decodeFromStream, $options));
        }

        $this->assertSame($paths, $dumpedPaths);
    }

    public function testDoNotRegenerateDeletedFileWithinTheSameProcess()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);

        unlink($path = $generator->generate(Type::object(ClassicDummy::class), false));

        $this->assertSame($path, $generator->generate(Type::object(ClassicDummy::class), false));
        $this->assertFileDoesNotExist($path);
    }

    public function testDoNotMemoizeFailedGeneration()
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);
        $type = Type::intersection(Type::object(\Traversable::class), Type::object(\Stringable::class));

        try {
            $generator->generate($type, false);
        } catch (UnsupportedException) {
        }

        $this->expectException(UnsupportedException::class);

        $generator->generate($type, false);
    }

    #[DataProvider('invalidCacheVariants')]
    public function testCacheVariantOptionRejectsInvalidValues(mixed $variant)
    {
        $generator = new StreamReaderGenerator(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), $this->streamReadersDir);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "cache_variant" option must match "[a-zA-Z0-9_-]+"');

        $generator->generate(Type::object(ClassicDummy::class), false, ['cache_variant' => $variant]);
    }

    public static function invalidCacheVariants(): iterable
    {
        yield 'empty' => [''];
        yield 'directory separator' => ['a/b'];
        yield 'parent directory' => ['../../escaped'];
        yield 'dot' => ['json.stream'];
        yield 'null byte' => ["json\0evil"];
        yield 'newline' => ["json\nld"];
        yield 'trailing newline' => ["jsonld\n"];
        yield 'non-ascii' => ['jsonld✓'];
        yield 'array' => [['a']];
        yield 'true' => [true];
        yield 'integer' => [1];
    }
}
