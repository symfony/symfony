<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorBuilder;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyInfo\Attribute\WithAccessors;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoCacheExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyNameExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Exception\RuntimeException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummyWithIsPrefixedProperty;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\MaxDepthDummy;
use Symfony\Component\Serializer\Tests\Fixtures\CircularReferenceDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ContainingWithAccessorsDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DummyFirstChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummyPrivatePropertyWithoutGetter;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectConstructor;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithUnion;
use Symfony\Component\Serializer\Tests\Fixtures\MagicSetDummy;
use Symfony\Component\Serializer\Tests\Fixtures\OtherSerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Php74Dummy;
use Symfony\Component\Serializer\Tests\Fixtures\Php74DummyPrivate;
use Symfony\Component\Serializer\Tests\Fixtures\Php80Dummy;
use Symfony\Component\Serializer\Tests\Fixtures\SiblingHolder;
use Symfony\Component\Serializer\Tests\Fixtures\StdClassNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\VoidNeverReturnTypeDummy;
use Symfony\Component\Serializer\Tests\Normalizer\Features\AttributesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CacheableObjectAttributesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CallbacksTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CircularReferenceTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ConstructorArgumentsTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ContextMetadataTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\FilterBoolTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\GroupsTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\IgnoredAttributesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\MaxDepthTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectDummy;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectToPopulateTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\SkipNullValuesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\SkipUninitializedValuesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\TypedPropertiesObject;
use Symfony\Component\Serializer\Tests\Normalizer\Features\TypedPropertiesObjectWithGetters;
use Symfony\Component\Serializer\Tests\Normalizer\Features\TypeEnforcementTestTrait;
use Symfony\Component\TypeInfo\Type;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class ObjectNormalizerTest extends TestCase
{
    use AttributesTestTrait;
    use CacheableObjectAttributesTestTrait;
    use CallbacksTestTrait;
    use CircularReferenceTestTrait;
    use ConstructorArgumentsTestTrait;
    use ContextMetadataTestTrait;
    use FilterBoolTestTrait;
    use GroupsTestTrait;
    use IgnoredAttributesTestTrait;
    use MaxDepthTestTrait;
    use ObjectToPopulateTestTrait;
    use SkipNullValuesTestTrait;
    use SkipUninitializedValuesTestTrait;
    use TypeEnforcementTestTrait;

    private ObjectNormalizer $normalizer;
    private SerializerInterface&NormalizerInterface $serializer;

    protected function setUp(): void
    {
        $this->createNormalizer();
    }

    private function createNormalizer(array $defaultContext = [], ?ClassMetadataFactoryInterface $classMetadataFactory = null): void
    {
        $this->normalizer = new ObjectNormalizer($classMetadataFactory, null, null, null, null, null, $defaultContext);
        $this->serializer = new Serializer([new StdClassNormalizer(), $this->normalizer]);
        $this->normalizer->setSerializer($this->serializer);
    }

    public function testNormalize()
    {
        $obj = new ObjectDummy();
        $object = new \stdClass();
        $obj->setFoo('foo');
        $obj->bar = 'bar';
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');
        $obj->setObject($object);
        $obj->setGo(true);

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => 'string_object',
                'go' => true,
            ],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeWithoutSerializer()
    {
        $obj = new ObjectDummy();
        $obj->setFoo('foo');
        $obj->bar = 'bar';
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');
        $obj->setObject(null);
        $obj->setGo(true);

        $this->normalizer = new ObjectNormalizer();

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => null,
                'go' => true,
            ],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeObjectWithUninitializedProperties()
    {
        $obj = new Php74Dummy();
        $this->assertEquals(
            ['initializedProperty' => 'defaultValue'],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeObjectWithUnsetProperties()
    {
        $obj = new ObjectInner();
        unset($obj->foo);
        $this->assertEquals(
            ['bar' => null],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeObjectWithLazyProperties()
    {
        $obj = new LazyObjectInner();
        unset($obj->foo);
        $this->assertEquals(
            ['foo' => 123, 'bar' => null],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeWithDisabledMagicMethodsExtractionInContext()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $propertyInfoExtractor = $this->createMock(PropertyInfoExtractorInterface::class);
        $propertyInfoExtractor
            ->expects($this->once())
            ->method('isReadable')
            ->with(ObjectWithGroupedMagicGetPrivateProperty::class, 'foo', ['enable_magic_methods_extraction' => 0])
            ->willReturn(false);
        $propertyAccessor = $this->createMock(PropertyAccessorInterface::class);
        $propertyAccessor
            ->expects($this->once())
            ->method('isReadable')
            ->with($this->isInstanceOf(ObjectWithGroupedMagicGetPrivateProperty::class), 'foo')
            ->willReturn(false);
        $normalizer = new ObjectNormalizer($classMetadataFactory, null, $propertyAccessor, null, null, null, [], $propertyInfoExtractor);

        $this->assertSame([], $normalizer->normalize(new ObjectWithGroupedMagicGetPrivateProperty(), null, [
            'groups' => ['read'],
            'enable_magic_methods_extraction' => 0,
        ]));
    }

    public function testNormalizeObjectWithUninitializedPrivateProperties()
    {
        $obj = new Php74DummyPrivate();
        $this->assertEquals(
            ['initializedProperty' => 'defaultValue'],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeObjectWithPrivatePropertyWithoutGetter()
    {
        $obj = new DummyPrivatePropertyWithoutGetter();
        $this->assertEquals(
            ['bar' => 'bar'],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testDenormalize()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => 'bar', 'baz' => true, 'fooBar' => 'foobar'],
            ObjectDummy::class,
            'any'
        );
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->bar);
        $this->assertTrue($obj->isBaz());
    }

    public function testDenormalizeEmptyXmlArray()
    {
        $normalizer = $this->getDenormalizerForObjectToPopulate();
        $obj = $normalizer->denormalize(
            ['bar' => ''],
            ObjectDummy::class,
            'xml'
        );

        $this->assertSame([], $obj->bar);
    }

    public function testDenormalizeWithObject()
    {
        $data = new \stdClass();
        $data->foo = 'foo';
        $data->bar = 'bar';
        $data->fooBar = 'foobar';
        $obj = $this->normalizer->denormalize($data, ObjectDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->bar);
    }

    public function testDenormalizeNull()
    {
        $this->assertEquals(new ObjectDummy(), $this->normalizer->denormalize(null, ObjectDummy::class));
    }

    public function testConstructorDenormalize()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => 'bar', 'baz' => true, 'fooBar' => 'foobar'],
            ObjectConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->bar);
        $this->assertTrue($obj->isBaz());
    }

    public function testConstructorDenormalizeWithNullArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => null, 'baz' => true],
            ObjectConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertNull($obj->bar);
        $this->assertTrue($obj->isBaz());
    }

    public function testConstructorDenormalizeWithMissingOptionalArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'test', 'baz' => [1, 2, 3]],
            ObjectConstructorOptionalArgsDummy::class, 'any');
        $this->assertEquals('test', $obj->getFoo());
        $this->assertEquals([], $obj->bar);
        $this->assertEquals([1, 2, 3], $obj->getBaz());
    }

    public function testConstructorDenormalizeWithOptionalDefaultArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['bar' => 'test'],
            ObjectConstructorArgsWithDefaultValueDummy::class, 'any');
        $this->assertEquals([], $obj->getFoo());
        $this->assertEquals('test', $obj->getBar());
    }

    public function testConstructorWithObjectDenormalize()
    {
        $data = new \stdClass();
        $data->foo = 'foo';
        $data->bar = 'bar';
        $data->baz = true;
        $data->fooBar = 'foobar';
        $obj = $this->normalizer->denormalize($data, ObjectConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->bar);
    }

    public function testConstructorWithObjectDenormalizeUsingPropertyInfoExtractor()
    {
        $serializer = $this->createStub(ObjectSerializerNormalizer::class);
        $normalizer = new ObjectNormalizer(null, null, null, null, null, null, [], new PropertyInfoExtractor());
        $normalizer->setSerializer($serializer);

        $data = new \stdClass();
        $data->foo = 'foo';
        $data->bar = 'bar';
        $data->baz = true;
        $data->fooBar = 'foobar';
        $obj = $normalizer->denormalize($data, ObjectConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->bar);
    }

    public function testConstructorParameterTypeIsUsedWhenPropertyTypeExtractorReturnsDifferentType()
    {
        $propertyInfoExtractor = new class implements PropertyInfoExtractorInterface {
            public function getType(string $class, string $property, array $context = []): ?Type
            {
                if (SerializerConstructorTypeConversionDummy::class === $class && 'attributes' === $property) {
                    return Type::list(Type::string());
                }

                return null;
            }

            public function getTypes(string $class, string $property, array $context = []): ?array
            {
                return null;
            }

            public function getProperties(string $class, array $context = []): ?array
            {
                return null;
            }

            public function isReadable(string $class, string $property, array $context = []): ?bool
            {
                return null;
            }

            public function isWritable(string $class, string $property, array $context = []): ?bool
            {
                return !(SerializerConstructorTypeConversionDummy::class === $class && 'attributes' === $property);
            }

            public function getShortDescription(string $class, string $property, array $context = []): ?string
            {
                return null;
            }

            public function getLongDescription(string $class, string $property, array $context = []): ?string
            {
                return null;
            }
        };

        $normalizer = new ObjectNormalizer(null, null, null, $propertyInfoExtractor, null, null, [], $propertyInfoExtractor);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $obj = $normalizer->denormalize(
            ['attributes' => 'displayName,userName'],
            SerializerConstructorTypeConversionDummy::class,
            'csv',
            [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]
        );

        $this->assertInstanceOf(SerializerConstructorTypeConversionDummy::class, $obj);
        $this->assertFalse($obj->isAttributeAllowed('displayName'));
        $this->assertFalse($obj->isAttributeAllowed('userName'));
    }

    public function testCollectionPropertyTypeNotOverriddenByNullableConstructorParameterType()
    {
        $extractor = new class implements PropertyTypeExtractorInterface {
            public function getTypes(string $class, string $property, array $context = []): ?array
            {
                return null;
            }

            public function getType(string $class, string $property, array $context = []): ?Type
            {
                if (NullableArrayWithObjectsDummy::class === $class && 'items' === $property) {
                    return Type::array(Type::object(NullableArrayItemDummy::class));
                }

                return null;
            }
        };

        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), $normalizer]);
        $normalizer->setSerializer($serializer);

        $obj = $normalizer->denormalize(
            ['items' => [['name' => 'foo']]],
            NullableArrayWithObjectsDummy::class,
        );

        $this->assertInstanceOf(NullableArrayWithObjectsDummy::class, $obj);
        $this->assertCount(1, $obj->items);
        $this->assertInstanceOf(NullableArrayItemDummy::class, $obj->items[0]);
        $this->assertSame('foo', $obj->items[0]->name);
    }

    public function testDenormalizeMatchingScalarTypes()
    {
        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());
        $data = ['quantity' => 0, 'price' => 2.5, 'code' => '0012', 'available' => false];

        $item = $normalizer->denormalize($data, ScalarPropertiesDummy::class, 'json');

        $this->assertSame($data, get_object_vars($item));
    }

    public function testDenormalizeMismatchedScalarReportsCollectionPath()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);

        $this->expectException(NotNormalizableValueException::class);

        try {
            $serializer->denormalize([['quantity' => 1], ['quantity' => '2']], ScalarPropertiesDummy::class.'[]', 'json');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('[1].quantity', $e->getPath());

            throw $e;
        }
    }

    public function testConstructorWithObjectTypeHintDenormalize()
    {
        $data = [
            'id' => 10,
            'inner' => [
                'foo' => 'oof',
                'bar' => 'rab',
            ],
        ];

        $normalizer = new ObjectNormalizer();
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $obj = $normalizer->denormalize($data, DummyWithConstructorObject::class);
        $this->assertInstanceOf(DummyWithConstructorObject::class, $obj);
        $this->assertEquals(10, $obj->getId());
        $this->assertInstanceOf(ObjectInner::class, $obj->getInner());
        $this->assertEquals('oof', $obj->getInner()->foo);
        $this->assertEquals('rab', $obj->getInner()->bar);
    }

    #[DataProvider('provideNullableAttributesWithNonNullablePhpDoc')]
    public function testDenormalizeNullWhenOnlyTheNativeTypeIsNullable(string $attribute)
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, $extractor)]);

        $object = $serializer->denormalize([$attribute => null], NullablePropertiesWithNonNullablePhpDocDummy::class);

        $this->assertNull($object->$attribute);
    }

    public static function provideNullableAttributesWithNonNullablePhpDoc(): iterable
    {
        yield 'object' => ['object'];
        yield 'array' => ['array'];
        yield 'int' => ['int'];
        yield 'setter' => ['withSetter'];
    }

    #[DataProvider('provideAttributesWithoutNullableNativeType')]
    public function testDenormalizeNullWhenTheNativeTypeIsNotNullable(string $attribute)
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('must be one of "int" ("null" given)');

        $serializer->denormalize([$attribute => null], NullablePropertiesWithNonNullablePhpDocDummy::class);
    }

    public static function provideAttributesWithoutNullableNativeType(): iterable
    {
        yield 'setter' => ['withNonNullableSetter'];
        yield 'untyped property' => ['untyped'];
    }

    public function testDenormalizeNullWhenTheNativeTypeIsMixed()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('must be one of "int" ("null" given)');

        $serializer->denormalize(['mixed' => null], NullablePropertiesWithNonNullablePhpDocDummy::class);
    }

    public function testConstructorWithUnconstructableNullableObjectTypeHintDenormalize()
    {
        $data = [
            'id' => 10,
            'inner' => null,
        ];

        $normalizer = new ObjectNormalizer();
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $obj = $normalizer->denormalize($data, DummyWithNullableConstructorObject::class);
        $this->assertInstanceOf(DummyWithNullableConstructorObject::class, $obj);
        $this->assertEquals(10, $obj->getId());
        $this->assertNull($obj->getInner());
    }

    public function testConstructorWithUnknownObjectTypeHintDenormalize()
    {
        $data = [
            'id' => 10,
            'unknown' => [
                'foo' => 'oof',
                'bar' => 'rab',
            ],
        ];

        $normalizer = new ObjectNormalizer();
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not determine the class of the parameter "unknown".');

        $normalizer->denormalize($data, DummyWithConstructorInexistingObject::class);
    }

    public function testConstructorWithNotMatchingUnionTypes()
    {
        $data = [
            'value' => 'string',
            'value2' => 'string',
        ];
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()]));

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The type of the "value" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\DummyWithUnion" must be one of "float", "int" ("string" given).');

        $normalizer->denormalize($data, DummyWithUnion::class, 'xml', [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);
    }

    public function testTypeMismatchOnTypedPropertyIsCollectedAsDenormalizationError()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        try {
            $serializer->denormalize(
                ['name' => ['oops']],
                ObjectTypedDummy::class,
                null,
                [
                    DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                    AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true,
                ],
            );

            $this->fail(\sprintf('Expected a "%s".', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(1, $e->getNotNormalizableValueErrors());
            $error = $e->getNotNormalizableValueErrors()[0];
            $this->assertInstanceOf(NotNormalizableValueException::class, $error);
            $this->assertSame('name', $error->getPath());
            $this->assertSame('array', $error->getCurrentType());
            $this->assertSame([class_exists(InvalidTypeException::class) ? 'string' : 'unknown'], $error->getExpectedTypes());
        }
    }

    // attributes

    protected function getNormalizerForAttributes(): ObjectNormalizer
    {
        $normalizer = new ObjectNormalizer();
        // instantiate a serializer with the normalizer to handle normalizing recursive structures
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getDenormalizerForAttributes(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, null, null, new ReflectionExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getNormalizerForFilterBool(): ObjectNormalizer
    {
        return new ObjectNormalizer();
    }

    public function testAttributesContextDenormalizeConstructor()
    {
        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());
        $serializer = new Serializer([$normalizer]);

        $objectInner = new ObjectInner();
        $objectInner->bar = 'bar';

        $obj = new DummyWithConstructorObjectAndDefaultValue('a', $objectInner);

        $context = ['attributes' => ['inner' => ['bar']]];
        $this->assertEquals($obj, $serializer->denormalize([
            'foo' => 'b',
            'inner' => ['foo' => 'foo', 'bar' => 'bar'],
        ], DummyWithConstructorObjectAndDefaultValue::class, null, $context));
    }

    public function testNormalizeSameObjectWithDifferentAttributes()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($classMetadataFactory);
        $serializer = new Serializer([$this->normalizer]);
        $this->normalizer->setSerializer($serializer);

        $dummy = new ObjectOuter();
        $dummy->foo = new ObjectInner();
        $dummy->foo->foo = 'foo.foo';
        $dummy->foo->bar = 'foo.bar';

        $dummy->bar = new ObjectInner();
        $dummy->bar->foo = 'bar.foo';
        $dummy->bar->bar = 'bar.bar';

        $this->assertEquals([
            'foo' => [
                'bar' => 'foo.bar',
            ],
            'bar' => [
                'foo' => 'bar.foo',
            ],
        ], $this->normalizer->normalize($dummy, 'json', [
            'attributes' => [
                'foo' => ['bar'],
                'bar' => ['foo'],
            ],
        ]));
    }

    // callbacks

    protected function getNormalizerForCallbacks(): ObjectNormalizer
    {
        return new ObjectNormalizer();
    }

    protected function getNormalizerForCallbacksWithPropertyTypeExtractor(): ObjectNormalizer
    {
        return new ObjectNormalizer(null, null, null, $this->getCallbackPropertyTypeExtractor());
    }

    // circular reference

    protected function getNormalizerForCircularReference(array $defaultContext): ObjectNormalizer
    {
        $normalizer = new ObjectNormalizer(null, null, null, null, null, null, $defaultContext);
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getSelfReferencingModel()
    {
        return new CircularReferenceDummy();
    }

    public function testSiblingReference()
    {
        $serializer = new Serializer([$this->normalizer]);
        $this->normalizer->setSerializer($serializer);

        $siblingHolder = new SiblingHolder();

        $expected = [
            'sibling0' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
            'sibling1' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
            'sibling2' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
        ];
        $this->assertEquals($expected, $this->normalizer->normalize($siblingHolder));
    }

    // constructor arguments

    protected function getDenormalizerForConstructArguments(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $denormalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        $serializer = new Serializer([$denormalizer]);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    // groups

    protected function getNormalizerForGroups(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);
        // instantiate a serializer with the normalizer to handle normalizing recursive structures
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getDenormalizerForGroups(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new ObjectNormalizer($classMetadataFactory);
    }

    public function testGroupsNormalizeWithNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());
        $this->normalizer->setSerializer($this->serializer);

        $obj = new GroupDummy();
        $obj->setFooBar('@dunglas');
        $obj->setSymfony('@coopTilleuls');
        $obj->setCoopTilleuls('les-tilleuls.coop');

        $this->assertEquals(
            [
                'bar' => null,
                'foo_bar' => '@dunglas',
                'symfony' => '@coopTilleuls',
            ],
            $this->normalizer->normalize($obj, null, [ObjectNormalizer::GROUPS => ['name_converter']])
        );
    }

    public function testGroupsDenormalizeWithNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());
        $this->normalizer->setSerializer($this->serializer);

        $obj = new GroupDummy();
        $obj->setFooBar('@dunglas');
        $obj->setSymfony('@coopTilleuls');

        $this->assertEquals(
            $obj,
            $this->normalizer->denormalize([
                'bar' => null,
                'foo_bar' => '@dunglas',
                'symfony' => '@coopTilleuls',
                'coop_tilleuls' => 'les-tilleuls.coop',
            ], GroupDummy::class, null, [ObjectNormalizer::GROUPS => ['name_converter']])
        );
    }

    public function testGroupsDenormalizeWithMetaDataNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        $this->normalizer->setSerializer($this->serializer);

        $obj = new OtherSerializedNameDummy();
        $obj->setBuz('Aldrin');

        $this->assertEquals(
            $obj,
            $this->normalizer->denormalize([
                'buz' => 'Aldrin',
            ], 'Symfony\Component\Serializer\Tests\Fixtures\OtherSerializedNameDummy', null, [ObjectNormalizer::GROUPS => ['a']])
        );
    }

    public function testDenormalizeSerializedNameOfGroupedAttributeWithoutContextGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        $this->normalizer->setSerializer($this->serializer);

        $obj = new OtherSerializedNameDummy();
        $obj->qux = 'Aldrin';

        $this->assertEquals($obj, $this->normalizer->denormalize(['quux' => 'Aldrin'], OtherSerializedNameDummy::class));
    }

    // ignored attributes

    protected function getNormalizerForIgnoredAttributes(): ObjectNormalizer
    {
        $normalizer = new ObjectNormalizer();
        // instantiate a serializer with the normalizer to handle normalizing recursive structures
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getDenormalizerForIgnoredAttributes(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, null, null, new ReflectionExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    // max depth

    protected function getNormalizerForMaxDepth(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        return $normalizer;
    }

    public function testMaxDepthHandlerInDefaultContext()
    {
        $level1 = new MaxDepthDummy();
        $level1->bar = 'level1';

        $level2 = new MaxDepthDummy();
        $level2->bar = 'level2';
        $level1->child = $level2;

        $level3 = new MaxDepthDummy();
        $level3->bar = 'level3';
        $level2->child = $level3;

        $level4 = new MaxDepthDummy();
        $level4->bar = 'level4';
        $level3->child = $level4;

        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, null, null, null, [
            AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
            AbstractObjectNormalizer::MAX_DEPTH_HANDLER => static fn ($object, $parentObject, $attributeName) => 'bar' === $attributeName ? 'handler' : null,
        ]);
        new Serializer([$normalizer]);

        $result = $normalizer->normalize($level1);

        $this->assertSame('handler', $result['child']['child']['child']['bar']);
    }

    // object to populate

    protected function getDenormalizerForObjectToPopulate(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, null, null, new PhpDocExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    public function testDeepObjectToPopulateDoesNotCallMethodNamedAfterUntypedAttribute()
    {
        $object = new class {
            public $data = [];
            public $loggedOut = false;

            public function __set($name, $value): void
            {
                $this->data[$name] = $value;
            }

            public function logout()
            {
                $this->loggedOut = true;
            }
        };

        foreach ([null, new ReflectionExtractor()] as $propertyTypeExtractor) {
            $normalizer = new ObjectNormalizer(null, null, null, $propertyTypeExtractor);
            new Serializer([$normalizer]);
            $normalizer->denormalize(['logout' => ['foo' => 'bar']], $object::class, null, [
                'object_to_populate' => $object,
                'deep_object_to_populate' => true,
            ]);
        }

        $this->assertFalse($object->loggedOut);
        $this->assertSame(['logout' => ['foo' => 'bar']], $object->data);
    }

    public function testDeepObjectToPopulateReadsThroughMethodNamedAfterTypedAttribute()
    {
        $inner = new ObjectInner();
        $inner->bar = 'bar';

        $object = new class($inner) {
            private $inner;

            public function __construct(ObjectInner $inner)
            {
                $this->inner = $inner;
            }

            public function inner(): ObjectInner
            {
                return $this->inner;
            }

            public function setInner(ObjectInner $inner): void
            {
                $this->inner = $inner;
            }
        };

        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());
        new Serializer([$normalizer]);
        $normalizer->denormalize(['inner' => ['foo' => 'foo']], $object::class, null, [
            'object_to_populate' => $object,
            'deep_object_to_populate' => true,
        ]);

        $this->assertSame($inner, $object->inner());
        $this->assertSame('foo', $inner->foo);
        $this->assertSame('bar', $inner->bar);
    }

    // skip null

    protected function getNormalizerForSkipNullValues(): ObjectNormalizer
    {
        return new ObjectNormalizer();
    }

    // skip uninitialized

    protected function getNormalizerForSkipUninitializedValues(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new ObjectNormalizer($classMetadataFactory);
    }

    protected function getObjectCollectionWithExpectedArray(): array
    {
        $typedPropsObject = new TypedPropertiesObject();
        $typedPropsObject->unInitialized = 'value2';

        $collection = [
            new TypedPropertiesObject(),
            $typedPropsObject,
            new TypedPropertiesObjectWithGetters(),
            (new TypedPropertiesObjectWithGetters())->setUninitialized('value2'),
        ];

        $expectedArrays = [
            ['initialized' => 'value', 'initialized2' => 'value'],
            ['unInitialized' => 'value2', 'initialized' => 'value', 'initialized2' => 'value'],
            ['initialized' => 'value', 'initialized2' => 'value'],
            ['unInitialized' => 'value2', 'initialized' => 'value', 'initialized2' => 'value'],
        ];

        return [$collection, $expectedArrays];
    }

    protected function getNormalizerForCacheableObjectAttributesTest(): ObjectNormalizer
    {
        return new ObjectNormalizer();
    }

    // type enforcement

    protected function getDenormalizerForTypeEnforcement(): ObjectNormalizer
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        new Serializer([new ArrayDenormalizer(), $normalizer]);

        return $normalizer;
    }

    public function testUnableToNormalizeObjectAttribute()
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $this->normalizer->setSerializer($serializer);

        $obj = new ObjectDummy();
        $object = new \stdClass();
        $obj->setObject($object);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot normalize attribute "object" because the injected serializer is not a normalizer');

        $this->normalizer->normalize($obj, 'any');
    }

    public function testDenormalizeNonExistingAttribute()
    {
        $this->assertEquals(
            new ObjectDummy(),
            $this->normalizer->denormalize(['non_existing' => true], ObjectDummy::class)
        );
    }

    public function testDenormalizeMagicSet()
    {
        $obj = $this->normalizer->denormalize(
            ['param1' => 'test', 'param2' => 42],
            MagicSetDummy::class,
            'any',
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => true]
        );

        $this->assertSame('test', $obj->params['param1']);
        $this->assertSame(42, $obj->params['param2']);
    }

    public function testDenormalizeDoesNotLookUpUnknownAttributes()
    {
        $cache = new ArrayAdapter();
        $propertyInfo = new PropertyInfoCacheExtractor(new PropertyInfoExtractor([], [new ReflectionExtractor()], [], [new ReflectionExtractor()]), $cache);
        $normalizer = new ObjectNormalizer(null, null, null, $propertyInfo, null, null, [], $propertyInfo);

        $normalizer->denormalize(['foo' => 'foo'], ObjectDummy::class);
        $cachedValues = $cache->getValues();

        $obj = $normalizer->denormalize(['foo' => 'foo', 'foo_' => 'bar', 'unknown1' => 1, 'unknown2' => 2], ObjectDummy::class);

        $this->assertSame('bar', $obj->getFoo());
        $this->assertSame($cachedValues, $cache->getValues());
    }

    public function testDenormalizeDoesNotLookUpMagicAttributes()
    {
        $object = new class {
            public $foo;
            public $values = [];

            public function __set(string $name, $value): void
            {
                $this->values[$name] = $value;
            }
        };
        $cache = new ArrayAdapter();
        $propertyInfo = new PropertyInfoCacheExtractor(new PropertyInfoExtractor([], [new ReflectionExtractor()], [], [new ReflectionExtractor()]), $cache);
        $normalizer = new ObjectNormalizer(null, null, null, $propertyInfo, null, null, [], $propertyInfo);

        $normalizer->denormalize(['foo' => 'foo'], $object::class, null, ['object_to_populate' => $object]);
        $cachedValues = $cache->getValues();

        $normalizer->denormalize(['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], $object::class, null, ['object_to_populate' => $object]);

        $this->assertSame(['bar' => 'bar', 'baz' => 'baz'], $object->values);
        $this->assertSame($cachedValues, $cache->getValues());
    }

    public function testDenormalizeLooksUpCaseVariantsByTheirDeclaredName()
    {
        $cache = new ArrayAdapter();
        $propertyInfo = new PropertyInfoCacheExtractor(new PropertyInfoExtractor([], [new ReflectionExtractor()], [], [new ReflectionExtractor()]), $cache);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $propertyInfo, null, null, [], $propertyInfo)]);

        $serializer->denormalize(['inner' => ['foo' => 'foo']], ObjectOuter::class);
        $cachedValues = $cache->getValues();

        foreach (['INNER', 'Inner', 'iNnEr'] as $attribute) {
            $obj = $serializer->denormalize([$attribute => ['foo' => 'foo']], ObjectOuter::class);

            $this->assertInstanceOf(ObjectInner::class, $obj->getInner());
            $this->assertSame('foo', $obj->getInner()->foo);
        }

        $this->assertSame($cachedValues, $cache->getValues());
    }

    public function testNoTraversableSupport()
    {
        $this->assertFalse($this->normalizer->supportsNormalization(new \ArrayObject()));
    }

    public function testNormalizeStatic()
    {
        $this->assertEquals(['foo' => 'K'], $this->normalizer->normalize(new ObjectWithStaticPropertiesAndMethods()));
    }

    public function testNormalizeStaticWithGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->createNormalizer([], $classMetadataFactory);
        $this->assertEquals(['baz' => 'L'], $this->normalizer->normalize(new ObjectWithStaticMethodWithGroups(), null, [AbstractNormalizer::GROUPS => ['test']]));
    }

    public function testNormalizeUpperCaseAttributes()
    {
        $this->assertEquals(['Foo' => 'Foo', 'Bar' => 'BarBar'], $this->normalizer->normalize(new ObjectWithUpperCaseAttributeNames()));
    }

    public function testNormalizeNotSerializableContext()
    {
        $objectDummy = new ObjectDummy();
        $expected = [
            'foo' => null,
            'baz' => null,
            'fooBar' => '',
            'camelCase' => null,
            'object' => null,
            'bar' => null,
            'go' => null,
        ];

        $this->assertEquals($expected, $this->normalizer->normalize($objectDummy, null, ['not_serializable' => static function () {
        }]));
    }

    public function testIsWritableCacheSizeLimit()
    {
        for ($i = 0; $i < 2000; ++$i) {
            $this->normalizer->denormalize(['unknown'.$i => 'value'], ObjectDummy::class);
        }

        $this->assertLessThanOrEqual(1001, \count((new \ReflectionProperty(ObjectNormalizer::class, 'isWritableCache'))->getValue()));
    }

    public function testIsWritableCacheSkipsLongKeys()
    {
        $isWritableCache = new \ReflectionProperty(ObjectNormalizer::class, 'isWritableCache');
        $isWritableCache->setValue(null, []);

        $dummy = $this->normalizer->denormalize([str_repeat('a', 100000) => 'value', 'foo' => 'bar'], ObjectDummy::class);

        $this->assertSame('bar', $dummy->getFoo());
        $this->assertSame([ObjectDummy::class.'::foo::'], array_keys($isWritableCache->getValue()));
    }

    public function testThrowUnexpectedValueException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize(['foo' => 'bar'], ObjectTypeHinted::class);
    }

    public function testDenomalizeRecursive()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), new DateTimeNormalizer(), $normalizer]);

        $obj = $serializer->denormalize([
            'inner' => ['foo' => 'foo', 'bar' => 'bar'],
            'date' => '1988/01/21',
            'inners' => [['foo' => 1], ['foo' => 2]],
        ], ObjectOuter::class, null, ['datetime_format' => 'Y/m/d']);

        $this->assertSame('foo', $obj->getInner()->foo);
        $this->assertSame('bar', $obj->getInner()->bar);
        $this->assertSame('1988-01-21', $obj->getDate()->format('Y-m-d'));
        $this->assertSame(1, $obj->getInners()[0]->foo);
        $this->assertSame(2, $obj->getInners()[1]->foo);
    }

    public function testAcceptJsonNumber()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), new DateTimeNormalizer(), $normalizer]);

        $this->assertSame(10.0, $serializer->denormalize(['number' => 10], JsonNumber::class, 'json')->number);
        $this->assertSame(10.0, $serializer->denormalize(['number' => 10], JsonNumber::class, 'jsonld')->number);
    }

    public function testJsonIntegerStaysIntWhenUnionAcceptsInt()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), new DateTimeNormalizer(), $normalizer]);

        $this->assertSame(50, $serializer->denormalize(['number' => 50], JsonIntOrFloat::class, 'json')->number);
        $this->assertSame(50, $serializer->denormalize(['nullableNumber' => 50], JsonIntOrFloat::class, 'json')->nullableNumber);
        $this->assertSame(1.5, $serializer->denormalize(['number' => 1.5], JsonIntOrFloat::class, 'json')->number);
    }

    public function testDoesntHaveIssuesWithUnionConstTypes()
    {
        if (!class_exists(PhpDocParser::class)) {
            $this->markTestSkipped('phpstan/phpdoc-parser required for this test');
        }

        $extractor = new PropertyInfoExtractor([], [new PhpStanExtractor(), new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), new DateTimeNormalizer(), $normalizer]);

        $this->assertSame('bar', $serializer->denormalize(['foo' => 'bar'], (new class {
            public const TEST = 'me';

            /** @var self::*|null */
            public $foo;
        })::class)->foo);
    }

    public function testExtractAttributesRespectsContext()
    {
        $normalizer = new ObjectNormalizer();

        $data = new ObjectDummy();
        $data->setFoo('bar');
        $data->bar = 'foo';

        $this->assertSame(['foo' => 'bar', 'bar' => 'foo'], $normalizer->normalize($data, null, [AbstractNormalizer::ATTRIBUTES => ['foo', 'bar']]));
    }

    public function testDenormalizeFalsePseudoType()
    {
        // given a serializer that extracts the attribute types of an object via ReflectionExtractor
        $propertyTypeExtractor = new PropertyInfoExtractor([], [new ReflectionExtractor()], [], [], []);
        $objectNormalizer = new ObjectNormalizer(null, null, null, $propertyTypeExtractor);

        $serializer = new Serializer([$objectNormalizer]);

        // when denormalizing some data into an object where an attribute uses the false pseudo type
        /** @var Php80Dummy $object */
        $object = $serializer->denormalize(['canBeFalseOrString' => false], Php80Dummy::class);

        // then the attribute that declared false was filled correctly
        $this->assertFalse($object->canBeFalseOrString);
    }

    public function testNameConverterProperties()
    {
        $nameConverter = new class implements NameConverterInterface {
            public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return \sprintf('%s-%s-%s-%s', $propertyName, $class, $format, $context['foo']);
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return \sprintf('%s-%s-%s-%s', $propertyName, $class, $format, $context['foo']);
            }
        };

        $normalizer = new ObjectNormalizer(null, $nameConverter);
        $this->assertArrayHasKey('foo-Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectDummy-json-bar', $normalizer->normalize(new ObjectDummy(), 'json', ['foo' => 'bar']));
    }

    public function testDefaultObjectClassResolver()
    {
        $normalizer = new ObjectNormalizer();

        $obj = new ObjectDummy();
        $obj->setFoo('foo');
        $obj->bar = 'bar';
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');
        $obj->unwantedProperty = 'notwanted';
        $obj->setGo(false);

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => null,
                'go' => false,
            ],
            $normalizer->normalize($obj, 'any')
        );
    }

    public function testObjectClassResolver()
    {
        $classResolver = static fn ($object) => ObjectDummy::class;

        $normalizer = new ObjectNormalizer(null, null, null, null, null, $classResolver);

        $obj = new ProxyObjectDummy();
        $obj->setFoo('foo');
        $obj->bar = 'bar';
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');
        $obj->unwantedProperty = 'notwanted';

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => null,
                'go' => null,
            ],
            $normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeStdClass()
    {
        $o1 = new \stdClass();
        $o1->foo = 'f';
        $o1->bar = 'b';

        $this->assertSame(['foo' => 'f', 'bar' => 'b'], $this->normalizer->normalize($o1));

        $o2 = new \stdClass();
        $o2->baz = 'baz';

        $this->assertSame(['baz' => 'baz'], $this->normalizer->normalize($o2));
    }

    public function testNotNormalizableValueInvalidType()
    {
        if (!class_exists(InvalidTypeException::class)) {
            $this->markTestSkipped('Skipping test as the improvements on PropertyAccess are required.');
        }

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Expected argument of type "string", "array" given at property path "initialized"');

        try {
            $this->normalizer->denormalize(['initialized' => ['not a string']], TypedPropertiesObject::class, 'array');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame(['string'], $e->getExpectedTypes());

            throw $e;
        }
    }

    public function testNormalizeWithoutSerializerSet()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot normalize attribute "foo" because the injected serializer is not a normalizer.');

        $normalizer->normalize(new ObjectConstructorDummy([], [], []));
    }

    public function testNormalizeWithIgnoreAttributeAndPrivateProperties()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);

        $this->assertSame(['foo' => 'foo'], $normalizer->normalize(new ObjectDummyWithIgnoreAttributeAndPrivateProperty()));
    }

    public function testDenormalizeWithIgnoreAttributeAndPrivateProperties()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);

        $obj = $normalizer->denormalize([
            'foo' => 'set',
            'ignore' => 'set',
            'private' => 'set',
        ], ObjectDummyWithIgnoreAttributeAndPrivateProperty::class);

        $expected = new ObjectDummyWithIgnoreAttributeAndPrivateProperty();
        $expected->foo = 'set';

        $this->assertEquals($expected, $obj);
    }

    public function testNormalizeWithPropertyPath()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $dummyInner = new ObjectInner();
        $dummyInner->foo = 'foo';
        $dummy = new ObjectOuter();
        $dummy->setInner($dummyInner);

        $this->assertSame(['inner_foo' => 'foo'], $normalizer->normalize($dummy, 'json', ['groups' => 'read']));
    }

    public function testNormalizeWithPropertyPathDoesNotDependOnTheFirstNormalizedObject()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        try {
            $normalizer->normalize(new ObjectWithNullableInner(), 'json', ['groups' => 'read']);
            $this->fail(\sprintf('Expected a "%s".', UnexpectedTypeException::class));
        } catch (UnexpectedTypeException) {
        }

        $dummy = new ObjectWithNullableInner();
        $dummy->inner = new ObjectInner();
        $dummy->inner->foo = 'foo';

        $this->assertSame(['inner_foo' => 'foo'], $normalizer->normalize($dummy, 'json', ['groups' => 'read']));
    }

    public function testNormalizeWithPropertyPathSkipsUninitializedPropertiesPerObject()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $dummy = new ObjectWithUninitializedInner();
        $dummy->inner = new ObjectInner();
        $dummy->inner->foo = 'foo';

        $this->assertSame([], $normalizer->normalize(new ObjectWithUninitializedInner(), 'json', ['groups' => 'read']));
        $this->assertSame(['inner_foo' => 'foo'], $normalizer->normalize($dummy, 'json', ['groups' => 'read']));
    }

    public function testDenormalizeWithPropertyPath()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $dummy = new ObjectOuter();
        $dummy->setInner(new ObjectInner());

        $obj = $normalizer->denormalize(['inner_foo' => 'foo'], ObjectOuter::class, 'json', [
            'object_to_populate' => $dummy,
            'groups' => 'read',
        ]);

        $expectedInner = new ObjectInner();
        $expectedInner->foo = 'foo';
        $expected = new ObjectOuter();
        $expected->setInner($expectedInner);

        $this->assertEquals($expected, $obj);
    }

    public function testDenormalizeWithPropertyPathIndex()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $obj = $normalizer->denormalize(['first_value' => 'foo'], ObjectWithArrayProperty::class, 'json', ['groups' => 'read']);

        $this->assertSame(['first' => 'foo'], $obj->values);
    }

    public function testDenormalizeWithPropertyPathAndWithoutGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping-without-groups.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $dummy = new ObjectOuter();
        $dummy->setInner(new ObjectInner());

        $obj = $normalizer->denormalize(['inner_foo' => 'foo'], ObjectOuter::class, 'json', [
            'object_to_populate' => $dummy,
        ]);

        $this->assertSame('foo', $obj->getInner()->foo);
    }

    public function testDenormalizeWithPropertyPathIndexAndWithoutGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping-without-groups.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $obj = $normalizer->denormalize(['first_value' => 'foo'], ObjectWithArrayProperty::class, 'json');

        $this->assertSame(['first' => 'foo'], $obj->values);
    }

    public function testDenormalizeIgnoresUndeclaredPropertyPath()
    {
        $normalizer = new ObjectNormalizer();

        $dummy = new ObjectOuter();
        $dummy->setInner(new ObjectInner());

        $obj = $normalizer->denormalize(['inner.foo' => 'foo'], ObjectOuter::class, 'json', [
            'object_to_populate' => $dummy,
        ]);

        $this->assertNull($obj->getInner()->foo);
    }

    public function testDenormalizeIgnoresUndeclaredPropertyPathWithClassMetadata()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory);

        $dummy = new ObjectOuter();
        $dummy->setInner(new ObjectInner());

        $obj = $normalizer->denormalize(['inner.bar' => 'bar'], ObjectOuter::class, 'json', [
            'object_to_populate' => $dummy,
        ]);

        $this->assertNull($obj->getInner()->bar);
    }

    public function testDenormalizeIgnoresUndeclaredPropertyPathIndex()
    {
        $normalizer = new ObjectNormalizer();

        $obj = $normalizer->denormalize(['values[first]' => 'foo'], ObjectWithArrayProperty::class, 'json');

        $this->assertSame([], $obj->values);
    }

    public function testDenormalizeIgnoresUndeclaredPropertyPathIndexWithClassMetadata()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-mapping.yaml'));
        $normalizer = new ObjectNormalizer($classMetadataFactory);

        $obj = $normalizer->denormalize(['values[second]' => 'foo'], ObjectWithArrayProperty::class, 'json');

        $this->assertSame([], $obj->values);
    }

    public function testObjectNormalizerWithAttributeLoaderAndObjectHasStaticProperty()
    {
        $class = new class {
            public static string $foo;
        };

        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));
        $this->assertSame([], $normalizer->normalize($class));
    }

    public function testDenormalizeDoesNotMixUpAttributesOfClassesWithSimilarNames()
    {
        (new ObjectNormalizer())->denormalize(['Lineid' => 1], Order::class);

        $this->assertSame(5, (new ObjectNormalizer())->denormalize(['id' => 5], OrderLine::class)->id);
    }

    public function testNormalizeDoesNotMixUpAttributesOfClassesWithSimilarNames()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        (new ObjectNormalizer($classMetadataFactory))->normalize(new Order());

        $line = new OrderLine();
        $line->id = 5;

        $this->assertSame(['id' => 5], (new ObjectNormalizer($classMetadataFactory))->normalize($line));
    }

    // accessors

    protected function getNormalizerForAccessors($accessorPrefixes = null): ObjectNormalizer
    {
        $accessorPrefixes ??= ReflectionExtractor::$defaultAccessorPrefixes;
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $propertyAccessorBuilder = (new PropertyAccessorBuilder())
            ->setReadInfoExtractor(
                new ReflectionExtractor([], $accessorPrefixes, null, false)
            );

        return new ObjectNormalizer(
            $classMetadataFactory,
            null,
            $propertyAccessorBuilder->getPropertyAccessor(),
        );
    }

    public function testNormalizeWithAnExtractorThatDoesNotExtractPropertyNames()
    {
        // an extractor written before PropertyNameExtractorInterface existed
        $extractor = new class implements PropertyInfoExtractorInterface {
            public function getTypes(string $class, string $property, array $context = []): ?array
            {
                return null;
            }

            public function getType(string $class, string $property, array $context = []): ?Type
            {
                return null;
            }

            public function getShortDescription(string $class, string $property, array $context = []): ?string
            {
                return null;
            }

            public function getLongDescription(string $class, string $property, array $context = []): ?string
            {
                return null;
            }

            public function isReadable(string $class, string $property, array $context = []): ?bool
            {
                return true;
            }

            public function isWritable(string $class, string $property, array $context = []): ?bool
            {
                return true;
            }

            public function getProperties(string $class, array $context = []): ?array
            {
                return null;
            }
        };

        $normalizer = new ObjectNormalizer(propertyInfoExtractor: $extractor);
        $normalizer->setSerializer(new Serializer([$normalizer]));

        $obj = new ObjectDummy();
        $obj->setFoo('foo');
        $obj->bar = 'bar';

        $normalized = $normalizer->normalize($obj);

        $this->assertSame('foo', $normalized['foo']);
        $this->assertSame('bar', $normalized['bar']);
    }

    public function testNormalizeContainingWithAccessorsAttribute()
    {
        if (!interface_exists(PropertyNameExtractorInterface::class)) {
            $this->markTestSkipped('Test requires symfony/property-info 8.2+');
        }

        $normalizer = $this->getNormalizerForAccessors();

        $object = new ContainingWithAccessorsDummy('Alice', 5, true);
        $normalized = $normalizer->normalize($object);

        $this->assertSame([
            'name' => 'Alice',
            'priority' => 5,
            'active' => true,
        ], $normalized);
    }

    public function testDenormalizeContainingWithAccessorsAttribute()
    {
        $normalizer = $this->getNormalizerForAccessors();

        $object = $normalizer->denormalize([
            'name' => 'Bob',
            'priority' => 3,
        ], ContainingWithAccessorsDummy::class);

        $this->assertSame('Bob', $object->retrieveName());
        $this->assertSame(3, $object->currentPriority());
    }

    public function testNormalizeWithMethodNamesSimilarToAccessors()
    {
        $normalizer = $this->getNormalizerForAccessors();

        $object = new ObjectWithAccessorishMethods();
        $normalized = $normalizer->normalize($object);

        $this->assertFalse($object->isAccessorishCalled());
        $this->assertSame([
            'accessorishCalled' => false,
            'tell' => true,
            'class' => true,
            'responsibility' => true,
            123 => 321,
        ], $normalized);
    }

    public function testNormalizeObjectWithPublicPropertyAccessorPrecedence()
    {
        $normalizer = $this->getNormalizerForAccessors();

        $object = new ObjectWithPropertyAndAllAccessorMethods(
            'foo',
        );
        $normalized = $normalizer->normalize($object);

        // The getter method should take precedence over all other accessor methods
        $this->assertSame([
            'foo' => 'foo',
        ], $normalized);
    }

    public function testNormalizeObjectWithPropertyAndAccessorMethodsWithSameName()
    {
        $normalizer = $this->getNormalizerForAccessors();

        $object = new ObjectWithPropertyAndAccessorSameName(
            'foo',
            'getFoo',
            'canFoo',
            'hasFoo',
            'isFoo'
        );
        $normalized = $normalizer->normalize($object);

        // Accessor methods with exactly the same name as the property should take precedence
        $this->assertSame([
            'getFoo' => 'getFoo',
            'canFoo' => 'canFoo',
            'hasFoo' => 'hasFoo',
            'isFoo' => 'isFoo',
            // The getFoo accessor method is used for foo, thus it's also 'getFoo' instead of 'foo'
            'foo' => 'getFoo',
        ], $normalized);

        $denormalized = $this->normalizer->denormalize($normalized, ObjectWithPropertyAndAccessorSameName::class);

        $this->assertSame('getFoo', $denormalized->getFoo());

        // On the initial object the value was 'foo', but the normalizer prefers the accessor method 'getFoo'
        // Thus on the denormalized object the value is 'getFoo'
        $this->assertSame('foo', $object->foo);
        $this->assertSame('getFoo', $denormalized->foo);

        $this->assertSame('hasFoo', $denormalized->hasFoo());
        $this->assertSame('canFoo', $denormalized->canFoo());
        $this->assertSame('isFoo', $denormalized->isFoo());
    }

    public function testNormalizeChildExtendsObjectWithPropertyAndAccessorSameName()
    {
        // This test follows the same logic used in testNormalizeObjectWithPropertyAndAccessorMethodsWithSameName()
        $normalizer = $this->getNormalizerForAccessors();

        $object = new ChildExtendsObjectWithPropertyAndAccessorSameName(
            'foo',
            'getFoo',
            'canFoo',
            'hasFoo',
            'isFoo'
        );
        $normalized = $normalizer->normalize($object);

        $this->assertSame([
            'getFoo' => 'getFoo',
            'canFoo' => 'canFoo',
            'hasFoo' => 'hasFoo',
            'isFoo' => 'isFoo',
            // The getFoo accessor method is used for foo, thus it's also 'getFoo' instead of 'foo'
            'foo' => 'getFoo',
        ], $normalized);

        $denormalized = $this->normalizer->denormalize($normalized, ChildExtendsObjectWithPropertyAndAccessorSameName::class);

        $this->assertSame('getFoo', $denormalized->getFoo());

        // On the initial object the value was 'foo', but the normalizer prefers the accessor method 'getFoo'
        // Thus on the denormalized object the value is 'getFoo'
        $this->assertSame('foo', $object->foo);
        $this->assertSame('getFoo', $denormalized->foo);

        $this->assertSame('hasFoo', $denormalized->hasFoo());
        $this->assertSame('canFoo', $denormalized->canFoo());
        $this->assertSame('isFoo', $denormalized->isFoo());
    }

    public function testNormalizeChildWithPropertySameAsParentMethod()
    {
        $normalizer = $this->getNormalizerForAccessors();

        $object = new ChildWithPropertySameAsParentMethod('foo');
        $normalized = $normalizer->normalize($object);

        $this->assertSame([
            'foo' => 'foo',
        ], $normalized);
    }

    public function testNormalizeObjectWithMethodSameNameAsProperty()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = new ObjectWithMethodSameNameThanProperty(true);

        $this->assertSame(['shouldDoThing' => true], $normalizer->normalize($object));
        $this->assertSame(['shouldDoThing' => true], $normalizer->normalize($object, null, ['groups' => 'foo']));
        $this->assertSame([], $normalizer->normalize($object, null, ['groups' => 'bar']));
    }

    public function testIgnoreAttributeOnMethodWithSameNameAsProperty()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = new ObjectWithIgnoredMethodSameNameAsProperty('should_be_ignored', 'should_be_serialized');

        $this->assertSame(['visible' => 'should_be_serialized'], $normalizer->normalize($object));
    }

    public function testIgnoreAttributeOnMethodWithSameNameAsPropertyWithGroups()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = new ObjectWithIgnoredMethodSameNameAsPropertyWithGroups('ignored', 'visible_default', 'visible_group');

        // without groups - should include both visible properties
        $this->assertSame(['visibleDefault' => 'visible_default', 'visibleGroup' => 'visible_group'], $normalizer->normalize($object));

        // with groups - should only include group-specific property, ignored method should never appear
        $this->assertSame(['visibleGroup' => 'visible_group'], $normalizer->normalize($object, null, ['groups' => ['group1']]));
    }

    public function testIgnoreAttributeOnGetterWithSameNameAsProperty()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = new ObjectWithIgnoredGetterSameNameAsProperty();

        $this->assertSame(['name' => 'foo'], $normalizer->normalize($object));
    }

    /**
     * Priority of accessor methods is defined by the PropertyReadInfoExtractorInterface passed to the PropertyAccessor
     * component. By default ReflectionExtractor::$defaultAccessorPrefixes are used.
     */
    public function testPrecedenceOfAccessorMethods()
    {
        // by default 'is' comes before 'has'
        $defaultAccessorPrefixNormalizer = $this->getNormalizerForAccessors();
        $swappedAccessorPrefixNormalizer = $this->getNormalizerForAccessors(['has', 'is']);

        // Nearly equal class, only accessor order is different
        $isserHasserObject = new ObjectWithPropertyIsserAndHasser('foo');
        $hasserIsserObject = new ObjectWithPropertyHasserAndIsser('foo');

        // default precedence (is, has)
        $normalizedDefaultIsserHasser = $defaultAccessorPrefixNormalizer->normalize($isserHasserObject);
        $normalizedDefaultHasserIsser = $defaultAccessorPrefixNormalizer->normalize($hasserIsserObject);

        $this->assertSame([
            'foo' => 'isFoo',
        ], $normalizedDefaultIsserHasser);
        $this->assertSame([
            'foo' => 'isFoo',
        ], $normalizedDefaultHasserIsser);

        // swapped precedence (has, is)
        $normalizedSwappedIsserHasser = $swappedAccessorPrefixNormalizer->normalize($isserHasserObject);
        $normalizedSwappedHasserIsser = $swappedAccessorPrefixNormalizer->normalize($hasserIsserObject);

        $this->assertSame([
            'foo' => 'hasFoo',
        ], $normalizedSwappedIsserHasser);
        $this->assertSame([
            'foo' => 'hasFoo',
        ], $normalizedSwappedHasserIsser);
    }

    public function testSerializedNamesOnPropertiesNamedLikeAccessors()
    {
        $object = new class {
            #[SerializedName('get_ready')]
            private bool $getReady = false;

            #[SerializedName('has_answers')]
            private bool $hasAnswers = true;

            #[SerializedName('can_subscribe')]
            private bool $canSubscribe = false;

            #[SerializedName('is_active')]
            private bool $isActive = true;

            public function getReady(): bool
            {
                return $this->getReady;
            }

            public function hasAnswers(): bool
            {
                return $this->hasAnswers;
            }

            public function canSubscribe(): bool
            {
                return $this->canSubscribe;
            }

            public function isActive(): bool
            {
                return $this->isActive;
            }
        };
        $metadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($metadataFactory, new MetadataAwareNameConverter($metadataFactory));

        $this->assertSame([
            'get_ready' => false,
            'has_answers' => true,
            'can_subscribe' => false,
            'is_active' => true,
        ], $normalizer->normalize($object));
    }

    public function testSerializedPathOnPropertyNamedLikeItsAccessor()
    {
        $object = new class {
            #[SerializedPath('[flags][active]')]
            private bool $isActive = true;

            public function isActive(): bool
            {
                return $this->isActive;
            }
        };
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame(['flags' => ['active' => true]], $normalizer->normalize($object));
    }

    public function testIsserPrefersBaseNameWhenNoCollision()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithIsPrefixedPropertyOnly(true);

        $this->assertSame(['published' => true], $normalizer->normalize($object));
    }

    public function testIsserKeepsPrefixWhenBaseNameCollides()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithIsPrefixedPropertyAndPublishedGetter(true, 'live');

        $this->assertEquals([
            'published' => 'live',
            'isPublished' => true,
        ], $normalizer->normalize($object));
    }

    public function testIsserKeepsPrefixWhenPublicPropertyCollidesWithoutGetter()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithIsserAndPublicPropertyNoGetter(true, 'live');

        // Both should appear: isPublished keeps prefix because $published property exists
        $this->assertEquals([
            'isPublished' => true,
            'published' => 'live',
        ], $normalizer->normalize($object));
    }

    public function testNormalizeDoesNotAddAttributesForSetters()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithIsPrefixedPropertiesAndSetters(true, false);

        $this->assertSame(['published' => true, 'children' => false], $normalizer->normalize($object));
    }

    public function testNormalizeDoesNotAddAttributesForWithAccessorsSetters()
    {
        $normalizer = new ObjectNormalizer();

        $this->assertSame(['enabled' => true], $normalizer->normalize(new ObjectWithAccessorsSetterOnIsPrefixedProperty()));
    }

    public function testNormalizeWithAPropertyInfoExtractorWithoutPropertyNameExtractors()
    {
        $reflectionExtractor = new ReflectionExtractor();
        $propertyInfoExtractor = new PropertyInfoExtractor([$reflectionExtractor], [$reflectionExtractor], [], [$reflectionExtractor], [$reflectionExtractor]);
        $normalizer = new ObjectNormalizer(null, null, null, null, null, null, [], $propertyInfoExtractor);

        $object = new ObjectWithIsPrefixedPropertiesAndSetters(true, false);

        $this->assertSame(['published' => true, 'children' => false], $normalizer->normalize($object));
    }

    public function testNormalizeKeepsTheConventionalNamesOfGettersWithAcronyms()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $object = new ObjectWithAcronymGetters();

        $this->assertSame(['uRL' => 'https://symfony.com', 'iD' => 42], (new ObjectNormalizer())->normalize($object));
        $this->assertSame(['uRL' => 'https://symfony.com', 'identifier' => 42], (new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory)))->normalize($object));
    }

    public function testNormalizeIgnoresMethodsWithUppercaseAccessorPrefixes()
    {
        $normalizer = new ObjectNormalizer();

        $this->assertSame([], $normalizer->normalize(new ObjectWithUppercaseAccessorPrefixes()));
    }

    public function testNormalizeWithAccessorsOnGettersWithUppercaseLetters()
    {
        if (!interface_exists(PropertyNameExtractorInterface::class)) {
            $this->markTestSkipped('Test requires symfony/property-info 8.2+');
        }

        $normalizer = new ObjectNormalizer();

        $this->assertSame(['url' => 'https://symfony.com', 'isbn' => '978-2-1234-5680-3'], $normalizer->normalize(new ObjectWithAccessorsOnGettersWithUppercaseLetters()));
    }

    public function testIsserWithPublicPropertyCollision()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithPublicPublishedPropertyAndIsser('live');

        // The isser takes precedence over the public property - this documents existing behavior
        $this->assertSame(['published' => true], $normalizer->normalize($object));
    }

    public function testIsserWithPrivatePropertyNoMethodNamedProperty()
    {
        $normalizer = new ObjectNormalizer();

        $object = new ObjectWithPrivatePublishedAndIsser(true);

        // isPublished() should normalize to 'published', not 'isPublished'
        // because there's no $isPublished property that would cause a collision
        $this->assertSame(['published' => true], $normalizer->normalize($object));
    }

    public function testDiscriminatorWithAllowExtraAttributesFalse()
    {
        // Discriminator type property should be allowed with allow_extra_attributes=false
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new ObjectNormalizer($classMetadataFactory, null, null, null, $discriminator);

        $obj = $normalizer->denormalize(
            ['type' => 'type_a'],
            DiscriminatorDummyInterface::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]
        );

        $this->assertInstanceOf(DiscriminatorDummyTypeA::class, $obj);
    }

    public function testDiscriminatorTypePropertyRenamedByNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $serializer = new Serializer([new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter(), null, null, $discriminator)]);

        $object = new CamelCaseDiscriminatorDummyTypeA();
        $object->someValue = 'foo';

        $data = $serializer->normalize($object);
        $this->assertSame(['object_type' => 'type_a', 'some_value' => 'foo'], $data);

        $this->assertEquals($object, $serializer->denormalize($data, CamelCaseDiscriminatorDummy::class));
        $this->assertEquals($object, $serializer->denormalize($data, CamelCaseDiscriminatorDummy::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDiscriminatorTypePropertyFromItsPhpName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $serializer = new Serializer([new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter(), null, null, $discriminator)]);

        $object = new CamelCaseDiscriminatorDummyTypeA();
        $object->someValue = 'foo';

        $this->expectUserDeprecationMessage('Since symfony/serializer 8.2: Denormalizing the "objectType" property of class "Symfony\Component\Serializer\Tests\Normalizer\CamelCaseDiscriminatorDummyTypeA" from its PHP name is deprecated and the key will be ignored in 9.0, use the "object_type" key instead.');

        $this->assertEquals($object, $serializer->denormalize(['objectType' => 'type_a', 'some_value' => 'foo'], CamelCaseDiscriminatorDummy::class));
    }

    public function testDiscriminatorTypePropertyWithSerializedName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $serializer = new Serializer([new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, null, $discriminator)]);

        $data = $serializer->normalize(new SerializedNameDiscriminatorDummyTypeA());
        $this->assertSame(['@kind' => 'type_a'], $data);

        $this->assertInstanceOf(SerializedNameDiscriminatorDummyTypeA::class, $serializer->denormalize($data, SerializedNameDiscriminatorDummy::class));
    }

    public function testNameConverterWithWrongCaseAndAllowExtraAttributesFalse()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());

        $result = $normalizer->denormalize(
            ['some_camel_case_property' => 1],
            NameConverterTestDummy::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]
        );
        $this->assertSame(1, $result->someCamelCaseProperty);

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('someCamelCaseProperty');
        $normalizer->denormalize(
            ['someCamelCaseProperty' => 1],
            NameConverterTestDummy::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]
        );
    }

    public function testNameConverterDoesNotDeprecateRawKeysThatAreNotDenormalized()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());

        $result = $normalizer->denormalize(['some_camel_case_property' => 1, 'otherCamelCaseProperty' => 2, 'ignoredCamelCaseProperty' => 3, 'unknownCamelCaseProperty' => 4], NameConverterRawKeyDummy::class, null, ['groups' => ['a']]);

        $this->assertSame(1, $result->someCamelCaseProperty);
        $this->assertSame(0, $result->otherCamelCaseProperty);
        $this->assertSame(0, $result->ignoredCamelCaseProperty);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNameConverterWithRawKeyIsDeprecated()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());

        $this->expectUserDeprecationMessage('Since symfony/serializer 8.2: Denormalizing the "someCamelCaseProperty" property of class "Symfony\Component\Serializer\Tests\Normalizer\NameConverterRawKeyDummy" from its PHP name is deprecated and the key will be ignored in 9.0, use the "some_camel_case_property" key instead.');

        $result = $normalizer->denormalize(['someCamelCaseProperty' => 1], NameConverterRawKeyDummy::class, null, ['groups' => ['a']]);

        $this->assertSame(1, $result->someCamelCaseProperty);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNameConverterWithWrongCaseAndAllowExtraAttributesTrue()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());

        $this->expectUserDeprecationMessage('Since symfony/serializer 8.2: Denormalizing the "someCamelCaseProperty" property of class "Symfony\Component\Serializer\Tests\Normalizer\NameConverterTestDummy" from its PHP name is deprecated and the key will be ignored in 9.0, use the "some_camel_case_property" key instead.');

        $result = $normalizer->denormalize(
            ['someCamelCaseProperty' => 999],
            NameConverterTestDummy::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => true]
        );
        $this->assertSame(0, $result->someCamelCaseProperty);

        $result = $normalizer->denormalize(
            ['some_camel_case_property' => 42],
            NameConverterTestDummy::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => true]
        );
        $this->assertSame(42, $result->someCamelCaseProperty);
    }

    public function testNormalizeObjectWithGroupsAndIsPrefixedProperty()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $object = new GroupDummyWithIsPrefixedProperty();

        $normalizedWithoutGroups = $normalizer->normalize($object);
        $this->assertArrayHasKey('something', $normalizedWithoutGroups);

        $normalizedWithGroups = $normalizer->normalize($object, null, [AbstractNormalizer::GROUPS => ['test']]);
        $this->assertArrayHasKey('something', $normalizedWithGroups);
    }

    public function testNormalizeObjectWithGroupsAndIsPrefixedPropertyWithCollision()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $object = new GroupDummyWithIsPrefixedPropertyAndPublishedGetter();

        $normalizedWithGroups = $normalizer->normalize($object, null, [AbstractNormalizer::GROUPS => ['test']]);

        $this->assertArrayHasKey('isPublished', $normalizedWithGroups);
        $this->assertArrayNotHasKey('published', $normalizedWithGroups);
    }

    public function testSkipVoidNeverReturnTypeAccessors()
    {
        $obj = new VoidNeverReturnTypeDummy();
        $normalized = $this->normalizer->normalize($obj);
        $this->assertArrayHasKey('normalProperty', $normalized);
        $this->assertArrayNotHasKey('voidProperty', $normalized);
        $this->assertArrayNotHasKey('neverProperty', $normalized);
        $this->assertEquals('value', $normalized['normalProperty']);
    }

    public function testIgnoredAttributesCannotBeWrittenThroughSetterAliases()
    {
        $object = new class {
            private int $barData = 0;
            public int $bazData = 0;

            public function setBarData(int $value): void
            {
                $this->barData = $value;
            }

            public function getBarData(): int
            {
                return $this->barData;
            }
        };
        $normalizer = new ObjectNormalizer();
        $normalizer->denormalize(['bArDaTa' => 42, 'bar_data' => 43, 'bar data' => 44, 'bazData' => 21], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['barData'],
        ]);

        $this->assertSame(0, $object->getBarData());
        $this->assertSame(21, $object->bazData);
    }

    public function testIgnoredAttributesCannotBeWrittenThroughAdderAliases()
    {
        $object = new class {
            private array $lineItems = [];

            public function addLineItem(string $item): void
            {
                $this->lineItems[] = $item;
            }

            public function removeLineItem(string $item): void
            {
            }

            public function getLineItems(): array
            {
                return $this->lineItems;
            }
        };
        $normalizer = new ObjectNormalizer();
        $normalizer->denormalize(['lInEiTeMs' => ['item']], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['lineItems'],
        ]);

        $this->assertSame([], $object->getLineItems());
    }

    public function testIgnoredAttributesKeepOtherMagicProperties()
    {
        $object = new class {
            public array $values = [];

            public function __set(string $name, mixed $value): void
            {
                $this->values[$name] = $value;
            }
        };
        $normalizer = new ObjectNormalizer();
        $normalizer->denormalize(['barData' => 42, 'BarData' => 43, 'bazData' => 21], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['barData'],
        ]);

        $this->assertSame(['BarData' => 43, 'bazData' => 21], $object->values);
    }

    public function testIgnoredAttributesKeepCaseSensitiveProperties()
    {
        $object = new class {
            public int $barData = 0;
            public int $bArDaTa = 0;
        };
        $normalizer = new ObjectNormalizer();
        $normalizer->denormalize(['barData' => 42, 'bArDaTa' => 21], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['barData'],
        ]);

        $this->assertSame(0, $object->barData);
        $this->assertSame(21, $object->bArDaTa);
    }

    public function testIgnoredAttributesKeepSingularAndPluralProperties()
    {
        $object = new class {
            public ?string $category = null;
            public array $categories = [];

            public function setCategory(?string $category): void
            {
                $this->category = $category;
            }

            public function addCategory(string $category): void
            {
                $this->categories[] = $category;
            }

            public function removeCategory(string $category): void
            {
            }
        };
        $normalizer = new ObjectNormalizer();
        $normalizer->denormalize(['category' => 'main', 'categories' => ['a']], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['category'],
        ]);

        $this->assertNull($object->category);
        $this->assertSame(['a'], $object->categories);

        $normalizer->denormalize(['category' => 'main', 'categories' => ['b']], $object::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['categories'],
        ]);

        $this->assertSame('main', $object->category);
        $this->assertSame(['a'], $object->categories);
    }

    public function testAliasesOfIgnoredAttributesFollowTheContext()
    {
        $class = (new class {
            public array $written = [];

            public function setBarData(int $barData): void
            {
                $this->written[] = 'barData';
            }

            public function setBazData(int $bazData): void
            {
                $this->written[] = 'bazData';
            }
        })::class;
        $normalizer = new ObjectNormalizer();
        $data = ['BARDATA' => 1, 'BAZDATA' => 2];

        $this->assertSame(['bazData'], $normalizer->denormalize($data, $class, null, [AbstractNormalizer::IGNORED_ATTRIBUTES => ['barData']])->written);
        $this->assertSame(['barData'], $normalizer->denormalize($data, $class, null, [AbstractNormalizer::IGNORED_ATTRIBUTES => ['bazData']])->written);
        $this->assertSame(['barData', 'bazData'], $normalizer->denormalize($data, $class)->written);
    }

    #[DataProvider('provideExcludedCollections')]
    public function testExcludedCollectionCannotBeWrittenThroughAnotherNameOfItsAdder(string $class, string $key, array $context)
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = $normalizer->denormalize([$key => ['ROLE_ADMIN']], $class, null, $context);

        $this->assertSame(['ROLE_USER'], $object->getCollection());
    }

    public static function provideExcludedCollections(): iterable
    {
        yield 'groups' => [ObjectWithGroupedCollection::class, 'role', ['groups' => ['user']]];
        yield 'ignored attributes' => [ObjectWithGroupedCollection::class, 'role', ['ignored_attributes' => ['roles']]];
        yield 'ignore' => [ObjectWithIgnoredCollection::class, 'role', []];
        yield 'irregular plural' => [ObjectWithGroupedPeople::class, 'persons', ['groups' => ['user']]];
        yield 'property named after the adder' => [ObjectWithRoleAndRoles::class, 'role', ['groups' => ['user']]];
    }

    public function testCollectionCanBeWrittenThroughAnotherNameOfItsAdderWhenNoneIsExcluded()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $object = $normalizer->denormalize(['role' => ['ROLE_ADMIN']], ObjectWithGroupedCollection::class, null, ['groups' => ['user', 'admin']]);
        $this->assertSame(['ROLE_USER', 'ROLE_ADMIN'], $object->getCollection());

        // the name the adder is made of doesn't own the collection
        $object = $normalizer->denormalize(['roles' => ['ROLE_ADMIN']], ObjectWithGroupedCollection::class, null, ['groups' => ['admin']]);
        $this->assertSame(['ROLE_USER', 'ROLE_ADMIN'], $object->getCollection());

        // a name that isn't a property doesn't own the collection of the property
        $object = $normalizer->denormalize(['people' => ['ROLE_ADMIN']], ObjectWithGroupedPeople::class, null, ['groups' => ['admin']]);
        $this->assertSame(['ROLE_USER', 'ROLE_ADMIN'], $object->getCollection());
    }

    public function testExclusionOfACollectionFollowsTheContextOnTheSameNormalizer()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        foreach ([false, true, false, true] as $excluded) {
            $object = $normalizer->denormalize(['role' => ['ROLE_ADMIN']], ObjectWithGroupedCollection::class, null, ['groups' => $excluded ? ['user'] : ['user', 'admin']]);

            $this->assertSame($excluded ? ['ROLE_USER'] : ['ROLE_USER', 'ROLE_ADMIN'], $object->getCollection());
        }

        $object = $normalizer->denormalize(['role' => ['ROLE_ADMIN']], ObjectWithGroupedCollection::class, null, ['ignored_attributes' => ['roles']]);
        $this->assertSame(['ROLE_USER'], $object->getCollection());
    }

    public function testAttributeNamedLikeACacheKeyDoesNotChangeWhatIsWritable()
    {
        $context = ['enable_getter_setter_extraction' => true];
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        // the name ends with the hash of the context, the way the cache keys of the writable attributes do
        $normalizer->denormalize(['email'.hash('xxh128', serialize($context)) => 'mallory@example.com'], ObjectWithEmail::class);

        $this->assertSame('alice@example.com', $normalizer->denormalize(['email' => 'alice@example.com'], ObjectWithEmail::class, null, $context)->getEmail());
    }

    public function testMetadataIsAppliedToTheRightValue()
    {
        $obj = new ObjectWithMetadata();
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));
        $normalized = $normalizer->normalize($obj);

        $this->assertSame(['name' => 'John', 'foo' => 42, 'hello' => 'Hello i am John'], $normalized);
    }

    public function testDenormalizeWithAlreadyInstantiatedObject()
    {
        $nested = new DummyFirstChildQuux('foo');
        $obj = $this->normalizer->denormalize(
            ['nested' => $nested],
            DummyWithObjectConstructor::class,
            'any'
        );

        $this->assertInstanceOf(DummyWithObjectConstructor::class, $obj);
        $this->assertSame($nested, $obj->nested);
        $this->assertSame('foo', $obj->nested->getValue());
    }

    #[DataProvider('provideDiscriminatorMapGroups')]
    public function testNormalizeConcreteDiscriminatorMapClassKeepsOwnAttributesOnly(array $groups)
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));
        $context = [AbstractNormalizer::GROUPS => $groups];

        $this->assertSame([
            'foo' => ObjectNormalizerDiscriminatorBase::FOO,
            'type' => ObjectNormalizerDiscriminatorBase::TYPE,
        ], $normalizer->normalize(new ObjectNormalizerDiscriminatorBase(), null, $context));

        $this->assertSame([
            'bar' => ObjectNormalizerDiscriminatorSub::BAR,
            'foo' => ObjectNormalizerDiscriminatorBase::FOO,
            'type' => ObjectNormalizerDiscriminatorSub::TYPE,
        ], $normalizer->normalize(new ObjectNormalizerDiscriminatorSub(), null, $context));
    }

    public static function provideDiscriminatorMapGroups(): iterable
    {
        yield 'wildcard group' => [['*']];
        yield 'no group' => [[]];
    }

    public function testDenormalizeConcreteDiscriminatorMapBaseClassAllowsMappedAttributes()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $denormalized = $normalizer->denormalize(
            ['type' => ObjectNormalizerDiscriminatorSub::TYPE, 'foo' => 'FOO', 'bar' => 'BAR'],
            ObjectNormalizerDiscriminatorBase::class,
            null,
            [AbstractNormalizer::GROUPS => ['*']]
        );

        $this->assertInstanceOf(ObjectNormalizerDiscriminatorSub::class, $denormalized);
        $this->assertSame('FOO', $denormalized->foo);
        $this->assertSame('BAR', $denormalized->bar);
    }

    public function testDenormalizeNestedDiscriminatorMapWithoutExtraAttributes()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $denormalized = $normalizer->denormalize(['type' => 'sub', 'nested_type' => 'sub_sub', 'foo' => 'FOO', 'bar' => 'BAR', 'baz' => 'BAZ'], NestedDiscriminatorBase::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertInstanceOf(NestedDiscriminatorSubSub::class, $denormalized);
        $this->assertSame('FOO', $denormalized->foo);
        $this->assertSame('BAR', $denormalized->bar);
        $this->assertSame('BAZ', $denormalized->baz);
    }

    public function testDenormalizeDiscriminatorMapWithUnrestrictedMappedClass()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $denormalized = $normalizer->denormalize(['type' => 'plain', 'bar' => 'BAR'], DiscriminatorWithIgnoredAttribute::class);

        $this->assertInstanceOf(DiscriminatorWithoutIgnoredAttribute::class, $denormalized);
        $this->assertSame('BAR', $denormalized->bar);
    }

    public function testDenormalizeDiscriminatorMapKeepsIgnoredAttributes()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $denormalized = $normalizer->denormalize(['type' => 'ignoring', 'foo' => 'FOO', 'hidden' => 'HIDDEN'], DiscriminatorWithIgnoredAttribute::class);

        $this->assertInstanceOf(DiscriminatorWithIgnoredAttribute::class, $denormalized);
        $this->assertSame('FOO', $denormalized->foo);
        $this->assertSame('hidden', $denormalized->hidden);
    }

    public function testDenormalizeReadonlyConstructorParameters()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $denormalized = $normalizer->denormalize(['foo' => 'FOO', 'bar' => 'BAR'], ReadonlyConstructorDummy::class, null, ['allow_extra_attributes' => false]);

        $this->assertSame('FOO', $denormalized->foo);
        $this->assertSame('BAR', $denormalized->bar);
    }

    public function testDenormalizeReadonlyConstructorParametersWithConstructorExtractionDisabled()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $this->expectException(MissingConstructorArgumentsException::class);

        $normalizer->denormalize(['foo' => 'FOO', 'bar' => 'BAR'], ReadonlyConstructorDummy::class, null, ['enable_constructor_extraction' => false]);
    }

    public function testDenormalizeReadonlyPropertyNotInTheConstructorOfTheChildClass()
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()));

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("foo" is unknown).');

        $normalizer->denormalize(['foo' => 'FOO', 'baz' => 'BAZ'], ReadonlyConstructorChildDummy::class, null, ['allow_extra_attributes' => false]);
    }

    public function testDenormalizeIgnoresUndeclaredPropertyPathIndexWithMagicSetter()
    {
        $object = new class {
            public $values = [];

            public function __set($name, $value): void
            {
            }
        };

        (new ObjectNormalizer())->denormalize(['values[first]' => 'foo'], $object::class, 'json', [
            'object_to_populate' => $object,
            'ignored_attributes' => ['values'],
        ]);

        $this->assertSame([], $object->values);
    }

    public function testDenormalizeWritesPublicPropertyRatherThanMethodOfSameName()
    {
        $object = new class {
            public $refund = false;
            public $refunded = false;

            public function refund($notify)
            {
                $this->refunded = true;
            }
        };

        (new ObjectNormalizer())->denormalize(['refund' => true], $object::class, 'json', [
            'object_to_populate' => $object,
        ]);

        $this->assertTrue($object->refund);
        $this->assertFalse($object->refunded);
    }

    public function testDenormalizeWritesMagicPropertyRatherThanMethodOfSameName()
    {
        $object = new class {
            public $data = [];
            public $deleted = false;

            public function __set($name, $value): void
            {
                $this->data[$name] = $value;
            }

            public function delete($confirm)
            {
                $this->deleted = true;
            }
        };

        (new ObjectNormalizer())->denormalize(['delete' => true], $object::class, 'json', [
            'object_to_populate' => $object,
        ]);

        $this->assertSame(['delete' => true], $object->data);
        $this->assertFalse($object->deleted);
    }

    public function testDenormalizeDoesNotCallMethodNamedAfterConstructorArgument()
    {
        $object = new class(1) {
            public $calls = 0;
            private $amount;

            public function __construct($amount)
            {
                $this->amount = $amount;
            }

            public function amount($multiplier)
            {
                ++$this->calls;
            }
        };

        (new ObjectNormalizer())->denormalize(['amount' => 2], $object::class, 'json', [
            'object_to_populate' => $object,
        ]);

        $this->assertSame(0, $object->calls);
    }

    public function testDenormalizeDoesNotCallMethodNamedAfterAdder()
    {
        $object = new class {
            public $calls = [];

            public function addRefund($refund)
            {
                $this->calls[] = 'addRefund';
            }

            public function removeRefund($refund)
            {
                $this->calls[] = 'removeRefund';
            }

            public function refund($amount)
            {
                $this->calls[] = 'refund';
            }
        };

        (new ObjectNormalizer())->denormalize(['refund' => 5], $object::class, 'json', [
            'object_to_populate' => $object,
        ]);

        $this->assertSame([], $object->calls);
    }

    public function testDenormalizeCallsMethodOfSameNameWhenGetterSetterExtractionIsEnabled()
    {
        $object = new class {
            public $calls = [];

            public function refund($amount)
            {
                $this->calls[] = $amount;
            }
        };

        (new ObjectNormalizer())->denormalize(['refund' => 5], $object::class, 'json', [
            'object_to_populate' => $object,
            'enable_getter_setter_extraction' => true,
        ]);

        $this->assertSame([5], $object->calls);
    }

    public function testDenormalizePropertyPathResolvesLeafTypes()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();
        $person->company->address = new PropertyPathAddress();
        $person->company->address->zip = '75001';

        $serializer->denormalize([
            'name' => 'Jane Doe',
            'company_name' => 'Acme Inc.',
            'company_secret' => 'top-secret',
            'company_year' => 2001,
            'company_founded_at' => '2001-02-03',
            'company_city' => 'Paris',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractNormalizer::CALLBACKS => [
                'company.name' => static fn (string $value) => strtoupper($value),
            ],
        ]);

        $this->assertSame('Jane Doe', $person->name);
        $this->assertSame('ACME INC.', $person->company->name);
        $this->assertSame('top-secret', $person->company->secret);
        $this->assertSame(2001, $person->company->year);
        $this->assertEquals(new \DateTimeImmutable('2001-02-03'), $person->company->foundedAt);
        $this->assertSame('Paris', $person->company->address->city);
        $this->assertSame('75001', $person->company->address->zip);
    }

    public function testDenormalizePropertyPathObjectLeafAndDeepObjectToPopulate()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();
        $existingAddress = new PropertyPathAddress();
        $existingAddress->city = 'Old';
        $existingAddress->zip = '75001';
        $person->company->address = $existingAddress;

        $serializer->denormalize([
            'company_address' => ['city' => 'Lyon'],
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertSame($existingAddress, $person->company->address);
        $this->assertSame('Lyon', $person->company->address->city);
        $this->assertSame('75001', $person->company->address->zip);
    }

    public function testDenormalizePropertyPathDoesNotReDenormalizeExistingParent()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-type-mapping.yaml'));
        $extractor = new PropertyInfoExtractor([new ReflectionExtractor()], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor);
        $parentDenormalizerCalled = false;
        $parentDenormalizer = new class($parentDenormalizerCalled) implements DenormalizerInterface {
            public function __construct(private bool &$called)
            {
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                $this->called = true;

                return new PropertyPathCompany();
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return PropertyPathCompany::class === $type;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [PropertyPathCompany::class => true];
            }
        };

        $serializer = new Serializer([$parentDenormalizer, new DateTimeNormalizer(), new ArrayDenormalizer(), $normalizer]);

        $person = new PropertyPathPerson();
        $existingCompany = new PropertyPathCompany();
        $person->company = $existingCompany;

        $serializer->denormalize([
            'company_founded_at' => '2001-02-03',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
        ]);

        $this->assertFalse($parentDenormalizerCalled);
        $this->assertSame($existingCompany, $person->company);
        $this->assertEquals(new \DateTimeImmutable('2001-02-03'), $person->company->foundedAt);
    }

    public function testDenormalizePropertyPathPreservesExistingParentsAcrossTypes()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        // Interface-typed parent: typed member declared on interface + extra member on concrete class
        $person = new PropertyPathPerson();
        $concrete = new PropertyPathCompany();
        $person->companyInterface = $concrete;
        $serializer->denormalize([
            'interface_founded_at' => '2020-05-06T00:00:00+00:00',
            'interface_extra' => 'kept',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['interface'],
        ]);
        $this->assertSame($concrete, $person->companyInterface);
        $this->assertEquals(new \DateTimeImmutable('2020-05-06T00:00:00+00:00'), $concrete->foundedAt);
        $this->assertSame('kept', $concrete->extra);

        // Union-typed parent holding second member
        $person = new PropertyPathPerson();
        $other = new PropertyPathOther();
        $person->companyUnion = $other;
        $serializer->denormalize([
            'union_name' => 'Other Corp',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['union'],
        ]);
        $this->assertSame($other, $person->companyUnion);
        $this->assertSame('Other Corp', $other->name);

        // Deep array parent preserves existing sibling keys
        $person = new PropertyPathPerson();
        $person->data = ['a' => ['keep' => 1, 'y' => 2]];
        $serializer->denormalize([
            'nested_y' => 99,
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['array'],
        ]);
        $this->assertSame(['a' => ['keep' => 1, 'y' => 99]], $person->data);

        // stdClass and ArrayObject parents
        $person = new PropertyPathPerson();
        $person->stdCompany = (object) ['name' => 'Old'];
        $person->arrayObjectCompany = new \ArrayObject();
        $serializer->denormalize([
            'std_name' => 'Std Corp',
            'array_object_name' => 'Arr Corp',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['dynamic'],
        ]);
        $this->assertSame('Std Corp', $person->stdCompany->name);
        $this->assertSame('Arr Corp', $person->arrayObjectCompany['name']);
    }

    public function testDenormalizePropertyPathNullSafe()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        // Null company + null input for non-nullable leaf string does not throw
        $person = new PropertyPathPerson();
        $serializer->denormalize([
            'nullsafe_company_name' => null,
            'nullsafe_company_founded_at' => null,
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['nullsafe'],
        ]);
        $this->assertNull($person->company);

        // Existing company still denormalizes leaf date through nullsafe path
        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();
        $serializer->denormalize([
            'nullsafe_company_name' => 'Acme',
            'nullsafe_company_founded_at' => '2021-01-02T00:00:00+00:00',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['nullsafe'],
        ]);
        $this->assertSame('Acme', $person->company->name);
        $this->assertEquals(new \DateTimeImmutable('2021-01-02T00:00:00+00:00'), $person->company->foundedAt);

        // Default constructor instance is kept when nullsafe leaf receives null
        $defaultPerson = $serializer->denormalize([
            'company_founded_at' => null,
        ], PropertyPathPersonWithDefaultCompany::class, 'json', [
            AbstractNormalizer::GROUPS => ['api'],
        ]);
        $this->assertInstanceOf(PropertyPathCompany::class, $defaultPerson->company);
        $this->assertNull($defaultPerson->company->foundedAt);
    }

    public function testDenormalizePropertyPathCollectionsAndWriteTargetAdaptation()
    {
        if (!class_exists(PhpDocParser::class)) {
            $this->markTestSkipped('phpstan/phpdoc-parser required for this test');
        }

        $serializer = $this->createPropertyPathTypeSerializer(true);

        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();
        $person->companies = ['primary' => new PropertyPathCompany()];
        $person->companyCollection = new \ArrayObject([new PropertyPathCompany()]);

        $serializer->denormalize([
            'primary_founded_at' => '2019-03-04T00:00:00+00:00',
            'collection_founded_at' => '2018-07-08T00:00:00+00:00',
            'company_tags' => [['label' => 'php'], ['label' => 'symfony']],
            'company_array_tags' => [['label' => 'array-tag']],
            'primary_tags' => [['label' => 'grouped']],
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api', 'collection'],
        ]);

        $this->assertEquals(new \DateTimeImmutable('2019-03-04T00:00:00+00:00'), $person->companies['primary']->foundedAt);
        $this->assertEquals(new \DateTimeImmutable('2018-07-08T00:00:00+00:00'), $person->companyCollection[0]->foundedAt);

        $this->assertInstanceOf(PropertyPathTagCollection::class, $person->company->tags);
        $this->assertCount(2, $person->company->tags);
        $this->assertInstanceOf(PropertyPathTag::class, $person->company->tags[0]);
        $this->assertSame('php', $person->company->tags[0]->label);

        $this->assertIsArray($person->company->getArrayTags());
        $this->assertCount(1, $person->company->getArrayTags());
        $this->assertSame('array-tag', $person->company->getArrayTags()[0]->label);

        $this->assertInstanceOf(PropertyPathTagCollection::class, $person->tagGroups['primary']);
        $this->assertSame('grouped', $person->tagGroups['primary'][0]->label);
    }

    public function testDenormalizePropertyPathShapesAndGenerics()
    {
        if (!class_exists(PhpDocParser::class)) {
            $this->markTestSkipped('phpstan/phpdoc-parser required for this test');
        }

        $serializer = $this->createPropertyPathTypeSerializer(true);

        $person = new PropertyPathPerson();
        $person->shapedCompany = (object) ['foundedAt' => null];
        $person->box = new PropertyPathBox();
        $person->box->item = new PropertyPathCompany();
        $person->boundedBox = new PropertyPathBoundedBox();
        $person->boundedBox->item = new PropertyPathCompany();

        $serializer->denormalize([
            'meta_founded_at' => '2022-09-10T00:00:00+00:00',
            'meta_unknown' => 'raw-value',
            'shaped_founded_at' => '2023-11-12T00:00:00+00:00',
            'box_founded_at' => '2024-01-15T00:00:00+00:00',
            'bounded_box_founded_at' => '2025-02-16T00:00:00+00:00',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['shape', 'generic'],
        ]);

        $this->assertEquals(new \DateTimeImmutable('2022-09-10T00:00:00+00:00'), $person->meta['foundedAt']);
        $this->assertSame('raw-value', $person->meta['unknown']);
        $this->assertEquals(new \DateTimeImmutable('2023-11-12T00:00:00+00:00'), $person->shapedCompany->foundedAt);
        $this->assertEquals(new \DateTimeImmutable('2024-01-15T00:00:00+00:00'), $person->box->item->foundedAt);
        $this->assertEquals(new \DateTimeImmutable('2025-02-16T00:00:00+00:00'), $person->boundedBox->item->foundedAt);
    }

    public function testDenormalizePropertyPathHonorsLeafIsNullAllowed()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();

        $serializer->denormalize([
            'company_nullable_label' => null,
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
        ]);

        $this->assertNull($person->company->nullableLabel);
    }

    public function testDenormalizePropertyPathTypeEnforcementAndContextOptions()
    {
        $serializer = $this->createPropertyPathTypeSerializer();

        // Type mismatch throws with deserialization_path
        $person = new PropertyPathPerson();
        $person->company = new PropertyPathCompany();
        try {
            $serializer->denormalize([
                'company_year' => '2020',
            ], PropertyPathPerson::class, 'json', [
                AbstractNormalizer::OBJECT_TO_POPULATE => $person,
                AbstractNormalizer::GROUPS => ['api'],
            ]);
            $this->fail('Expected NotNormalizableValueException.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('company.year', $e->getPath());
        }

        // DISABLE_TYPE_ENFORCEMENT allows PHP coercion
        $serializer->denormalize([
            'company_year' => '2020',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true,
        ]);
        $this->assertSame(2020, $person->company->year);

        // SKIP_INVALID_ATTRIBUTES skips bad leaf while applying valid ones
        $serializer->denormalize([
            'company_name' => 'Valid',
            'company_founded_at' => 'not-a-date',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractNormalizer::SKIP_INVALID_ATTRIBUTES => true,
        ]);
        $this->assertSame('Valid', $person->company->name);
        $this->assertNull($person->company->foundedAt);

        // COLLECT_DENORMALIZATION_ERRORS collects leaf error
        try {
            $serializer->denormalize([
                'company_founded_at' => 'not-a-date',
            ], PropertyPathPerson::class, 'json', [
                AbstractNormalizer::OBJECT_TO_POPULATE => $person,
                AbstractNormalizer::GROUPS => ['api'],
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            $this->fail('Expected PartialDenormalizationException.');
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(1, $e->getNotNormalizableValueErrors());
            $this->assertSame('company.foundedAt', $e->getNotNormalizableValueErrors()[0]->getPath());
        }

        // groups, ignored_groups, attributes, allow_extra_attributes apply as usual
        $person->company->name = 'Before';
        $serializer->denormalize([
            'company_name' => 'IgnoredByGroup',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::IGNORED_GROUPS => ['api'],
        ]);
        $this->assertSame('Before', $person->company->name);

        $serializer->denormalize([
            'name' => 'AllowedOnly',
            'company_name' => 'FilteredOut',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractNormalizer::ATTRIBUTES => ['name'],
        ]);
        $this->assertSame('AllowedOnly', $person->name);
        $this->assertSame('Before', $person->company->name);

        $this->expectException(ExtraAttributesException::class);
        $serializer->denormalize([
            'company_name' => 'Rejected',
            'unknown' => 'nope',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['api'],
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);
    }

    public function testDenormalizePropertyPathIgnoresInvalidOrEscapedPathsInTypeResolution()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-type-mapping.yaml'));
        $extractor = new PropertyInfoExtractor([new ReflectionExtractor()], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $written = [];
        $normalizer = new class($written, $classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), $extractor) extends AbstractObjectNormalizer {
            public function __construct(private array &$written, ClassMetadataFactoryInterface $classMetadataFactory, NameConverterInterface $nameConverter, PropertyTypeExtractorInterface $extractor)
            {
                parent::__construct($classMetadataFactory, $nameConverter, $extractor);
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return null;
            }

            protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
            {
                $this->written[$attribute] = $value;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [PropertyPathPerson::class => true];
            }
        };

        $normalizer->denormalize([
            'invalid_path' => 'raw-invalid',
            'escaped_path' => 'raw-escaped',
        ], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::GROUPS => ['invalid'],
        ]);

        $this->assertSame([
            'company..invalid' => 'raw-invalid',
            'foo\.bar' => 'raw-escaped',
        ], $written);
    }

    public function testDenormalizePropertyPathOfMappedClassKeepsTheTypeOfTheExistingObject()
    {
        $classMetadataFactory = new ClassMetadataFactory(new LoaderChain([new AttributeLoader(), new YamlFileLoader(__DIR__.'/../Fixtures/property-path-type-mapping.yaml')]));
        $extractor = new PropertyInfoExtractor([new ReflectionExtractor()], [new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor, new ClassDiscriminatorFromClassMetadata($classMetadataFactory));

        $person = new PropertyPathPerson();
        $person->pet = new PropertyPathDog();

        (new Serializer([$normalizer]))->denormalize(['pet_size' => 'big'], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['pet'],
        ]);

        $this->assertSame('big', $person->pet->size);
    }

    public function testDenormalizePropertyPathWithMissingIndexAndDeepObjectToPopulate()
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-type-mapping.yaml'));
        $extractor = new PropertyInfoExtractor([new ReflectionExtractor()], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $propertyAccessor = PropertyAccess::createPropertyAccessorBuilder()->enableExceptionOnInvalidIndex()->getPropertyAccessor();
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), $propertyAccessor, $extractor);

        $person = (new Serializer([new DateTimeNormalizer(), $normalizer]))->denormalize(['first_date' => '2020-01-02T00:00:00+00:00'], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::GROUPS => ['dates'],
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertEquals(['first' => new \DateTimeImmutable('2020-01-02T00:00:00+00:00')], $person->dates);
    }

    public function testDenormalizeDoesNotFollowUndeclaredPropertyPaths()
    {
        $normalizer = new class(null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()])) extends AbstractObjectNormalizer {
            public array $written = [];

            public function getSupportedTypes(?string $format): array
            {
                return ['object' => true];
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return null;
            }

            protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
            {
                $this->written[$attribute] = $value;
            }
        };

        $normalizer->denormalize(['company.name' => 123], PropertyPathPerson::class, 'json');

        $this->assertSame(['company.name' => 123], $normalizer->written);
    }

    public function testDenormalizePropertyPathWithUnknownClassInPhpDoc()
    {
        $person = new PropertyPathPerson();
        $person->undocumented = new PropertyPathOther();

        $this->createPropertyPathTypeSerializer()->denormalize(['undocumented_name' => 'Acme'], PropertyPathPerson::class, 'json', [
            AbstractNormalizer::OBJECT_TO_POPULATE => $person,
            AbstractNormalizer::GROUPS => ['undocumented'],
        ]);

        $this->assertSame('Acme', $person->undocumented->name);
    }

    private function createPropertyPathTypeSerializer(bool $withPhpStan = false): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/property-path-type-mapping.yaml'));
        $typeExtractors = $withPhpStan
            ? [new PhpStanExtractor(), new PhpDocExtractor(), new ReflectionExtractor()]
            : [new PhpDocExtractor(), new ReflectionExtractor()];
        $extractor = new PropertyInfoExtractor([new ReflectionExtractor()], $typeExtractors);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor);

        return new Serializer([new DateTimeNormalizer(), new ArrayDenormalizer(), $normalizer]);
    }
}

class ProxyObjectDummy extends ObjectDummy
{
    public $unwantedProperty;
}

class ScalarPropertiesDummy
{
    public int $quantity;
    public float $price;
    public string $code;
    public bool $available;
}

class ObjectConstructorDummy
{
    protected $foo;
    public $bar;
    private $baz;

    public function __construct($foo, $bar, $baz)
    {
        $this->foo = $foo;
        $this->bar = $bar;
        $this->baz = $baz;
    }

    public function getFoo()
    {
        return $this->foo;
    }

    public function isBaz()
    {
        return $this->baz;
    }

    public function otherMethod()
    {
        throw new \RuntimeException('Dummy::otherMethod() should not be called');
    }
}

abstract class ObjectSerializerNormalizer implements SerializerInterface, NormalizerInterface
{
}

class ObjectConstructorOptionalArgsDummy
{
    protected $foo;
    public $bar;
    private $baz;

    public function __construct($foo, $bar = [], $baz = [])
    {
        $this->foo = $foo;
        $this->bar = $bar;
        $this->baz = $baz;
    }

    public function getFoo()
    {
        return $this->foo;
    }

    public function getBaz()
    {
        return $this->baz;
    }

    public function otherMethod()
    {
        throw new \RuntimeException('Dummy::otherMethod() should not be called');
    }
}

class ObjectConstructorArgsWithDefaultValueDummy
{
    protected $foo;
    protected $bar;

    public function __construct($foo = [], $bar = null)
    {
        $this->foo = $foo;
        $this->bar = $bar;
    }

    public function getFoo()
    {
        return $this->foo;
    }

    public function getBar()
    {
        return $this->bar;
    }

    public function otherMethod()
    {
        throw new \RuntimeException('Dummy::otherMethod() should not be called');
    }
}

class ObjectWithStaticPropertiesAndMethods
{
    public $foo = 'K';
    public static $bar = 'A';

    public static function getBaz()
    {
        return 'L';
    }
}

class ObjectWithStaticMethodWithGroups
{
    #[Groups('test')]
    public static function getBaz()
    {
        return 'L';
    }
}

class ObjectTypeHinted
{
    public function setFoo(array $f)
    {
    }
}

class ObjectOuter
{
    public $foo;
    public $bar;
    /**
     * @var ObjectInner
     */
    private $inner;
    private $date;

    /**
     * @var ObjectInner[]
     */
    private $inners;

    public function getInner()
    {
        return $this->inner;
    }

    public function setInner(ObjectInner $inner)
    {
        $this->inner = $inner;
    }

    public function setDate(\DateTimeInterface $date)
    {
        $this->date = $date;
    }

    public function getDate()
    {
        return $this->date;
    }

    public function setInners(array $inners)
    {
        $this->inners = $inners;
    }

    public function getInners()
    {
        return $this->inners;
    }
}

class ObjectInner
{
    public $foo;
    public $bar;
}

class ObjectWithArrayProperty
{
    public array $values = [];
}

class ObjectWithNullableInner
{
    public ?ObjectInner $inner = null;
}

class ObjectWithUninitializedInner
{
    public ObjectInner $inner;
}

class Order
{
    private ?int $Lineid = null;
}

class OrderLine
{
    public ?int $id = null;
}

class LazyObjectInner extends ObjectInner
{
    public function __get($name)
    {
        if ('foo' === $name) {
            return $this->foo = 123;
        }
    }

    public function __isset($name): bool
    {
        return 'foo' === $name;
    }
}

class ObjectWithGroupedMagicGetPrivateProperty
{
    #[Groups(['read'])]
    private string $foo = 'foo';

    public function __get($name)
    {
        return 'foo';
    }
}

class DummyWithConstructorObject
{
    private $id;
    private $inner;

    public function __construct($id, ObjectInner $inner)
    {
        $this->id = $id;
        $this->inner = $inner;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getInner()
    {
        return $this->inner;
    }
}

class DummyWithConstructorInexistingObject
{
    public function __construct($id, Unknown $unknown)
    {
    }
}

class JsonNumber
{
    /**
     * @var float
     */
    public $number;
}

class JsonIntOrFloat
{
    /**
     * @var int|float
     */
    public $number;

    /**
     * @var int|float|null
     */
    public $nullableNumber;
}

class DummyWithConstructorObjectAndDefaultValue
{
    private $foo;
    private $inner;

    public function __construct($foo = 'a', ?ObjectInner $inner = null)
    {
        $this->foo = $foo;
        $this->inner = $inner;
    }

    public function getFoo()
    {
        return $this->foo;
    }

    public function getInner()
    {
        return $this->inner;
    }
}

class ObjectWithUpperCaseAttributeNames
{
    private $Foo = 'Foo';
    public $Bar = 'BarBar';

    public function getFoo()
    {
        return $this->Foo;
    }
}

class DummyWithNullableConstructorObject
{
    private $id;
    private $inner;

    public function __construct($id, ?ObjectConstructorDummy $inner)
    {
        $this->id = $id;
        $this->inner = $inner;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getInner()
    {
        return $this->inner;
    }
}

class ObjectDummyWithIgnoreAttributeAndPrivateProperty
{
    public $foo = 'foo';

    #[Ignore]
    public $ignored = 'ignored';

    private $private = 'private';
}

class ObjectWithAccessorishMethods
{
    private $accessorishCalled = false;

    public function isAccessorishCalled()
    {
        return $this->accessorishCalled;
    }

    public function cancel()
    {
        $this->accessorishCalled = true;
    }

    public function hash()
    {
        $this->accessorishCalled = true;
    }

    public function canTell()
    {
        return true;
    }

    public function getClass()
    {
        return true;
    }

    public function hasResponsibility()
    {
        return true;
    }

    public function get_foo()
    {
        return 'bar';
    }

    public function get123()
    {
        return 321;
    }

    public function gettings()
    {
        $this->accessorishCalled = true;
    }

    public function settings()
    {
        $this->accessorishCalled = true;
    }

    public function isolate()
    {
        $this->accessorishCalled = true;
    }
}

#[DiscriminatorMap(
    typeProperty: 'type',
    mapping: [
        'type_a' => DiscriminatorDummyTypeA::class,
        'type_b' => DiscriminatorDummyTypeB::class,
    ]
)]
interface DiscriminatorDummyInterface
{
}

class DiscriminatorDummyTypeA implements DiscriminatorDummyInterface
{
}

class DiscriminatorDummyTypeB implements DiscriminatorDummyInterface
{
}

#[DiscriminatorMap(typeProperty: 'objectType', mapping: ['type_a' => CamelCaseDiscriminatorDummyTypeA::class])]
abstract class CamelCaseDiscriminatorDummy
{
    public ?string $someValue = null;
}

class CamelCaseDiscriminatorDummyTypeA extends CamelCaseDiscriminatorDummy
{
}

#[DiscriminatorMap(typeProperty: 'kind', mapping: ['type_a' => SerializedNameDiscriminatorDummyTypeA::class])]
abstract class SerializedNameDiscriminatorDummy
{
    #[SerializedName('@kind')]
    public string $kind = 'type_a';
}

class SerializedNameDiscriminatorDummyTypeA extends SerializedNameDiscriminatorDummy
{
}

class ObjectWithPropertyAndAllAccessorMethods
{
    public function __construct(
        private $foo,
    ) {
    }

    public function canFoo()
    {
        return 'canFoo';
    }

    public function getFoo()
    {
        return $this->foo;
    }

    public function hasFoo()
    {
        return 'hasFoo';
    }

    public function isFoo()
    {
        return 'isFoo';
    }
}

class ObjectWithPropertyAndAccessorSameName
{
    public function __construct(
        public $foo,
        private $getFoo,
        private $canFoo = null,
        private $hasFoo = null,
        private $isFoo = null,
    ) {
    }

    public function getFoo()
    {
        return $this->getFoo;
    }

    public function canFoo()
    {
        return $this->canFoo;
    }

    public function hasFoo()
    {
        return $this->hasFoo;
    }

    public function isFoo()
    {
        return $this->isFoo;
    }
}

class ChildExtendsObjectWithPropertyAndAccessorSameName extends ObjectWithPropertyAndAccessorSameName
{
}

class ChildWithPropertySameAsParentMethod extends ObjectWithPropertyAndAllAccessorMethods
{
    private $canFoo;
    private $getFoo;
    private $hasFoo;
    private $isFoo;
}

class ObjectWithPropertyHasserAndIsser
{
    public function __construct(
        private $foo,
    ) {
    }

    public function hasFoo()
    {
        return 'hasFoo';
    }

    public function isFoo()
    {
        return 'isFoo';
    }
}

class ObjectWithPropertyIsserAndHasser
{
    public function __construct(
        private $foo,
    ) {
    }

    public function isFoo()
    {
        return 'isFoo';
    }

    public function hasFoo()
    {
        return 'hasFoo';
    }
}

class ObjectWithIsPrefixedPropertyOnly
{
    public function __construct(
        private bool $isPublished,
    ) {
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }
}

class ObjectWithIsPrefixedPropertyAndPublishedGetter
{
    public function __construct(
        private bool $isPublished,
        private string $published,
    ) {
    }

    public function getPublished(): string
    {
        return $this->published;
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }
}

class GroupDummyWithIsPrefixedPropertyAndPublishedGetter
{
    private bool $isPublished = true;
    private string $published = 'live';

    #[Groups(['test'])]
    public function isPublished(): bool
    {
        return $this->isPublished;
    }

    public function getPublished(): string
    {
        return $this->published;
    }
}

class ObjectWithPublicPublishedPropertyAndIsser
{
    public string $published;

    public function __construct(string $published)
    {
        $this->published = $published;
    }

    public function isPublished(): bool
    {
        return '' !== $this->published;
    }
}

class ObjectWithPrivatePublishedAndIsser
{
    public function __construct(
        private bool $published,
    ) {
    }

    public function isPublished(): bool
    {
        return $this->published;
    }
}

class ObjectWithIsserAndPublicPropertyNoGetter
{
    public string $published;

    public function __construct(
        private bool $isPublished,
        string $published,
    ) {
        $this->published = $published;
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }
}

class ObjectWithIsPrefixedPropertiesAndSetters
{
    public function __construct(
        private bool $isPublished,
        private bool $hasChildren,
    ) {
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }

    public function setIsPublished(bool $isPublished): void
    {
        $this->isPublished = $isPublished;
    }

    public function hasChildren(): bool
    {
        return $this->hasChildren;
    }

    public function setHasChildren(bool $hasChildren = true): static
    {
        $this->hasChildren = $hasChildren;

        return $this;
    }
}

class ObjectWithAccessorsSetterOnIsPrefixedProperty
{
    #[WithAccessors(setter: 'enable')]
    private bool $isEnabled = true;

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function enable(bool $enabled = true): static
    {
        $this->isEnabled = $enabled;

        return $this;
    }
}

class ObjectWithAcronymGetters
{
    private string $url = 'https://symfony.com';
    private int $id = 42;

    public function getURL(): string
    {
        return $this->url;
    }

    #[SerializedName('identifier')]
    public function getID(): int
    {
        return $this->id;
    }
}

class ObjectWithUppercaseAccessorPrefixes
{
    private string $foo = 'foo';

    public function GetFoo(): string
    {
        return $this->foo;
    }

    public function ISBN(): string
    {
        return '978-2-1234-5680-3';
    }
}

class ObjectWithAccessorsOnGettersWithUppercaseLetters
{
    #[WithAccessors(getter: 'getURL')]
    private string $url = 'https://symfony.com';

    #[WithAccessors(getter: 'ISBN')]
    private string $isbn = '978-2-1234-5680-3';

    public function getURL(): string
    {
        return $this->url;
    }

    public function ISBN(): string
    {
        return $this->isbn;
    }
}

class ObjectWithMethodSameNameThanProperty
{
    public function __construct(
        private $shouldDoThing,
    ) {
    }

    #[Groups(['Default', 'foo'])]
    public function shouldDoThing()
    {
        return $this->shouldDoThing;
    }
}

class ObjectWithIgnoredMethodSameNameAsProperty
{
    public string $visible;

    private $ignored;

    public function __construct(string $ignored, string $visible)
    {
        $this->ignored = $ignored;
        $this->visible = $visible;
    }

    #[Ignore]
    public function ignored()
    {
        return $this->ignored;
    }
}

class ObjectWithIgnoredMethodSameNameAsPropertyWithGroups
{
    public string $visibleDefault;
    public string $visibleGroup;

    private $ignored;

    public function __construct(string $ignored, string $visibleDefault, string $visibleGroup)
    {
        $this->ignored = $ignored;
        $this->visibleDefault = $visibleDefault;
        $this->visibleGroup = $visibleGroup;
    }

    #[Ignore]
    public function ignored()
    {
        return $this->ignored;
    }

    #[Groups(['group1'])]
    public function visibleGroup()
    {
        return $this->visibleGroup;
    }
}

class ObjectWithIgnoredGetterSameNameAsProperty
{
    public string $name = 'foo';

    #[Ignore]
    public function getName(): string
    {
        return $this->name;
    }
}

class NameConverterTestDummy
{
    public function __construct(
        public readonly int $someCamelCaseProperty = 0,
    ) {
    }
}

class NameConverterRawKeyDummy
{
    #[Groups(['a'])]
    public int $someCamelCaseProperty = 0;

    #[Groups(['b'])]
    public int $otherCamelCaseProperty = 0;

    #[Ignore]
    public int $ignoredCamelCaseProperty = 0;
}

class NameConverterTestDummyMultiple
{
    public function __construct(
        public readonly int $someCamelCaseProperty = 0,
        public readonly int $anotherProperty = 0,
    ) {
    }
}

class SerializerConstructorTypeConversionDummy
{
    /** @var list<string> */
    private array $attributes;

    public function __construct(string $attributes = '')
    {
        $this->attributes = $attributes ? explode(',', $attributes) : [];
    }

    public function isAttributeAllowed(string $attribute): bool
    {
        return !\in_array($attribute, $this->attributes, true);
    }
}

class ObjectWithMetadata
{
    private int $foo;
    private string $name;

    public function __construct()
    {
        $this->foo = 42;
        $this->name = 'John';
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getFoo(): int
    {
        return $this->foo;
    }

    #[Ignore]
    public function isEqualTo(self $test): bool
    {
        return $this->name === $test->getName();
    }

    public function getHello(): string
    {
        return 'Hello i am '.$this->getName();
    }
}

class NullableArrayWithObjectsDummy
{
    public function __construct(
        /** @var NullableArrayItemDummy[] */
        public ?array $items = null,
    ) {
    }
}

class NullablePropertiesWithNonNullablePhpDocDummy
{
    /** @var ObjectTypedDummy The object */
    public ?ObjectTypedDummy $object = null;

    /** @var ObjectTypedDummy[] The objects */
    public ?array $array = null;

    /** @var int The number */
    public ?int $int = null;

    /** @var int The number */
    public mixed $mixed = 1;

    /** @var ObjectTypedDummy The object */
    public $withSetter;

    /** @var int The number */
    public $untyped;

    /** @var int The number */
    private ?int $withNonNullableSetter = null;

    public function setWithSetter(?ObjectTypedDummy $withSetter): void
    {
        $this->withSetter = $withSetter;
    }

    public function setWithNonNullableSetter(int $withNonNullableSetter): void
    {
        $this->withNonNullableSetter = $withNonNullableSetter;
    }
}

class NullableArrayItemDummy
{
    public function __construct(
        public string $name,
    ) {
    }
}

class ObjectTypedDummy
{
    public string $name;
}

#[DiscriminatorMap(
    typeProperty: 'type',
    mapping: [
        ObjectNormalizerDiscriminatorBase::TYPE => ObjectNormalizerDiscriminatorBase::class,
        ObjectNormalizerDiscriminatorSub::TYPE => ObjectNormalizerDiscriminatorSub::class,
    ],
)]
class ObjectNormalizerDiscriminatorBase
{
    public const TYPE = 'base';
    public const FOO = 'foo';
    public const BAZ = 'baz';

    public string $foo = self::FOO;

    #[Ignore]
    public string $baz = self::BAZ;
}

class ObjectNormalizerDiscriminatorSub extends ObjectNormalizerDiscriminatorBase
{
    public const TYPE = 'sub';
    public const BAR = 'bar';

    public string $bar = self::BAR;
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'base' => NestedDiscriminatorBase::class,
    'sub' => NestedDiscriminatorSub::class,
])]
class NestedDiscriminatorBase
{
    public string $foo = 'foo';
}

#[DiscriminatorMap(typeProperty: 'nested_type', mapping: [
    'sub' => NestedDiscriminatorSub::class,
    'sub_sub' => NestedDiscriminatorSubSub::class,
])]
class NestedDiscriminatorSub extends NestedDiscriminatorBase
{
    public string $bar = 'bar';
}

class NestedDiscriminatorSubSub extends NestedDiscriminatorSub
{
    public string $baz = 'baz';
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'ignoring' => DiscriminatorWithIgnoredAttribute::class,
    'plain' => DiscriminatorWithoutIgnoredAttribute::class,
])]
class DiscriminatorWithIgnoredAttribute
{
    public string $foo = 'foo';

    #[Ignore]
    public string $hidden = 'hidden';
}

class DiscriminatorWithoutIgnoredAttribute
{
    public string $bar = 'bar';
}

class ReadonlyConstructorDummy
{
    public readonly string $bar;

    public function __construct(
        public readonly string $foo,
        string $bar = 'bar',
    ) {
        $this->bar = $bar;
    }
}

class ReadonlyConstructorChildDummy extends ReadonlyConstructorDummy
{
    public function __construct(
        public readonly string $baz,
    ) {
        parent::__construct('parent');
    }
}

class ObjectWithGroupedCollection
{
    #[Groups(['admin'])]
    private $roles = ['ROLE_USER'];

    #[Groups(['user'])]
    public function getRole(): string
    {
        return $this->roles[0];
    }

    #[Groups(['admin'])]
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function addRole(string $role): void
    {
        $this->roles[] = $role;
    }

    public function removeRole(string $role): void
    {
    }

    public function getCollection(): array
    {
        return $this->roles;
    }
}

class ObjectWithIgnoredCollection
{
    #[Ignore]
    private $roles = ['ROLE_USER'];

    public function getRole(): string
    {
        return $this->roles[0];
    }

    #[Ignore]
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function addRole(string $role): void
    {
        $this->roles[] = $role;
    }

    public function removeRole(string $role): void
    {
    }

    #[Ignore]
    public function getCollection(): array
    {
        return $this->roles;
    }
}

class ObjectWithGroupedPeople
{
    #[Groups(['admin'])]
    private $people = ['ROLE_USER'];

    #[Groups(['user'])]
    public function getPersons(): array
    {
        return $this->people;
    }

    #[Groups(['admin'])]
    public function getPeople(): array
    {
        return $this->people;
    }

    public function addPerson(string $person): void
    {
        $this->people[] = $person;
    }

    public function removePerson(string $person): void
    {
    }

    #[Ignore]
    public function getCollection(): array
    {
        return $this->people;
    }
}

class ObjectWithRoleAndRoles
{
    #[Groups(['user'])]
    public $role = 'ROLE_USER';

    #[Groups(['admin'])]
    private $roles = ['ROLE_USER'];

    #[Groups(['admin'])]
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function addRole(string $role): void
    {
        $this->roles[] = $role;
    }

    public function removeRole(string $role): void
    {
    }

    #[Ignore]
    public function getCollection(): array
    {
        return $this->roles;
    }
}

class ObjectWithEmail
{
    private ?string $email = null;

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }
}

interface PropertyPathCompanyInterface
{
    public function getFoundedAt(): ?\DateTimeImmutable;

    public function setFoundedAt(?\DateTimeImmutable $foundedAt): void;
}

class PropertyPathAddress
{
    public string $city = '';
    public string $zip = '';
}

class PropertyPathTag
{
    public string $label = '';
}

/**
 * @template TKey of array-key
 * @template TValue
 *
 * @extends \ArrayObject<TKey, TValue>
 */
class PropertyPathTagCollection extends \ArrayObject
{
}

class PropertyPathCompany implements PropertyPathCompanyInterface
{
    public string $name = '';
    #[Ignore]
    public string $secret = '';
    public ?int $year = null;
    /** @var string Contradicts the native type on purpose */
    public ?string $nullableLabel = 'initial';
    public ?\DateTimeImmutable $foundedAt = null;
    public ?PropertyPathAddress $address = null;
    public string $extra = '';
    /** @var PropertyPathTagCollection<int, PropertyPathTag>|null */
    public ?PropertyPathTagCollection $tags = null;
    /** @var PropertyPathTagCollection<int, PropertyPathTag> */
    private array $arrayTags = [];

    public function getFoundedAt(): ?\DateTimeImmutable
    {
        return $this->foundedAt;
    }

    public function setFoundedAt(?\DateTimeImmutable $foundedAt): void
    {
        $this->foundedAt = $foundedAt;
    }

    public function getArrayTags(): array
    {
        return $this->arrayTags;
    }

    public function setArrayTags(array $tags): void
    {
        $this->arrayTags = $tags;
    }
}

class PropertyPathOther
{
    public string $name = '';
}

/**
 * @template T
 */
class PropertyPathBox
{
    /** @var T */
    public mixed $item = null;
}

/**
 * @template T of PropertyPathCompany
 */
class PropertyPathBoundedBox
{
    /** @var T */
    public mixed $item = null;
}

#[DiscriminatorMap(typeProperty: 'type', mapping: ['cat' => PropertyPathCat::class, 'dog' => PropertyPathDog::class])]
abstract class PropertyPathPet
{
}

class PropertyPathCat extends PropertyPathPet
{
    public int $size = 0;
}

class PropertyPathDog extends PropertyPathPet
{
    public string $size = '';
}

class PropertyPathPerson
{
    public string $name = '';
    public ?PropertyPathCompany $company = null;
    public ?PropertyPathCompanyInterface $companyInterface = null;
    public PropertyPathCompany|PropertyPathOther|null $companyUnion = null;
    /** @var array<string, PropertyPathCompany> */
    public array $companies = [];
    /** @var \ArrayObject<int, PropertyPathCompany> */
    public \ArrayObject $companyCollection;
    /** @var array<string, PropertyPathTagCollection<int, PropertyPathTag>> */
    public array $tagGroups = [];
    public array $data = [];
    public ?\stdClass $stdCompany = null;
    public ?\ArrayObject $arrayObjectCompany = null;
    /** @var array{foundedAt: \DateTimeImmutable, name: string} */
    public array $meta = [];
    /** @var object{foundedAt: \DateTimeImmutable} */
    public ?\stdClass $shapedCompany = null;
    /** @var PropertyPathBox<PropertyPathCompany> */
    public ?PropertyPathBox $box = null;
    public ?PropertyPathBoundedBox $boundedBox = null;
    public ?PropertyPathPet $pet = null;
    /** @var array<string, \DateTimeImmutable> */
    public array $dates = [];
    /** @var UnknownClass */
    public ?object $undocumented = null;
}

class PropertyPathPersonWithDefaultCompany
{
    public function __construct(
        public ?PropertyPathCompany $company = new PropertyPathCompany(),
    ) {
    }
}
