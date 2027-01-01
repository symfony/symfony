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

use Doctrine\Persistence\Proxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Debug\TraceableSerializer;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizableInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummyFirstChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummySecondChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPathPerGroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPerGroupWithContextDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DummyFirstChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageNumberFour;
use Symfony\Component\Serializer\Tests\Fixtures\DummySecondChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummyString;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithNotNormalizable;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectOrBool;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectOrNull;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithStringObject;
use Symfony\Component\Serializer\Tests\Fixtures\IntegerBackedEnumDummy;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectDummyWithContextAttribute;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectInner;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectOuter;
use Symfony\Component\TypeInfo\Type;

class AbstractObjectNormalizerTest extends TestCase
{
    public function testDenormalize()
    {
        $normalizer = new AbstractObjectNormalizerDummy();
        $normalizedData = $normalizer->denormalize(['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], Dummy::class);

        $this->assertSame('foo', $normalizedData->foo);
        $this->assertNull($normalizedData->bar);
        $this->assertSame('baz', $normalizedData->baz);
    }

    public function testInstantiateObjectDenormalizer()
    {
        $data = ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'];
        $class = Dummy::class;
        $context = [];

        $normalizer = new AbstractObjectNormalizerDummy();

        $this->assertInstanceOf(Dummy::class, $normalizer->instantiateObject($data, $class, $context, new \ReflectionClass($class), []));
    }

    public function testDenormalizeWithExtraAttribute()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new AbstractObjectNormalizerDummy($factory);

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo" is unknown).');

        $normalizer->denormalize(
            ['fooFoo' => 'foo'],
            Dummy::class,
            'any',
            ['allow_extra_attributes' => false]
        );
    }

    public function testDenormalizeWithExtraAttributes()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new AbstractObjectNormalizerDummy($factory);

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo", "fooBar" are unknown).');

        $normalizer->denormalize(
            ['fooFoo' => 'foo', 'fooBar' => 'bar'],
            Dummy::class,
            'any',
            ['allow_extra_attributes' => false]
        );
    }

    public function testDenormalizeWithExtraAttributesAndNoGroupsWithMetadataFactory()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo", "fooBar" are unknown).');

        $normalizer->denormalize(
            ['fooFoo' => 'foo', 'fooBar' => 'bar', 'bar' => 'bar'],
            Dummy::class,
            'any',
            ['allow_extra_attributes' => false]
        );
    }

    public function testDenormalizePlainObject()
    {
        $extractor = new PhpDocExtractor();
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $dummy = $normalizer->denormalize(['plainObject' => (object) ['foo' => 'bar']], DummyWithPlainObject::class);

        $this->assertInstanceOf(DummyWithPlainObject::class, $dummy);
        $this->assertInstanceOf(\stdClass::class, $dummy->plainObject);
        $this->assertSame('bar', $dummy->plainObject->foo);
    }

    public function testDenormalizeWithDuplicateNestedAttributes()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Duplicate serialized path: "one,two,three" used for properties "foo" and "bar".');

        $normalizer->denormalize([], DuplicateValueNestedDummy::class, 'any');
    }

    public function testDenormalizeWithNestedAttributesWithoutMetadata()
    {
        $normalizer = new AbstractObjectNormalizerDummy();
        $data = [
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ];
        $test = $normalizer->denormalize($data, NestedDummy::class, 'any');
        $this->assertSame('notfoo', $test->foo);
        $this->assertSame('baz', $test->baz);
        $this->assertNull($test->notfoo);
    }

    public function testDenormalizeWithSnakeCaseNestedAttributes()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($factory, new CamelCaseToSnakeCaseNameConverter());
        $data = [
            'one' => [
                'two_three' => 'fooBar',
            ],
        ];
        $test = $normalizer->denormalize($data, SnakeCaseNestedDummy::class, 'any');
        $this->assertSame('fooBar', $test->fooBar);
    }

    public function testNormalizeWithSnakeCaseNestedAttributes()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($factory, new CamelCaseToSnakeCaseNameConverter());
        $dummy = new SnakeCaseNestedDummy();
        $dummy->fooBar = 'fooBar';
        $test = $normalizer->normalize($dummy, 'any');
        $this->assertSame(['one' => ['two_three' => 'fooBar']], $test);
    }

    public function testDenormalizeWithNestedAttributes()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();
        $data = [
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ];
        $test = $normalizer->denormalize($data, NestedDummy::class, 'any');
        $this->assertSame('baz', $test->baz);
        $this->assertSame('foo', $test->foo);
        $this->assertSame('quux', $test->quux);
        $this->assertSame('notfoo', $test->notfoo);
    }

    public function testDenormalizeWithNestedAttributesDuplicateKeys()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();
        $data = [
            'one' => [
                'four' => 'quux',
            ],
            'quux' => 'notquux',
        ];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Duplicate values for key "quux" found. One value is set via the SerializedPath attribute: "one->four", the other one is set via the SerializedName attribute: "notquux".');

        $normalizer->denormalize($data, DuplicateKeyNestedDummy::class, 'any');
    }

    public function testDenormalizePrefersSerializedNameOverRawPropertyName()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $object = $normalizer->denormalize(['subproject' => 'from raw key', 'subproject_id' => 'from serialized name'], SerializedNameDuplicateRawKeyDummy::class, 'any');
        $this->assertSame('from serialized name', $object->subproject);

        $object = $normalizer->denormalize(['subproject_id' => 'from serialized name', 'subproject' => 'from raw key'], SerializedNameDuplicateRawKeyDummy::class, 'any');
        $this->assertSame('from serialized name', $object->subproject);
    }

    public function testDenormalizePrefersSerializedNameOverRawPropertyNameInConstructor()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $object = $normalizer->denormalize(['subproject' => 'from raw key', 'subproject_id' => 'from serialized name'], SerializedNameDuplicateRawKeyConstructorDummy::class, 'any');
        $this->assertSame('from serialized name', $object->subproject);

        $object = $normalizer->denormalize(['subproject_id' => 'from serialized name', 'subproject' => 'from raw key'], SerializedNameDuplicateRawKeyConstructorDummy::class, 'any');
        $this->assertSame('from serialized name', $object->subproject);
    }

    public function testDenormalizeReportsRawPropertyNameAsExtraAttribute()
    {
        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("subproject" is unknown).');

        $normalizer = new AbstractObjectNormalizerWithMetadata();
        $normalizer->denormalize([
            'subproject' => 'from raw key',
            'subproject_id' => 'from serialized name',
        ], SerializedNameDuplicateRawKeyDummy::class, 'any', [AbstractObjectNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDenormalizeUsingRawPropertyNameInsteadOfSerializedNameIsDeprecated()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $this->expectUserDeprecationMessage('Since symfony/serializer 8.2: Denormalizing the "subproject" property of class "Symfony\Component\Serializer\Tests\Normalizer\SerializedNameDuplicateRawKeyDummy" from its PHP name is deprecated and the key will be ignored in 9.0, use the "subproject_id" key instead.');

        $object = $normalizer->denormalize(['subproject' => 'from raw key'], SerializedNameDuplicateRawKeyDummy::class, 'any');

        $this->assertSame('from raw key', $object->subproject);
    }

    public function testDenormalizeWithNestedAttributesInConstructor()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();
        $data = [
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ];
        $test = $normalizer->denormalize($data, NestedDummyWithConstructor::class, 'any');
        $this->assertSame('foo', $test->foo);
        $this->assertSame('quux', $test->quux);
        $this->assertSame('notfoo', $test->notfoo);
        $this->assertSame('baz', $test->baz);
    }

    public function testDenormalizeWithNestedAttributesInConstructorAndDiscriminatorMap()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();
        $data = [
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ];

        $test1 = $normalizer->denormalize($data + ['type' => 'first'], AbstractNestedDummyWithConstructorAndDiscriminator::class, 'any');
        $this->assertInstanceOf(FirstNestedDummyWithConstructorAndDiscriminator::class, $test1);
        $this->assertSame('foo', $test1->foo);
        $this->assertSame('notfoo', $test1->notfoo);
        $this->assertSame('baz', $test1->baz);

        $test2 = $normalizer->denormalize($data + ['type' => 'second'], AbstractNestedDummyWithConstructorAndDiscriminator::class, 'any');
        $this->assertInstanceOf(SecondNestedDummyWithConstructorAndDiscriminator::class, $test2);
        $this->assertSame('quux', $test2->quux);
        $this->assertSame('notfoo', $test2->notfoo);
        $this->assertSame('baz', $test2->baz);
    }

    public function testNormalizeWithNestedAttributesMixingArrayTypes()
    {
        $foobar = new AlreadyPopulatedNestedDummy();
        $foobar->foo = 'foo';
        $foobar->bar = 'bar';
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The element you are trying to set is already populated: "[one][two]"');

        $normalizer->normalize($foobar, 'any');
    }

    public function testNormalizeWithNestedAttributesElementAlreadySet()
    {
        $foobar = new DuplicateValueNestedDummy();
        $foobar->foo = 'foo';
        $foobar->bar = 'bar';
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The element you are trying to set is already populated: "[one][two][three]"');

        $normalizer->normalize($foobar, 'any');
    }

    public function testNormalizeWithNestedAttributes()
    {
        $foobar = new NestedDummy();
        $foobar->foo = 'foo';
        $foobar->quux = 'quux';
        $foobar->baz = 'baz';
        $foobar->notfoo = 'notfoo';
        $data = [
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ];
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        $test = $normalizer->normalize($foobar, 'any');
        $this->assertSame($data, $test);
    }

    public function testNormalizeWithNestedAttributesWithoutMetadata()
    {
        $foobar = new NestedDummy();
        $foobar->foo = 'foo';
        $foobar->quux = 'quux';
        $foobar->baz = 'baz';
        $foobar->notfoo = 'notfoo';
        $data = [
            'foo' => 'foo',
            'quux' => 'quux',
            'notfoo' => 'notfoo',
            'baz' => 'baz',
        ];
        $normalizer = new ObjectNormalizer();
        $test = $normalizer->normalize($foobar, 'any');
        $this->assertSame($data, $test);
    }

    public function testNormalizeWithNestedAttributesInConstructor()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $test = $normalizer->normalize(new NestedDummyWithConstructor('foo', 'quux', 'notfoo', 'baz'), 'any');
        $this->assertSame([
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ], $test);
    }

    public function testNormalizeWithNestedAttributesInConstructorAndDiscriminatorMap()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $test1 = $normalizer->normalize(new FirstNestedDummyWithConstructorAndDiscriminator('foo', 'notfoo', 'baz'), 'any');
        $this->assertSame([
            'type' => 'first',
            'one' => [
                'two' => [
                    'three' => 'foo',
                ],
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ], $test1);

        $test2 = $normalizer->normalize(new SecondNestedDummyWithConstructorAndDiscriminator('quux', 'notfoo', 'baz'), 'any');
        $this->assertSame([
            'type' => 'second',
            'one' => [
                'four' => 'quux',
            ],
            'foo' => 'notfoo',
            'baz' => 'baz',
        ], $test2);
    }

    public function testDenormalizeCollectionDecodedFromXmlWithOneChild()
    {
        $denormalizer = $this->getDenormalizerForDummyCollection();

        $dummyCollection = $denormalizer->denormalize(
            [
                'children' => [
                    'bar' => 'first',
                ],
            ],
            DummyCollection::class,
            'xml'
        );

        $this->assertInstanceOf(DummyCollection::class, $dummyCollection);
        $this->assertIsArray($dummyCollection->children);
        $this->assertCount(1, $dummyCollection->children);
        $this->assertInstanceOf(DummyChild::class, $dummyCollection->children[0]);
    }

    public function testDenormalizeCollectionDecodedFromXmlWithTwoChildren()
    {
        $denormalizer = $this->getDenormalizerForDummyCollection();

        $dummyCollection = $denormalizer->denormalize(
            [
                'children' => [
                    ['bar' => 'first'],
                    ['bar' => 'second'],
                ],
            ],
            DummyCollection::class,
            'xml'
        );

        $this->assertInstanceOf(DummyCollection::class, $dummyCollection);
        $this->assertIsArray($dummyCollection->children);
        $this->assertCount(2, $dummyCollection->children);
        $this->assertInstanceOf(DummyChild::class, $dummyCollection->children[0]);
        $this->assertInstanceOf(DummyChild::class, $dummyCollection->children[1]);
    }

    private function getDenormalizerForDummyCollection()
    {
        $extractor = $this->createStub(PhpDocExtractor::class);
        $extractor->method('getType')->willReturn(Type::list(Type::object(DummyChild::class)), null);

        $denormalizer = new AbstractObjectNormalizerCollectionDummy(null, null, $extractor);
        $arrayDenormalizer = new ArrayDenormalizerDummy();
        $serializer = new SerializerCollectionDummy([$arrayDenormalizer, $denormalizer]);
        $arrayDenormalizer->setSerializer($serializer);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    public function testDenormalizeStringCollectionDecodedFromXmlWithOneChild()
    {
        $denormalizer = $this->getDenormalizerForStringCollection();

        // if an xml-node can have children which should be deserialized as string[]
        // and only one child exists
        $stringCollection = $denormalizer->denormalize(['children' => 'foo'], StringCollection::class, 'xml');

        $this->assertInstanceOf(StringCollection::class, $stringCollection);
        $this->assertIsArray($stringCollection->children);
        $this->assertCount(1, $stringCollection->children);
        $this->assertEquals('foo', $stringCollection->children[0]);
    }

    public function testDenormalizeStringCollectionDecodedFromXmlWithTwoChildren()
    {
        $denormalizer = $this->getDenormalizerForStringCollection();

        // if an xml-node can have children which should be deserialized as string[]
        // and only one child exists
        $stringCollection = $denormalizer->denormalize(['children' => ['foo', 'bar']], StringCollection::class, 'xml');

        $this->assertInstanceOf(StringCollection::class, $stringCollection);
        $this->assertIsArray($stringCollection->children);
        $this->assertCount(2, $stringCollection->children);
        $this->assertEquals('foo', $stringCollection->children[0]);
        $this->assertEquals('bar', $stringCollection->children[1]);
    }

    public function testDenormalizeDeepObjectToPopulateWithoutPropertyTypeExtractorPassesTheCurrentValue()
    {
        $normalizer = new ObjectToPopulateRecordingNormalizer();
        $object = new Dummy();
        $object->foo = $inner = new \stdClass();

        $normalizer->denormalize(['foo' => ['bar' => 'baz']], Dummy::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertSame($inner, $normalizer->objectsToPopulate['foo']);
    }

    public function testDenormalizeDeepObjectToPopulateWithPropertyTypeExtractorSkipsTheCurrentValueOfUntypedAttributes()
    {
        $normalizer = new ObjectToPopulateRecordingNormalizer(null, null, new ReflectionExtractor());
        $object = new Dummy();
        $object->foo = new \stdClass();

        $normalizer->denormalize(['foo' => ['bar' => 'baz']], Dummy::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $object,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertArrayHasKey('foo', $normalizer->objectsToPopulate);
        $this->assertNull($normalizer->objectsToPopulate['foo']);
    }

    public function testDenormalizeNotSerializableObjectToPopulate()
    {
        $normalizer = new AbstractObjectNormalizerDummy();
        $normalizedData = $normalizer->denormalize(['foo' => 'foo'], Dummy::class, null, [AbstractObjectNormalizer::OBJECT_TO_POPULATE => new NotSerializable()]);

        $this->assertSame('foo', $normalizedData->foo);
    }

    private function getDenormalizerForStringCollection()
    {
        $extractor = $this->createStub(PhpDocExtractor::class);
        $extractor->method('getType')->willReturn(Type::list(Type::string()), null);

        $denormalizer = new AbstractObjectNormalizerCollectionDummy(null, null, $extractor);
        $arrayDenormalizer = new ArrayDenormalizerDummy();
        $serializer = new SerializerCollectionDummy([$arrayDenormalizer, $denormalizer]);
        $arrayDenormalizer->setSerializer($serializer);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    #[DataProvider('provideInvalidDiscriminatorTypes')]
    public function testDenormalizeWithDiscriminatorMapHandlesInvalidTypeValue(mixed $typeValue, bool $shouldFail)
    {
        if ($shouldFail) {
            $this->expectException(NotNormalizableValueException::class);
            $this->expectExceptionMessage(
                'The type property "type" for the abstract object "Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummy" must be a string or a stringable object.'
            );
        }

        $factory = new ClassMetadataFactory(new AttributeLoader());

        $loaderMock = new class implements ClassMetadataFactoryInterface {
            public function getMetadataFor($value): ClassMetadataInterface
            {
                if (AbstractDummy::class === $value) {
                    return new ClassMetadata(
                        AbstractDummy::class,
                        new ClassDiscriminatorMapping('type', [
                            'first' => AbstractDummyFirstChild::class,
                            'second' => AbstractDummySecondChild::class,
                        ])
                    );
                }

                throw new InvalidArgumentException();
            }

            public function hasMetadataFor($value): bool
            {
                return AbstractDummy::class === $value;
            }
        };

        $discriminatorResolver = new ClassDiscriminatorFromClassMetadata($loaderMock);
        $normalizer = new AbstractObjectNormalizerDummy($factory, null, new ReflectionExtractor(), $discriminatorResolver);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);
        $normalizedData = $normalizer->denormalize(['foo' => 'foo', 'baz' => 'baz', 'quux' => ['value' => 'quux'], 'type' => $typeValue], AbstractDummy::class);

        $this->assertInstanceOf(DummyFirstChildQuux::class, $normalizedData->quux);
    }

    /**
     * @return iterable<array{0: mixed, 1: bool}>
     */
    public static function provideInvalidDiscriminatorTypes(): iterable
    {
        $toStringObject = new class {
            public function __toString()
            {
                return 'first';
            }
        };

        yield [[], true];
        yield [new \stdClass(), true];
        yield [123, true];
        yield [false, true];
        yield ['first', false];
        yield [$toStringObject, false];
    }

    public function testExternalDiscriminatorRoundTripsWithoutSiblingProperty()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $data = ['payload_kind' => 'text', 'payload' => ['message' => 'Hello']];
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $record = $serializer->denormalize($data, ExternalDiscriminatorRecord::class, null, $context);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('Hello', $record->payload->message);
        $this->assertEquals($data, $serializer->normalize($record, null, $context));
    }

    public function testExternalDiscriminatorOverridesSiblingPropertyOnNormalization()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = $serializer->denormalize(['type' => 'text', 'payload' => ['message' => 'Hello']], ExternalDiscriminatorRecordWithConstructor::class);
        $record->type = 'image';

        $this->assertSame(['type' => 'text', 'payload' => ['message' => 'Hello']], $serializer->normalize($record));
    }

    public function testExternalDiscriminatorSuppliesRequiredPayloadConstructorArgument()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecord();
        $record->payload = new ExternalPayloadWithKind('required', 'Hello');
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $data = $serializer->normalize($record, null, $context);
        $this->assertEquals(['payload_kind' => 'required', 'payload' => ['message' => 'Hello']], $data);

        $record = $serializer->denormalize($data, ExternalDiscriminatorRecord::class, null, $context);
        $this->assertInstanceOf(ExternalPayloadWithKind::class, $record->payload);
        $this->assertSame('required', $record->payload->kind);
    }

    public function testExternalDiscriminatorSuppliesPayloadTypePropertyThroughNameConverter()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecordWithCamelCaseType();
        $record->payload = new ExternalPayloadWithContentType();
        $record->payload->message = 'Hello';
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $data = $serializer->normalize($record, null, $context);
        $this->assertEquals(['type' => 'text', 'payload' => ['message' => 'Hello']], $data);

        $record = $serializer->denormalize($data, ExternalDiscriminatorRecordWithCamelCaseType::class, null, $context);
        $this->assertSame('text', $record->payload->contentType);
    }

    public function testExternalDiscriminatorSuppliesTypePropertyOfNestedMappedClass()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecordWithNestedMap();
        $record->payload = new ExternalVideoPayload('media', 'https://example.com');
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $data = $serializer->normalize($record, null, $context);
        $this->assertEquals(['type' => 'media', 'payload' => ['media_type' => 'video', 'url' => 'https://example.com']], $data);

        $record = $serializer->denormalize($data, ExternalDiscriminatorRecordWithNestedMap::class, null, $context);
        $this->assertInstanceOf(ExternalVideoPayload::class, $record->payload);
        $this->assertSame('media', $record->payload->kind);
    }

    public function testExternalDiscriminatorAcceptsIgnoredSiblingInStrictMode()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecordWithIgnoredSibling();
        $record->payload = new ExternalTextPayload();
        $record->payload->message = 'Hello';
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $data = $serializer->normalize($record, null, $context);
        $this->assertEquals(['payload_kind' => 'text', 'payload' => ['message' => 'Hello']], $data);

        $record = $serializer->denormalize($data, ExternalDiscriminatorRecordWithIgnoredSibling::class, null, $context);
        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('ignored', $record->payloadKind);
    }

    public function testExternalDiscriminatorAcceptsSiblingOutsideSelectedGroupsInStrictMode()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false, AbstractNormalizer::GROUPS => ['public']];
        $input = ['payload_kind' => 'text', 'payload' => []];

        $record = $serializer->denormalize($input, ExternalDiscriminatorRecordWithGroupedSibling::class, null, $context);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('internal', $record->payloadKind);
        $this->assertEquals($input, $serializer->normalize($record, null, $context));
    }

    public function testExternalDiscriminatorReportsSiblingPath()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();

        foreach ([[], ['payload_kind' => null], ['payload_kind' => 'unknown'], ['payload_kind' => []]] as $input) {
            try {
                $serializer->denormalize($input + ['payload' => ['message' => 'Hello']], ExternalDiscriminatorRecord::class);
                $this->fail('Expected an invalid external discriminator.');
            } catch (NotNormalizableValueException $e) {
                $this->assertSame('payload_kind', $e->getPath());
                $this->assertStringContainsString('payload_kind', $e->getMessage());
            }
        }
    }

    public function testExternalDiscriminatorCanFallBackToInlineType()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();

        $record = $serializer->denormalize(['payload' => ['kind' => 'text', 'message' => 'Hello']], ExternalDiscriminatorRecord::class);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
    }

    public function testExternalDiscriminatorPrefersSiblingType()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = $serializer->denormalize(['payload_kind' => 'text', 'payload' => ['kind' => 'image', 'message' => 'Hello']], ExternalDiscriminatorRecord::class);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('Hello', $record->payload->message);
    }

    public function testExternalDiscriminatorRoundTripsCollections()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();

        foreach ([['payload' => []], ['payload' => [['message' => 'Hello'], ['message' => 'World']], 'type' => 'text']] as $data) {
            $record = $serializer->denormalize($data, ExternalDiscriminatorCollection::class);

            foreach ($record->payload as $item) {
                $this->assertInstanceOf(ExternalTextPayload::class, $item);
            }
            $this->assertEquals($data, $serializer->normalize($record));
        }
    }

    public function testExternalDiscriminatorPreservesEmptyPayloadObjects()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecord();
        $record->payload = new ExternalEmptyPayload();

        $this->assertEquals(['payload' => new \ArrayObject(), 'payload_kind' => 'empty'], $serializer->normalize($record, null, [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true]));
    }

    public function testExternalDiscriminatorDoesNotLeakIntoCustomNormalizer()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorRecord();
        $record->payload = new ExternalCustomPayload();

        $this->assertEquals(['payload_kind' => 'custom', 'payload' => ['nested' => ['value' => 'Hello']]], $serializer->normalize($record));
    }

    public function testExternalDiscriminatorWorksWithReflectionConstructorType()
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $serializer = new Serializer([new ObjectNormalizer($metadata, null, null, null, new ClassDiscriminatorFromClassMetadata($metadata))]);

        $record = $serializer->denormalize(['type' => 'text', 'payload' => ['message' => 'Hello']], ExternalDiscriminatorRecordWithConstructor::class);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('Hello', $record->payload->message);
    }

    public function testExternalDiscriminatorDoesNotLeakIntoCustomDenormalizer()
    {
        $denormalizer = new class implements DenormalizerInterface, DenormalizerAwareInterface {
            use DenormalizerAwareTrait;

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): ExternalTextPayload
            {
                $shape = $this->denormalizer->denormalize($data['shape'], ExternalPayloadShape::class, $format, $context);

                $payload = new ExternalTextPayload();
                $payload->message = $shape::class;

                return $payload;
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return ExternalPayload::class === $type;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [ExternalPayload::class => true];
            }
        };
        $serializer = $this->createExternalDiscriminatorSerializer($denormalizer);

        $record = $serializer->denormalize(['payload_kind' => 'text', 'payload' => ['shape' => ['form' => 'circle']]], ExternalDiscriminatorRecord::class);

        $this->assertSame(ExternalPayloadCircle::class, $record->payload->message);
    }

    public function testExternalDiscriminatorRejectsMixedCollections()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();
        $record = new ExternalDiscriminatorCollection();
        $record->payload = [new ExternalTextPayload(), new ExternalImagePayload()];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The external discriminator "type" cannot represent both "text" and "image".');
        $serializer->normalize($record);
    }

    public function testExternalDiscriminatorRejectsMissingMapping()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();

        $this->expectException(InvalidArgumentException::class);
        $serializer->denormalize(['type' => 'text', 'payload' => 'Hello'], ExternalDiscriminatorWithoutMap::class);
    }

    public function testExternalDiscriminatorRejectsInvalidOption()
    {
        $serializer = $this->createExternalDiscriminatorSerializer();

        $this->expectException(InvalidArgumentException::class);
        $serializer->denormalize(['payload' => []], ExternalDiscriminatorWithInvalidOption::class);
    }

    public function testDenormalizeWithDiscriminatorMapUsesCorrectClassname()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        $loaderMock = new class implements ClassMetadataFactoryInterface {
            public function getMetadataFor($value): ClassMetadataInterface
            {
                if (AbstractDummy::class === $value) {
                    return new ClassMetadata(
                        AbstractDummy::class,
                        new ClassDiscriminatorMapping('type', [
                            'first' => AbstractDummyFirstChild::class,
                            'second' => AbstractDummySecondChild::class,
                        ])
                    );
                }

                throw new InvalidArgumentException();
            }

            public function hasMetadataFor($value): bool
            {
                return AbstractDummy::class === $value;
            }
        };

        $discriminatorResolver = new ClassDiscriminatorFromClassMetadata($loaderMock);
        $normalizer = new AbstractObjectNormalizerDummy($factory, null, new PhpDocExtractor(), $discriminatorResolver);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);
        $normalizedData = $normalizer->denormalize(['foo' => 'foo', 'baz' => 'baz', 'quux' => ['value' => 'quux'], 'type' => 'second'], AbstractDummy::class);

        $this->assertInstanceOf(DummySecondChildQuux::class, $normalizedData->quux);
    }

    public function testDenormalizeWithDiscriminatorMapUsesCorrectClassnameWithDefaultType()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        $loaderMock = new class implements ClassMetadataFactoryInterface {
            public function getMetadataFor($value): ClassMetadataInterface
            {
                if (AbstractDummy::class === $value) {
                    return new ClassMetadata(
                        AbstractDummy::class,
                        new ClassDiscriminatorMapping('type', [
                            'first' => AbstractDummyFirstChild::class,
                            'second' => AbstractDummySecondChild::class,
                        ], 'second')
                    );
                }

                throw new InvalidArgumentException(\sprintf('"%s" is not handled.', $value));
            }

            public function hasMetadataFor($value): bool
            {
                return AbstractDummy::class === $value;
            }
        };

        $discriminatorResolver = new ClassDiscriminatorFromClassMetadata($loaderMock);
        $normalizer = new AbstractObjectNormalizerDummy($factory, null, new PhpDocExtractor(), $discriminatorResolver);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);
        $normalizedData = $normalizer->denormalize(['foo' => 'foo', 'baz' => 'baz', 'quux' => ['value' => 'quux']], AbstractDummy::class);

        $this->assertInstanceOf(DummySecondChildQuux::class, $normalizedData->quux);
    }

    public function testDenormalizeWithDiscriminatorMapAndObjectToPopulateUsesCorrectClassname()
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        $loaderMock = new class implements ClassMetadataFactoryInterface {
            public function getMetadataFor($value): ClassMetadataInterface
            {
                if (AbstractDummy::class === $value) {
                    return new ClassMetadata(
                        AbstractDummy::class,
                        new ClassDiscriminatorMapping('type', [
                            'first' => AbstractDummyFirstChild::class,
                            'second' => AbstractDummySecondChild::class,
                        ])
                    );
                }

                throw new InvalidArgumentException();
            }

            public function hasMetadataFor($value): bool
            {
                return AbstractDummy::class === $value;
            }
        };

        $discriminatorResolver = new ClassDiscriminatorFromClassMetadata($loaderMock);
        $normalizer = new AbstractObjectNormalizerDummy($factory, null, new PhpDocExtractor(), $discriminatorResolver);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $data = [
            'foo' => 'foo',
            'quux' => ['value' => 'quux'],
        ];

        $normalizedData1 = $normalizer->denormalize($data + ['bar' => 'bar'], AbstractDummy::class, 'any', [
            AbstractNormalizer::OBJECT_TO_POPULATE => new AbstractDummyFirstChild('notfoo', 'notbar'),
        ]);
        $this->assertInstanceOf(AbstractDummyFirstChild::class, $normalizedData1);
        $this->assertSame('foo', $normalizedData1->foo);
        $this->assertSame('notbar', $normalizedData1->bar);
        $this->assertInstanceOf(DummyFirstChildQuux::class, $normalizedData1->quux);
        $this->assertSame('quux', $normalizedData1->quux->getValue());

        $normalizedData2 = $normalizer->denormalize($data + ['baz' => 'baz'], AbstractDummy::class, 'any', [
            AbstractNormalizer::OBJECT_TO_POPULATE => new AbstractDummySecondChild('notfoo', 'notbaz'),
        ]);
        $this->assertInstanceOf(AbstractDummySecondChild::class, $normalizedData2);
        $this->assertSame('foo', $normalizedData2->foo);
        $this->assertSame('baz', $normalizedData2->baz);
        $this->assertInstanceOf(DummySecondChildQuux::class, $normalizedData2->quux);
        $this->assertSame('quux', $normalizedData2->quux->getValue());
    }

    public function testDenormalizeWithNestedDiscriminatorMap()
    {
        $classDiscriminatorResolver = new class implements ClassDiscriminatorResolverInterface {
            public function getMappingForClass(string $class): ?ClassDiscriminatorMapping
            {
                return match ($class) {
                    AbstractDummy::class => new ClassDiscriminatorMapping('type', [
                        'foo' => AbstractDummyFirstChild::class,
                    ]),
                    AbstractDummyFirstChild::class => new ClassDiscriminatorMapping('nested_type', [
                        'bar' => AbstractDummySecondChild::class,
                    ]),
                    default => null,
                };
            }

            public function getMappingForMappedObject($object): ?ClassDiscriminatorMapping
            {
                return null;
            }

            public function getTypeForMappedObject($object): ?string
            {
                return null;
            }
        };

        $normalizer = new AbstractObjectNormalizerDummy(null, null, null, $classDiscriminatorResolver);

        $denormalizedData = $normalizer->denormalize(['type' => 'foo', 'nested_type' => 'bar'], AbstractDummy::class);

        $this->assertInstanceOf(AbstractDummySecondChild::class, $denormalizedData);
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapRespectsIgnoreOnTheMappedClass(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'restricted', 'name' => 'foo', 'verified' => true, 'secret' => 'leaked'];

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class);

        $this->assertInstanceOf(RestrictedDiscriminatorChild::class, $object);
        $this->assertSame('foo', $object->getName());
        $this->assertFalse($object->getVerified());
        $this->assertSame('default', $object->getSecret());

        try {
            $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
            $this->fail(ExtraAttributesException::class.' expected');
        } catch (ExtraAttributesException $e) {
            $this->assertEqualsCanonicalizing(['verified', 'secret'], $e->getExtraAttributes());
        }
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapRespectsGroupsOfTheMappedClass(AbstractObjectNormalizer $normalizer)
    {
        $context = [AbstractNormalizer::GROUPS => ['write']];

        $restricted = $normalizer->denormalize(['type' => 'restricted', 'name' => 'foo', 'role' => 'admin'], RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(RestrictedDiscriminatorChild::class, $restricted);
        $this->assertSame('foo', $restricted->getName());
        $this->assertSame('user', $restricted->getRole());

        $open = $normalizer->denormalize(['type' => 'open', 'name' => 'foo', 'role' => 'admin'], RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(OpenDiscriminatorChild::class, $open);
        $this->assertSame('admin', $open->getRole());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeObjectToPopulateRespectsIgnoreOnItsClass(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['name' => 'foo', 'verified' => true], RestrictedDiscriminatorBase::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $child = new RestrictedDiscriminatorChild(),
        ]);

        $this->assertSame($child, $object);
        $this->assertSame('foo', $object->getName());
        $this->assertFalse($object->getVerified());

        $object = $normalizer->denormalize(['verified' => true], UnmappedParent::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $child = new UnmappedChildWithIgnoredAttribute(),
        ]);

        $this->assertSame($child, $object);
        $this->assertFalse($object->getVerified());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeNestedDiscriminatorMapRespectsIgnoreOnTheMappedClass(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo', 'verified' => true];

        $object = $normalizer->denormalize($data, NestedRestrictedDiscriminatorBase::class);

        $this->assertInstanceOf(NestedRestrictedDiscriminatorLeaf::class, $object);
        $this->assertSame('foo', $object->getName());
        $this->assertFalse($object->getVerified());

        $object = $normalizer->denormalize(['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo'], NestedRestrictedDiscriminatorBase::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertInstanceOf(NestedRestrictedDiscriminatorLeaf::class, $object);
        $this->assertSame('foo', $object->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeConcreteDiscriminatorMapRootIgnoresAttributesOfOtherMappedClasses(AbstractObjectNormalizer $normalizer)
    {
        $root = $normalizer->denormalize(['type' => 'root', 'role' => 'admin'], ConcreteRestrictedDiscriminatorRoot::class);

        $this->assertInstanceOf(ConcreteRestrictedDiscriminatorRoot::class, $root);
        $this->assertSame('user', $root->getRole());

        $other = $normalizer->denormalize(['type' => 'other', 'role' => 'admin'], ConcreteRestrictedDiscriminatorRoot::class);

        $this->assertInstanceOf(ConcreteRestrictedDiscriminatorOther::class, $other);
        $this->assertSame('admin', $other->getRole());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDeepObjectToPopulateRespectsIgnoreOnItsClass(AbstractObjectNormalizer $normalizer)
    {
        $normalizer->setSerializer(new Serializer([$normalizer]));
        $holder = new RestrictedDiscriminatorHolder();
        $holder->setNotification($child = new RestrictedDiscriminatorChild());

        $normalizer->denormalize(['notification' => ['name' => 'foo', 'verified' => true]], RestrictedDiscriminatorHolder::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $holder,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertSame($child, $holder->getNotification());
        $this->assertSame('foo', $child->getName());
        $this->assertFalse($child->getVerified());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDeepObjectToPopulateReplacesTheCurrentValueWhenTheDataNameAnotherType(AbstractObjectNormalizer $normalizer)
    {
        $normalizer->setSerializer(new Serializer([$normalizer]));
        $holder = new RestrictedDiscriminatorHolder();
        $holder->setNotification($restricted = new RestrictedDiscriminatorChild());
        $context = [
            AbstractNormalizer::OBJECT_TO_POPULATE => $holder,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ];

        $normalizer->denormalize(['notification' => ['type' => 'open', 'name' => 'foo', 'role' => 'admin']], RestrictedDiscriminatorHolder::class, null, $context);

        $this->assertInstanceOf(OpenDiscriminatorChild::class, $open = $holder->getNotification());
        $this->assertSame('foo', $open->getName());
        $this->assertSame('admin', $open->getRole());
        $this->assertSame('', $restricted->getName());

        $normalizer->denormalize(['notification' => ['type' => 'open', 'name' => 'bar']], RestrictedDiscriminatorHolder::class, null, $context);
        $normalizer->denormalize(['notification' => ['type' => 'unknown']], RestrictedDiscriminatorHolder::class, null, $context);

        $this->assertSame($open, $holder->getNotification());
        $this->assertSame('bar', $open->getName());
        $this->assertSame('admin', $open->getRole());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDeepObjectToPopulateReplacesTheItemsOfAnotherType(AbstractObjectNormalizer $normalizer)
    {
        $serializer = new Serializer([$normalizer, new ArrayDenormalizer()]);
        $holder = new KeyedDiscriminatorHolder();
        $holder->setNotifications(['a' => new RestrictedDiscriminatorChild(), 'b' => $b = new OpenDiscriminatorChild(), 'c' => $c = new RestrictedDiscriminatorChild()]);

        $serializer->denormalize(['notifications' => [
            'a' => ['type' => 'open', 'name' => 'foo'],
            'b' => ['type' => 'open', 'name' => 'bar'],
            'c' => ['name' => 'baz'],
        ]], KeyedDiscriminatorHolder::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $holder,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $notifications = $holder->getNotifications();
        $this->assertInstanceOf(OpenDiscriminatorChild::class, $notifications['a']);
        $this->assertSame('foo', $notifications['a']->getName());
        $this->assertSame(['b' => $b, 'c' => $c], ['b' => $notifications['b'], 'c' => $notifications['c']]);
        $this->assertSame(['bar', 'baz'], [$b->getName(), $c->getName()]);
    }

    public function testDenormalizeDeepObjectToPopulateReplacesTheCurrentValueOfAnotherExternalType()
    {
        [$normalizer] = iterator_to_array(self::provideDiscriminatorAwareNormalizers())['ObjectNormalizer'];
        $normalizer->setSerializer(new Serializer([$normalizer]));
        $record = new ExternalDiscriminatorRecord();
        $record->payload = new ExternalTextPayload();
        $context = [
            AbstractNormalizer::OBJECT_TO_POPULATE => $record,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ];

        $normalizer->denormalize(['payloadKind' => 'image', 'payload' => ['url' => '/a.png']], ExternalDiscriminatorRecord::class, null, $context);

        $this->assertInstanceOf(ExternalImagePayload::class, $image = $record->payload);
        $this->assertSame('/a.png', $image->url);

        $normalizer->denormalize(['payloadKind' => 'image', 'payload' => ['url' => '/b.png']], ExternalDiscriminatorRecord::class, null, $context);

        $this->assertSame($image, $record->payload);
        $this->assertSame('/b.png', $image->url);
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeKeepsTheObjectToPopulateOfTheCallerWhenTheDataNameAnotherType(AbstractObjectNormalizer $normalizer)
    {
        $chosen = new RestrictedDiscriminatorChild();
        $finder = new class($chosen) implements DenormalizerInterface, DenormalizerAwareInterface {
            use DenormalizerAwareTrait;

            public function __construct(private object $chosen)
            {
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return $this->denormalizer->denormalize($data, $type, $format, ['found' => true, AbstractNormalizer::OBJECT_TO_POPULATE => $this->chosen] + $context);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return RestrictedDiscriminatorBase::class === $type && !isset($context['found']);
            }

            public function getSupportedTypes(?string $format): array
            {
                return [RestrictedDiscriminatorBase::class => false];
            }
        };
        $serializer = new Serializer([$finder, $normalizer]);
        $holder = new RestrictedDiscriminatorHolder();
        $holder->setNotification(new RestrictedDiscriminatorChild());

        $serializer->denormalize(['notification' => ['type' => 'open', 'name' => 'foo']], RestrictedDiscriminatorHolder::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $holder,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertSame($chosen, $holder->getNotification());
        $this->assertSame('foo', $chosen->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeObjectToPopulateIgnoresThePropertiesOfDoctrineProxies(AbstractObjectNormalizer $normalizer)
    {
        if (!interface_exists(Proxy::class)) {
            $this->markTestSkipped('The "doctrine/persistence" package is not installed.');
        }

        $proxy = new class extends RestrictedDiscriminatorChild implements Proxy {
            public $__initializer__;
            public $__cloner__;
            public $__isInitialized__ = false;

            public function __load(): void
            {
            }

            public function __isInitialized(): bool
            {
                return $this->__isInitialized__;
            }
        };

        $object = $normalizer->denormalize(['name' => 'foo', '__initializer__' => 'bar', '__cloner__' => 'bar', '__isInitialized__' => true], RestrictedDiscriminatorBase::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $proxy,
        ]);

        $this->assertSame($proxy, $object);
        $this->assertSame('foo', $proxy->getName());
        $this->assertNull($proxy->__initializer__);
        $this->assertNull($proxy->__cloner__);
        $this->assertFalse($proxy->__isInitialized__);
    }

    #[DataProvider('provideNormalizersWithObjectClassResolver')]
    public function testDenormalizeObjectToPopulateComputesTheAllowedAttributesForTheResolvedClass(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['name' => 'foo', 'role' => 'admin'], RestrictedDiscriminatorBase::class, null, [
            AbstractNormalizer::GROUPS => ['write'],
            AbstractNormalizer::OBJECT_TO_POPULATE => $child = new RestrictedDiscriminatorChildWithWritableRole(),
        ]);

        $this->assertSame($child, $object);
        $this->assertSame('foo', $child->getName());
        $this->assertSame('user', $child->getRole());
    }

    #[DataProvider('provideNormalizersWithObjectClassResolver')]
    public function testDenormalizeObjectToPopulateIgnoresAResolvedClassItIsNotAnInstanceOf(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['name' => 'foo'], RestrictedDiscriminatorBase::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $child = new OpenDiscriminatorChild(),
        ]);

        $this->assertSame($child, $object);
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeNestedDiscriminatorMapPassesTheTypePropertiesToTheConstructor(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo'];

        $object = $normalizer->denormalize($data, NestedConstructorDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write']]);

        $this->assertInstanceOf(NestedConstructorDiscriminatorLeaf::class, $object);
        $this->assertSame('middle', $object->getType());
        $this->assertSame('foo', $object->getName());

        $object = $normalizer->denormalize($data, NestedConstructorDiscriminatorBase::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertSame('middle', $object->getType());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeIntoAMappedClassIgnoresTheTypePropertiesOfOuterMaps(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['type' => 'client', 'name' => 'foo'], NestedRestrictedDiscriminatorLeafWithIgnoredType::class);

        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapDoesNotWriteAnIgnoredTypeProperty(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['type' => 'middle', 'nested_type' => 'leaf_with_ignored_type', 'name' => 'foo'], NestedRestrictedDiscriminatorBase::class);

        $this->assertInstanceOf(NestedRestrictedDiscriminatorLeafWithIgnoredType::class, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());

        $object = $normalizer->denormalize(['type' => 'client', 'name' => 'foo'], NestedRestrictedDiscriminatorBase::class, null, [
            AbstractNormalizer::OBJECT_TO_POPULATE => $leaf = new NestedRestrictedDiscriminatorLeafWithIgnoredType(),
        ]);

        $this->assertSame($leaf, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapDoesNotWriteATypePropertyOfOtherGroups(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'admin_type', 'name' => 'foo'];
        $context = [AbstractNormalizer::GROUPS => ['write'], AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(AdminTypeDiscriminatorChild::class, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write', 'admin']] + $context);

        $this->assertSame('admin_type', $object->getType());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapDoesNotWriteATypePropertyOfIgnoredGroups(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'admin_type', 'name' => 'foo'];
        $context = [AbstractNormalizer::IGNORED_GROUPS => ['admin'], AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(AdminTypeDiscriminatorChild::class, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write', 'admin']] + $context);
        $this->assertSame('server', $object->getType());

        $object = $normalizer->denormalize(['type' => 'client', 'name' => 'foo'], AdminTypeDiscriminatorChild::class, null, $context);
        $this->assertSame('server', $object->getType());

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::IGNORED_GROUPS => ['other']] + $context);
        $this->assertSame('admin_type', $object->getType());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapDoesNotWriteAnUngroupedTypePropertyOfIgnoredDefaultGroups(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'ungrouped_type', 'name' => 'foo'];
        $context = [AbstractNormalizer::ENABLE_DEFAULT_GROUPS => true, AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        foreach (['Default', 'UngroupedTypeDiscriminatorChild'] as $ignoredGroup) {
            $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::IGNORED_GROUPS => [$ignoredGroup]] + $context);

            $this->assertInstanceOf(UngroupedTypeDiscriminatorChild::class, $object);
            $this->assertSame('server', $object->getType());
            $this->assertSame('foo', $object->getName());
        }

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::IGNORED_GROUPS => ['Default'], AbstractNormalizer::ENABLE_DEFAULT_GROUPS => false] + $context);
        $this->assertSame('ungrouped_type', $object->getType());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapAppliesTheDefaultGroupsToTheTypeProperty(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'ungrouped_type', 'name' => 'foo'];
        $context = [AbstractNormalizer::GROUPS => ['write'], AbstractNormalizer::ENABLE_DEFAULT_GROUPS => true, AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(UngroupedTypeDiscriminatorChild::class, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());

        foreach (['Default', 'UngroupedTypeDiscriminatorChild'] as $group) {
            $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write', $group]] + $context);
            $this->assertSame('ungrouped_type', $object->getType());
        }

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::ENABLE_DEFAULT_GROUPS => false] + $context);
        $this->assertSame('ungrouped_type', $object->getType());

        $data = ['type' => 'default_group_type', 'name' => 'foo'];

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, $context);
        $this->assertInstanceOf(DefaultGroupTypeDiscriminatorChild::class, $object);
        $this->assertSame('server', $object->getType());

        $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write', 'DefaultGroupTypeDiscriminatorChild']] + $context);
        $this->assertSame('default_group_type', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeDiscriminatorMapAcceptsATypePropertyThatTheContextLeavesOut(AbstractObjectNormalizer $normalizer)
    {
        $child = new AdminTypeDiscriminatorChild();
        $child->setName('foo');

        foreach ([[AbstractNormalizer::ATTRIBUTES => ['name']], [AbstractNormalizer::IGNORED_ATTRIBUTES => ['type']]] as $context) {
            $context[AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES] = false;
            $data = $normalizer->normalize($child, null, $context);

            $this->assertSame(['name' => 'foo', 'type' => 'admin_type'], $data);

            $object = $normalizer->denormalize($data, RestrictedDiscriminatorBase::class, null, $context);

            $this->assertInstanceOf(AdminTypeDiscriminatorChild::class, $object);
            $this->assertSame('server', $object->getType());
            $this->assertSame('foo', $object->getName());

            $object = $normalizer->denormalize(['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo'], NestedRestrictedDiscriminatorBase::class, null, $context);

            $this->assertInstanceOf(NestedRestrictedDiscriminatorLeaf::class, $object);
            $this->assertSame('foo', $object->getName());
        }
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testNormalizeNestedDiscriminatorMapWritesTheTypePropertyOfEachMap(AbstractObjectNormalizer $normalizer)
    {
        $leaf = new NestedRestrictedDiscriminatorLeaf();
        $leaf->setName('foo');

        $data = $normalizer->normalize($leaf);

        $this->assertSame(['name' => 'foo', 'type' => 'middle', 'nested_type' => 'leaf'], $data);
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorBase::class));

        $context = [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $this->assertSame($data, $normalizer->normalize($leaf, null, $context));
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorBase::class, null, $context));
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorMiddle::class, null, $context));
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorLeaf::class, null, $context));

        $leaf = new NestedRestrictedDiscriminatorLeafWithIgnoredType();
        $leaf->setName('foo');
        $data = $normalizer->normalize($leaf, null, $context);

        $this->assertSame(['name' => 'foo', 'type' => 'middle', 'nested_type' => 'leaf_with_ignored_type'], $data);
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorBase::class, null, $context));
        $this->assertEquals($leaf, $normalizer->denormalize($data, NestedRestrictedDiscriminatorLeafWithIgnoredType::class, null, $context));
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeWritesATypePropertyWithoutGroupsToNewObjectsOnly(AbstractObjectNormalizer $normalizer)
    {
        $context = [AbstractNormalizer::GROUPS => ['write'], AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false];

        $object = $normalizer->denormalize(['type' => 'ungrouped_type', 'name' => 'foo'], RestrictedDiscriminatorBase::class, null, $context);

        $this->assertInstanceOf(UngroupedTypeDiscriminatorChild::class, $object);
        $this->assertSame('ungrouped_type', $object->getType());

        $child = new UngroupedTypeDiscriminatorChild();
        $object = $normalizer->denormalize(['type' => 'open', 'name' => 'foo'], RestrictedDiscriminatorBase::class, null, [AbstractNormalizer::OBJECT_TO_POPULATE => $child] + $context);

        $this->assertSame($child, $object);
        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    #[DataProvider('provideDiscriminatorAwareNormalizers')]
    public function testDenormalizeWritesAnAllowedTypePropertyToExistingObjects(AbstractObjectNormalizer $normalizer)
    {
        foreach ([[new UngroupedTypeDiscriminatorChild(), []], [new UngroupedTypeDiscriminatorChild(), ['*']], [new AdminTypeDiscriminatorChild(), ['write', 'admin']]] as [$child, $groups]) {
            $object = $normalizer->denormalize(['type' => 'open', 'name' => 'foo'], RestrictedDiscriminatorBase::class, null, [
                AbstractNormalizer::OBJECT_TO_POPULATE => $child,
                AbstractNormalizer::GROUPS => $groups,
            ]);

            $this->assertSame('open', $object->getType());
            $this->assertSame('foo', $object->getName());
        }
    }

    public static function provideDiscriminatorAwareNormalizers(): iterable
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        yield 'ObjectNormalizer' => [new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $discriminator)];
        yield 'PropertyNormalizer' => [new PropertyNormalizer($classMetadataFactory, null, $extractor, $discriminator)];
        yield 'GetSetMethodNormalizer' => [new GetSetMethodNormalizer($classMetadataFactory, null, $extractor, $discriminator)];
    }

    public static function provideNormalizersWithObjectClassResolver(): iterable
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $objectClassResolver = static fn (object $object): string => match (true) {
            $object instanceof RestrictedDiscriminatorChildWithWritableRole => RestrictedDiscriminatorChild::class,
            $object instanceof OpenDiscriminatorChild => \stdClass::class,
            default => $object::class,
        };

        yield 'ObjectNormalizer' => [new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $discriminator, $objectClassResolver)];
        yield 'PropertyNormalizer' => [new PropertyNormalizer($classMetadataFactory, null, $extractor, $discriminator, $objectClassResolver)];
        yield 'GetSetMethodNormalizer' => [new GetSetMethodNormalizer($classMetadataFactory, null, $extractor, $discriminator, $objectClassResolver)];
    }

    #[DataProvider('denormalizeBasicTypePropertiesConversionDataProvider')]
    public function testDenormalizeBasicTypePropertiesConversion(string $format, array $context = [])
    {
        $denormalizer = $this->getDenormalizerForObjectWithBasicProperties();

        // bool
        $objectWithBooleanProperties = $denormalizer->denormalize(
            [
                'boolTrue1' => 'true',
                'boolFalse1' => 'false',
                'boolTrue2' => '1',
                'boolFalse2' => '0',
                'int1' => '4711',
                'int2' => '-4711',
                'float1' => '123.456',
                'float2' => '-1.2344e56',
                'float3' => '45E-6',
                'floatNaN' => 'NaN',
                'floatInf' => 'INF',
                'floatNegInf' => '-INF',
            ],
            ObjectWithBasicProperties::class,
            $format,
            $context
        );

        $this->assertInstanceOf(ObjectWithBasicProperties::class, $objectWithBooleanProperties);

        // Bool Properties
        $this->assertTrue($objectWithBooleanProperties->boolTrue1);
        $this->assertFalse($objectWithBooleanProperties->boolFalse1);
        $this->assertTrue($objectWithBooleanProperties->boolTrue2);
        $this->assertFalse($objectWithBooleanProperties->boolFalse2);

        // Integer Properties
        $this->assertEquals(4711, $objectWithBooleanProperties->int1);
        $this->assertEquals(-4711, $objectWithBooleanProperties->int2);

        // Float Properties
        $this->assertEqualsWithDelta(123.456, $objectWithBooleanProperties->float1, 0.01);
        $this->assertEqualsWithDelta(-1.2344e56, $objectWithBooleanProperties->float2, 1);
        $this->assertEqualsWithDelta(45E-6, $objectWithBooleanProperties->float3, 1);
        $this->assertNan($objectWithBooleanProperties->floatNaN);
        $this->assertInfinite($objectWithBooleanProperties->floatInf);
        $this->assertEquals(-\INF, $objectWithBooleanProperties->floatNegInf);
    }

    public function testDenormalizeBasicTypePropertiesThrowsWithoutTypeConversion()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessageMatches('/must be one of "bool" \("string" given\)/');
        $denormalizer = $this->getDenormalizerForObjectWithBasicProperties();
        $denormalizer->denormalize(
            [
                'boolTrue1' => 'true',
            ],
            ObjectWithBasicProperties::class,
            'other',
            [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => false]
        );
    }

    public static function denormalizeBasicTypePropertiesConversionDataProvider(): array
    {
        return [
            ['xml', []],
            ['csv', []],
            ['other', [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => true]],
        ];
    }

    private function getDenormalizerForObjectWithBasicProperties()
    {
        $extractor = $this->createStub(PhpDocExtractor::class);
        $extractor->method('getType')
            ->willReturn(
                Type::bool(),
                Type::bool(),
                Type::bool(),
                Type::bool(),
                Type::int(),
                Type::int(),
                Type::float(),
                Type::float(),
                Type::float(),
                Type::float(),
                Type::float(),
                Type::float(),
            );

        $denormalizer = new AbstractObjectNormalizerCollectionDummy(null, null, $extractor);
        $arrayDenormalizer = new ArrayDenormalizerDummy();
        $serializer = new SerializerCollectionDummy([$arrayDenormalizer, $denormalizer]);
        $arrayDenormalizer->setSerializer($serializer);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    /**
     * Test that additional attributes throw an exception if no metadata factory is specified.
     */
    public function testExtraAttributesException()
    {
        $normalizer = new ObjectNormalizer();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A class metadata factory must be provided in the constructor when setting "allow_extra_attributes" to false.');

        $normalizer->denormalize([], \stdClass::class, 'xml', [
            'allow_extra_attributes' => false,
        ]);
    }

    public function testNormalizeEmptyObject()
    {
        $normalizer = new AbstractObjectNormalizerDummy();

        // This results in objects turning into arrays in some encoders
        $normalizedData = $normalizer->normalize(new EmptyDummy());
        $this->assertEquals([], $normalizedData);

        $normalizedData = $normalizer->normalize(new EmptyDummy(), 'any', ['preserve_empty_objects' => true]);
        $this->assertEquals(new \ArrayObject(), $normalizedData);
    }

    public function testDenormalizeRecursiveWithObjectAttributeWithStringValue()
    {
        $extractor = new ReflectionExtractor();
        $normalizer = new ObjectNormalizer(null, null, null, $extractor);
        $serializer = new Serializer([$normalizer]);

        $obj = $serializer->denormalize(['inner' => 'foo'], ObjectOuter::class);

        $this->assertInstanceOf(ObjectInner::class, $obj->getInner());
    }

    public function testDenormalizeUsesContextAttributeForPropertiesInConstructorWithSeralizedName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor);
        $serializer = new Serializer([new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'd-m-Y']), $normalizer]);

        /** @var ObjectDummyWithContextAttribute $obj */
        $obj = $serializer->denormalize(['property_with_serialized_name' => '01-02-2022', 'propertyWithoutSerializedName' => '01-02-2022'], ObjectDummyWithContextAttribute::class);

        $this->assertSame($obj->propertyWithSerializedName->format('Y-m-d'), $obj->propertyWithoutSerializedName->format('Y-m-d'));
    }

    public function testNormalizeUsesContextAttributeForPropertiesInConstructorWithSerializedPath()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor);
        $serializer = new Serializer([new DateTimeNormalizer(), $normalizer]);

        $obj = new ObjectDummyWithContextAttributeAndSerializedPath(new \DateTimeImmutable('22-02-2023'));

        $data = $serializer->normalize($obj);

        $this->assertSame(['property' => ['with_path' => '02-22-2023']], $data);
    }

    public function testNormalizeUsesContextAttributeForProperties()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor);
        $serializer = new Serializer([$normalizer]);

        $obj = new ObjectDummyWithContextAttributeSkipNullValues();

        $data = $serializer->normalize($obj);

        $this->assertSame(['propertyWithoutNullSkipNullValues' => 'foo'], $data);
    }

    public function testDefaultExcludeFromCacheKey()
    {
        $object = new DummyChild();
        $object->bar = 'not called';

        $normalizer = new class(null, null, null, null, null, [AbstractObjectNormalizer::EXCLUDE_FROM_CACHE_KEY => ['foo']]) extends AbstractObjectNormalizerDummy {
            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                AbstractObjectNormalizerTest::assertContains('foo', $this->defaultContext[ObjectNormalizer::EXCLUDE_FROM_CACHE_KEY]);
                $data->bar = 'called';

                return true;
            }
        };

        $serializer = new Serializer([$normalizer]);
        $serializer->normalize($object);

        $this->assertSame('called', $object->bar);
    }

    public function testDenormalizeUnionOfEnums()
    {
        $serializer = new Serializer([
            new BackedEnumNormalizer(),
            new ObjectNormalizer(
                classMetadataFactory: new ClassMetadataFactory(new AttributeLoader()),
                propertyTypeExtractor: new PropertyInfoExtractor([], [new ReflectionExtractor()]),
            ),
        ]);

        $normalized = $serializer->normalize(new DummyWithEnumUnion(EnumA::A));
        $this->assertEquals(new DummyWithEnumUnion(EnumA::A), $serializer->denormalize($normalized, DummyWithEnumUnion::class));

        $normalized = $serializer->normalize(new DummyWithEnumUnion(EnumB::B));
        $this->assertEquals(new DummyWithEnumUnion(EnumB::B), $serializer->denormalize($normalized, DummyWithEnumUnion::class));
    }

    public function testDenormalizeSelfConstructorPromotedParameter()
    {
        $serializer = new Serializer([
            new ObjectNormalizer(
                propertyTypeExtractor: new PropertyInfoExtractor([], [new ReflectionExtractor()]),
            ),
        ]);

        $normalized = $serializer->normalize(new DummyWithSelfConstructorPromotedParameter('A', new DummyWithSelfConstructorPromotedParameter('B')));
        $this->assertEquals(new DummyWithSelfConstructorPromotedParameter('A', new DummyWithSelfConstructorPromotedParameter('B')), $serializer->denormalize($normalized, DummyWithSelfConstructorPromotedParameter::class));
    }

    public function testDenormalizeSelfConstructorPromotedParameterDeclaredByParentClass()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()]))]);

        $expected = new DummyWithSelfConstructorPromotedParameterChild('A', new DummyWithSelfConstructorPromotedParameter('B'));
        $this->assertEquals($expected, $serializer->denormalize(['name' => 'A', 'partner' => ['name' => 'B']], DummyWithSelfConstructorPromotedParameterChild::class));
    }

    public function testDenormalizeParentConstructorParameterDeclaredByParentClass()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()]))]);

        $expected = new DummyWithParentConstructorParameterChild('A', new DummyWithSelfConstructorPromotedParameter('B'));
        $this->assertEquals($expected, $serializer->denormalize(['name' => 'A', 'origin' => ['name' => 'B']], DummyWithParentConstructorParameterChild::class));
    }

    public function testDenormalizeParametersWithTheSameNameOfDifferentConstructors()
    {
        $normalizer = new class(null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            public function getSupportedTypes(?string $format): array
            {
                return [DummyWithNamedConstructors::class => true];
            }

            protected function getConstructor(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, array|bool $allowedAttributes): ?\ReflectionMethod
            {
                return $context['named_constructor'] ?? null ? new \ReflectionMethod($class, $context['named_constructor']) : parent::getConstructor($data, $class, $context, $reflectionClass, $allowedAttributes);
            }
        };
        $serializer = new Serializer([$normalizer, new ObjectNormalizer()]);

        $this->assertEquals(new DummyChildWithConstructor('foo'), $serializer->denormalize(['value' => ['bar' => 'foo']], DummyWithNamedConstructors::class)->value);
        $this->assertInstanceOf(DummyDtoItem::class, $serializer->denormalize(['value' => ['value' => 'foo']], DummyWithNamedConstructors::class, null, ['named_constructor' => 'fromItem'])->value);
    }

    public function testDenormalizeUsesConstructorUnionTypeWhenExtractorIsLessPrecise()
    {
        $extractor = new class implements PropertyTypeExtractorInterface {
            public function getType(string $class, string $property, array $context = []): ?Type
            {
                return Type::string();
            }

            public function getTypes(string $class, string $property, array $context = []): ?array
            {
                return null;
            }
        };

        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        $this->assertEquals(new DummyWithIntOrString(1), $serializer->denormalize(['value' => 1], DummyWithIntOrString::class));
    }

    public function testDenormalizeMixedConstructorParameterUsesExtractorType()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);

        $entityDenormalizer = new class implements DenormalizerInterface {
            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return new DummyEntity((int) $data);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return DummyEntity::class === $type;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [DummyEntity::class => true];
            }
        };

        $serializer = new Serializer([
            $entityDenormalizer,
            new ObjectNormalizer(null, null, null, $extractor),
        ]);

        $result = $serializer->denormalize(['entity' => 42], DummyWithMixedConstructorParamAndEntityGetter::class);

        $this->assertInstanceOf(DummyWithMixedConstructorParamAndEntityGetter::class, $result);
        $this->assertInstanceOf(DummyEntity::class, $result->getEntity());
        $this->assertSame(42, $result->getEntity()->id);
    }

    public function testDenormalizeIterableConstructorParameterDenormalizesItems()
    {
        if (!method_exists(PropertyInfoExtractor::class, 'getType')) {
            $this->markTestSkipped('The PropertyInfo component before Symfony 7.1 does not keep the collection value type for iterable constructor parameters.');
        }

        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(
            ['items' => [['value' => 'foo'], ['value' => 'bar']]],
            DummyWithIterableOfDtos::class,
        );

        $this->assertInstanceOf(DummyWithIterableOfDtos::class, $result);
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items));
    }

    public function testDenormalizeArrayObjectConstructorParameterDenormalizesItems()
    {
        if (!method_exists(PropertyInfoExtractor::class, 'getType')) {
            $this->markTestSkipped('The PropertyInfo component before Symfony 7.1 does not keep the collection value type for iterable constructor parameters.');
        }

        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(
            ['items' => [['value' => 'foo'], ['value' => 'bar']]],
            DummyWithArrayObjectOfDtos::class,
        );

        $this->assertInstanceOf(DummyWithArrayObjectOfDtos::class, $result);
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items->getArrayCopy()));
    }

    public function testDenormalizeCollectionOfObjectsIntoTheDeclaredCollectionClass()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionOfDtos::class);

        $this->assertInstanceOf(DummyWithDummyCollectionOfDtos::class, $result);
        $this->assertInstanceOf(DummyDtoCollection::class, $result->items);
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->items)));
    }

    public function testDenormalizeCollectionOfObjectsIntoAnInterfaceThroughADenormalizer()
    {
        $serializer = new Serializer([
            new DummyCollectionDenormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionInterfaceOfDtos::class);

        $this->assertInstanceOf(DummyWithDummyCollectionInterfaceOfDtos::class, $result);
        $this->assertInstanceOf(DummyDtoCollection::class, $result->items);
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->items)));
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToAnArrayConstructorParameter()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionOfDtosAndArrayConstructor::class);

        $this->assertInstanceOf(DummyDtoCollection::class, $result->items);
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->items)));
    }

    public function testDenormalizeCollectionUnionLeavesTheArrayToAnArrayConstructorParameter()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionUnionOfDtosAndArrayConstructor::class);

        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items));
    }

    public function testDenormalizeCollectionUnionLeavesTheArrayToAnArrayProperty()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionUnionOfDtosAndArrayProperty::class);

        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items));
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToANullableArrayConstructorParameter()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithNullableDummyCollectionOfDtosAndNullableArrayConstructor::class);

        $this->assertInstanceOf(DummyDtoCollection::class, $result->items);
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->items)));

        $result = $serializer->denormalize(['items' => null], DummyWithNullableDummyCollectionOfDtosAndNullableArrayConstructor::class);

        $this->assertNull($result->items);
    }

    public function testDenormalizeCollectionClassWithObjectKeysIntoAnIterableProperty()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => ['foo' => 'bar']], DummyWithIterableOfObjectKeyedCollection::class);

        $this->assertSame(['foo' => 'bar'], $result->items);
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToAnArraySetter()
    {
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionOfDtosAndArraySetter::class);

        $this->assertInstanceOf(DummyDtoCollection::class, $result->getItems());
        $this->assertContainsOnlyInstancesOf(DummyDtoItem::class, $result->getItems());
        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->getItems())));
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToAnArraySetterOfGetSetMethodNormalizer()
    {
        $propertyInfo = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new GetSetMethodNormalizer(null, null, $propertyInfo), new ObjectNormalizer(null, null, null, $propertyInfo)]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithDummyCollectionOfDtosAndArraySetter::class);

        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, iterator_to_array($result->getItems())));
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToAnArrayPropertyOfPropertyNormalizer()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new PropertyNormalizer(null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithArrayPropertyOfDtosDocumentedAsArrayObject::class);

        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items));
    }

    public function testDenormalizeCollectionOfObjectsLeavesTheArrayToAnUntypedProperty()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);

        $result = $serializer->denormalize(['items' => [['value' => 'foo'], ['value' => 'bar']]], DummyWithUntypedDummyCollectionOfDtos::class);

        $this->assertSame(['foo', 'bar'], \array_map(static fn (DummyDtoItem $i) => $i->value, $result->items));
    }

    public function testDenormalizeCollectionOfObjectsDoesNotDelegateAbstractCollectionClasses()
    {
        $serializer = new Serializer([
            new DummyCollectionDenormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->denormalize(['items' => [['value' => 'foo']]], DummyWithAbstractDummyCollectionOfDtos::class);
    }

    public function testDenormalizeDoesNotPassTheElementTypeOfAParentCollectionToNestedAttributes()
    {
        $serializer = new Serializer([
            new DummyCollectionDenormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['owners' => [['items' => ['foo', 'bar']]]], DummyWithListOfDummyCollectionOwners::class);

        $this->assertSame(['foo', 'bar'], iterator_to_array($result->owners[0]->items));
    }

    public function testDenormalizeCollectionOfScalarsIntoAnInterfaceThroughADenormalizer()
    {
        $serializer = new Serializer([
            new DummyCollectionDenormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()])),
        ]);

        $result = $serializer->denormalize(['items' => ['foo', 'bar']], DummyWithDummyCollectionInterfaceOfScalars::class);

        $this->assertInstanceOf(DummyDtoCollection::class, $result->items);
        $this->assertSame(['foo', 'bar'], iterator_to_array($result->items));
    }

    public function testDenormalizeWithNumberAsSerializedNameAndNoArrayReindex()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $data = [
            '1' => 'foo',
            '99' => 'baz',
        ];

        $obj = new class {
            #[SerializedName('1')]
            public $foo;

            #[SerializedName('99')]
            public $baz;
        };

        $test = $normalizer->denormalize($data, $obj::class);
        $this->assertSame('foo', $test->foo);
        $this->assertSame('baz', $test->baz);
    }

    public function testDenormalizeWithCorrectOrderOfAttributeAndProperty()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $data = [
            'id' => 'root-level-id',
            'data' => [
                'id' => 'nested-id',
            ],
        ];

        $obj = new class {
            #[SerializedPath('[data][id]')]
            public $id;
        };

        $test = $normalizer->denormalize($data, $obj::class);
        $this->assertSame('nested-id', $test->id);
    }

    public function testDenormalizeMissingAndNullNestedValues()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $data = [
            'data' => [
                'foo' => null,
            ],
        ];

        $obj = new class {
            #[SerializedPath('[data][foo]')]
            public ?string $foo;

            #[SerializedPath('[data][bar]')]
            public ?string $bar;
        };

        $test = $normalizer->denormalize($data, $obj::class);
        $this->assertNull($test->foo);
        $this->assertFalse((new \ReflectionProperty($obj, 'bar'))->isInitialized($obj));
    }

    public function testDenormalizeInvalidNestedValue()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $obj = new class {
            #[SerializedPath('[data][foo]')]
            public ?string $foo;
        };

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The value at path "[data]" must be an array ("string" given).');

        $normalizer->denormalize(['data' => 'foo'], $obj::class);
    }

    public function testDenormalizeNullCoalescingValues()
    {
        if (!method_exists(PropertyPath::class, 'isNullSafe')) {
            $this->markTestSkipped('null coalescing property path is not supported before symfony/property-access 6.2');
        }

        $normalizer = new AbstractObjectNormalizerWithMetadata();

        $data = [
            'data' => [
                'foo' => 'test',
            ],
            'empty_data' => null,
        ];

        $obj = new class {
            #[SerializedPath('[data][foo?]')]
            public ?string $foo;

            #[SerializedPath('[data][bar?]')]
            public ?string $bar;

            #[SerializedPath('[empty_data?][nothing]')]
            public ?string $nothing;

            #[SerializedPath('[not_set?][nothing]')]
            public ?string $notSet;

            #[SerializedPath('[not_set?][other?]')]
            public ?string $other = 'default';
        };

        $test = $normalizer->denormalize($data, $obj::class);
        $this->assertSame('test', $test->foo);
        $this->assertFalse((new \ReflectionProperty($obj, 'bar'))->isInitialized($obj));
        $this->assertNull($test->nothing);
        $this->assertFalse((new \ReflectionProperty($obj, 'notSet'))->isInitialized($test));
        $this->assertNull($test->other);
    }

    public function testSerializedPathsOfSeveralObjectsWithTheSameNormalizer()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));

        $obj = new class {
            #[SerializedPath('[data][foo]')]
            public ?string $foo = null;

            #[SerializedPath('[data][bar]')]
            public ?string $bar = null;
        };

        foreach (['a', 'b'] as $value) {
            $obj->foo = $value;
            $this->assertSame(['data' => ['foo' => $value, 'bar' => null]], $normalizer->normalize($obj));

            $test = $normalizer->denormalize(['data' => ['foo' => $value]], $obj::class);
            $this->assertSame($value, $test->foo);
            $this->assertNull($test->bar);
        }
    }

    public function testNormalizeBasedOnAllowedAttributes()
    {
        $normalizer = new class extends AbstractObjectNormalizer {
            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            protected function getAllowedAttributes($classOrObject, array $context, bool $attributesAsString = false): array
            {
                return ['foo'];
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->$attribute;
            }

            protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
            {
            }
        };

        $object = new Dummy();
        $object->foo = 'foo';
        $object->bar = 'bar';

        $this->assertSame(['foo' => 'foo'], $normalizer->normalize($object));
    }

    public function testDenormalizeUntypedFormat()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => ''], DummyWithObjectOrNull::class, 'xml');

        $this->assertEquals(new DummyWithObjectOrNull(null), $actual);
    }

    public function testDenormalizeUntypedFormatNotNormalizable()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Custom exception message');
        $serializer = new Serializer([new CustomNormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $serializer->denormalize(['value' => 'test'], DummyWithNotNormalizable::class, 'xml');
    }

    public function testDenormalizeUntypedFormatMissingArg()
    {
        $this->expectException(MissingConstructorArgumentsException::class);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $serializer->denormalize(['value' => 'invalid'], DummyWithObjectOrNull::class, 'xml');
    }

    public function testDenormalizeUntypedFormatScalar()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => 'false'], DummyWithObjectOrBool::class, 'xml');

        $this->assertEquals(new DummyWithObjectOrBool(false), $actual);
    }

    public function testDenormalizeUntypedStringObject()
    {
        $serializer = new Serializer([new CustomNormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => ''], DummyWithStringObject::class, 'xml');

        $this->assertEquals(new DummyWithStringObject(new DummyString()), $actual);
        $this->assertEquals('', $actual->value->value);
    }

    public function testDenormalizeStringKeyedCollectionDecodedFromXml()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new BackedEnumNormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['children' => ['a' => ['bar' => 'first']], 'enums' => ['a' => 'a'], 'strings' => ['a' => 'first']], StringKeyedCollectionsDummy::class, 'xml');

        $child = new DummyChild();
        $child->bar = 'first';
        $this->assertEquals(['a' => $child], $actual->children);
        $this->assertSame(['a' => EnumA::A], $actual->enums);
        $this->assertSame(['a' => 'first'], $actual->strings);
    }

    #[DataProvider('provideCollectionClasses')]
    public function testDenormalizeEmptyCollectionDecodedFromXml(string $class)
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);

        $this->assertSame([], $serializer->denormalize(['children' => ''], $class, 'xml')->children);
    }

    public static function provideCollectionClasses(): iterable
    {
        yield 'strings' => [StringCollection::class];
        yield 'objects' => [DummyCollection::class];
        yield 'objects with a required constructor argument' => [DummyWithListOfChildren::class];
    }

    public function testEmptyCollectionRoundTripInXml()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))], [new XmlEncoder()]);
        $object = new DummyWithListOfChildren([]);

        $this->assertEquals($object, $serializer->deserialize($serializer->serialize($object, 'xml'), DummyWithListOfChildren::class, 'xml'));
    }

    public function testDenormalizeUnionOfCollectionAndScalarDecodedFromXml()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['children' => 'plain'], DummyWithChildrenOrString::class, 'xml');

        $this->assertSame('plain', $actual->children);
    }

    public function testDenormalizeObjectIntoListOfObjects()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);

        try {
            $serializer->denormalize(['children' => new \DateTimeImmutable()], DummyWithListOfChildren::class);
            $this->fail('A NotNormalizableValueException should have been thrown.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame(\sprintf('The type of the "children" attribute for class "%s" must be one of "%s[]" ("DateTimeImmutable" given).', DummyWithListOfChildren::class, DummyChildWithConstructor::class), $e->getMessage());
        }

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('The type of the "children" attribute for class "%s" must be one of "%s[]" ("stdClass" given).', DummyWithListOfChildren::class, DummyChildWithConstructor::class));

        $serializer->denormalize(['children' => (object) ['bar' => 'first']], DummyWithListOfChildren::class);
    }

    public function testDenormalizeObjectIntoObjectCollectionOfObjects()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $children = new \ArrayObject([new DummyChildWithConstructor('first')]);

        $this->assertSame($children, $serializer->denormalize(['children' => $children], DummyWithArrayObjectOfChildren::class)->children);
    }

    public function testDenormalizeArrayIntoListOfObjects()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['children' => [['bar' => 'first']]], DummyWithListOfChildren::class);

        $this->assertEquals([new DummyChildWithConstructor('first')], $actual->children);
    }

    #[DataProvider('provideScalarsForUnionWithObjectAndScalarTypes')]
    public function testDenormalizeScalarIntoUnionWithObjectTypeTriesTheOtherTypes(string $attribute, mixed $data, mixed $expected)
    {
        $actual = $this->getDenormalizerForUnionsWithObjectType()->denormalize([$attribute => $data], DummyWithObjectOrScalarUnion::class);

        $this->assertSame($expected, $actual->$attribute);
    }

    public static function provideScalarsForUnionWithObjectAndScalarTypes(): iterable
    {
        yield 'int' => ['int', 5, 5];
        yield 'int from phpdoc' => ['docBlock', 5, 5];
        yield 'string' => ['string', 'abc', 'abc'];
        yield 'backed enum' => ['enum', 'a', EnumA::A];
    }

    #[DataProvider('provideScalarsForObjectTypesDenormalizedFromScalars')]
    public function testDenormalizeScalarIntoUnionKeepsObjectTypesDenormalizedFromScalars(string $attribute, mixed $data, object $expected, ?string $format = null)
    {
        $actual = $this->getDenormalizerForUnionsWithObjectType()->denormalize([$attribute => $data], DummyWithObjectOrScalarUnion::class, $format);

        $this->assertEquals($expected, $actual->$attribute);
    }

    public static function provideScalarsForObjectTypesDenormalizedFromScalars(): iterable
    {
        yield 'date' => ['date', '2024-01-01T00:00:00+00:00', new \DateTimeImmutable('2024-01-01T00:00:00+00:00')];
        yield 'backed enum' => ['enumOrString', 200, IntegerBackedEnumDummy::SUCCESS];

        $string = new DummyString();
        $string->value = 5;
        yield 'denormalizable' => ['denormalizable', 5, $string];

        $xml = new XmlScalarDummy();
        $xml->value = '5';
        yield 'xml' => ['xml', '5', $xml, 'xml'];
    }

    #[TestWith(['nullable'])]
    #[TestWith(['nullableDocBlock'])]
    #[TestWith(['nullableXml'])]
    public function testDenormalizeEmptyXmlElementIntoNullableObject(string $attribute)
    {
        $actual = $this->getDenormalizerForUnionsWithObjectType()->denormalize([$attribute => ''], DummyWithObjectOrScalarUnion::class, 'xml');

        $this->assertNull($actual->$attribute);
    }

    public function testDenormalizeEmptyXmlElementIntoObject()
    {
        $actual = $this->getDenormalizerForUnionsWithObjectType()->denormalize(['int' => '', 'nullableXml' => '5'], DummyWithObjectOrScalarUnion::class, 'xml');

        $this->assertEquals(new DummyChild(), $actual->int);
        $this->assertSame('5', $actual->nullableXml->value);
    }

    #[DataProvider('provideScalarsMatchingNoTypeOfUnionWithObjectType')]
    public function testDenormalizeScalarMatchingNoTypeOfUnionWithObjectType(string $attribute, mixed $data, string $expectedMessage)
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->getDenormalizerForUnionsWithObjectType()->denormalize([$attribute => $data], DummyWithObjectOrScalarUnion::class);
    }

    public static function provideScalarsMatchingNoTypeOfUnionWithObjectType(): iterable
    {
        yield 'string' => ['int', 'abc', \sprintf('The type of the "int" attribute for class "%s" must be one of "%s", "int" ("string" given).', DummyWithObjectOrScalarUnion::class, DummyChild::class)];
        yield 'null' => ['int', null, \sprintf('The type of the "int" attribute for class "%s" must be one of "%s", "int" ("null" given).', DummyWithObjectOrScalarUnion::class, DummyChild::class)];
        yield 'nullable' => ['nullable', 5, \sprintf('The type of the "nullable" attribute for class "%s" must be one of "%s", "null" ("int" given).', DummyWithObjectOrScalarUnion::class, DummyChild::class)];
    }

    #[DataProvider('provideScalarsMatchingNoTypeOfUntypedUnionWithObjectType')]
    public function testDenormalizeScalarMatchingNoTypeOfUnionWithObjectTypeWithoutTypeEnforcement(string $attribute, mixed $data)
    {
        $actual = $this->getDenormalizerForUnionsWithObjectType()->denormalize([$attribute => $data], DummyWithObjectOrScalarUnion::class, null, [AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true]);

        $this->assertSame($data, $actual->$attribute);
    }

    public static function provideScalarsMatchingNoTypeOfUntypedUnionWithObjectType(): iterable
    {
        yield 'string' => ['docBlock', 'abc'];
        yield 'nullable' => ['nullableDocBlock', 5];
    }

    public function testDebugTraceIdDoesNotChangeContextCacheKey()
    {
        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public int $extractAttributesCalls = 0;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                ++$this->extractAttributesCalls;

                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->{$attribute};
            }
        };

        $serializer = new Serializer([$normalizer]);

        $dummy = new Dummy();
        $dummy->foo = 'foo';

        $serializer->normalize($dummy, null, [TraceableSerializer::DEBUG_TRACE_ID => 'first']);
        $serializer->normalize($dummy, null, [TraceableSerializer::DEBUG_TRACE_ID => 'second']);

        $this->assertSame(1, $normalizer->extractAttributesCalls);
    }

    public function testResetClearsTheAttributesCache()
    {
        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public int $extractAttributesCalls = 0;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                ++$this->extractAttributesCalls;

                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->{$attribute};
            }
        };

        $serializer = new Serializer([$normalizer]);

        $dummy = new Dummy();
        $dummy->foo = 'foo';

        $serializer->normalize($dummy);
        $serializer->normalize($dummy);

        $this->assertSame(1, $normalizer->extractAttributesCalls);

        $normalizer->reset();
        $serializer->normalize($dummy);

        $this->assertSame(2, $normalizer->extractAttributesCalls);
    }

    public function testProvidingContextCacheKeyGeneratesSameChildContextCacheKey()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public $childContextCacheKey;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->{$attribute};
            }

            protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
            {
                $childContext = parent::createChildContext($parentContext, $attribute, $format);
                $this->childContextCacheKey = $childContext['cache_key'];

                return $childContext;
            }
        };

        $serializer = new Serializer([$normalizer]);

        $serializer->normalize($foobar, null, ['cache_key' => 'hardcoded', 'iri' => '/dummy/1']);
        $firstChildContextCacheKey = $normalizer->childContextCacheKey;

        $serializer->normalize($foobar, null, ['cache_key' => 'hardcoded', 'iri' => '/dummy/2']);
        $secondChildContextCacheKey = $normalizer->childContextCacheKey;

        $this->assertSame($firstChildContextCacheKey, $secondChildContextCacheKey);
    }

    public function testChildContextChangesContextCacheKey()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public array $childContextCacheKeys = [];

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->{$attribute};
            }

            protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
            {
                $childContext = parent::createChildContext($parentContext, $attribute, $format);
                $this->childContextCacheKeys[$attribute] = $childContext['cache_key'];

                return $childContext;
            }
        };

        $serializer = new Serializer([$normalizer]);
        $serializer->normalize($foobar, null, ['cache_key' => 'hardcoded', 'iri' => '/dummy/1']);

        $this->assertSame(['foo' => 'hardcoded-foo', 'bar' => 'hardcoded-bar', 'baz' => 'hardcoded-baz'], $normalizer->childContextCacheKeys);
    }

    public function testChildContextCacheKeyStaysFalseWhenOriginalCacheKeyIsFalse()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public $childContextCacheKey;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return $object->{$attribute};
            }

            protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
            {
                $childContext = parent::createChildContext($parentContext, $attribute, $format);
                $this->childContextCacheKey = $childContext['cache_key'];

                return $childContext;
            }
        };

        $serializer = new Serializer([$normalizer]);
        $serializer->normalize($foobar, null, ['cache_key' => false]);

        $this->assertFalse($normalizer->childContextCacheKey);
    }

    #[DataProvider('provideNormalizersWithMetadata')]
    public function testAttributeContextIsPartOfTheCacheKeyOfChildren(string $normalizerClass)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $widening = new ParentWideningChildGroups(new ChildWithGroups('Alice', 'alice@example.com'));
        $plain = new ParentKeepingChildGroups(new ChildWithGroups('Bob', 'bob@example.com'));
        $context = ['groups' => ['public']];

        $serializer = new Serializer([new $normalizerClass($classMetadataFactory)]);
        $this->assertSame([
            ['child' => ['name' => 'Alice', 'email' => 'alice@example.com']],
            ['child' => ['name' => 'Bob']],
        ], $serializer->normalize([$widening, $plain], null, $context));

        $serializer = new Serializer([new $normalizerClass($classMetadataFactory)]);
        $this->assertSame([
            ['child' => ['name' => 'Bob']],
            ['child' => ['name' => 'Alice', 'email' => 'alice@example.com']],
        ], $serializer->normalize([$plain, $widening], null, $context));
    }

    public static function provideNormalizersWithMetadata(): iterable
    {
        yield [ObjectNormalizer::class];
        yield [PropertyNormalizer::class];
        yield [GetSetMethodNormalizer::class];
    }

    #[DataProvider('provideNormalizersWritingCaseVariants')]
    public function testAttributeContextAppliesToOtherSpellingsOfTheAttribute(AbstractObjectNormalizer $normalizer, array $keys)
    {
        $serializer = new Serializer([$normalizer]);

        foreach ($keys as $key) {
            $order = $serializer->denormalize([$key => ['name' => 'Alice', 'vip' => true]], OrderWithCustomerContext::class);

            $this->assertSame('Alice', $order->getCustomer()->getName(), $key);
            $this->assertFalse($order->getCustomer()->isVip(), $key);
        }
    }

    #[DataProvider('provideNormalizersWritingCaseVariants')]
    public function testDeserializationPathKeepsTheSpellingOfTheKey(AbstractObjectNormalizer $normalizer, array $keys)
    {
        $serializer = new Serializer([$normalizer]);

        foreach ($keys as $key) {
            try {
                $serializer->denormalize([$key => ['name' => []]], OrderWithCustomerContext::class);
                $this->fail();
            } catch (NotNormalizableValueException $e) {
                $this->assertSame($key.'.name', $e->getPath());
            }
        }
    }

    #[DataProvider('provideNormalizersWritingOtherSpellingsOfName')]
    public function testCallbacksApplyToOtherSpellingsOfTheAttribute(AbstractObjectNormalizer $normalizer, array $keys)
    {
        $context = [AbstractNormalizer::CALLBACKS => ['name' => static fn (string $name): string => strtolower($name)]];

        foreach ($keys as $key) {
            $customer = $normalizer->denormalize([$key => 'ALICE'], CustomerWithWriteGroups::class, null, $context);

            $this->assertSame('alice', $customer->getName(), $key);
        }
    }

    public function testCallbacksUseTheExactOrFirstFoldedDeclaredAttribute()
    {
        $normalizer = new ObjectNormalizer();
        $applied = [];
        $context = [AbstractNormalizer::CALLBACKS => [
            'firstName' => static function (string $value) use (&$applied): string {
                $applied[] = 'firstName';

                return $value;
            },
            'first_name' => static function (string $value) use (&$applied): string {
                $applied[] = 'first_name';

                return $value;
            },
        ]];

        $normalizer->denormalize(['FIRSTNAME' => 'x'], FoldedNameCollisionDummy::class, null, $context);
        $this->assertSame(['firstName'], $applied);

        $applied = [];
        $normalizer->denormalize(['first_name' => 'x'], FoldedNameCollisionDummy::class, null, $context);
        $this->assertSame(['first_name'], $applied);
    }

    public static function provideNormalizersWritingCaseVariants(): iterable
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $typeExtractor = new ReflectionExtractor();

        yield [new ObjectNormalizer($classMetadataFactory, null, null, $typeExtractor), ['customer', 'Customer', 'CUSTOMER']];
        yield [new GetSetMethodNormalizer($classMetadataFactory, null, $typeExtractor), ['customer', 'Customer', 'CUSTOMER']];
    }

    public static function provideNormalizersWritingOtherSpellingsOfName(): iterable
    {
        yield [new ObjectNormalizer(), ['name', 'Name', 'na_me']];
        yield [new GetSetMethodNormalizer(), ['name', 'Name']];
    }

    public function testCollectionItemsShareTheSameCacheKey()
    {
        $nameConverter = new class implements NameConverterInterface {
            public $cacheKeys = [];

            public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return $propertyName;
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                $this->cacheKeys[$context['cache_key']] = true;

                return $propertyName;
            }
        };

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, $nameConverter)]);
        $serializer->denormalize(['first' => ['foo' => 'a'], 'second' => ['foo' => 'b'], 'third' => ['foo' => 'c']], Dummy::class.'[]');

        $this->assertCount(1, $nameConverter->cacheKeys);
    }

    public function testNestedObjectsShareTheCachesOfTheNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $serializer = new Serializer([new ObjectNormalizer($classMetadataFactory, $nameConverter, null, new PhpDocExtractor())]);

        $data = ['baz' => 'foo0'];
        for ($i = 1; $i < 100; ++$i) {
            $data = ['baz' => 'foo'.$i, 'child' => $data];
        }

        $object = $serializer->denormalize($data, SerializedNameDummy::class);

        for ($i = 99; $i >= 0; --$i) {
            $this->assertSame('foo'.$i, $object->foo);
            $object = $object->child;
        }

        $caches = \Closure::bind(fn () => [$this->denormalizeCache, $this->attributesMetadataCache], $nameConverter, MetadataAwareNameConverter::class)();

        foreach ($caches as $cache) {
            $this->assertCount(1, $cache);
        }
    }

    public function testAttributesAreCachedWhenTheContextHasHandlers()
    {
        $normalizer = new ObjectNormalizer();
        $serializer = new Serializer([$normalizer]);
        $dummy = new Dummy();
        $circular = new Dummy();
        $circular->foo = $circular;

        foreach (['first', 'second'] as $value) {
            $context = [
                AbstractNormalizer::CALLBACKS => ['bar' => static fn () => $value],
                AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => static fn () => $value,
                AbstractObjectNormalizer::MAX_DEPTH_HANDLER => static fn () => $value,
            ];

            $this->assertSame([
                ['foo' => null, 'bar' => $value, 'baz' => null],
                ['foo' => $value, 'bar' => $value, 'baz' => null],
            ], $serializer->normalize([$dummy, $circular], null, $context));
        }

        $this->assertCount(1, \Closure::bind(fn () => $this->attributesCache, $normalizer, AbstractObjectNormalizer::class)());
    }

    public function testAttributesCacheSizeLimit()
    {
        $createTree = static function (int $depth) use (&$createTree) {
            $node = new Dummy();

            if ($depth) {
                $node->foo = $createTree($depth - 1);
                $node->bar = $createTree($depth - 1);
            }

            return $node;
        };
        $normalizer = new ObjectNormalizer();
        $serializer = new Serializer([$normalizer]);

        $data = $serializer->normalize($createTree(10));

        $this->assertNull($data['bar']['foo']['bar']['foo']['bar']['foo']['bar']['foo']['bar']['foo']['bar']);

        $attributesCache = \Closure::bind(fn () => $this->attributesCache, $normalizer, AbstractObjectNormalizer::class)();

        $this->assertLessThanOrEqual(1001, \count($attributesCache));
    }

    public function testTypesCacheSizeLimit()
    {
        $object = new class {
            public function __set(string $name, $value): void
            {
            }
        };
        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());

        for ($i = 0; $i < 2000; ++$i) {
            $normalizer->denormalize(['attribute'.$i => 'value'], $object::class, null, ['object_to_populate' => $object]);
        }

        $typeCache = \Closure::bind(fn () => $this->typeCache, $normalizer, AbstractObjectNormalizer::class)();

        $this->assertLessThanOrEqual(1001, \count($typeCache));
    }

    public function testDenormalizeXmlScalar()
    {
        $normalizer = new class extends AbstractObjectNormalizer {
            public function __construct()
            {
                parent::__construct(null, new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader())));
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
            {
                return null;
            }

            protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
            {
                $object->$attribute = $value;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };

        $this->assertSame('scalar', $normalizer->denormalize('scalar', XmlScalarDummy::class, 'xml')->value);
    }

    public function testNormalizationWithMaxDepthOnStdclassObjectDoesNotThrowWarning()
    {
        $object = new \stdClass();
        $object->string = 'yes';

        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory);
        $normalized = $normalizer->normalize($object, null, [
            AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
        ]);

        $this->assertSame(['string' => 'yes'], $normalized);
    }

    public function testDenormalizeCollectionOfScalarTypesPropertyWithPhpDocExtractor()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();
        $data = [
            'type' => 'foo',
            'values' => [
                ['1'],
                ['2'],
                ['3'],
                ['4'],
                ['5'],
            ],
        ];
        $expected = new ScalarCollectionDocBlockDummy([[1], [2], [3], [4], [5]]);

        $this->assertEquals($expected, $normalizer->denormalize($data, ScalarCollectionDocBlockDummy::class));
    }

    public function testDenormalizeConvertsScalarCollectionElements()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize([
            'ints' => ['1', '2'],
            'floats' => ['1.5', null],
            'bools' => ['name' => 'true'],
        ], ScalarCollectionsDummy::class, null, [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => true]);

        $this->assertSame([1, 2], $dummy->ints);
        $this->assertSame([1.5, null], $dummy->floats);
        $this->assertSame(['name' => true], $dummy->bools);
    }

    public function testDenormalizeConvertsScalarCollectionElementsDecodedFromXml()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize(['ints' => ['1', '2']], ScalarCollectionsDummy::class, 'xml');

        $this->assertSame([1, 2], $dummy->ints);
    }

    public function testDenormalizeNestedScalarCollectionDecodedFromXml()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $episodes = [['@system' => 'xmltv_ns', '#' => '3.4.0/1'], ['@system' => 'onscreen', '#' => 'S04E05']];
        $dummy = $normalizer->denormalize(['stringMaps' => $episodes], ScalarCollectionsDummy::class, 'xml');
        $this->assertSame($episodes, $dummy->stringMaps);

        // a single node is decoded as the element itself instead of a list
        $dummy = $normalizer->denormalize(['stringMaps' => $episodes[1]], ScalarCollectionsDummy::class, 'xml');
        $this->assertSame([$episodes[1]], $dummy->stringMaps);
    }

    public function testDenormalizeStringKeyedScalarCollectionDecodedFromXml()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize(['bools' => ['a' => 'true'], 'intsByName' => ['a' => ['1', '2'], 'b' => '3']], ScalarCollectionsDummy::class, 'xml', [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => true]);

        $this->assertSame(['a' => true], $dummy->bools);
        $this->assertSame(['a' => [1, 2], 'b' => [3]], $dummy->intsByName);
    }

    public function testDenormalizeEnforcesScalarListElementTypeOnSingleNodeDecodedFromXml()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        try {
            $normalizer->denormalize(['ints' => ['@id' => '1', '#' => '2']], ScalarCollectionsDummy::class, 'xml');
            $this->fail(\sprintf('A "%s" should have been thrown.', NotNormalizableValueException::class));
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('ints[0]', $e->getPath());
        }
    }

    public function testDenormalizeEnforcesScalarCollectionElementType()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        try {
            $normalizer->denormalize(['ints' => [1, 'nope']], ScalarCollectionsDummy::class, null, [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => true]);
            $this->fail(\sprintf('A "%s" should have been thrown.', NotNormalizableValueException::class));
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('The type of the "ints" attribute for class "'.ScalarCollectionsDummy::class.'" must be int ("nope" given).', $e->getMessage());
            $this->assertSame('ints[1]', $e->getPath());
        }
    }

    public function testDenormalizeEnforcesNestedScalarCollectionElementType()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        try {
            $normalizer->denormalize(['intsByName' => ['a' => [1, 'nope']]], ScalarCollectionsDummy::class);
            $this->fail(\sprintf('A "%s" should have been thrown.', NotNormalizableValueException::class));
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('intsByName[a][1]', $e->getPath());
        }
    }

    public function testDenormalizeConvertsNestedScalarCollectionElements()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize(['intsByName' => ['a' => ['1', '2']]], ScalarCollectionsDummy::class, null, [AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION => true]);

        $this->assertSame(['a' => [1, 2]], $dummy->intsByName);
    }

    public function testDenormalizeCollectsScalarCollectionElementErrors()
    {
        $serializer = new Serializer([new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors()]);

        try {
            $serializer->denormalize(['ints' => ['nope', 2, ['a' => 1]]], ScalarCollectionsDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            $this->fail(\sprintf('A "%s" should have been thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['ints[0]', 'ints[2]'], \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
            $this->assertSame([1 => 2], $e->getData()->ints);
        }
    }

    public function testDenormalizeStopsCollectingScalarCollectionElementErrorsOnceEnoughAreCollected()
    {
        $serializer = new Serializer([new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors()]);

        try {
            $serializer->denormalize(['ints' => array_fill(0, 10, 'nope')], ScalarCollectionsDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                '_max_collected_denormalization_errors' => 3,
            ]);
            $this->fail(\sprintf('A "%s" should have been thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['ints[0]', 'ints[1]', 'ints[2]'], \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testDenormalizeCollectingErrorsKeepsUnionCollectionFallback()
    {
        $serializer = new Serializer([new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors()]);

        $dummy = $serializer->denormalize(['intsOrStrings' => ['nope']], ScalarCollectionsDummy::class, null, [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]);

        $this->assertSame(['nope'], $dummy->intsOrStrings);
    }

    public function testDenormalizeKeepsScalarCollectionElementsWhenTypeEnforcementIsDisabled()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize(['ints' => [1, 'nope']], ScalarCollectionsDummy::class, null, [
            AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true,
        ]);

        $this->assertSame([1, 'nope'], $dummy->ints);
    }

    #[DataProvider('denormalizeBasicTypePropertiesConversionDataProvider')]
    public function testDenormalizeKeepsUnconvertibleScalarCollectionElementsWhenTypeEnforcementIsDisabled(string $format, array $context)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize(['ints' => ['1', 'nope', '']], ScalarCollectionsDummy::class, $format, $context + [AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true]);

        $this->assertSame([1, 'nope', ''], $dummy->ints);
    }

    #[DataProvider('denormalizeBasicTypePropertiesConversionDataProvider')]
    public function testDenormalizeKeepsUnconvertibleBasicTypePropertiesWhenTypeEnforcementIsDisabled(string $format, array $context)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $object = $normalizer->denormalize(['boolTrue1' => 'maybe', 'int1' => 'nope', 'float1' => 'nope'], ObjectWithBasicProperties::class, $format, $context + [AbstractObjectNormalizer::DISABLE_TYPE_ENFORCEMENT => true]);

        $this->assertSame('maybe', $object->boolTrue1);
        $this->assertSame('nope', $object->int1);
        $this->assertSame('nope', $object->float1);
    }

    public function testDenormalizeCollectionOfUnionTypesPropertyWithPhpDocExtractor()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();
        $data = [
            'values1' => [
                'foo' => 'foo',
                'bar' => 222,
            ],
            'values2' => [
                'baz' => 'baz',
                'qux' => 333,
            ],
        ];
        $expected = new UnionCollectionDocBlockDummy($data['values1']);
        $expected->values2 = $data['values2'];

        $this->assertEquals($expected, $normalizer->denormalize($data, UnionCollectionDocBlockDummy::class));
    }

    public function testDenormalizeMixedProperty()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();
        $expected = new MixedPropertyDummy();
        $expected->foo = 'bar';

        $this->assertEquals($expected, $normalizer->denormalize(['foo' => 'bar'], MixedPropertyDummy::class));
    }

    #[DataProvider('provideBooleanTypesData')]
    public function testDenormalizeBooleanTypesWithNotMatchingData(array $data, string $type)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $this->expectException(NotNormalizableValueException::class);

        $normalizer->denormalize($data, $type);
    }

    public static function provideBooleanTypesData()
    {
        return [
            [['foo' => true], FalsePropertyDummy::class],
            [['foo' => false], TruePropertyDummy::class],
        ];
    }

    public function testDeserializeAndSerializeConstructorAndIgnoreAndInterfacedObjectsWithTheClassMetadataDiscriminator()
    {
        $example = new DummyMessageNumberFour('Hello');

        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $normalizer = new PropertyNormalizer(
            $classMetadataFactory,
            null,
            new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]),
            new ClassDiscriminatorFromClassMetadata($classMetadataFactory),
        );

        $serialized = $normalizer->normalize($example, 'json');
        $deserialized = $normalizer->denormalize($serialized, DummyMessageInterface::class, 'json');

        $this->assertEquals($example, $deserialized);
    }

    #[DataProvider('provideDenormalizeWithFilterBoolData')]
    public function testDenormalizeBooleanTypeWithFilterBool(array $data, ?bool $expectedFoo)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $dummy = $normalizer->denormalize($data, BoolPropertyDummy::class, null, [AbstractNormalizer::FILTER_BOOL => true]);

        $this->assertSame($expectedFoo, $dummy->foo);
    }

    #[DataProvider('provideDenormalizeWithFilterBoolData')]
    public function testDenormalizeBooleanTypeWithFilterBoolForTypeConvertingFormats(array $data, ?bool $expectedFoo)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        // FILTER_BOOL must keep working for the formats that convert scalar types (xml and csv):
        // the result is expected to be identical to using FILTER_BOOL alone.
        foreach ([XmlEncoder::FORMAT, CsvEncoder::FORMAT] as $format) {
            $dummy = $normalizer->denormalize($data, BoolPropertyDummy::class, $format, [AbstractNormalizer::FILTER_BOOL => true]);

            $this->assertSame($expectedFoo, $dummy->foo);
        }
    }

    public function testDenormalizeUnionTypeWithFilterBool()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        foreach ([null, XmlEncoder::FORMAT, CsvEncoder::FORMAT] as $format) {
            $dummy = $normalizer->denormalize(['foo' => 'publish'], UnionBoolPropertyDummy::class, $format, [AbstractNormalizer::FILTER_BOOL => true]);
            $this->assertSame('publish', $dummy->foo);

            $dummy = $normalizer->denormalize(['foo' => 'on'], UnionBoolPropertyDummy::class, $format, [AbstractNormalizer::FILTER_BOOL => true]);
            $this->assertTrue($dummy->foo);
        }
    }

    public function testDenormalizeUnionTypeWithFilterBoolKeepsEmptyArray()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        foreach ([XmlEncoder::FORMAT, CsvEncoder::FORMAT] as $format) {
            $dummy = $normalizer->denormalize(['foo' => ''], UnionArrayBoolPropertyDummy::class, $format, [AbstractNormalizer::FILTER_BOOL => true]);
            $this->assertSame([], $dummy->foo);
        }
    }

    public function testDenormalizeUnionTypeWithFilterBoolKeepsBackedEnum()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();
        new Serializer([new BackedEnumNormalizer(), $normalizer]);

        $dummy = $normalizer->denormalize(['foo' => 'on'], UnionEnumBoolPropertyDummy::class, null, [AbstractNormalizer::FILTER_BOOL => true]);
        $this->assertSame(SwitchEnum::On, $dummy->foo);
    }

    public function testXmlAndCsvIntegerStaysIntWhenUnionAcceptsInt()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        foreach ([XmlEncoder::FORMAT, CsvEncoder::FORMAT] as $format) {
            $this->assertSame(50, $normalizer->denormalize(['foo' => '50'], UnionIntFloatPropertyDummy::class, $format)->foo);
            $this->assertSame(-50, $normalizer->denormalize(['foo' => '-50'], UnionIntFloatPropertyDummy::class, $format)->foo);
            $this->assertSame(1.5, $normalizer->denormalize(['foo' => '1.5'], UnionIntFloatPropertyDummy::class, $format)->foo);
            $this->assertSame(50.0, $normalizer->denormalize(['foo' => '50.0'], UnionIntFloatPropertyDummy::class, $format)->foo);
            $this->assertSame(1.0E20, $normalizer->denormalize(['foo' => '100000000000000000000'], UnionIntFloatPropertyDummy::class, $format)->foo);
        }

        $this->assertSame(50, $normalizer->denormalize(['foo' => 50], UnionIntFloatPropertyDummy::class, XmlEncoder::FORMAT)->foo);
        $this->assertSame(1.5, $normalizer->denormalize(['foo' => 1.5], UnionIntFloatPropertyDummy::class, XmlEncoder::FORMAT)->foo);
    }

    #[DataProvider('provideOutOfRangeIntegers')]
    public function testRejectOutOfRangeInteger(string $format, string $value)
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $this->expectException(NotNormalizableValueException::class);
        $normalizer->denormalize(['foo' => $value], IntPropertyDummy::class, $format);
    }

    public static function provideOutOfRangeIntegers(): iterable
    {
        foreach ([XmlEncoder::FORMAT, CsvEncoder::FORMAT] as $format) {
            yield [$format, \PHP_INT_MAX.'0'];
            yield [$format, \PHP_INT_MIN.'0'];
        }
    }

    public function testXmlFloatIsNotTruncatedToInt()
    {
        $normalizer = new AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors();

        $this->assertSame(50, $normalizer->denormalize(['foo' => 50], IntPropertyDummy::class, XmlEncoder::FORMAT)->foo);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The type of the "foo" attribute for class "Symfony\\Component\\Serializer\\Tests\\Normalizer\\IntPropertyDummy" must be one of "int" ("float" given).');

        $normalizer->denormalize(['foo' => 1.5], IntPropertyDummy::class, XmlEncoder::FORMAT);
    }

    public static function provideDenormalizeWithFilterBoolData(): array
    {
        return [
            [['foo' => 'true'], true],
            [['foo' => 'True'], true],
            [['foo' => 'TRUE'], true],
            [['foo' => '1'], true],
            [['foo' => 1], true],
            [['foo' => 'yes'], true],
            [['foo' => 'Yes'], true],
            [['foo' => 'YES'], true],
            [['foo' => 'on'], true],
            [['foo' => 'On'], true],
            [['foo' => 'ON'], true],
            [['foo' => 'false'], false],
            [['foo' => 'False'], false],
            [['foo' => 'FALSE'], false],
            [['foo' => '0'], false],
            [['foo' => 0], false],
            [['foo' => 'no'], false],
            [['foo' => 'No'], false],
            [['foo' => 'NO'], false],
            [['foo' => 'off'], false],
            [['foo' => 'Off'], false],
            [['foo' => 'OFF'], false],
            [['foo' => ''], false],
            [['foo' => null], null],
            [['foo' => 'null'], null],
            [['foo' => 'something'], null],
            [['foo' => 'foo'], null],
            [['foo' => 1234567890], null],
            [['foo' => -1234567890], null],
        ];
    }

    public function testDenormalizeArrayObject()
    {
        $normalizer = new class extends AbstractObjectNormalizerDummy {
            public function __construct()
            {
                parent::__construct(null, null, new PhpDocExtractor());
            }

            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $actual = $normalizer->denormalize(['foo' => ['array' => ['key' => 'value']]], DummyWithArrayObject::class);

        $this->assertInstanceOf(DummyWithArrayObject::class, $actual);
        $this->assertInstanceOf(\ArrayObject::class, $actual->foo);
        $this->assertSame(1, $actual->foo->count());
    }

    public function testDenormalizeList()
    {
        $denormalizer = $this->getDenormalizerForListCollection(Type::list(Type::int()));

        /** @var ListCollection $object */
        $object = $denormalizer->denormalize(
            ['list' => [1, 2, 3]],
            ListCollection::class,
        );

        $this->assertTrue(array_is_list($object->list));
        $this->assertCount(3, $object->list);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('provideDenormalizeListWithArray')]
    public function testDenormalizeListWithArray(Type $type)
    {
        $denormalizer = $this->getDenormalizerForListCollection($type);

        $this->expectUserDeprecationMessage('Since symfony/serializer 8.2: Denormalizing an array that is not a list into the "list" property of class "Symfony\Component\Serializer\Tests\Normalizer\ListCollection" is deprecated.');

        /** @var ListCollection $object */
        $object = $denormalizer->denormalize(
            ['list' => [1 => 1, 4 => 2, 'foo' => 3]],
            ListCollection::class
        );

        $this->assertFalse(array_is_list($object->list));
        $this->assertCount(3, $object->list);
    }

    public static function provideDenormalizeListWithArray()
    {
        yield 'list<int>' => [Type::list(Type::int())];
        yield '?list<int>' => [Type::nullable(Type::list(Type::int()))];
    }

    private function getDenormalizerForListCollection(Type $type)
    {
        $extractor = $this->createStub(PhpDocExtractor::class);
        $extractor->method('getType')->willReturn($type, null);

        $denormalizer = new AbstractObjectNormalizerCollectionDummy(null, null, $extractor);
        $arrayDenormalizer = new ArrayDenormalizerDummy();
        $serializer = new SerializerCollectionDummy([$arrayDenormalizer, $denormalizer]);
        $arrayDenormalizer->setSerializer($serializer);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    public function testTemplateTypeWhenAnObjectIsPassedToDenormalize()
    {
        $normalizer = new class(new ClassMetadataFactory(new AttributeLoader()), null, new PropertyInfoExtractor([], [new PhpStanExtractor(), new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $denormalizedData = $normalizer->denormalize(['value' => new DummyGenericsValue()], DummyGenericsValueWrapper::class);

        $this->assertInstanceOf(DummyGenericsValueWrapper::class, $denormalizedData);
        $this->assertInstanceOf(DummyGenericsValue::class, $denormalizedData->value);

        $this->assertSame('dummy', $denormalizedData->value->type);
    }

    public function testDenormalizeTemplateType()
    {
        $normalizer = new class(classMetadataFactory: new ClassMetadataFactory(new AttributeLoader()), propertyTypeExtractor: new PropertyInfoExtractor(typeExtractors: [new PhpStanExtractor(), new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([new ArrayDenormalizer(), $normalizer]);
        $normalizer->setSerializer($serializer);

        $denormalizedData = $normalizer->denormalize(['value' => ['type' => 'dummy'], 'values' => [['type' => 'dummy']]], DummyGenericsValueWrapper::class);

        $this->assertInstanceOf(DummyGenericsValueWrapper::class, $denormalizedData);
        $this->assertInstanceOf(DummyGenericsValue::class, $denormalizedData->value);
        $this->assertContainsOnlyInstancesOf(DummyGenericsValue::class, $denormalizedData->values);
        $this->assertCount(1, $denormalizedData->values);
        $this->assertSame('dummy', $denormalizedData->value->type);
        $this->assertSame('dummy', $denormalizedData->values[0]->type);
    }

    public function testDenormalizeGenericType()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['box' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericDrawing::class, $drawing);
        $this->assertInstanceOf(GenericBox::class, $drawing->box);
        $this->assertInstanceOf(GenericCircle::class, $drawing->box->item);
        $this->assertSame('circle', $drawing->box->item->kind);
        $this->assertSame(2.0, $drawing->box->item->radius);
    }

    public function testDenormalizeGenericTypeWithUnboundedTemplate()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['unboundedBox' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->unboundedBox->item);
        $this->assertSame(2.0, $drawing->unboundedBox->item->radius);
    }

    public function testDenormalizeGenericTypeInCollections()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize([
            'box' => ['items' => [['kind' => 'circle', 'radius' => 1.0], ['kind' => 'circle', 'radius' => 2.0]]],
            'boxes' => [['item' => ['kind' => 'circle', 'radius' => 3.0]], ['item' => ['kind' => 'circle', 'radius' => 4.0]]],
            'boxesByName' => ['small' => ['item' => ['kind' => 'circle', 'radius' => 5.0]]],
        ], GenericDrawing::class);

        $this->assertCount(2, $drawing->box->items);
        $this->assertContainsOnlyInstancesOf(GenericCircle::class, $drawing->box->items);
        $this->assertSame([1.0, 2.0], \array_map(static fn (GenericCircle $circle) => $circle->radius, $drawing->box->items));

        $this->assertCount(2, $drawing->boxes);
        $this->assertContainsOnlyInstancesOf(GenericBox::class, $drawing->boxes);
        $this->assertInstanceOf(GenericCircle::class, $drawing->boxes[0]->item);
        $this->assertInstanceOf(GenericCircle::class, $drawing->boxes[1]->item);
        $this->assertSame(4.0, $drawing->boxes[1]->item->radius);

        $this->assertInstanceOf(GenericBox::class, $drawing->boxesByName['small']);
        $this->assertInstanceOf(GenericCircle::class, $drawing->boxesByName['small']->item);
        $this->assertSame(5.0, $drawing->boxesByName['small']->item->radius);
    }

    public function testDenormalizeGenericTypeWithNullableTemplate()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['box' => ['optionalItem' => null], 'nullableBox' => null], GenericDrawing::class);

        $this->assertNull($drawing->box->optionalItem);
        $this->assertNull($drawing->nullableBox);

        $drawing = $serializer->denormalize(['box' => ['optionalItem' => ['kind' => 'circle', 'radius' => 1.0]], 'nullableBox' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->box->optionalItem);
        $this->assertSame(1.0, $drawing->box->optionalItem->radius);
        $this->assertInstanceOf(GenericBox::class, $drawing->nullableBox);
        $this->assertInstanceOf(GenericCircle::class, $drawing->nullableBox->item);
        $this->assertSame(2.0, $drawing->nullableBox->item->radius);
    }

    public function testDenormalizeGenericTypeInUnionType()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['unboundedBox' => ['itemOrLabel' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->unboundedBox->itemOrLabel);
        $this->assertSame(2.0, $drawing->unboundedBox->itemOrLabel->radius);
    }

    public function testDenormalizeGenericTypeWithMixedVariableType()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['mixedBox' => ['item' => ['kind' => 'circle'], 'itemOrLabel' => ['kind' => 'circle']]], GenericDrawing::class);

        $this->assertSame(['kind' => 'circle'], $drawing->mixedBox->item);
        $this->assertSame(['kind' => 'circle'], $drawing->mixedBox->itemOrLabel);
    }

    public function testDenormalizeNestedGenericType()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['nestedBox' => ['item' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericUnboundedBox::class, $drawing->nestedBox);
        $this->assertInstanceOf(GenericUnboundedBox::class, $drawing->nestedBox->item);
        $this->assertInstanceOf(GenericCircle::class, $drawing->nestedBox->item->item);
        $this->assertSame(2.0, $drawing->nestedBox->item->item->radius);
    }

    public function testDenormalizeGenericTypeWithSeveralTemplates()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['pair' => ['first' => ['kind' => 'circle', 'radius' => 1.0], 'second' => ['kind' => 'square', 'side' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->pair->first);
        $this->assertSame(1.0, $drawing->pair->first->radius);
        $this->assertInstanceOf(GenericSquare::class, $drawing->pair->second);
        $this->assertSame(2.0, $drawing->pair->second->side);
    }

    public function testDenormalizeGenericTypeKeepsTemplatesWithoutVariableType()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['partialPair' => ['first' => ['kind' => 'circle', 'radius' => 1.0], 'second' => ['kind' => 'square', 'side' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->partialPair->first);
        // "V" has no variable type, so it falls back to its bound, which is "mixed"
        $this->assertSame(['kind' => 'square', 'side' => 2.0], $drawing->partialPair->second);
    }

    public function testDenormalizeGenericTypeInConstructor()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['constructedBox' => ['item' => ['kind' => 'circle', 'radius' => 2.0], 'label' => 'round']], GenericDrawing::class);

        $this->assertInstanceOf(GenericBoxWithConstructor::class, $drawing->constructedBox);
        $this->assertInstanceOf(GenericCircle::class, $drawing->constructedBox->item);
        $this->assertSame(2.0, $drawing->constructedBox->item->radius);
        $this->assertSame('round', $drawing->constructedBox->label);
    }

    public function testDenormalizeGenericTypeWithDiscriminatorMap()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['mappedBox' => ['type' => 'gift', 'item' => ['kind' => 'circle', 'radius' => 2.0], 'wrapping' => ['kind' => 'circle']]], GenericDrawing::class);

        $this->assertInstanceOf(GenericGiftBox::class, $drawing->mappedBox);
        $this->assertInstanceOf(GenericCircle::class, $drawing->mappedBox->item);
        $this->assertSame(2.0, $drawing->mappedBox->item->radius);
        // the variable type is given for "T" of the declared class, while "U" belongs to the mapped one
        $this->assertSame(['kind' => 'circle'], $drawing->mappedBox->wrapping);
    }

    public function testDenormalizeGenericTypeWithDiscriminatorMapToGenericClass()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['mappedBox' => ['type' => 'bag', 'item' => ['kind' => 'circle', 'radius' => 1.0], 'spares' => [['kind' => 'circle', 'radius' => 2.0]]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericGiftBag::class, $drawing->mappedBox);
        $this->assertInstanceOf(GenericCircle::class, $drawing->mappedBox->item);
        $this->assertContainsOnlyInstancesOf(GenericCircle::class, $drawing->mappedBox->spares);
        $this->assertSame(2.0, $drawing->mappedBox->spares[0]->radius);
    }

    public function testDenormalizeGenericTypeWithDiscriminatorMapToSeveralClasses()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['mappedBoxes' => [
            ['type' => 'gift', 'item' => ['kind' => 'circle', 'radius' => 1.0]],
            ['type' => 'bag', 'item' => ['kind' => 'circle', 'radius' => 2.0], 'spares' => [['kind' => 'circle', 'radius' => 3.0]]],
        ]], GenericDrawing::class);

        $this->assertInstanceOf(GenericGiftBox::class, $drawing->mappedBoxes[0]);
        $this->assertInstanceOf(GenericCircle::class, $drawing->mappedBoxes[0]->item);
        $this->assertInstanceOf(GenericGiftBag::class, $drawing->mappedBoxes[1]);
        $this->assertInstanceOf(GenericCircle::class, $drawing->mappedBoxes[1]->item);
        $this->assertContainsOnlyInstancesOf(GenericCircle::class, $drawing->mappedBoxes[1]->spares);
        $this->assertSame(3.0, $drawing->mappedBoxes[1]->spares[0]->radius);
    }

    public function testDenormalizeGenericTypeOfParentClasses()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize([
            'envelope' => ['extra' => 1, 'data' => ['kind' => 'circle', 'radius' => 2.0]],
            'deepEnvelope' => ['extra' => 3, 'data' => ['kind' => 'circle', 'radius' => 4.0]],
        ], GenericDrawing::class);

        $this->assertSame(1, $drawing->envelope->extra);
        $this->assertInstanceOf(GenericCircle::class, $drawing->envelope->data);
        $this->assertSame(2.0, $drawing->envelope->data->radius);
        $this->assertSame(3, $drawing->deepEnvelope->extra);
        $this->assertInstanceOf(GenericCircle::class, $drawing->deepEnvelope->data);
        $this->assertSame(4.0, $drawing->deepEnvelope->data->radius);
    }

    public function testDenormalizeGenericTypeOfParentClassesOfNonGenericClass()
    {
        $serializer = self::createGenericTypeSerializer();

        $envelope = $serializer->denormalize(['data' => ['kind' => 'circle', 'radius' => 2.0]], GenericCircleEnvelope::class);

        $this->assertInstanceOf(GenericCircle::class, $envelope->data);
        $this->assertSame(2.0, $envelope->data->radius);

        $drawing = $serializer->denormalize(['circleEnvelopes' => [['data' => ['kind' => 'circle', 'radius' => 3.0]]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->circleEnvelopes[0]->data);
        $this->assertSame(3.0, $drawing->circleEnvelopes[0]->data->radius);
    }

    public function testDenormalizeGenericTypeOfParentClassesWithoutExtendsTag()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['sameNameEnvelope' => ['data' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericCircle::class, $drawing->sameNameEnvelope->data);
        $this->assertSame(2.0, $drawing->sameNameEnvelope->data->radius);
    }

    public function testDenormalizeGenericTypeOfParentAccessors()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['accessorEnvelope' => ['extra' => 1, 'data' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertSame(1, $drawing->accessorEnvelope->extra);
        $this->assertInstanceOf(GenericCircle::class, $drawing->accessorEnvelope->getData());
        $this->assertSame(2.0, $drawing->accessorEnvelope->getData()->radius);
    }

    public function testDenormalizeGenericTypeOfParentConstructor()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['constructedEnvelope' => ['extra' => 1, 'data' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertSame(1, $drawing->constructedEnvelope->extra);
        $this->assertInstanceOf(GenericCircle::class, $drawing->constructedEnvelope->data);
        $this->assertSame(2.0, $drawing->constructedEnvelope->data->radius);
    }

    public function testDenormalizeGenericTypeWithDiscriminatorMapOnInterface()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['shapeHolder' => ['type' => 'holder', 'shape' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericShapeHolder::class, $drawing->shapeHolder);
        $this->assertInstanceOf(GenericCircle::class, $drawing->shapeHolder->shape);
        $this->assertSame(2.0, $drawing->shapeHolder->shape->radius);
    }

    public function testDenormalizeGenericTypeWithDiscriminatorMapOnInterfaceWithoutImplementsTag()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize([
            'shapeHolder' => ['type' => 'untagged', 'shape' => ['kind' => 'circle', 'radius' => 2.0]],
            'otherShapeHolder' => ['type' => 'untagged_child', 'shape' => ['kind' => 'circle', 'radius' => 3.0]],
        ], GenericDrawing::class);

        $this->assertInstanceOf(GenericUntaggedShapeHolder::class, $drawing->shapeHolder);
        $this->assertInstanceOf(GenericCircle::class, $drawing->shapeHolder->shape);
        $this->assertSame(2.0, $drawing->shapeHolder->shape->radius);
        $this->assertInstanceOf(GenericUntaggedChildShapeHolder::class, $drawing->otherShapeHolder);
        $this->assertInstanceOf(GenericCircle::class, $drawing->otherShapeHolder->shape);
        $this->assertSame(3.0, $drawing->otherShapeHolder->shape->radius);
    }

    public function testDenormalizeGenericTypeOfTraitProperties()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['traitUser' => ['extra' => 1, 'item' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);

        $this->assertSame(1, $drawing->traitUser->extra);
        $this->assertInstanceOf(GenericCircle::class, $drawing->traitUser->item);
        $this->assertSame(2.0, $drawing->traitUser->item->radius);
    }

    public function testDenormalizeGenericTypeDoesNotLeakToNestedObjects()
    {
        $serializer = self::createGenericTypeSerializer();

        $drawing = $serializer->denormalize(['box' => ['inner' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]]], GenericDrawing::class);

        $this->assertInstanceOf(GenericUnboundedBox::class, $drawing->box->inner);
        // the inner box is not declared as a generic type, so its template keeps its "mixed" bound
        $this->assertSame(['kind' => 'circle', 'radius' => 2.0], $drawing->box->inner->item);
    }

    public function testDenormalizeGenericTypeWithoutVariableTypesFallsBackToBound()
    {
        $serializer = self::createGenericTypeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Failed to create object because the class "'.GenericShape::class.'" is not instantiable.');

        $serializer->denormalize(['plainBox' => ['item' => ['kind' => 'circle', 'radius' => 2.0]]], GenericDrawing::class);
    }

    private static function createGenericTypeSerializer(): Serializer
    {
        $normalizer = new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, new PropertyInfoExtractor(typeExtractors: [new PhpStanExtractor(), new ReflectionExtractor()]));

        return new Serializer([new ArrayDenormalizer(), $normalizer]);
    }

    public function testNotNormalizableValueExceptionCurrentTypeUsesAttributeValue()
    {
        $serializer = new Serializer([new ObjectNormalizer(propertyAccessor: PropertyAccess::createPropertyAccessor())]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('bool');

        try {
            $serializer->denormalize(['field' => ['value']], DummyBoolField::class);
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('array', $e->getCurrentType());

            throw $e;
        }
    }

    public function testNotNormalizableValueExceptionCurrentTypeUsesSetterValueAfterCallbacks()
    {
        $serializer = new Serializer([new ObjectNormalizer(propertyAccessor: PropertyAccess::createPropertyAccessor())]);

        $this->expectException(NotNormalizableValueException::class);

        try {
            $serializer->denormalize(['field' => '123'], DummyIntField::class, null, [
                AbstractNormalizer::CALLBACKS => [
                    'field' => static fn () => null,
                ],
            ]);
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('null', $e->getCurrentType());

            throw $e;
        }
    }

    public function testSerializedPathPerGroupIsUsedWhenNormalizing()
    {
        $normalizer = $this->getSerializedPathPerGroupNormalizer();
        $object = new SerializedPathPerGroupDummy();
        $object->eleven = 'ELEVEN';

        $this->assertSame(['six' => ['five' => 'ELEVEN']], $normalizer->normalize($object, null, ['groups' => ['a']]));
        $this->assertSame(['five' => ['six' => 'ELEVEN']], $normalizer->normalize($object, null, ['groups' => ['b']]));
    }

    public function testSerializedPathPerGroupIsUsedWhenDenormalizing()
    {
        $normalizer = $this->getSerializedPathPerGroupNormalizer();

        $inA = $normalizer->denormalize(['six' => ['five' => 'ELEVEN']], SerializedPathPerGroupDummy::class, null, ['groups' => ['a']]);
        $this->assertSame('ELEVEN', $inA->eleven);

        $inB = $normalizer->denormalize(['five' => ['six' => 'ELEVEN']], SerializedPathPerGroupDummy::class, null, ['groups' => ['b']]);
        $this->assertSame('ELEVEN', $inB->eleven);
    }

    public function testSerializedPathPerGroupRoundTrips()
    {
        $normalizer = $this->getSerializedPathPerGroupNormalizer();
        $object = new SerializedPathPerGroupDummy();
        $object->eleven = 'ELEVEN';

        foreach ([['a'], ['b']] as $groups) {
            $data = $normalizer->normalize($object, null, ['groups' => $groups]);
            $this->assertSame('ELEVEN', $normalizer->denormalize($data, SerializedPathPerGroupDummy::class, null, ['groups' => $groups])->eleven);
        }
    }

    public function testSerializedPerGroupIgnoresTheGroupsOfPerAttributeContexts()
    {
        $normalizer = $this->getSerializedPathPerGroupNormalizer();
        $object = new SerializedPerGroupWithContextDummy();
        $object->name = 'NAME';
        $object->path = 'PATH';

        $data = $normalizer->normalize($object, null, ['groups' => ['a']]);

        $this->assertSame(['inA' => 'NAME', 'in' => ['a' => 'PATH']], $data);

        $denormalized = $normalizer->denormalize($data, SerializedPerGroupWithContextDummy::class, null, ['groups' => ['a']]);

        $this->assertSame('NAME', $denormalized->name);
        $this->assertSame('PATH', $denormalized->path);
    }

    private function getSerializedPathPerGroupNormalizer(): ObjectNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        new Serializer([$normalizer]);

        return $normalizer;
    }

    public function testDenormalizeIntersectionTypes()
    {
        $normalizer = new class(new ClassMetadataFactory(new AttributeLoader()), null, new PropertyInfoExtractor([], [new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $both = new DummyImplementingBothInterfaces();

        $result = $normalizer->denormalize(['intersection' => $both, 'nullable' => $both, 'value' => $both], DummyWithIntersectionTypes::class);
        $this->assertSame($both, $result->intersection);
        $this->assertSame($both, $result->nullable);
        $this->assertSame($both, $result->value);

        $result = $normalizer->denormalize(['nullable' => null, 'value' => 'hello'], DummyWithIntersectionTypes::class);
        $this->assertNull($result->nullable);
        $this->assertSame('hello', $result->value);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('The type of the "intersection" attribute for class "%s" must be one of "%s&%s" ("array" given).', DummyWithIntersectionTypes::class, DummyDnfInterfaceA::class, DummyDnfInterfaceB::class));

        $normalizer->denormalize(['intersection' => ['foo' => 'bar']], DummyWithIntersectionTypes::class);
    }

    public function testDenormalizeIntersectionTypesCollectsErrors()
    {
        $normalizer = new class(new ClassMetadataFactory(new AttributeLoader()), null, new PropertyInfoExtractor([], [new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $intersection = DummyDnfInterfaceA::class.'&'.DummyDnfInterfaceB::class;

        try {
            $serializer->denormalize(['intersection' => [], 'nullable' => [], 'value' => []], DummyWithIntersectionTypes::class, null, [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]);
            $this->fail('A PartialDenormalizationException should have been thrown.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame([
                ['intersection', [$intersection], \sprintf('The type of the "intersection" attribute for class "%s" must be one of "%s" ("array" given).', DummyWithIntersectionTypes::class, $intersection)],
                ['nullable', [$intersection, 'null'], \sprintf('The type of the "nullable" attribute for class "%s" must be one of "%s", "null" ("array" given).', DummyWithIntersectionTypes::class, $intersection)],
                ['value', [$intersection, 'string'], \sprintf('The type of the "value" attribute for class "%s" must be one of "%s", "string" ("array" given).', DummyWithIntersectionTypes::class, $intersection)],
            ], \array_map(static fn (NotNormalizableValueException $e): array => [$e->getPath(), $e->getExpectedTypes(), $e->getMessage()], $e->getNotNormalizableValueErrors()));
        }
    }

    public function testDenormalizeUnionBoundTemplateType()
    {
        $normalizer = new class(new ClassMetadataFactory(new AttributeLoader()), null, new PropertyInfoExtractor([], [new PhpStanExtractor(), new ReflectionExtractor()])) extends AbstractObjectNormalizerDummy {
            protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
            {
                return true;
            }
        };
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        $result = $normalizer->denormalize(['value' => 42, 'nullableValue' => null], DummyWithUnionBoundTemplate::class);
        $this->assertSame(42, $result->value);
        $this->assertNull($result->nullableValue);

        $result = $normalizer->denormalize(['value' => 'hello', 'nullableValue' => 'world'], DummyWithUnionBoundTemplate::class);
        $this->assertSame('hello', $result->value);
        $this->assertSame('world', $result->nullableValue);

        $result = $normalizer->denormalize(['value' => 'abc', 'nullableValue' => '42'], DummyWithUnionBoundTemplate::class, 'xml');
        $this->assertSame('abc', $result->value);
        $this->assertSame(42, $result->nullableValue);

        $this->expectException(NotNormalizableValueException::class);
        $normalizer->denormalize(['value' => ['invalid']], DummyWithUnionBoundTemplate::class);
    }

    private function getDenormalizerForUnionsWithObjectType(): Serializer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        return new Serializer([new BackedEnumNormalizer(), new DateTimeNormalizer(), new CustomNormalizer(), new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor)]);
    }

    private function createExternalDiscriminatorSerializer(DenormalizerInterface ...$denormalizers): Serializer
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $types = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new ObjectNormalizer($metadata, new CamelCaseToSnakeCaseNameConverter(), null, $types, new ClassDiscriminatorFromClassMetadata($metadata));

        return new Serializer([...$denormalizers, new CustomNormalizer(), $normalizer, new ArrayDenormalizer()]);
    }
}

class AbstractObjectNormalizerDummy extends AbstractObjectNormalizer
{
    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return [];
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
    {
        $object->$attribute = $value;
    }

    protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
    {
        return \in_array($attribute, ['foo', 'baz', 'quux', 'value'], true);
    }

    public function instantiateObject(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, $allowedAttributes, ?string $format = null): object
    {
        return parent::instantiateObject($data, $class, $context, $reflectionClass, $allowedAttributes, $format);
    }
}

class ObjectToPopulateRecordingNormalizer extends AbstractObjectNormalizerDummy
{
    public $objectsToPopulate = [];

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        return $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
    {
        $this->objectsToPopulate[$attribute] = $context[self::OBJECT_TO_POPULATE] ?? null;
    }
}

class Dummy
{
    public $foo;
    public $bar;
    public $baz;
}

class EmptyDummy
{
}

class AlreadyPopulatedNestedDummy
{
    #[SerializedPath('[one][two][three]')]
    public $foo;

    #[SerializedPath('[one][two]')]
    public $bar;
}

class DuplicateValueNestedDummy
{
    #[SerializedPath('[one][two][three]')]
    public $foo;

    #[SerializedPath('[one][two][three]')]
    public $bar;

    public $baz;
}

class NestedDummy
{
    #[SerializedPath('[one][two][three]')]
    public $foo;

    #[SerializedPath('[one][four]')]
    public $quux;

    #[SerializedPath('[foo]')]
    public $notfoo;

    public $baz;
}

class NestedDummyWithConstructor
{
    public function __construct(
        #[SerializedPath('[one][two][three]')]
        public $foo,

        #[SerializedPath('[one][four]')]
        public $quux,

        #[SerializedPath('[foo]')]
        public $notfoo,

        public $baz,
    ) {
    }
}

class SnakeCaseNestedDummy
{
    #[SerializedPath('[one][two_three]')]
    public $fooBar;
}

class MixedPropertyDummy
{
    public mixed $foo;
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'first' => FirstNestedDummyWithConstructorAndDiscriminator::class,
    'second' => SecondNestedDummyWithConstructorAndDiscriminator::class,
])]
abstract class AbstractNestedDummyWithConstructorAndDiscriminator
{
    public function __construct(
        #[SerializedPath('[foo]')]
        public $notfoo,

        public $baz,
    ) {
    }
}

class FirstNestedDummyWithConstructorAndDiscriminator extends AbstractNestedDummyWithConstructorAndDiscriminator
{
    public function __construct(
        #[SerializedPath('[one][two][three]')]
        public $foo,

        $notfoo,
        $baz,
    ) {
        parent::__construct($notfoo, $baz);
    }
}

class SecondNestedDummyWithConstructorAndDiscriminator extends AbstractNestedDummyWithConstructorAndDiscriminator
{
    public function __construct(
        #[SerializedPath('[one][four]')]
        public $quux,

        $notfoo,
        $baz,
    ) {
        parent::__construct($notfoo, $baz);
    }
}

class DuplicateKeyNestedDummy
{
    #[SerializedPath('[one][four]')]
    public $quux;

    #[SerializedName('quux')]
    public $notquux;
}

class SerializedNameDuplicateRawKeyDummy
{
    #[SerializedName('subproject_id')]
    public string $subproject;
}

class SerializedNameDuplicateRawKeyConstructorDummy
{
    public function __construct(
        #[SerializedName('subproject_id')]
        public string $subproject,
    ) {
    }
}

class ObjectDummyWithContextAttributeAndSerializedPath
{
    public function __construct(
        #[Context([DateTimeNormalizer::FORMAT_KEY => 'm-d-Y'])]
        #[SerializedPath('[property][with_path]')]
        public \DateTimeImmutable $propertyWithPath,
    ) {
    }
}

class ObjectDummyWithContextAttributeSkipNullValues
{
    #[Context([AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
    public ?string $propertyWithoutNullSkipNullValues = 'foo';

    #[Context([AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
    public ?string $propertyWithNullSkipNullValues = null;
}

class AbstractObjectNormalizerWithMetadata extends AbstractObjectNormalizer
{
    public function __construct()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        parent::__construct($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
    {
        if (property_exists($object, $attribute)) {
            $object->$attribute = $value;
        }
    }
}

class DummyWithPlainObject
{
    /** @var object */
    public $plainObject;
}

class ObjectWithBasicProperties
{
    /** @var bool */
    public $boolTrue1;

    /** @var bool */
    public $boolFalse1;

    /** @var bool */
    public $boolTrue2;

    /** @var bool */
    public $boolFalse2;

    /** @var int */
    public $int1;

    /** @var int */
    public $int2;

    /** @var float */
    public $float1;

    /** @var float */
    public $float2;

    /** @var float */
    public $float3;

    /** @var float */
    public $floatNaN;

    /** @var float */
    public $floatInf;

    /** @var float */
    public $floatNegInf;
}

class StringCollection
{
    /** @var string[] */
    public $children;
}

class ListCollection
{
    /** @var list<int> */
    public $list;
}

class DummyCollection
{
    /** @var DummyChild[] */
    public $children;
}

class DummyChild
{
    public $bar;
}

class StringKeyedCollectionsDummy
{
    /** @var array<string, DummyChild> */
    public array $children = [];

    /** @var array<string, EnumA> */
    public array $enums = [];

    /** @var array<string, string> */
    public array $strings = [];
}

class DummyChildWithConstructor
{
    public function __construct(public string $bar)
    {
    }
}

class DummyWithChildrenOrString
{
    /** @var DummyChildWithConstructor[]|string */
    public array|string $children = [];
}

class DummyWithListOfChildren
{
    /**
     * @param list<DummyChildWithConstructor> $children
     */
    public function __construct(public array $children)
    {
    }
}

class DummyWithArrayObjectOfChildren
{
    /**
     * @param \ArrayObject<int, DummyChildWithConstructor> $children
     */
    public function __construct(public \ArrayObject $children)
    {
    }
}

class XmlScalarDummy
{
    #[SerializedName('#')]
    public $value;
}

class DummyWithObjectOrScalarUnion
{
    public DummyChild|int $int;
    /** @var DummyChild|int */
    public $docBlock;
    public DummyChild|string $string;
    public DummyChild|EnumA $enum;
    public ?DummyChild $nullable;
    /** @var DummyChild|null */
    public $nullableDocBlock;
    public \DateTimeImmutable|string $date;
    public IntegerBackedEnumDummy|string $enumOrString;
    public DummyString|int $denormalizable;
    public XmlScalarDummy|int $xml;
    public ?XmlScalarDummy $nullableXml;
}

class FalsePropertyDummy
{
    /** @var false */
    public $foo;
}

class TruePropertyDummy
{
    /** @var true */
    public $foo;
}

class BoolPropertyDummy
{
    /** @var bool|null */
    public $foo;
}

class UnionBoolPropertyDummy
{
    public bool|string $foo;
}

class UnionArrayBoolPropertyDummy
{
    public array|bool $foo;
}

class UnionEnumBoolPropertyDummy
{
    public bool|SwitchEnum $foo;
}

class IntPropertyDummy
{
    public int $foo;
}

class UnionIntFloatPropertyDummy
{
    public int|float $foo;
}

class DummyWithArrayObject
{
    /** @var \ArrayObject<string, mixed> */
    public $foo;
}

class SerializerCollectionDummy implements SerializerInterface, DenormalizerInterface
{
    private array $normalizers;

    /**
     * @param DenormalizerInterface[] $normalizers
     */
    public function __construct(array $normalizers)
    {
        $this->normalizers = $normalizers;
    }

    public function serialize($data, string $format, array $context = []): string
    {
    }

    public function deserialize($data, string $type, string $format, array $context = []): mixed
    {
    }

    public function denormalize($data, string $type, ?string $format = null, array $context = []): mixed
    {
        foreach ($this->normalizers as $normalizer) {
            if ($normalizer instanceof DenormalizerInterface && $normalizer->supportsDenormalization($data, $type, $format, $context)) {
                return $normalizer->denormalize($data, $type, $format, $context);
            }
        }

        return null;
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    public function supportsDenormalization($data, string $type, ?string $format = null, array $context = []): bool
    {
        return true;
    }
}

class AbstractObjectNormalizerCollectionDummy extends AbstractObjectNormalizer
{
    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
    {
        $object->$attribute = $value;
    }

    protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
    {
        return true;
    }

    public function instantiateObject(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, $allowedAttributes, ?string $format = null): object
    {
        return parent::instantiateObject($data, $class, $context, $reflectionClass, $allowedAttributes, $format);
    }

    public function serialize($data, string $format, array $context = [])
    {
    }

    public function deserialize($data, string $type, string $format, array $context = [])
    {
    }
}

class ArrayDenormalizerDummy implements DenormalizerInterface, SerializerAwareInterface
{
    private SerializerInterface&DenormalizerInterface $serializer;

    /**
     * @throws NotNormalizableValueException
     */
    public function denormalize($data, string $type, ?string $format = null, array $context = []): mixed
    {
        $serializer = $this->serializer;
        $type = substr($type, 0, -2);

        foreach ($data as $key => $value) {
            $data[$key] = $serializer->denormalize($value, $type, $format, $context);
        }

        return $data;
    }

    public function getSupportedTypes(?string $format): array
    {
        return $this->serializer->getSupportedTypes($format);
    }

    public function supportsDenormalization($data, string $type, ?string $format = null, array $context = []): bool
    {
        return str_ends_with($type, '[]')
            && $this->serializer->supportsDenormalization($data, substr($type, 0, -2), $format, $context);
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        \assert($serializer instanceof DenormalizerInterface);
        $this->serializer = $serializer;
    }
}

class NotSerializable
{
    public function __serialize(): array
    {
        throw new \Error('not serializable');
    }
}

enum EnumA: string
{
    case A = 'a';
}

enum EnumB: string
{
    case B = 'b';
}

enum SwitchEnum: string
{
    case On = 'on';
    case Off = 'off';
}

class DummyWithEnumUnion
{
    public function __construct(
        public readonly EnumA|EnumB $enum,
    ) {
    }
}

class DummyWithSelfConstructorPromotedParameter
{
    public function __construct(
        public readonly string $name,
        public readonly ?self $partner = null,
    ) {
    }
}

class DummyWithSelfConstructorPromotedParameterChild extends DummyWithSelfConstructorPromotedParameter
{
}

class DummyWithParentConstructorParameter extends DummyWithSelfConstructorPromotedParameter
{
    public function __construct(
        string $name,
        public readonly ?parent $origin = null,
    ) {
        parent::__construct($name);
    }
}

class DummyWithParentConstructorParameterChild extends DummyWithParentConstructorParameter
{
}

class DummyWithNamedConstructors
{
    public object $value;

    public function __construct(DummyChildWithConstructor $value)
    {
        $this->value = $value;
    }

    public static function fromItem(DummyDtoItem $value): self
    {
        $dummy = new self(new DummyChildWithConstructor(''));
        $dummy->value = $value;

        return $dummy;
    }
}

class DummyWithIntOrString
{
    public function __construct(
        public readonly int|string $value,
    ) {
    }
}

#[DiscriminatorMap('type', ['foo' => ScalarCollectionDocBlockDummy::class])]
class ScalarCollectionDocBlockDummy
{
    /**
     * @param array<int, array<int, string>>|null $values
     */
    public function __construct(
        private readonly ?array $values = null,
    ) {
    }

    /** @return array<int, array<int, string>>|null */
    public function getValues(): ?array
    {
        return $this->values;
    }
}

class ScalarCollectionsDummy
{
    /** @var list<int> */
    public array $ints = [];

    /** @var list<?float> */
    public array $floats = [];

    /** @var array<string, bool> */
    public array $bools = [];

    /** @var int[]|string[] */
    public array $intsOrStrings = [];

    /** @var array<string, list<int>> */
    public array $intsByName = [];

    /** @var array<string, string>[] */
    public array $stringMaps = [];
}

class UnionCollectionDocBlockDummy
{
    /**
     * @param array<string, string|int> $values1
     */
    public function __construct(
        public array $values1,
    ) {
    }

    /**
     * @var array<string, string|int>
     */
    public array $values2;
}

class AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors extends AbstractObjectNormalizer
{
    public function __construct()
    {
        parent::__construct(new ClassMetadataFactory(new AttributeLoader()), null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]));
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
        if (property_exists($object, $attribute)) {
            $object->$attribute = $value;
        }
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            '*' => false,
        ];
    }
}

#[DiscriminatorMap('type', ['dummy' => DummyGenericsValue::class])]
abstract class AbstractDummyGenericsValue
{
    public function __construct(
        public string $type,
    ) {
    }
}

class DummyGenericsValue extends AbstractDummyGenericsValue
{
    public function __construct()
    {
        parent::__construct('dummy');
    }
}

/**
 * @template T of AbstractDummyGenericsValue
 */
class DummyGenericsValueWrapper
{
    /** @var T */
    public mixed $value;
    /** @var T[] */
    public array $values;
}

class DummyBoolField
{
    public bool $field;
}

class DummyIntField
{
    public int $field;
}

class DummyEntity
{
    public function __construct(
        public int $id,
    ) {
    }
}

class DummyWithMixedConstructorParamAndEntityGetter
{
    public function __construct(
        private mixed $entity = null,
    ) {
    }

    public function getEntity(): ?DummyEntity
    {
        return $this->entity;
    }
}

class DummyDtoItem
{
    public string $value;
}

class DummyWithIterableOfDtos
{
    /** @var array<DummyDtoItem> */
    public array $items;

    /**
     * @param iterable<DummyDtoItem> $items
     */
    public function __construct(iterable $items)
    {
        $this->items = iterator_to_array((static function () use ($items) {
            yield from $items;
        })());
    }
}

class DummyWithArrayObjectOfDtos
{
    /** @var \ArrayObject<DummyDtoItem> */
    public \ArrayObject $items;

    public function __construct(iterable $items)
    {
        $this->items = new \ArrayObject(iterator_to_array($items));
    }
}

interface DummyDtoCollectionInterface extends \Traversable, \Countable
{
}

class DummyDtoCollection extends \ArrayObject implements DummyDtoCollectionInterface
{
}

class DummyWithDummyCollectionOfDtos
{
    /** @var DummyDtoCollection<DummyDtoItem> */
    public DummyDtoCollection $items;

    public function __construct()
    {
        $this->items = new DummyDtoCollection();
    }
}

class DummyWithDummyCollectionInterfaceOfDtos
{
    /** @var DummyDtoCollectionInterface<DummyDtoItem> */
    public DummyDtoCollectionInterface $items;

    public function __construct()
    {
        $this->items = new DummyDtoCollection();
    }
}

class DummyWithDummyCollectionOfDtosAndArrayConstructor
{
    /** @var DummyDtoCollection<DummyDtoItem> */
    public DummyDtoCollection $items;

    public function __construct(array $items = [])
    {
        $this->items = new DummyDtoCollection($items);
    }
}

class DummyWithDummyCollectionUnionOfDtosAndArrayConstructor
{
    /** @var DummyDtoCollection<DummyDtoItem>|DummyDtoItem[] */
    public array $items;

    /** @param DummyDtoCollection<DummyDtoItem>|DummyDtoItem[] $items */
    public function __construct(array $items = [])
    {
        $this->items = $items;
    }
}

class DummyWithDummyCollectionUnionOfDtosAndArrayProperty
{
    /** @var DummyDtoCollection<DummyDtoItem>|DummyDtoItem[] */
    public array $items = [];
}

class DummyWithNullableDummyCollectionOfDtosAndNullableArrayConstructor
{
    /** @var DummyDtoCollection<DummyDtoItem>|null */
    public ?DummyDtoCollection $items;

    public function __construct(?array $items = null)
    {
        $this->items = null === $items ? null : new DummyDtoCollection($items);
    }
}

class DummyWithIterableOfObjectKeyedCollection
{
    /** @var \WeakMap<DummyDtoItem, string> */
    public iterable $items = [];
}

class DummyWithDummyCollectionOfDtosAndArraySetter
{
    /** @var DummyDtoCollection<DummyDtoItem> */
    private DummyDtoCollection $items;

    public function __construct()
    {
        $this->items = new DummyDtoCollection();
    }

    public function setItems(array $items): void
    {
        $this->items = new DummyDtoCollection($items);
    }

    public function getItems(): DummyDtoCollection
    {
        return $this->items;
    }
}

abstract class AbstractDummyCollection extends \ArrayObject
{
}

class ConcreteDummyCollection extends AbstractDummyCollection
{
}

class DummyWithArrayPropertyOfDtosDocumentedAsArrayObject
{
    /** @var \ArrayObject<int, DummyDtoItem> */
    public array $items = [];
}

class DummyWithUntypedDummyCollectionOfDtos
{
    /** @var DummyDtoCollection<DummyDtoItem> */
    public $items;
}

class DummyWithAbstractDummyCollectionOfDtos
{
    /** @var AbstractDummyCollection<DummyDtoItem> */
    public AbstractDummyCollection $items;

    public function __construct()
    {
        $this->items = new ConcreteDummyCollection();
    }
}

class DummyWithDummyCollectionInterfaceOfScalars
{
    /** @var DummyDtoCollectionInterface<string> */
    public DummyDtoCollectionInterface $items;

    public function __construct()
    {
        $this->items = new DummyDtoCollection();
    }
}

class DummyWithListOfDummyCollectionOwners
{
    /** @var list<DummyCollectionOwner> */
    public array $owners = [];
}

class DummyCollectionOwner
{
    public DummyDtoCollectionInterface $items;
}

class DummyCollectionDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    public function getSupportedTypes(?string $format): array
    {
        return [DummyDtoCollectionInterface::class => true];
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return is_a($type, DummyDtoCollectionInterface::class, true);
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $valueType = $context['value_type'] ?? null;
        while ($valueType instanceof Type\WrappingTypeInterface) {
            $valueType = $valueType->getWrappedType();
        }
        $elementClass = $valueType instanceof Type\ObjectType ? $valueType->getClassName() : null;

        $collection = new DummyDtoCollection();

        foreach ($data as $key => $value) {
            $collection[$key] = null !== $elementClass ? $this->denormalizer->denormalize($value, $elementClass, $format, $context) : $value;
        }

        return $collection;
    }
}

abstract class GenericShape
{
    public string $kind = '';
}

class GenericCircle extends GenericShape
{
    public float $radius = 0.0;
}

class GenericSquare extends GenericShape
{
    public float $side = 0.0;
}

/**
 * @template T of GenericShape
 */
class GenericBox
{
    /** @var T */
    public mixed $item = null;

    /** @var ?T */
    public mixed $optionalItem = null;

    /** @var list<T> */
    public array $items = [];

    public ?GenericUnboundedBox $inner = null;
}

/**
 * @template T
 */
class GenericUnboundedBox
{
    /** @var T */
    public mixed $item = null;

    /** @var T|string */
    public mixed $itemOrLabel = null;
}

/**
 * @template T of GenericShape
 */
class GenericBoxWithConstructor
{
    /**
     * @param T $item
     */
    public function __construct(
        public mixed $item,
        public string $label = '',
    ) {
    }
}

/**
 * @template K
 * @template V
 */
class GenericPair
{
    /** @var K */
    public mixed $first = null;

    /** @var V */
    public mixed $second = null;
}

/**
 * @template T of GenericShape
 */
#[DiscriminatorMap('type', ['gift' => GenericGiftBox::class, 'bag' => GenericGiftBag::class])]
abstract class AbstractGenericBox
{
    /** @var T */
    public mixed $item = null;
}

/**
 * @template U
 */
class GenericGiftBox extends AbstractGenericBox
{
    /** @var U */
    public mixed $wrapping = null;
}

/**
 * @template V of GenericShape
 *
 * @extends AbstractGenericBox<V>
 */
class GenericGiftBag extends AbstractGenericBox
{
    /** @var list<V> */
    public array $spares = [];
}

/**
 * @template T
 */
class GenericEnvelope
{
    /** @var T */
    public mixed $data = null;
}

/**
 * @template T
 * @template U of GenericShape
 *
 * @extends GenericEnvelope<U>
 */
class GenericChildEnvelope extends GenericEnvelope
{
    /** @var T */
    public mixed $extra = null;
}

/**
 * @template T of GenericShape
 *
 * @extends GenericChildEnvelope<int, T>
 */
class GenericGrandChildEnvelope extends GenericChildEnvelope
{
}

/**
 * @template T of GenericShape
 */
class GenericSameNameEnvelope extends GenericEnvelope
{
}

/**
 * @extends GenericEnvelope<GenericCircle>
 */
class GenericCircleEnvelope extends GenericEnvelope
{
}

/**
 * @template T
 */
class GenericAccessorEnvelope
{
    private mixed $data = null;

    /**
     * @return T
     */
    public function getData(): mixed
    {
        return $this->data;
    }

    /**
     * @param T $data
     */
    public function setData(mixed $data): void
    {
        $this->data = $data;
    }
}

/**
 * @template T
 * @template U of GenericShape
 *
 * @extends GenericAccessorEnvelope<U>
 */
class GenericChildAccessorEnvelope extends GenericAccessorEnvelope
{
    /** @var T */
    public mixed $extra = null;
}

/**
 * @template T
 */
class GenericConstructedEnvelope
{
    /**
     * @param T $data
     */
    public function __construct(
        public mixed $data = null,
    ) {
    }
}

/**
 * @template T
 * @template U of GenericShape
 *
 * @extends GenericConstructedEnvelope<U>
 */
class GenericChildConstructedEnvelope extends GenericConstructedEnvelope
{
    /** @var T */
    public mixed $extra = null;
}

/**
 * @template T of GenericShape
 */
#[DiscriminatorMap('type', ['holder' => GenericShapeHolder::class, 'untagged' => GenericUntaggedShapeHolder::class, 'untagged_child' => GenericUntaggedChildShapeHolder::class])]
interface GenericShapeHolderInterface
{
}

/**
 * @template V of GenericShape
 *
 * @implements GenericShapeHolderInterface<V>
 */
class GenericShapeHolder implements GenericShapeHolderInterface
{
    /** @var V */
    public mixed $shape = null;
}

/**
 * @template T of GenericShape
 */
class GenericUntaggedShapeHolder implements GenericShapeHolderInterface
{
    /** @var T */
    public mixed $shape = null;
}

/**
 * @template V of GenericShape
 *
 * @extends GenericUntaggedShapeHolder<V>
 */
class GenericUntaggedChildShapeHolder extends GenericUntaggedShapeHolder
{
}

/**
 * @template T
 */
trait GenericItemTrait
{
    /** @var T */
    public mixed $item = null;
}

/**
 * @template T
 * @template U of GenericShape
 */
class GenericTraitUser
{
    /** @use GenericItemTrait<U> */
    use GenericItemTrait;

    /** @var T */
    public mixed $extra = null;
}

class GenericDrawing
{
    /** @var GenericBox<GenericCircle> */
    public GenericBox $box;

    /** @var GenericUnboundedBox<GenericCircle> */
    public GenericUnboundedBox $unboundedBox;

    /** @var ?GenericBox<GenericCircle> */
    public ?GenericBox $nullableBox = null;

    /** @var list<GenericBox<GenericCircle>> */
    public array $boxes = [];

    /** @var array<string, GenericBox<GenericCircle>> */
    public array $boxesByName = [];

    /** @var GenericUnboundedBox<mixed> */
    public GenericUnboundedBox $mixedBox;

    /** @var GenericUnboundedBox<GenericUnboundedBox<GenericCircle>> */
    public GenericUnboundedBox $nestedBox;

    /** @var GenericPair<GenericCircle, GenericSquare> */
    public GenericPair $pair;

    /** @var GenericPair<GenericCircle> */
    public GenericPair $partialPair;

    /** @var GenericBoxWithConstructor<GenericCircle> */
    public GenericBoxWithConstructor $constructedBox;

    /** @var AbstractGenericBox<GenericCircle> */
    public AbstractGenericBox $mappedBox;

    /** @var list<AbstractGenericBox<GenericCircle>> */
    public array $mappedBoxes = [];

    /** @var GenericChildEnvelope<int, GenericCircle> */
    public GenericChildEnvelope $envelope;

    /** @var GenericGrandChildEnvelope<GenericCircle> */
    public GenericGrandChildEnvelope $deepEnvelope;

    /** @var GenericSameNameEnvelope<GenericCircle> */
    public GenericSameNameEnvelope $sameNameEnvelope;

    /** @var list<GenericCircleEnvelope> */
    public array $circleEnvelopes = [];

    /** @var GenericChildAccessorEnvelope<int, GenericCircle> */
    public GenericChildAccessorEnvelope $accessorEnvelope;

    /** @var GenericChildConstructedEnvelope<int, GenericCircle> */
    public GenericChildConstructedEnvelope $constructedEnvelope;

    /** @var GenericShapeHolderInterface<GenericCircle> */
    public GenericShapeHolderInterface $shapeHolder;

    /** @var GenericShapeHolderInterface<GenericCircle> */
    public GenericShapeHolderInterface $otherShapeHolder;

    /** @var GenericTraitUser<int, GenericCircle> */
    public GenericTraitUser $traitUser;

    public GenericBox $plainBox;
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'restricted' => RestrictedDiscriminatorChild::class,
    'open' => OpenDiscriminatorChild::class,
    'admin_type' => AdminTypeDiscriminatorChild::class,
    'ungrouped_type' => UngroupedTypeDiscriminatorChild::class,
    'default_group_type' => DefaultGroupTypeDiscriminatorChild::class,
])]
abstract class RestrictedDiscriminatorBase
{
    #[Groups(['write'])]
    private string $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

class RestrictedDiscriminatorChild extends RestrictedDiscriminatorBase
{
    #[Ignore]
    private bool $verified = false;

    private string $role = 'user';

    public function __construct(
        #[Ignore]
        private string $secret = 'default',
    ) {
    }

    public function getVerified(): bool
    {
        return $this->verified;
    }

    public function setVerified(bool $verified): void
    {
        $this->verified = $verified;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): void
    {
        $this->role = $role;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }
}

class RestrictedDiscriminatorChildWithWritableRole extends RestrictedDiscriminatorChild
{
    #[Groups(['write'])]
    public function setRole(string $role): void
    {
        parent::setRole($role);
    }
}

class OpenDiscriminatorChild extends RestrictedDiscriminatorBase
{
    #[Groups(['write'])]
    private string $role = 'user';

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): void
    {
        $this->role = $role;
    }
}

class AdminTypeDiscriminatorChild extends RestrictedDiscriminatorBase
{
    #[Groups(['admin'])]
    private string $type = 'server';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }
}

class UngroupedTypeDiscriminatorChild extends RestrictedDiscriminatorBase
{
    private string $type = 'server';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }
}

class DefaultGroupTypeDiscriminatorChild extends RestrictedDiscriminatorBase
{
    #[Groups(['Default'])]
    private string $type = 'server';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }
}

class UnmappedParent
{
}

class UnmappedChildWithIgnoredAttribute extends UnmappedParent
{
    #[Ignore]
    private bool $verified = false;

    public function getVerified(): bool
    {
        return $this->verified;
    }

    public function setVerified(bool $verified): void
    {
        $this->verified = $verified;
    }
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'middle' => NestedRestrictedDiscriminatorMiddle::class,
])]
abstract class NestedRestrictedDiscriminatorBase
{
    private string $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

#[DiscriminatorMap(typeProperty: 'nested_type', mapping: [
    'leaf' => NestedRestrictedDiscriminatorLeaf::class,
    'leaf_with_ignored_type' => NestedRestrictedDiscriminatorLeafWithIgnoredType::class,
])]
abstract class NestedRestrictedDiscriminatorMiddle extends NestedRestrictedDiscriminatorBase
{
}

class NestedRestrictedDiscriminatorLeaf extends NestedRestrictedDiscriminatorMiddle
{
    #[Ignore]
    private bool $verified = false;

    public function getVerified(): bool
    {
        return $this->verified;
    }

    public function setVerified(bool $verified): void
    {
        $this->verified = $verified;
    }
}

class RestrictedDiscriminatorHolder
{
    private ?RestrictedDiscriminatorBase $notification = null;

    public function getNotification(): ?RestrictedDiscriminatorBase
    {
        return $this->notification;
    }

    public function setNotification(?RestrictedDiscriminatorBase $notification): void
    {
        $this->notification = $notification;
    }
}

class KeyedDiscriminatorHolder
{
    /** @var array<string, RestrictedDiscriminatorBase> */
    private array $notifications = [];

    /** @return array<string, RestrictedDiscriminatorBase> */
    public function getNotifications(): array
    {
        return $this->notifications;
    }

    /** @param array<string, RestrictedDiscriminatorBase> $notifications */
    public function setNotifications(array $notifications): void
    {
        $this->notifications = $notifications;
    }
}

class NestedRestrictedDiscriminatorLeafWithIgnoredType extends NestedRestrictedDiscriminatorMiddle
{
    #[Ignore]
    private string $type = 'server';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'middle' => NestedConstructorDiscriminatorMiddle::class,
])]
abstract class NestedConstructorDiscriminatorBase
{
}

#[DiscriminatorMap(typeProperty: 'nested_type', mapping: [
    'leaf' => NestedConstructorDiscriminatorLeaf::class,
])]
abstract class NestedConstructorDiscriminatorMiddle extends NestedConstructorDiscriminatorBase
{
}

class NestedConstructorDiscriminatorLeaf extends NestedConstructorDiscriminatorMiddle
{
    public function __construct(
        private string $type,
        #[Groups(['write'])]
        private string $name = '',
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'root' => ConcreteRestrictedDiscriminatorRoot::class,
    'other' => ConcreteRestrictedDiscriminatorOther::class,
])]
class ConcreteRestrictedDiscriminatorRoot
{
    #[Ignore]
    private string $role = 'user';

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): void
    {
        $this->role = $role;
    }
}

class ConcreteRestrictedDiscriminatorOther
{
    private string $role = 'user';

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): void
    {
        $this->role = $role;
    }
}

interface DummyDnfInterfaceA
{
}

interface DummyDnfInterfaceB
{
}

class DummyImplementingBothInterfaces implements DummyDnfInterfaceA, DummyDnfInterfaceB
{
}

class DummyWithIntersectionTypes
{
    public DummyDnfInterfaceA&DummyDnfInterfaceB $intersection;
    public (DummyDnfInterfaceA&DummyDnfInterfaceB)|null $nullable = null;
    public (DummyDnfInterfaceA&DummyDnfInterfaceB)|string $value;
}

/**
 * @template T of int|string
 */
class DummyWithUnionBoundTemplate
{
    /** @var T */
    public mixed $value;

    /** @var T|null */
    public mixed $nullableValue = null;
}

class ChildWithGroups
{
    #[Groups(['public', 'owner'])]
    private $name;

    #[Groups(['owner'])]
    private $email;

    public function __construct(string $name, string $email)
    {
        $this->name = $name;
        $this->email = $email;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}

class ParentWideningChildGroups
{
    #[Groups(['public'])]
    #[Context(normalizationContext: ['groups' => ['owner']])]
    private $child;

    public function __construct(ChildWithGroups $child)
    {
        $this->child = $child;
    }

    public function getChild(): ChildWithGroups
    {
        return $this->child;
    }
}

class ParentKeepingChildGroups
{
    #[Groups(['public'])]
    private $child;

    public function __construct(ChildWithGroups $child)
    {
        $this->child = $child;
    }

    public function getChild(): ChildWithGroups
    {
        return $this->child;
    }
}

class OrderWithCustomerContext
{
    #[Context(denormalizationContext: ['groups' => ['customer:write']])]
    private $customer;

    public function getCustomer(): ?CustomerWithWriteGroups
    {
        return $this->customer;
    }

    public function setCustomer(?CustomerWithWriteGroups $customer): void
    {
        $this->customer = $customer;
    }
}

class CustomerWithWriteGroups
{
    #[Groups(['customer:write'])]
    private $name = '';

    #[Groups(['admin:write'])]
    private $vip = false;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function isVip(): bool
    {
        return $this->vip;
    }

    public function setVip(bool $vip): void
    {
        $this->vip = $vip;
    }
}

class FoldedNameCollisionDummy
{
    private string $firstName = '';
    private string $first_name = '';

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): void
    {
        $this->firstName = $firstName;
    }

    public function getFirst_name(): string
    {
        return $this->first_name;
    }

    public function setFirst_name(string $first_name): void
    {
        $this->first_name = $first_name;
    }
}

class ExternalDiscriminatorRecord
{
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'payloadKind'])]
    public ExternalPayload $payload;
}

class ExternalDiscriminatorRecordWithConstructor
{
    public function __construct(
        public string $type,
        #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
        public ExternalPayload $payload,
    ) {
    }
}

#[DiscriminatorMap(typeProperty: 'kind', mapping: ['text' => ExternalTextPayload::class, 'image' => ExternalImagePayload::class, 'required' => ExternalPayloadWithKind::class, 'custom' => ExternalCustomPayload::class, 'empty' => ExternalEmptyPayload::class])]
interface ExternalPayload
{
}

class ExternalTextPayload implements ExternalPayload
{
    public string $message;
}

#[DiscriminatorMap(typeProperty: 'form', mapping: ['circle' => ExternalPayloadCircle::class])]
interface ExternalPayloadShape
{
}

class ExternalPayloadCircle implements ExternalPayloadShape
{
}

class ExternalImagePayload implements ExternalPayload
{
    public string $url;
}

class ExternalDiscriminatorCollection
{
    /** @var list<ExternalPayload> */
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
    public array $payload;
}

class ExternalDiscriminatorWithoutMap
{
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
    public string $payload;
}

class ExternalDiscriminatorWithInvalidOption
{
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => []])]
    public ExternalPayload $payload;
}

class ExternalPayloadWithKind implements ExternalPayload
{
    public function __construct(public string $kind, public string $message)
    {
    }
}

class ExternalDiscriminatorRecordWithIgnoredSibling extends ExternalDiscriminatorRecord
{
    #[Ignore]
    public string $payloadKind = 'ignored';
}

class ExternalDiscriminatorRecordWithGroupedSibling
{
    #[Groups(['internal'])]
    public string $payloadKind = 'internal';

    #[Groups(['public'])]
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'payloadKind'])]
    public ExternalPayload $payload;
}

class ExternalEmptyPayload implements ExternalPayload
{
}

class ExternalCustomPayload implements ExternalPayload, NormalizableInterface
{
    public function normalize(NormalizerInterface $normalizer, ?string $format = null, array $context = []): array
    {
        return ['kind' => 'custom', 'nested' => $normalizer->normalize((object) ['value' => 'Hello'], $format, $context)];
    }
}

class ExternalDiscriminatorRecordWithCamelCaseType
{
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
    public ExternalPayloadWithCamelCaseType $payload;
}

#[DiscriminatorMap(typeProperty: 'contentType', mapping: ['text' => ExternalPayloadWithContentType::class])]
interface ExternalPayloadWithCamelCaseType
{
}

class ExternalPayloadWithContentType implements ExternalPayloadWithCamelCaseType
{
    public string $contentType = 'unset';
    public string $message;
}

class ExternalDiscriminatorRecordWithNestedMap
{
    #[Context([AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
    public ExternalNestedPayload $payload;
}

#[DiscriminatorMap(typeProperty: 'kind', mapping: ['media' => ExternalMediaPayload::class])]
interface ExternalNestedPayload
{
}

#[DiscriminatorMap(typeProperty: 'mediaType', mapping: ['video' => ExternalVideoPayload::class])]
abstract class ExternalMediaPayload implements ExternalNestedPayload
{
}

class ExternalVideoPayload extends ExternalMediaPayload
{
    public function __construct(public string $kind, public string $url)
    {
    }
}
