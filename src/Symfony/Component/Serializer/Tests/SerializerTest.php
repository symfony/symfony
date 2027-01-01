<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\DataUriNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeZoneNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Normalizer\UidNormalizer;
use Symfony\Component\Serializer\Normalizer\UnwrappingDenormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\Tests\Fixtures\AsymmetricVisibilityDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummyFirstChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummySecondChild;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupClassDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedNameAttributeDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DenormalizableDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DummyFirstChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageNumberOne;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageNumberThree;
use Symfony\Component\Serializer\Tests\Fixtures\DummyMessageNumberTwo;
use Symfony\Component\Serializer\Tests\Fixtures\DummyNullableInt;
use Symfony\Component\Serializer\Tests\Fixtures\DummyObjectWithEnumConstructor;
use Symfony\Component\Serializer\Tests\Fixtures\DummyObjectWithEnumProperty;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectOrNull;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithUnion;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithVariadicParameter;
use Symfony\Component\Serializer\Tests\Fixtures\FalseBuiltInDummy;
use Symfony\Component\Serializer\Tests\Fixtures\FooImplementationDummy;
use Symfony\Component\Serializer\Tests\Fixtures\FooInterfaceDummyDenormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\NormalizableTraversableDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ObjectCollectionPropertyDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Php74Full;
use Symfony\Component\Serializer\Tests\Fixtures\Php80WithOptionalConstructorParameter;
use Symfony\Component\Serializer\Tests\Fixtures\Php80WithPromotedTypedConstructor;
use Symfony\Component\Serializer\Tests\Fixtures\RecursiveConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\RecursiveListConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\RecursiveVariadicConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\TraversableDummy;
use Symfony\Component\Serializer\Tests\Fixtures\TrueBuiltInDummy;
use Symfony\Component\Serializer\Tests\Fixtures\WithTypedConstructor;
use Symfony\Component\Serializer\Tests\Normalizer\TestDenormalizer;
use Symfony\Component\Serializer\Tests\Normalizer\TestNormalizer;

class SerializerTest extends TestCase
{
    public function testItThrowsExceptionOnInvalidNormalizer()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The class "stdClass" neither implements "Symfony\\Component\\Serializer\\Normalizer\\NormalizerInterface" nor "Symfony\\Component\\Serializer\\Normalizer\\DenormalizerInterface".');

        new Serializer([new \stdClass()]);
    }

    public function testItThrowsExceptionOnInvalidEncoder()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The class "stdClass" neither implements "Symfony\\Component\\Serializer\\Encoder\\EncoderInterface" nor "Symfony\\Component\\Serializer\\Encoder\\DecoderInterface"');

        new Serializer([], [new \stdClass()]);
    }

    public function testShutdownKeepsTheSerializerUsable()
    {
        $serializer = new Serializer([new DateTimeNormalizer(), new ObjectNormalizer()], [new JsonEncoder()]);
        $serializer->shutdown();

        $object = new DummyEntityWithStringAndDateTime('foo', new \DateTimeImmutable('2026-10-21T00:00:00+00:00'));
        $json = '{"bar":"foo","date":"2026-10-21T00:00:00+00:00"}';

        $this->assertSame($json, $serializer->serialize($object, 'json'));
        $this->assertEquals($object, $serializer->deserialize($json, DummyEntityWithStringAndDateTime::class, 'json'));
    }

    public function testShutdownLetsPhpFreeTheSerializerWithoutTheGarbageCollector()
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new XmlEncoder()]);
        $serializer->serialize(new DummyNullableInt(), 'xml');
        $serializer->shutdown();

        $serializer = \WeakReference::create($serializer);

        $this->assertNull($serializer->get());
    }

    public function testTheNormalizersOfAFreedSerializerThrow()
    {
        $normalizer = new ObjectNormalizer();
        new Serializer([$normalizer])->shutdown();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The serializer was released when the kernel shut down.');

        $normalizer->normalize(new DummyEntityWithStringAndDateTime('foo', new \DateTimeImmutable()));
    }

    public function testNormalizeNoMatch()
    {
        $serializer = new Serializer([$this->createStub(NormalizerInterface::class)]);

        $this->expectException(UnexpectedValueException::class);

        $serializer->normalize(new \stdClass(), 'xml');
    }

    public function testNormalizeTraversable()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $result = $serializer->serialize(new TraversableDummy(), 'json');
        $this->assertEquals('{"foo":"foo","bar":"bar"}', $result);
    }

    public function testNormalizeGeneratorWithRepeatedKeys()
    {
        $generator = (static function () {
            yield from ['a', 'b'];
            yield from ['c', 'd', 'e'];
        })();

        $this->assertSame(['a', 'b', 'c', 'd', 'e'], (new Serializer())->normalize($generator));
    }

    public function testNormalizeTraversableKeepsItsKeys()
    {
        $generator = (static function () {
            yield 3 => 'a';
            yield 'foo' => 'b';
            yield 0 => 'c';
            yield 'foo' => 'd';
        })();

        $this->assertSame([3 => 'a', 'foo' => 'd', 0 => 'c'], (new Serializer())->normalize($generator));
    }

    public function testNormalizeGivesPriorityToInterfaceOverTraversable()
    {
        $serializer = new Serializer([new CustomNormalizer()], ['json' => new JsonEncoder()]);
        $result = $serializer->serialize(new NormalizableTraversableDummy(), 'json');
        $this->assertEquals('{"foo":"normalizedFoo","bar":"normalizedBar"}', $result);
    }

    public function testNormalizeOnDenormalizer()
    {
        $serializer = new Serializer([new TestDenormalizer()], []);

        $this->expectException(UnexpectedValueException::class);

        $serializer->normalize(new \stdClass(), 'json');
    }

    public function testDenormalizeNoMatch()
    {
        $serializer = new Serializer([$this->createStub(NormalizerInterface::class)]);

        $this->expectException(UnexpectedValueException::class);

        $serializer->denormalize('foo', 'stdClass');
    }

    public function testDenormalizeOnObjectThatOnlySupportsDenormalization()
    {
        $serializer = new Serializer([new CustomNormalizer()]);

        $obj = $serializer->denormalize('foo', (new DenormalizableDummy())::class, 'xml');
        $this->assertInstanceOf(DenormalizableDummy::class, $obj);
    }

    public function testDenormalizeOnNormalizer()
    {
        $serializer = new Serializer([new TestNormalizer()], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(UnexpectedValueException::class);

        $serializer->denormalize(json_encode($data), 'stdClass', 'json');
    }

    public function testCustomNormalizerCanNormalizeCollectionsAndScalar()
    {
        $serializer = new Serializer([new TestNormalizer()], []);
        $this->assertNull($serializer->normalize(['a', 'b']));
        $this->assertNull($serializer->normalize(new \ArrayObject(['c', 'd'])));
        $this->assertNull($serializer->normalize([]));
        $this->assertNull($serializer->normalize('test'));
    }

    public function testNormalizeWithSupportOnData()
    {
        $normalizer1 = $this->createStub(NormalizerInterface::class);
        $normalizer1->method('getSupportedTypes')->willReturn(['*' => false]);
        $normalizer1->method('supportsNormalization')
            ->willReturnCallback(static fn ($data, $format) => isset($data->test));
        $normalizer1->method('normalize')->willReturn('test1');

        $normalizer2 = $this->createStub(NormalizerInterface::class);
        $normalizer2->method('getSupportedTypes')->willReturn(['*' => false]);
        $normalizer2->method('supportsNormalization')
            ->willReturn(true);
        $normalizer2->method('normalize')->willReturn('test2');

        $serializer = new Serializer([$normalizer1, $normalizer2]);

        $data = new \stdClass();
        $data->test = true;
        $this->assertEquals('test1', $serializer->normalize($data));

        $this->assertEquals('test2', $serializer->normalize(new \stdClass()));
    }

    public function testDenormalizeWithSupportOnData()
    {
        $denormalizer1 = $this->createStub(DenormalizerInterface::class);
        $denormalizer1->method('getSupportedTypes')->willReturn(['*' => false]);
        $denormalizer1->method('supportsDenormalization')
            ->willReturnCallback(static fn ($data, $type, $format) => isset($data['test1']));
        $denormalizer1->method('denormalize')->willReturn('test1');

        $denormalizer2 = $this->createStub(DenormalizerInterface::class);
        $denormalizer2->method('getSupportedTypes')->willReturn(['*' => false]);
        $denormalizer2->method('supportsDenormalization')
            ->willReturn(true);
        $denormalizer2->method('denormalize')->willReturn('test2');

        $serializer = new Serializer([$denormalizer1, $denormalizer2]);

        $this->assertEquals('test1', $serializer->denormalize(['test1' => true], 'test'));

        $this->assertEquals('test2', $serializer->denormalize([], 'test'));
    }

    public function testSerialize()
    {
        $serializer = new Serializer([new GetSetMethodNormalizer()], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $result = $serializer->serialize(Model::fromArray($data), 'json');
        $this->assertEquals(json_encode($data), $result);
    }

    public function testSerializeScalar()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $result = $serializer->serialize('foo', 'json');
        $this->assertEquals('"foo"', $result);
    }

    public function testSerializeArrayOfScalars()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $data = ['foo', [5, 3]];
        $result = $serializer->serialize($data, 'json');
        $this->assertEquals(json_encode($data), $result);
    }

    public function testSerializeEmpty()
    {
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        $data = ['foo' => new \stdClass()];

        // Old buggy behaviour
        $result = $serializer->serialize($data, 'json');
        $this->assertEquals('{"foo":[]}', $result);

        $result = $serializer->serialize($data, 'json', ['preserve_empty_objects' => true]);
        $this->assertEquals('{"foo":{}}', $result);
    }

    public function testSerializeNoEncoder()
    {
        $serializer = new Serializer([], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(UnexpectedValueException::class);

        $serializer->serialize($data, 'json');
    }

    public function testSerializeNoNormalizer()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(LogicException::class);

        $serializer->serialize(Model::fromArray($data), 'json');
    }

    public function testDeserialize()
    {
        $serializer = new Serializer([new GetSetMethodNormalizer()], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $result = $serializer->deserialize(json_encode($data), Model::class, 'json');
        $this->assertEquals($data, $result->toArray());
    }

    public function testDeserializeUseCache()
    {
        $serializer = new Serializer([new GetSetMethodNormalizer()], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $serializer->deserialize(json_encode($data), Model::class, 'json');
        $data = ['title' => 'bar', 'numbers' => [2, 8]];
        $result = $serializer->deserialize(json_encode($data), Model::class, 'json');
        $this->assertEquals($data, $result->toArray());
    }

    public function testDeserializeNoNormalizer()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(LogicException::class);

        $serializer->deserialize(json_encode($data), Model::class, 'json');
    }

    public function testDeserializeWrongNormalizer()
    {
        $serializer = new Serializer([new CustomNormalizer()], ['json' => new JsonEncoder()]);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(UnexpectedValueException::class);

        $serializer->deserialize(json_encode($data), Model::class, 'json');
    }

    public function testDeserializeNoEncoder()
    {
        $serializer = new Serializer([], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];

        $this->expectException(UnexpectedValueException::class);

        $serializer->deserialize(json_encode($data), Model::class, 'json');
    }

    public function testDeserializeSupported()
    {
        $serializer = new Serializer([new GetSetMethodNormalizer()], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $this->assertTrue($serializer->supportsDenormalization(json_encode($data), Model::class, 'json'));
    }

    public function testDeserializeNotSupported()
    {
        $serializer = new Serializer([new GetSetMethodNormalizer()], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $this->assertFalse($serializer->supportsDenormalization(json_encode($data), 'stdClass', 'json'));
    }

    public function testDeserializeNotSupportedMissing()
    {
        $serializer = new Serializer([], []);
        $data = ['title' => 'foo', 'numbers' => [5, 3]];
        $this->assertFalse($serializer->supportsDenormalization(json_encode($data), Model::class, 'json'));
    }

    public function testEncode()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $data = ['foo', [5, 3]];
        $result = $serializer->encode($data, 'json');
        $this->assertEquals(json_encode($data), $result);
    }

    public function testDecode()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);
        $data = ['foo', [5, 3]];
        $result = $serializer->decode(json_encode($data), 'json');
        $this->assertEquals($data, $result);
    }

    public function testSupportsArrayDeserialization()
    {
        $serializer = new Serializer(
            [
                new GetSetMethodNormalizer(),
                new PropertyNormalizer(),
                new ObjectNormalizer(),
                new CustomNormalizer(),
                new ArrayDenormalizer(),
            ],
            [
                'json' => new JsonEncoder(),
            ]
        );

        $this->assertTrue(
            $serializer->supportsDenormalization([], __NAMESPACE__.'\Model[]', 'json')
        );
    }

    public function testDeserializeArray()
    {
        $jsonData = '[{"title":"foo","numbers":[5,3]},{"title":"bar","numbers":[2,8]}]';

        $expectedData = [
            Model::fromArray(['title' => 'foo', 'numbers' => [5, 3]]),
            Model::fromArray(['title' => 'bar', 'numbers' => [2, 8]]),
        ];

        $serializer = new Serializer(
            [
                new GetSetMethodNormalizer(),
                new ArrayDenormalizer(),
            ],
            [
                'json' => new JsonEncoder(),
            ]
        );

        $this->assertEquals(
            $expectedData,
            $serializer->deserialize($jsonData, __NAMESPACE__.'\Model[]', 'json')
        );
    }

    public function testNormalizerAware()
    {
        $normalizerAware = $this->createMock(NormalizerAwareNormalizer::class);
        $normalizerAware->expects($this->once())
            ->method('setNormalizer');

        new Serializer([$normalizerAware]);
    }

    public function testDenormalizerAware()
    {
        $denormalizerAware = $this->createMock(DenormalizerAwareDenormalizer::class);
        $denormalizerAware->expects($this->once())
            ->method('setDenormalizer');

        new Serializer([$denormalizerAware]);
    }

    public function testDeserializeObjectConstructorWithObjectTypeHint()
    {
        $jsonData = '{"bar":{"value":"baz"}}';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $this->assertEquals(new Foo(new Bar('baz')), $serializer->deserialize($jsonData, Foo::class, 'json'));
    }

    public function testDeserializeAndSerializeAbstractObjectsWithTheClassMetadataDiscriminatorResolver()
    {
        $example = new AbstractDummyFirstChild('foo-value', 'bar-value');
        $example->setQuux(new DummyFirstChildQuux('quux'));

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
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PhpDocExtractor(), $discriminatorResolver)], ['json' => new JsonEncoder()]);

        $jsonData = '{"type":"first","quux":{"value":"quux"},"bar":"bar-value","baz":null,"foo":"foo-value"}';

        $deserialized = $serializer->deserialize($jsonData, AbstractDummy::class, 'json');
        $this->assertEquals($example, $deserialized);

        $serialized = $serializer->serialize($deserialized, 'json');
        $this->assertEquals($jsonData, $serialized);
    }

    public function testDeserializeAndSerializeInterfacedObjectsWithTheClassMetadataDiscriminatorResolver()
    {
        $example = new DummyMessageNumberOne();
        $example->one = 1;

        $jsonData = '{"type":"one","one":1,"two":null}';

        $serializer = $this->serializerWithClassDiscriminator();
        $deserialized = $serializer->deserialize($jsonData, DummyMessageInterface::class, 'json');
        $this->assertEquals($example, $deserialized);

        $serialized = $serializer->serialize($deserialized, 'json');
        $this->assertEquals($jsonData, $serialized);
    }

    public function testDeserializeAndSerializeInterfacedObjectsWithTheClassMetadataDiscriminatorResolverAndGroups()
    {
        $example = new DummyMessageNumberOne();
        $example->two = 2;

        $serializer = $this->serializerWithClassDiscriminator();
        $deserialized = $serializer->deserialize('{"type":"one","one":1,"two":2}', DummyMessageInterface::class, 'json', [
            'groups' => ['two'],
        ]);

        $this->assertEquals($example, $deserialized);

        $serialized = $serializer->serialize($deserialized, 'json', [
            'groups' => ['two'],
        ]);

        $this->assertEquals('{"two":2,"type":"one"}', $serialized);
    }

    public function testDeserializeAndSerializeNestedInterfacedObjectsWithTheClassMetadataDiscriminator()
    {
        $nested = new DummyMessageNumberOne();
        $nested->one = 'foo';

        $example = new DummyMessageNumberTwo();
        $example->setNested($nested);

        $serializer = $this->serializerWithClassDiscriminator();

        $serialized = $serializer->serialize($example, 'json');
        $deserialized = $serializer->deserialize($serialized, DummyMessageInterface::class, 'json');

        $this->assertEquals($example, $deserialized);
    }

    public function testDeserializeAndSerializeNestedAbstractAndInterfacedObjectsWithTheClassMetadataDiscriminator()
    {
        $example = new DummyMessageNumberThree();

        $serializer = $this->serializerWithClassDiscriminator();

        $serialized = $serializer->serialize($example, 'json');
        $deserialized = $serializer->deserialize($serialized, DummyMessageInterface::class, 'json');

        $this->assertEquals($example, $deserialized);
    }

    public function testExceptionWhenTypeIsNotKnownInDiscriminator()
    {
        try {
            $this->serializerWithClassDiscriminator()->deserialize('{"type":"second","one":1}', DummyMessageInterface::class, 'json');

            $this->fail();
        } catch (\Throwable $e) {
            $this->assertInstanceOf(NotNormalizableValueException::class, $e);
            $this->assertSame('The type "second" is not a valid value.', $e->getMessage());
            $this->assertSame('string', $e->getCurrentType());
            $this->assertSame(['string'], $e->getExpectedTypes());
            $this->assertSame('type', $e->getPath());
            $this->assertTrue($e->canUseMessageForUser());
        }
    }

    public function testExceptionWhenTypeIsNotInTheBodyToDeserialiaze()
    {
        try {
            $this->serializerWithClassDiscriminator()->deserialize('{"one":1}', DummyMessageInterface::class, 'json');

            $this->fail();
        } catch (\Throwable $e) {
            $this->assertInstanceOf(NotNormalizableValueException::class, $e);
            $this->assertSame('Type property "type" not found for the abstract object "Symfony\Component\Serializer\Tests\Fixtures\DummyMessageInterface".', $e->getMessage());
            $this->assertSame('null', $e->getCurrentType());
            $this->assertSame(['string'], $e->getExpectedTypes());
            $this->assertSame('type', $e->getPath());
            $this->assertFalse($e->canUseMessageForUser());
        }
    }

    public function testNotNormalizableValueExceptionMessageForAResource()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('An unexpected value could not be normalized: "stream" resource');

        (new Serializer())->normalize(tmpfile());
    }

    public function testNormalizeTransformEmptyArrayObjectToArray()
    {
        $serializer = new Serializer(
            [
                new PropertyNormalizer(),
                new ObjectNormalizer(),
                new ArrayDenormalizer(),
            ],
            [
                'json' => new JsonEncoder(),
            ]
        );

        $object = [];
        $object['foo'] = new \ArrayObject();
        $object['bar'] = new \ArrayObject(['notempty']);
        $object['baz'] = new \ArrayObject(['nested' => new \ArrayObject()]);
        $object['a'] = new \ArrayObject(['nested' => []]);
        $object['b'] = [];

        $this->assertSame('{"foo":[],"bar":["notempty"],"baz":{"nested":[]},"a":{"nested":[]},"b":[]}', $serializer->serialize($object, 'json'));
    }

    public static function provideObjectOrCollectionTests()
    {
        $serializer = new Serializer(
            [
                new PropertyNormalizer(),
                new ObjectNormalizer(),
                new ArrayDenormalizer(),
            ],
            [
                'json' => new JsonEncoder(),
            ]
        );

        $data = [];
        $data['a1'] = new \ArrayObject();
        $data['a2'] = new \ArrayObject(['k' => 'v']);
        $data['b1'] = [];
        $data['b2'] = ['k' => 'v'];
        $data['c1'] = new \ArrayObject(['nested' => new \ArrayObject()]);
        $data['c2'] = new \ArrayObject(['nested' => new \ArrayObject(['k' => 'v'])]);
        $data['d1'] = new \ArrayObject(['nested' => []]);
        $data['d2'] = new \ArrayObject(['nested' => ['k' => 'v']]);
        $data['e1'] = new class {
            public $map = [];
        };
        $data['e2'] = new class {
            public $map = ['k' => 'v'];
        };
        $data['f1'] = new class(new \ArrayObject()) {
            public $map;

            public function __construct(\ArrayObject $map)
            {
                $this->map = $map;
            }
        };
        $data['f2'] = new class(new \ArrayObject(['k' => 'v'])) {
            public $map;

            public function __construct(\ArrayObject $map)
            {
                $this->map = $map;
            }
        };

        $data['g1'] = new Baz([]);
        $data['g2'] = new Baz(['greg']);

        yield [$serializer, $data];
    }

    #[DataProvider('provideObjectOrCollectionTests')]
    public function testNormalizeWithCollection(Serializer $serializer, array $data)
    {
        $expected = '{"a1":[],"a2":{"k":"v"},"b1":[],"b2":{"k":"v"},"c1":{"nested":[]},"c2":{"nested":{"k":"v"}},"d1":{"nested":[]},"d2":{"nested":{"k":"v"}},"e1":{"map":[]},"e2":{"map":{"k":"v"}},"f1":{"map":[]},"f2":{"map":{"k":"v"}},"g1":{"list":[],"settings":[]},"g2":{"list":["greg"],"settings":[]}}';
        $this->assertSame($expected, $serializer->serialize($data, 'json'));
    }

    #[DataProvider('provideObjectOrCollectionTests')]
    public function testNormalizePreserveEmptyArrayObject(Serializer $serializer, array $data)
    {
        $expected = '{"a1":{},"a2":{"k":"v"},"b1":[],"b2":{"k":"v"},"c1":{"nested":{}},"c2":{"nested":{"k":"v"}},"d1":{"nested":[]},"d2":{"nested":{"k":"v"}},"e1":{"map":[]},"e2":{"map":{"k":"v"}},"f1":{"map":{}},"f2":{"map":{"k":"v"}},"g1":{"list":{},"settings":[]},"g2":{"list":["greg"],"settings":[]}}';
        $this->assertSame($expected, $serializer->serialize($data, 'json', [
            AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true,
        ]));
    }

    #[DataProvider('provideObjectOrCollectionTests')]
    public function testNormalizeEmptyArrayAsObject(Serializer $serializer, array $data)
    {
        $expected = '{"a1":[],"a2":{"k":"v"},"b1":{},"b2":{"k":"v"},"c1":{"nested":[]},"c2":{"nested":{"k":"v"}},"d1":{"nested":{}},"d2":{"nested":{"k":"v"}},"e1":{"map":{}},"e2":{"map":{"k":"v"}},"f1":{"map":[]},"f2":{"map":{"k":"v"}},"g1":{"list":[],"settings":{}},"g2":{"list":["greg"],"settings":{}}}';
        $this->assertSame($expected, $serializer->serialize($data, 'json', [
            Serializer::EMPTY_ARRAY_AS_OBJECT => true,
        ]));
    }

    #[DataProvider('provideObjectOrCollectionTests')]
    public function testNormalizeEmptyArrayAsObjectAndPreserveEmptyArrayObject(Serializer $serializer, array $data)
    {
        $expected = '{"a1":{},"a2":{"k":"v"},"b1":{},"b2":{"k":"v"},"c1":{"nested":{}},"c2":{"nested":{"k":"v"}},"d1":{"nested":{}},"d2":{"nested":{"k":"v"}},"e1":{"map":{}},"e2":{"map":{"k":"v"}},"f1":{"map":{}},"f2":{"map":{"k":"v"}},"g1":{"list":{},"settings":{}},"g2":{"list":["greg"],"settings":{}}}';
        $this->assertSame($expected, $serializer->serialize($data, 'json', [
            Serializer::EMPTY_ARRAY_AS_OBJECT => true,
            AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true,
        ]));
    }

    public function testNormalizeScalar()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->assertSame('42', $serializer->serialize(42, 'json'));
        $this->assertSame('true', $serializer->serialize(true, 'json'));
        $this->assertSame('false', $serializer->serialize(false, 'json'));
        $this->assertSame('3.14', $serializer->serialize(3.14, 'json'));
        $this->assertSame('3.14', $serializer->serialize(31.4e-1, 'json'));
        $this->assertSame('"  spaces  "', $serializer->serialize('  spaces  ', 'json'));
        $this->assertSame('"@Ca$e%"', $serializer->serialize('@Ca$e%', 'json'));
    }

    public function testNormalizeScalarArray()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->assertSame('[42]', $serializer->serialize([42], 'json'));
        $this->assertSame('[true,false]', $serializer->serialize([true, false], 'json'));
        $this->assertSame('[3.14,3.24]', $serializer->serialize([3.14, 32.4e-1], 'json'));
        $this->assertSame('["  spaces  ","@Ca$e%"]', $serializer->serialize(['  spaces  ', '@Ca$e%'], 'json'));
    }

    public function testNormalizeNestedScalarsWithAFormatSpecificNormalizer()
    {
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('getSupportedTypes')->willReturnCallback(static fn ($format) => 'json' === $format ? ['native-string' => false] : []);
        $normalizer->method('supportsNormalization')->willReturnCallback(static fn ($data) => 'special' === $data);
        $normalizer->method('normalize')->willReturn('normalized');

        $serializer = new Serializer([$normalizer]);
        $data = ['ordinary', 'special'];

        $this->assertSame($data, $serializer->normalize($data));
        $this->assertSame($data, $serializer->normalize($data, 'xml'));
        $this->assertSame(['ordinary', 'normalized'], $serializer->normalize($data, 'json'));
        $this->assertSame($data, $serializer->normalize($data, 'xml'));
    }

    public function testNormalizeNestedScalarsWithAContextDependentNormalizer()
    {
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('getSupportedTypes')->willReturn(['native-string' => false]);
        $normalizer->method('supportsNormalization')->willReturnCallback(static fn ($data, $format, $context) => $context['uppercase'] ?? false);
        $normalizer->method('normalize')->willReturnCallback(static fn ($data) => strtoupper($data));

        $serializer = new Serializer([$normalizer]);
        $data = ['id' => 42, 'item' => ['id' => 7, 'name' => 'shirt']];

        $this->assertSame($data, $serializer->normalize($data, 'json'));
        $this->assertSame(['id' => 42, 'item' => ['id' => 7, 'name' => 'SHIRT']], $serializer->normalize($data, 'json', ['uppercase' => true]));
    }

    public function testNormalizeCallsOverriddenMethodForRepeatedScalars()
    {
        $serializer = new class extends Serializer {
            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
            {
                $value = parent::normalize($data, $format, $context);

                return \is_int($value) ? $value + 1 : $value;
            }
        };

        $this->assertSame([2, 3, 4], $serializer->normalize([1, 2, 3]));
    }

    public function testDeserializeScalar()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->assertSame(42, $serializer->deserialize('42', 'int', 'json'));
        $this->assertTrue($serializer->deserialize('true', 'bool', 'json'));
        $this->assertSame(3.14, $serializer->deserialize('3.14', 'float', 'json'));
        $this->assertSame(3.14, $serializer->deserialize('31.4e-1', 'float', 'json'));
        $this->assertSame('  spaces  ', $serializer->deserialize('"  spaces  "', 'string', 'json'));
        $this->assertSame('@Ca$e%', $serializer->deserialize('"@Ca$e%"', 'string', 'json'));
    }

    public function testDeserializeLegacyScalarType()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->expectException(LogicException::class);

        $serializer->deserialize('42', 'integer', 'json');
    }

    public function testDeserializeScalarTypeToCustomType()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->expectException(LogicException::class);

        $serializer->deserialize('"something"', Foo::class, 'json');
    }

    public function testDeserializeNonscalarTypeToScalar()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->deserialize('{"foo":true}', 'string', 'json');
    }

    public function testDeserializeInconsistentScalarType()
    {
        $serializer = new Serializer([], ['json' => new JsonEncoder()]);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->deserialize('"42"', 'int', 'json');
    }

    public function testDeserializeScalarArray()
    {
        $serializer = new Serializer([new ArrayDenormalizer()], ['json' => new JsonEncoder()]);

        $this->assertSame([42], $serializer->deserialize('[42]', 'int[]', 'json'));
        $this->assertSame([true, false], $serializer->deserialize('[true,false]', 'bool[]', 'json'));
        $this->assertSame([3.14, 3.24], $serializer->deserialize('[3.14,32.4e-1]', 'float[]', 'json'));
        $this->assertSame(['  spaces  ', '@Ca$e%'], $serializer->deserialize('["  spaces  ","@Ca$e%"]', 'string[]', 'json'));
    }

    public function testDeserializeInconsistentScalarArray()
    {
        $serializer = new Serializer([new ArrayDenormalizer()], ['json' => new JsonEncoder()]);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->deserialize('["42"]', 'int[]', 'json');
    }

    public function testDeserializeOnObjectWithObjectCollectionProperty()
    {
        $serializer = new Serializer([new FooInterfaceDummyDenormalizer(), new ObjectNormalizer(null, null, null, new PhpDocExtractor())], [new JsonEncoder()]);

        $obj = $serializer->deserialize('{"foo":[{"name":"bar"}]}', ObjectCollectionPropertyDummy::class, 'json');
        $this->assertInstanceOf(ObjectCollectionPropertyDummy::class, $obj);

        $fooDummyObjects = $obj->getFoo();
        $this->assertCount(1, $fooDummyObjects);

        $fooDummyObject = $fooDummyObjects[0];
        $this->assertInstanceOf(FooImplementationDummy::class, $fooDummyObject);
        $this->assertSame('bar', $fooDummyObject->name);
    }

    public function testDeserializeWrappedScalar()
    {
        $serializer = new Serializer([new UnwrappingDenormalizer()], ['json' => new JsonEncoder()]);

        $this->assertSame(42, $serializer->deserialize('{"wrapper": 42}', 'int', 'json', [UnwrappingDenormalizer::UNWRAP_PATH => '[wrapper]']));
    }

    public function testDeserializeNullableIntInXml()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['xml' => new XmlEncoder()]);

        $obj = $serializer->deserialize('<?xml version="1.0" encoding="UTF-8"?><DummyNullableInt><value/></DummyNullableInt>', DummyNullableInt::class, 'xml');
        $this->assertInstanceOf(DummyNullableInt::class, $obj);
        $this->assertNull($obj->value);
    }

    public function testDeserializeIntAsStringPropertyInXML()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer($classMetadataFactory, $nameConverter, null, $extractor)], ['xml' => new XmlEncoder()]);

        $obj = $serializer->deserialize('<?xml version="1.0" encoding="UTF-8"?><NameAttributeDummy foo="123" />', SerializedNameAttributeDummy::class, 'xml');

        $this->assertSame('123', $obj->foo);
    }

    public function testUnionTypeDeserializable()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer(
            [
                new DateTimeNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, new ClassDiscriminatorFromClassMetadata($classMetadataFactory)),
            ],
            ['json' => new JsonEncoder()]
        );

        $actual = $serializer->deserialize('{ "changed": null }', DummyUnionType::class, 'json', [
            DateTimeNormalizer::FORMAT_KEY => \DateTimeinterface::ATOM,
        ]);

        $this->assertEquals((new DummyUnionType())->setChanged(null), $actual, 'Union type denormalization first case failed.');

        $actual = $serializer->deserialize('{ "changed": "2022-03-22T16:15:05+0000" }', DummyUnionType::class, 'json', [
            DateTimeNormalizer::FORMAT_KEY => \DateTimeinterface::ATOM,
        ]);

        $expectedDateTime = \DateTimeImmutable::createFromFormat(\DateTimeinterface::ATOM, '2022-03-22T16:15:05+0000');
        $this->assertEquals((new DummyUnionType())->setChanged($expectedDateTime), $actual, 'Union type denormalization second case failed.');

        $actual = $serializer->deserialize('{ "changed": false }', DummyUnionType::class, 'json', [
            DateTimeNormalizer::FORMAT_KEY => \DateTimeinterface::ATOM,
        ]);

        $this->assertEquals(new DummyUnionType(), $actual, 'Union type denormalization third case failed.');
    }

    public function testUnionTypeDeserializableWithoutAllowedExtraAttributes()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer(
            [
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, new ClassDiscriminatorFromClassMetadata($classMetadataFactory)),
            ],
            ['json' => new JsonEncoder()]
        );

        $actual = $serializer->deserialize('{ "v": { "a": 0 }}', DummyUnionWithAAndCAndB::class, 'json', [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);

        $this->assertEquals(new DummyUnionWithAAndCAndB(new DummyATypeForUnion()), $actual);

        $actual = $serializer->deserialize('{ "v": { "b": 1 }}', DummyUnionWithAAndCAndB::class, 'json', [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);

        $this->assertEquals(new DummyUnionWithAAndCAndB(new DummyBTypeForUnion()), $actual);

        $actual = $serializer->deserialize('{ "v": { "c": 3 }}', DummyUnionWithAAndCAndB::class, 'json', [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);

        $this->assertEquals(new DummyUnionWithAAndCAndB(new DummyCTypeForUnion(3)), $actual);

        $this->expectException(ExtraAttributesException::class);
        $serializer->deserialize('{ "v": { "b": 1, "d": "i am not allowed" }}', DummyUnionWithAAndCAndB::class, 'json', [
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);
    }

    public function testNestedUnionTypesDeserializable()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        $expected = null;
        for ($i = 0; $i < 5; ++$i) {
            $child = $expected;
            $expected = new DummyNestedUnionB();
            $expected->child = $child;
            $expected->v = 'x';
        }
        $child = $expected;
        $expected = new DummyNestedUnionA();
        $expected->child = $child;

        $actual = $serializer->deserialize('{"child":'.str_repeat('{"child":', 5).'null'.str_repeat(',"v":"x"}', 5).'}', DummyNestedUnionA::class, 'json');

        $this->assertEquals($expected, $actual);
    }

    #[DataProvider('provideDeeplyNestedUnionTypes')]
    public function testDeeplyNestedUnionTypesAreNotDenormalizedForEachTypeOfEachLevel(string $json, array $context, string $expectedException, string $expectedMessage)
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, $extractor)], ['json' => new JsonEncoder()]);

        DummyNestedUnionA::$instances = 0;

        try {
            $serializer->deserialize($json, DummyNestedUnionA::class, 'json', $context);
            $this->fail('An exception should be thrown.');
        } catch (NotNormalizableValueException|ExtraAttributesException $e) {
            $this->assertInstanceOf($expectedException, $e);
            $this->assertSame($expectedMessage, $e->getMessage());
        }

        $this->assertLessThan(1000, DummyNestedUnionA::$instances);
    }

    public static function provideDeeplyNestedUnionTypes(): iterable
    {
        $nest = static fn (string $end): string => str_repeat('{"child":', 14).'null'.str_repeat($end, 14);
        $extraMessage = 'Extra attributes are not allowed ("'.str_repeat('child.', 13).'extra" is unknown).';

        yield 'no type accepts the values' => [$nest(',"v":[]}'), [], NotNormalizableValueException::class, \sprintf('The type of the "v" attribute for class "%s" must be one of "string" ("array" given).', DummyNestedUnionB::class)];
        yield 'extra attribute' => [$nest(',"extra":1}'), [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false], ExtraAttributesException::class, $extraMessage];
        yield 'extra attribute when collecting errors' => [$nest(',"extra":1}'), [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false, DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true], ExtraAttributesException::class, $extraMessage];
        yield 'the second type accepts the values' => ['{"child":'.$nest(',"v":"x"}').'}', [], NotNormalizableValueException::class, \sprintf('The type of the "v" attribute for class "%s" must be one of "int" ("string" given).', DummyNestedUnionA::class)];
    }

    public function testDeeplyNestedListsOfUnionTypesAreNotDenormalizedForEachTypeOfEachLevel()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        DummyNestedUnionA::$instances = 0;

        try {
            $serializer->deserialize(str_repeat('{"items":[', 8).str_repeat('],"v":[]}', 8), DummyNestedUnionListA::class, 'json');
            $this->fail('An exception should be thrown.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame(\sprintf('The type of the "items" attribute for class "%s" must be one of "array" ("array" given).', DummyNestedUnionListA::class), $e->getMessage());
        }

        $this->assertLessThan(1000, DummyNestedUnionA::$instances);
    }

    public function testUnionTypeWithManyTypesDeserializable()
    {
        $types = [];
        for ($i = 0; $i < 20; ++$i) {
            $types[] = $type = 'DummyTypeForLargeUnion'.$i;
            eval(\sprintf('namespace %s; class %s { public function __construct(public DummyATypeForUnion $a, public int $p%d) {} }', __NAMESPACE__, $type, $i));
        }
        eval(\sprintf('namespace %s; class DummyLargeUnion { public %s $v; }', __NAMESPACE__, implode('|', $types)));

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        $actual = $serializer->deserialize('{"v":{"a":{"a":1},"p19":1}}', __NAMESPACE__.'\DummyLargeUnion', 'json');

        $this->assertInstanceOf(__NAMESPACE__.'\DummyTypeForLargeUnion19', $actual->v);
    }

    public function testFalseBuiltInTypes()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        $actual = $serializer->deserialize('{"false":false}', FalseBuiltInDummy::class, 'json');

        $this->assertEquals(new FalseBuiltInDummy(), $actual);
    }

    public function testTrueBuiltInTypes()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        $actual = $serializer->deserialize('{"true":true}', TrueBuiltInDummy::class, 'json');

        $this->assertEquals(new TrueBuiltInDummy(), $actual);
    }

    public function testDeserializeUntypedFormat()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))], ['csv' => new CsvEncoder()]);
        $actual = $serializer->deserialize('value'.\PHP_EOL.',', DummyWithObjectOrNull::class, 'csv', [CsvEncoder::AS_COLLECTION_KEY => false]);

        $this->assertEquals(new DummyWithObjectOrNull(null), $actual);
    }

    public function testSerializeAndDeserializeObjectsWhoseClassIsMappedToSeveralDiscriminatorTypes()
    {
        $serializer = $this->serializerWithClassDiscriminator();

        $documents = [new DummyPassportDocument('current'), new DummyPassportDocument('previous')];

        $this->assertSame('[{"type":"current"},{"type":"previous"}]', $serializer->serialize($documents, 'json'));

        foreach ($documents as $document) {
            $this->assertEquals($document, $serializer->deserialize($serializer->serialize($document, 'json'), DummyIdentityDocument::class, 'json'));
        }
    }

    private function serializerWithClassDiscriminator()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([new ObjectNormalizer($classMetadataFactory, null, null, new ReflectionExtractor(), new ClassDiscriminatorFromClassMetadata($classMetadataFactory))], ['json' => new JsonEncoder()]);
    }

    public function testDeserializeAndUnwrap()
    {
        $jsonData = '{"baz": {"foo": "bar", "inner": {"title": "value", "numbers": [5,3]}}}';

        $expectedData = Model::fromArray(['title' => 'value', 'numbers' => [5, 3]]);

        $serializer = new Serializer([new UnwrappingDenormalizer(new PropertyAccessor()), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $this->assertEquals(
            $expectedData,
            $serializer->deserialize($jsonData, __NAMESPACE__.'\Model', 'json', [UnwrappingDenormalizer::UNWRAP_PATH => '[baz][inner]'])
        );
    }

    #[DataProvider('provideCollectDenormalizationErrors')]
    public function testCollectDenormalizationErrors(?ClassMetadataFactory $classMetadataFactory)
    {
        $json = '
        {
            "string": null,
            "int": null,
            "float": null,
            "bool": null,
            "dateTime": null,
            "dateTimeImmutable": null,
            "dateTimeZone": null,
            "splFileInfo": null,
            "uuid": null,
            "array": null,
            "collection": [
                {
                    "string": "string"
                },
                {
                    "string": null
                }
            ],
            "php74FullWithConstructor": {},
            "php74FullWithTypedConstructor": {
                "something": "not a float",
                "somethingElse": "not a bool"
            },
            "dummyMessage": {
            },
            "nestedObject": {
                "int": "string"
            },
            "anotherCollection": null
        }';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ArrayDenormalizer(),
                new DateTimeNormalizer(),
                new DateTimeZoneNormalizer(),
                new DataUriNormalizer(),
                new UidNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php74Full::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        /** @var PartialDenormalizationException $th */
        $this->assertInstanceOf(Php74Full::class, $th->getData());

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'string',
                'useMessageForUser' => false,
                'message' => 'The type of the "string" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "string" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'int',
                ],
                'path' => 'int',
                'useMessageForUser' => false,
                'message' => 'The type of the "int" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "int" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'float',
                ],
                'path' => 'float',
                'useMessageForUser' => false,
                'message' => 'The type of the "float" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "float" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'bool',
                ],
                'path' => 'bool',
                'useMessageForUser' => false,
                'message' => 'The type of the "bool" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "bool" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'dateTime',
                'useMessageForUser' => true,
                'message' => 'The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'dateTimeImmutable',
                'useMessageForUser' => true,
                'message' => 'The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'dateTimeZone',
                'useMessageForUser' => true,
                'message' => 'The data is either not a string or an empty string, you should pass a string that can be parsed as a DateTimeZone.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'splFileInfo',
                'useMessageForUser' => true,
                'message' => 'The provided "data:" URI is not valid.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'uuid',
                'useMessageForUser' => true,
                'message' => 'The data is not a valid "Symfony\Component\Uid\Uuid" string representation.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'array',
                ],
                'path' => 'array',
                'useMessageForUser' => false,
                'message' => 'The type of the "array" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "array" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'collection[1].string',
                'useMessageForUser' => false,
                'message' => 'The type of the "string" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\Php74Full" must be one of "string" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'unknown',
                ],
                'path' => 'php74FullWithConstructor.constructorArgument',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "constructorArgument" property.',
            ],
            [
                'currentType' => 'string',
                'expectedTypes' => [
                    'float',
                ],
                'path' => 'php74FullWithTypedConstructor.something',
                'useMessageForUser' => false,
                'message' => 'The type of the "something" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\Php74FullWithTypedConstructor" must be one of "float" ("string" given).',
            ],
            [
                'currentType' => 'string',
                'expectedTypes' => [
                    'bool',
                ],
                'path' => 'php74FullWithTypedConstructor.somethingElse',
                'useMessageForUser' => false,
                'message' => 'The type of the "somethingElse" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\Php74FullWithTypedConstructor" must be one of "bool" ("string" given).',
            ],
            $classMetadataFactory ?
                [
                    'currentType' => 'null',
                    'expectedTypes' => [
                        'string',
                    ],
                    'path' => 'dummyMessage.type',
                    'useMessageForUser' => false,
                    'message' => 'Type property "type" not found for the abstract object "Symfony\Component\Serializer\Tests\Fixtures\DummyMessageInterface".',
                ] :
                [
                    'currentType' => 'array',
                    'expectedTypes' => [
                        DummyMessageInterface::class,
                    ],
                    'path' => 'dummyMessage',
                    'useMessageForUser' => false,
                    'message' => 'The type of the "dummyMessage" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\Php74Full" must be one of "Symfony\Component\Serializer\Tests\Fixtures\DummyMessageInterface" ("array" given).',
                ],
            [
                'currentType' => 'string',
                'expectedTypes' => [
                    'int',
                ],
                'path' => 'nestedObject.int',
                'useMessageForUser' => false,
                'message' => 'The type of the "int" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\TestFoo" must be one of "int" ("string" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => ['Symfony\Component\Serializer\Tests\Fixtures\Php74Full[]'],
                'path' => 'anotherCollection',
                'useMessageForUser' => false,
                'message' => 'The type of the "anotherCollection" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\Php74Full" must be one of "Symfony\Component\Serializer\Tests\Fixtures\Php74Full[]" ("null" given).',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    #[DataProvider('provideCollectDenormalizationErrors')]
    public function testCollectDenormalizationErrors2(?ClassMetadataFactory $classMetadataFactory)
    {
        $json = '
        [
            {
                "string": null
            },
            {
                "string": null
            }
        ]';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ArrayDenormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php74Full::class.'[]', 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        /** @var PartialDenormalizationException $th */
        $this->assertCount(2, $th->getData());
        $this->assertInstanceOf(Php74Full::class, $th->getData()[0]);
        $this->assertInstanceOf(Php74Full::class, $th->getData()[1]);

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => '[0].string',
                'useMessageForUser' => false,
                'message' => 'The type of the "string" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "string" ("null" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => '[1].string',
                'useMessageForUser' => false,
                'message' => 'The type of the "string" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "string" ("null" given).',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testCollectDenormalizationErrorsWithoutTypeExtractor()
    {
        $json = '
        {
            "string": [],
            "int": [],
            "float": []
        }';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        try {
            $serializer->deserialize($json, Php74Full::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        $this->assertInstanceOf(Php74Full::class, $th->getData());

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'array',
                'expectedTypes' => [
                    class_exists(InvalidTypeException::class) ? 'string' : 'unknown',
                ],
                'path' => 'string',
                'useMessageForUser' => false,
                'message' => 'Failed to denormalize attribute "string" value for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full": Expected argument of type "string", "array" given at property path "string".',
            ],
            [
                'currentType' => 'array',
                'expectedTypes' => [
                    class_exists(InvalidTypeException::class) ? 'int' : 'unknown',
                ],
                'path' => 'int',
                'useMessageForUser' => false,
                'message' => 'Failed to denormalize attribute "int" value for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full": Expected argument of type "int", "array" given at property path "int".',
            ],
            [
                'currentType' => 'array',
                'expectedTypes' => [
                    class_exists(InvalidTypeException::class) ? 'float' : 'unknown',
                ],
                'path' => 'float',
                'useMessageForUser' => false,
                'message' => 'Failed to denormalize attribute "float" value for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full": Expected argument of type "float", "array" given at property path "float".',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testNoCollectExtraAttributesErrors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $json = '
        {
            "extra1": true,
            "collection": [
                {
                    "extra2": true
                },
                {
                    "extra3": true
                }
            ],
            "nestedObject2": {
                "extra4": true
            }
        }';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ArrayDenormalizer(),
                new DateTimeNormalizer(),
                new DateTimeZoneNormalizer(),
                new DataUriNormalizer(),
                new UidNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php74Full::class, 'json', [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => false,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(ExtraAttributesException::class, $th);
        }

        /** @var ExtraAttributesException $th */
        $exceptionAsArray = [
            'extraAttributes' => $th->getExtraAttributes(),
        ];

        $expected = [
            'extraAttributes' => [
                'collection[0].extra2',
            ],
        ];

        $this->assertSame($expected, $exceptionAsArray);
    }

    public function testCollectExtraAttributesErrors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $json = '
        {
            "extra1": true,
            "collection": [
                {
                    "extra2": true
                },
                {
                    "extra3": true
                }
            ],
            "nestedObject2": {
                "extra4": true
            }
        }';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ArrayDenormalizer(),
                new DateTimeNormalizer(),
                new DateTimeZoneNormalizer(),
                new DataUriNormalizer(),
                new UidNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php74Full::class, 'json', [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
            /** @var PartialDenormalizationException $th */
            $this->assertInstanceOf(ExtraAttributesException::class, $extraAttributeError = $th->getExtraAttributesError());
        }

        $this->assertInstanceOf(Php74Full::class, $th->getData());

        $exceptionAsArray = [
            'extraAttributes' => $extraAttributeError->getExtraAttributes(),
        ];

        $expected = [
            'extraAttributes' => [
                'collection[0].extra2',
                'collection[1].extra3',
                'nestedObject2.extra4',
                'extra1',
            ],
        ];

        $this->assertSame($expected, $exceptionAsArray);
    }

    public function testCollectDenormalizationAndExtraAttributesErrors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $json = '
        {
            "string": null,
            "extra1": true
        }';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ArrayDenormalizer(),
                new DateTimeNormalizer(),
                new DateTimeZoneNormalizer(),
                new DataUriNormalizer(),
                new UidNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php74Full::class, 'json', [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
            /** @var PartialDenormalizationException $th */
            $this->assertInstanceOf(ExtraAttributesException::class, $extraAttributeError = $th->getExtraAttributesError());
        }

        $this->assertInstanceOf(Php74Full::class, $th->getData());

        $extraAttributesExceptionAsArray = [
            'extraAttributes' => $extraAttributeError->getExtraAttributes(),
        ];

        $expectedExtraAttributesException = [
            'extraAttributes' => [
                'extra1',
            ],
        ];

        $this->assertSame($expectedExtraAttributesException, $extraAttributesExceptionAsArray);

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expectedExceptions = [[
            'currentType' => 'null',
            'expectedTypes' => [
                'string',
            ],
            'path' => 'string',
            'useMessageForUser' => false,
            'message' => 'The type of the "string" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php74Full" must be one of "string" ("null" given).',
        ]];

        $this->assertSame($expectedExceptions, $exceptionsAsArray);
    }

    #[DataProvider('provideCollectDenormalizationErrors')]
    public function testCollectDenormalizationErrorsWithConstructor(?ClassMetadataFactory $classMetadataFactory)
    {
        $json = '{"bool": "bool"}';

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        $serializer = new Serializer(
            [
                new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $classMetadataFactory ? new ClassDiscriminatorFromClassMetadata($classMetadataFactory) : null),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php80WithPromotedTypedConstructor::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        /** @var PartialDenormalizationException $th */
        $this->assertInstanceOf(Php80WithPromotedTypedConstructor::class, $th->getData());

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'string',
                'expectedTypes' => [
                    'bool',
                ],
                'path' => 'bool',
                'useMessageForUser' => false,
                'message' => 'The type of the "bool" attribute for class "Symfony\\Component\\Serializer\\Tests\\Fixtures\\Php80WithPromotedTypedConstructor" must be one of "bool" ("string" given).',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'string',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "string" property.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'int',
                ],
                'path' => 'int',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "int" property.',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testCollectDenormalizationErrorsWithInvalidConstructorTypes()
    {
        $json = '{"string": "some string", "bool": "bool", "int": true}';

        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);

        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, $extractor)],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, WithTypedConstructor::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        $this->assertInstanceOf(WithTypedConstructor::class, $object = $th->getData());

        $this->assertSame('some string', $object->string);
        $this->assertNull($object->bool);
        $this->assertNull($object->int);

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'string',
                'expectedTypes' => [
                    'bool',
                ],
                'path' => 'bool',
                'useMessageForUser' => false,
                'message' => 'The type of the "bool" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\WithTypedConstructor" must be one of "bool" ("string" given).',
            ],
            [
                'currentType' => 'bool',
                'expectedTypes' => [
                    'int',
                ],
                'path' => 'int',
                'useMessageForUser' => false,
                'message' => 'The type of the "int" attribute for class "Symfony\Component\Serializer\Tests\Fixtures\WithTypedConstructor" must be one of "int" ("bool" given).',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testCollectDenormalizationErrorsDoesNotPassInvalidArgumentsToTheConstructor()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        ConstructorCallsDummy::$constructed = 0;

        try {
            $serializer->deserialize('{"sortOrder": 1.5, "name": "foo"}', ConstructorCallsDummy::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertSame(0, ConstructorCallsDummy::$constructed);
        $this->assertCount(1, $e->getNotNormalizableValueErrors());
        $this->assertSame('sortOrder', $e->getNotNormalizableValueErrors()[0]->getPath());
        $this->assertSame('float', $e->getNotNormalizableValueErrors()[0]->getCurrentType());

        $this->assertInstanceOf(ConstructorCallsDummy::class, $object = $e->getData());
        $this->assertSame('foo', $object->name);
        $this->assertFalse((new \ReflectionProperty($object, 'sortOrder'))->isInitialized($object));
    }

    public function testCollectDenormalizationErrorsChecksVariadicArguments()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        VariadicIntDummy::$constructed = 0;

        try {
            $serializer->denormalize(['ints' => [1, 1.5, 3, true]], VariadicIntDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertSame(0, VariadicIntDummy::$constructed);
        $this->assertSame([['ints[1]', 'float'], ['ints[3]', 'bool']], \array_map(static fn (NotNormalizableValueException $e) => [$e->getPath(), $e->getCurrentType()], $e->getNotNormalizableValueErrors()));
        $this->assertSame([0 => 1, 2 => 3], $e->getData()->ints);
    }

    public function testCollectDenormalizationErrorsOfVariadicObjects()
    {
        $serializer = new Serializer([new UidNormalizer(), new ObjectNormalizer()]);

        try {
            $serializer->denormalize(['variadic' => ['foo', '018c0b6e-7a3c-7b8a-9c6e-3f2b1a0d4e5f', 'named' => 'bar']], DummyWithVariadicParameter::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertSame(['variadic[0]', 'variadic[named]'], \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
    }

    #[DataProvider('provideInvalidNestedValues')]
    public function testCollectDenormalizationErrorsOfInvalidNestedValues(array $data, string $expectedPath, string $expectedType)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor)]);

        try {
            $serializer->denormalize($data, SerializedPathDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertCount(1, $e->getNotNormalizableValueErrors());
        $this->assertSame($expectedPath, $e->getNotNormalizableValueErrors()[0]->getPath());
        $this->assertSame($expectedType, $e->getNotNormalizableValueErrors()[0]->getCurrentType());
        $this->assertSame(['array'], $e->getNotNormalizableValueErrors()[0]->getExpectedTypes());
        $this->assertTrue($e->getNotNormalizableValueErrors()[0]->canUseMessageForUser());
        $this->assertSame('bar', $e->getData()->name);
    }

    public function testSkipInvalidNestedValues()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, $extractor)]);

        $object = $serializer->denormalize(['name' => 'bar', 'one' => ['two' => 'foo']], SerializedPathDummy::class, null, [
            AbstractNormalizer::SKIP_INVALID_ATTRIBUTES => true,
            AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
        ]);

        $this->assertSame('bar', $object->name);
        $this->assertNull($object->three);
    }

    public static function provideInvalidNestedValues(): iterable
    {
        yield 'null' => [['name' => 'bar', 'one' => null], '[one]', 'null'];
        yield 'string' => [['name' => 'bar', 'one' => 'foo'], '[one]', 'string'];
        yield 'int' => [['name' => 'bar', 'one' => 1], '[one]', 'int'];
        yield 'deeper level' => [['name' => 'bar', 'one' => ['two' => 'foo']], '[one][two]', 'string'];
        yield 'nested object' => [['name' => 'bar', 'children' => [['name' => 'baz', 'one' => 'foo']]], 'children[0][one]', 'string'];
    }

    public function testInvalidVariadicArgumentThrowsNotNormalizableValueException()
    {
        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, $extractor)]);

        $this->assertSame([1, 2], $serializer->denormalize(['ints' => [1, 2]], VariadicIntDummy::class)->ints);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->denormalize(['ints' => [1, 'foo']], VariadicIntDummy::class);
    }

    public function testCollectDenormalizationErrorsWithUnionConstructorTypes()
    {
        $json = '{}';

        $serializer = new Serializer(
            [new ObjectNormalizer()],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize(
                $json,
                DummyWithUnion::class,
                'json',
                [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]
            );

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'int', 'float',
                ],
                'path' => 'value',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "value" property.',
            ],
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string', 'int',
                ],
                'path' => 'value2',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "value2" property.',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testAllTypesOfAUnionAreTriedWhenCollectingErrors()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new ReflectionExtractor()]))], ['json' => new JsonEncoder()]);
        $context = [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true];

        $this->assertEquals(new DummyPayment(new DummyCard('42')), $serializer->deserialize('{"method":{"number":"42"}}', DummyPayment::class, 'json', $context));
        $this->assertEquals(new DummyPayment(new DummyTransfer('GB1')), $serializer->deserialize('{"method":{"iban":"GB1"}}', DummyPayment::class, 'json', $context));
        $this->assertEquals(new DummyPayment(new DummyTransfer('GB1')), $serializer->deserialize('{"method":{"iban":"GB1"}}', DummyPayment::class, 'json', $context + [JsonDecode::ASSOCIATIVE => false]));

        try {
            $serializer->deserialize('{"method":{"iban":1}}', DummyPayment::class, 'json', $context);
            $this->fail('An exception should have been thrown.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['method.number'], \array_map(static fn (NotNormalizableValueException $e): ?string => $e->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testCollectDenormalizationErrorsWithEnumConstructor()
    {
        $serializer = new Serializer(
            [
                new BackedEnumNormalizer(),
                new ObjectNormalizer(),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize('{"invalid": "GET"}', DummyObjectWithEnumConstructor::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'null',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "get" property.',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testCollectDenormalizationErrorsWithWrongPropertyWithoutConstruct()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $reflectionExtractor = new ReflectionExtractor();
        $propertyInfoExtractor = new PropertyInfoExtractor([], [$reflectionExtractor], [], [], []);

        $serializer = new Serializer(
            [
                new BackedEnumNormalizer(),
                new ObjectNormalizer($classMetadataFactory, null, null, $propertyInfoExtractor),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize('{"get": "POST"}', DummyObjectWithEnumProperty::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
        } catch (\Throwable $e) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $e);
        }

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $e->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'string',
                'useMessageForUser' => true,
                'message' => 'The data must be one of the following values: "GET", "OPTIONS"',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testCollectDenormalizationErrorsWithWrongEnumOnConstructor()
    {
        $serializer = new Serializer(
            [
                new BackedEnumNormalizer(),
                new ObjectNormalizer(),
            ],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize('{"get": "POST"}', DummyObjectWithEnumConstructor::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            self::fail(\sprintf('Failed asserting that exception of type "%s" is thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $error): array => [
                'currentType' => $error->getCurrentType(),
                'path' => $error->getPath(),
                'useMessageForUser' => $error->canUseMessageForUser(),
                'message' => $error->getMessage(),
            ], $e->getNotNormalizableValueErrors());

            $this->assertSame([
                [
                    'currentType' => 'string',
                    'path' => 'get',
                    'useMessageForUser' => true,
                    'message' => 'The data must be one of the following values: "GET", "OPTIONS"',
                ],
            ], $exceptionsAsArray);
        }
    }

    public function testCollectDenormalizationErrorsCapturesConstructorTypeError()
    {
        $classStringDenormalizer = new class implements DenormalizerInterface {
            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): object
            {
                return new $data();
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return \is_string($data) && class_exists($data);
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };

        $serializer = new Serializer([$classStringDenormalizer, new ObjectNormalizer()]);

        $target = Fixtures\DummyWithObjectConstructor::class;
        $otherClass = Php74Full::class;

        try {
            $serializer->denormalize(
                ['nested' => $otherClass],
                $target,
                context: [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true],
            );
            self::fail(\sprintf('Failed asserting that exception of type "%s" is thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $capturedFromTypeError = array_values(array_filter(
                $e->getNotNormalizableValueErrors(),
                static fn (NotNormalizableValueException $error): bool => $error->getPrevious() instanceof \TypeError,
            ));
            self::assertCount(1, $capturedFromTypeError, 'Constructor TypeError must be captured exactly once as a NotNormalizableValueException.');
            self::assertFalse($capturedFromTypeError[0]->canUseMessageForUser());
            self::assertSame(['unknown'], $capturedFromTypeError[0]->getExpectedTypes());
        }
    }

    public function testCollectDenormalizationErrorsDoNotAffectCacheKey()
    {
        $nameConverter = new class implements NameConverterInterface {
            public array $cacheKeys = [];

            public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return $propertyName;
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                $this->cacheKeys[] = $context['cache_key'];

                return $propertyName;
            }
        };

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, $nameConverter, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);

        try {
            $serializer->deserialize('[{"value": "foo"}, {"value": "bar"}]', DummyNullableInt::class.'[]', 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                AbstractObjectNormalizer::EXCLUDE_FROM_CACHE_KEY => ['deserialization_path'],
            ]);
            $this->fail();
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(2, $e->getNotNormalizableValueErrors());
        }

        $this->assertCount(2, $nameConverter->cacheKeys);
        $this->assertSame($nameConverter->cacheKeys[0], $nameConverter->cacheKeys[1]);
    }

    public function testCollectExtraAttributesErrorsDoNotAffectCacheKey()
    {
        $nameConverter = new class implements NameConverterInterface {
            public array $cacheKeys = [];

            public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return $propertyName;
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                $this->cacheKeys[] = $context['cache_key'];

                return $propertyName;
            }
        };

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), $nameConverter, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);

        try {
            $serializer->deserialize('[{"foo": 1}, {"foo": 2}]', DummyNullableInt::class.'[]', 'json', [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ]);
            $this->fail();
        } catch (PartialDenormalizationException $e) {
            $this->assertNotNull($e->getExtraAttributesError());
        }

        $this->assertCount(2, $nameConverter->cacheKeys);
        $this->assertSame($nameConverter->cacheKeys[0], $nameConverter->cacheKeys[1]);
    }

    public function testPartialDenormalizationStopsOnceEnoughErrorsAreCollectedForVariadicParameter()
    {
        $itemDenormalizer = new class implements DenormalizerInterface {
            public int $calls = 0;

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                ++$this->calls;

                throw NotNormalizableValueException::createForUnexpectedDataType('Invalid item.', $data, ['string'], $context['deserialization_path'] ?? null);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return DummyWithVariadicParameter::class !== $type;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };
        $serializer = new Serializer([$itemDenormalizer, new ObjectNormalizer()]);

        try {
            $serializer->denormalize(['variadic' => array_fill(0, 10, 'a')], DummyWithVariadicParameter::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                '_max_collected_denormalization_errors' => 3,
            ]);
            $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException) {
            $this->assertSame(3, $itemDenormalizer->calls);
        }
    }

    public function testPartialDenormalizationStopsOnceEnoughErrorsAreCollectedForNestedObjects()
    {
        $data = ['value' => 'a'];
        for ($i = 0; $i < 10; ++$i) {
            $data = ['value' => 'a', 'child' => $data];
        }
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);

        try {
            $serializer->denormalize($data, NestedObjectDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
                '_max_collected_denormalization_errors' => 3,
            ]);
            $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['value', 'child.value', 'child.child.value'], \array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testPartialDenormalizationStopsAfter50ErrorsByDefault()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);

        try {
            $serializer->denormalize(array_fill(0, 100, []), NestedObjectDummy::class.'[]', null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(50, $e->getNotNormalizableValueErrors());
            $this->assertSame('[49].value', $e->getNotNormalizableValueErrors()[49]->getPath());
        }
    }

    public function testExtraAttributesCollectionStopsAfter50ErrorsByDefault()
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, new ReflectionExtractor())]);

        try {
            $serializer->denormalize(array_fill(0, 100, ['value' => 1, 'extra' => 1]), NestedObjectDummy::class.'[]', null, [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ]);
            $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(50, $e->getExtraAttributesError()->getExtraAttributes());
            $this->assertSame('[49].extra', $e->getExtraAttributesError()->getExtraAttributes()[49]);
        }
    }

    public function testExtraAttributesCollectionStopsBeforeRequiredConstructorArguments()
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, $extractor)]);
        $data = ['lines' => array_fill(0, 60, ['value' => 1, 'extra' => 1]), 'reference' => 'r'];

        foreach ([[], [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]] as $context) {
            try {
                $serializer->denormalize($data, ListBeforeRequiredArgumentDummy::class, null, $context + [
                    AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                    DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
                ]);
                $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
            } catch (PartialDenormalizationException $e) {
                $this->assertSame([], $e->getNotNormalizableValueErrors());
                $this->assertCount(50, $e->getExtraAttributesError()->getExtraAttributes());
            }
        }
    }

    public function testExtraAttributesCollectionStopsForObjectsNestedThroughProperties()
    {
        $data = ['extra' => 1, 'value' => 1];
        for ($i = 0; $i < 100; ++$i) {
            $data = ['extra' => 1, 'value' => 1, 'child' => $data];
        }
        $serializer = new Serializer([new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, new ReflectionExtractor())]);

        try {
            $serializer->denormalize($data, PropertyChainDummy::class, null, [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ]);
            $this->fail(\sprintf('Expected "%s" to be thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertCount(50, $e->getExtraAttributesError()->getExtraAttributes());
        }
    }

    public function testGroupsOnClassSerialization()
    {
        $obj = new GroupClassDummy();
        $obj->setFoo('foo');
        $obj->setBar('bar');
        $obj->setBaz('baz');

        $serializer = new Serializer(
            [
                new ObjectNormalizer(),
            ],
            [
                'json' => new JsonEncoder(),
            ]
        );

        $this->assertSame(
            '{"foo":"foo","bar":"bar","baz":"baz"}',
            $serializer->serialize($obj, 'json', ['groups' => ['a']])
        );
    }

    public static function provideCollectDenormalizationErrors(): array
    {
        return [
            [null],
            [new ClassMetadataFactory(new AttributeLoader())],
        ];
    }

    public function testSerializerUsesSupportedTypesMethod()
    {
        $neverCalledNormalizer = $this->createMock(DummyNormalizer::class);
        $neverCalledNormalizer
            // once for normalization, once for denormalization
            ->expects($this->exactly(2))
            ->method('getSupportedTypes')
            ->willReturn([
                Foo::class => true,
                Bar::class => false,
            ]);

        $supportedAndCachedNormalizer = $this->createMock(DummyNormalizer::class);
        $supportedAndCachedNormalizer
            // once for normalization, once for denormalization
            ->expects($this->exactly(2))
            ->method('getSupportedTypes')
            ->willReturn([
                Model::class => true,
            ]);

        $serializer = new Serializer(
            [
                $neverCalledNormalizer,
                $supportedAndCachedNormalizer,
                new ObjectNormalizer(),
            ],
            ['json' => new JsonEncoder()]
        );

        // Normalization process
        $neverCalledNormalizer
            ->expects($this->never())
            ->method('supportsNormalization');
        $neverCalledNormalizer
            ->expects($this->never())
            ->method('normalize');

        $supportedAndCachedNormalizer
            ->expects($this->once())
            ->method('supportsNormalization')
            ->willReturn(true);
        $supportedAndCachedNormalizer
            ->expects($this->exactly(2))
            ->method('normalize')
            ->willReturn(['foo' => 'bar']);

        $serializer->normalize(new Model(), 'json');
        $serializer->normalize(new Model(), 'json');

        // Denormalization pass
        $neverCalledNormalizer
            ->expects($this->never())
            ->method('supportsDenormalization');
        $neverCalledNormalizer
            ->expects($this->never())
            ->method('denormalize');
        $supportedAndCachedNormalizer
            ->expects($this->once())
            ->method('supportsDenormalization')
            ->willReturn(true);
        $supportedAndCachedNormalizer
            ->expects($this->exactly(2))
            ->method('denormalize')
            ->willReturn(new Model());

        $serializer->denormalize('foo', Model::class, 'json');
        $serializer->denormalize('foo', Model::class, 'json');
    }

    public function testSerializersCreatedWithTheSameSharedCacheKeyShareWhichNormalizersSupportWhichTypes()
    {
        $normalizer = $this->createSupportingNormalizer(1);

        $serializer = new Serializer([$normalizer], [], [], __METHOD__);
        $serializer->normalize(new Model());
        $serializer->denormalize('foo', Model::class);

        $serializer = new Serializer([$normalizer], [], [], __METHOD__);

        $this->assertSame(['foo' => 'bar'], $serializer->normalize(new Model()));
        $this->assertInstanceOf(Model::class, $serializer->denormalize('foo', Model::class));
    }

    public function testSerializersCreatedWithDifferentSharedCacheKeysDoNotShare()
    {
        $normalizer = $this->createSupportingNormalizer(2);

        foreach ([__METHOD__.'1', __METHOD__.'2'] as $key) {
            $serializer = new Serializer([$normalizer], [], [], $key);
            $serializer->normalize(new Model());
            $serializer->denormalize('foo', Model::class);
        }
    }

    public function testSerializersCreatedWithTheSameSharedCacheKeyButOtherNormalizersDoNotShare()
    {
        $serializer = new Serializer([new DateTimeNormalizer()], [], [], __METHOD__);
        $serializer->normalize(new \DateTimeImmutable());
        $serializer->denormalize('2026-10-25T00:00:00+00:00', \DateTimeImmutable::class);

        $serializer = new Serializer([new DateTimeZoneNormalizer(), new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'Y'])], [], [], __METHOD__);

        $this->assertSame('2026', $serializer->normalize(new \DateTimeImmutable('2026-10-25')));
        $this->assertEquals(new \DateTimeImmutable('2026-01-01'), $serializer->denormalize('2026', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => '!Y']));
    }

    public function testSerializersCreatedWithoutSharedCacheKeyDoNotShare()
    {
        $normalizer = $this->createSupportingNormalizer(2);

        for ($i = 0; $i < 2; ++$i) {
            $serializer = new Serializer([$normalizer]);
            $serializer->normalize(new Model());
            $serializer->denormalize('foo', Model::class);
        }
    }

    public function testCloningASerializerCreatedWithASharedCacheKey()
    {
        $serializer = new Serializer([new ObjectNormalizer()], [], [], __METHOD__);
        $clone = clone $serializer;

        $this->assertSame(['foo' => 'bar'], $clone->normalize((object) ['foo' => 'bar']));
        $this->assertSame(['foo' => 'bar'], $serializer->normalize((object) ['foo' => 'bar']));
        $this->assertSame(['foo' => 'bar'], (clone $serializer)->normalize((object) ['foo' => 'bar']));
    }

    private function createSupportingNormalizer(int $instances): DummyNormalizer
    {
        $normalizer = $this->createMock(DummyNormalizer::class);
        $normalizer
            ->expects($this->exactly(2 * $instances))
            ->method('getSupportedTypes')
            ->willReturn([Model::class => true]);
        $normalizer
            ->expects($this->exactly($instances))
            ->method('supportsNormalization')
            ->willReturn(true);
        $normalizer
            ->expects($this->exactly($instances))
            ->method('supportsDenormalization')
            ->willReturn(true);
        $normalizer->method('normalize')->willReturn(['foo' => 'bar']);
        $normalizer->method('denormalize')->willReturn(new Model());

        return $normalizer;
    }

    public function testPartialDenormalizationWithMissingConstructorTypes()
    {
        $json = '{"one": "one string", "three": "three string"}';

        $extractor = new PropertyInfoExtractor([], [new ReflectionExtractor()]);

        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, $extractor)],
            ['json' => new JsonEncoder()]
        );

        try {
            $serializer->deserialize($json, Php80WithOptionalConstructorParameter::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (\Throwable $th) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $th);
        }

        $this->assertInstanceOf(Php80WithOptionalConstructorParameter::class, $object = $th->getData());

        $this->assertSame('one string', $object->one);
        $this->assertFalse(isset($object->two));
        $this->assertSame('three string', $object->three);

        $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $e): array => [
            'currentType' => $e->getCurrentType(),
            'expectedTypes' => $e->getExpectedTypes(),
            'path' => $e->getPath(),
            'useMessageForUser' => $e->canUseMessageForUser(),
            'message' => $e->getMessage(),
        ], $th->getNotNormalizableValueErrors());

        $expected = [
            [
                'currentType' => 'null',
                'expectedTypes' => [
                    'string',
                ],
                'path' => 'two',
                'useMessageForUser' => true,
                'message' => 'Failed to create object because the class misses the "two" property.',
            ],
        ];

        $this->assertSame($expected, $exceptionsAsArray);
    }

    public function testPartialDenormalizationWithInvalidVariadicParameter()
    {
        $json = '{"variadic": ["a random string"]}';

        $serializer = new Serializer([new UidNormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $this->expectException(PartialDenormalizationException::class);

        $serializer->deserialize($json, DummyWithVariadicParameter::class, 'json', [
            DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
        ]);
    }

    public function testEmptyArrayAsObjectDefaultContext()
    {
        $serializer = new Serializer(
            defaultContext: [Serializer::EMPTY_ARRAY_AS_OBJECT => true],
        );
        $this->assertEquals(new \ArrayObject(), $serializer->normalize([]));
    }

    public function testPreserveEmptyObjectsAsDefaultContext()
    {
        $serializer = new Serializer(
            defaultContext: [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
        );
        $this->assertEquals(new \ArrayObject(), $serializer->normalize(new \ArrayIterator()));
    }

    public function testCollectDenormalizationErrorsDefaultContext()
    {
        $data = ['variadic' => ['a random string']];
        $serializer = new Serializer([new UidNormalizer(), new ObjectNormalizer()], [], [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]);

        $this->expectException(PartialDenormalizationException::class);

        $serializer->denormalize($data, DummyWithVariadicParameter::class);
    }

    #[DataProvider('provideCollectDenormalizationErrorsDisabled')]
    public function testCollectDenormalizationErrorsDisabled(array $defaultContext, array $context)
    {
        $data = ['variadic' => ['a random string']];
        $serializer = new Serializer([new UidNormalizer(), new ObjectNormalizer()], [], $defaultContext);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->denormalize($data, DummyWithVariadicParameter::class, null, $context);
    }

    public static function provideCollectDenormalizationErrorsDisabled(): iterable
    {
        yield 'false in context' => [[], [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => false]];
        yield 'false in default context' => [[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => false], []];
        yield 'false in context overrides true in default context' => [
            [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true],
            [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => false],
        ];
    }

    public function testDenormalizationFailsWithMultipleErrorsInDefaultContext()
    {
        $serializer = new Serializer(
            [new DateTimeNormalizer(), new ObjectNormalizer()],
            [],
            [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true]
        );

        $data = ['date' => '', 'unknown' => null];

        try {
            $serializer->denormalize($data, DummyEntityWithStringAndDateTime::class);
            $this->fail('Expected PartialDenormalizationException was not thrown');
        } catch (PartialDenormalizationException $e) {
            $this->assertIsArray($e->getNotNormalizableValueErrors());
            $this->assertCount(2, $e->getNotNormalizableValueErrors(), 'Expected two denormalization errors');

            $exceptionsAsArray = \array_map(static fn (NotNormalizableValueException $ex): array => [
                'currentType' => $ex->getCurrentType(),
                'expectedTypes' => $ex->getExpectedTypes(),
                'path' => $ex->getPath(),
                'useMessageForUser' => $ex->canUseMessageForUser(),
                'message' => $ex->getMessage(),
            ], $e->getNotNormalizableValueErrors());

            $expected = [
                [
                    'currentType' => 'null',
                    'expectedTypes' => ['string'],
                    'path' => 'bar',
                    'useMessageForUser' => true,
                    'message' => 'Failed to create object because the class misses the "bar" property.',
                ],
                [
                    'currentType' => 'string',
                    'expectedTypes' => ['string'],
                    'path' => 'date',
                    'useMessageForUser' => true,
                    'message' => 'The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.',
                ],
            ];

            $this->assertSame($expected, $exceptionsAsArray);
        }
    }

    public function testDeserializeObjectWithAsymmetricPropertyVisibility()
    {
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        /** @var AsymmetricVisibilityDummy $object */
        $object = $serializer->deserialize(json_encode(['type' => 'This value must not be changed because the property has a private setter', 'item' => 'one']), AsymmetricVisibilityDummy::class, 'json');

        $this->assertSame('one', $object->item);
        $this->assertSame('final', $object->type); // Value set in the constructor; must not be changed during deserialization
    }

    #[DataProvider('provideRecursiveConstructorClasses')]
    public function testPartialDenormalizationDoesNotDenormalizeConstructorArgumentsTwice(string $class, string $leaf, string $node, array $expectedPaths)
    {
        $json = $leaf;
        for ($i = 0; $i < 10; ++$i) {
            $json = \sprintf($node, $json);
        }

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        $class::$constructed = 0;
        try {
            $serializer->deserialize($json, $class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertSame(1, $class::$constructed);

        $object = $e->getData();
        for ($i = 0; $i < 10; ++$i) {
            $this->assertInstanceOf($class, $object);
            $this->assertCount(1, $object->children);
            $object = $object->children[0];
        }
        $this->assertSame('leaf', $object->name);

        $this->assertSame($expectedPaths, \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
    }

    public static function provideRecursiveConstructorClasses(): iterable
    {
        $paths = [];
        for ($i = 0; $i < 10; ++$i) {
            $paths[] = str_repeat('children[0].', $i).'name';
        }
        yield [RecursiveConstructorDummy::class, '{"children":[],"name":"leaf"}', '{"children":[%s],"name":[]}', array_reverse($paths)];

        $paths = [];
        for ($i = 0; $i < 10; ++$i) {
            $paths[] = str_repeat('children[0].', $i).'name';
        }
        yield [RecursiveVariadicConstructorDummy::class, '{"name":"leaf","children":[]}', '{"name":[],"children":[%s]}', $paths];
    }

    public function testPartialDenormalizationDoesNotDenormalizeFailedConstructorArgumentsAgain()
    {
        // each list fails at its last key, after the nested object it holds
        $json = '{"children":[],"name":"leaf"}';
        for ($i = 0; $i < 10; ++$i) {
            $json = \sprintf('{"children":{"0":%s,"key":null},"name":[]}', $json);
        }

        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, $extractor)], ['json' => new JsonEncoder()]);

        RecursiveListConstructorDummy::$constructed = 0;
        try {
            $serializer->deserialize($json, RecursiveListConstructorDummy::class, 'json', [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);

            $this->fail();
        } catch (PartialDenormalizationException $e) {
        }

        $this->assertSame(1, RecursiveListConstructorDummy::$constructed);
        $this->assertNull($e->getData()->children);
        $this->assertNull($e->getData()->name);

        $expectedPaths = [];
        for ($i = 9; $i >= 0; --$i) {
            $expectedPaths[] = str_repeat('children[0].', $i).'children[key]';
            $expectedPaths[] = str_repeat('children[0].', $i).'name';
        }

        $this->assertSame($expectedPaths, \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
    }
}

class SerializedPathDummy
{
    public ?string $name = null;

    #[SerializedPath('[one][two][three]')]
    public ?string $three = null;

    #[SerializedPath('[one][two][four]')]
    public ?string $four = null;

    /** @var SerializedPathDummy[] */
    public array $children = [];
}

class VariadicIntDummy
{
    public static int $constructed = 0;
    public array $ints;

    public function __construct(int ...$ints)
    {
        ++self::$constructed;
        $this->ints = $ints;
    }
}

class ConstructorCallsDummy
{
    public static int $constructed = 0;

    public function __construct(public ?int $sortOrder = null, public string $name = 'default')
    {
        ++self::$constructed;
    }
}

class NestedObjectDummy
{
    public function __construct(public int $value, public ?self $child = null)
    {
    }
}

class ListBeforeRequiredArgumentDummy
{
    /**
     * @param list<NestedObjectDummy> $lines
     */
    public function __construct(public array $lines, public string $reference)
    {
    }
}

class PropertyChainDummy
{
    public int $value;
    public ?PropertyChainDummy $child = null;
}

class Model
{
    private $title;
    private $numbers;

    public static function fromArray($array)
    {
        $model = new self();
        if (isset($array['title'])) {
            $model->setTitle($array['title']);
        }
        if (isset($array['numbers'])) {
            $model->setNumbers($array['numbers']);
        }

        return $model;
    }

    public function getTitle()
    {
        return $this->title;
    }

    public function setTitle($title)
    {
        $this->title = $title;
    }

    public function getNumbers()
    {
        return $this->numbers;
    }

    public function setNumbers($numbers)
    {
        $this->numbers = $numbers;
    }

    public function toArray()
    {
        return ['title' => $this->title, 'numbers' => $this->numbers];
    }
}

class Foo
{
    private $bar;

    public function __construct(Bar $bar)
    {
        $this->bar = $bar;
    }
}

class Bar
{
    private $value;

    public function __construct($value)
    {
        $this->value = $value;
    }
}

class DummyEntityWithStringAndDateTime
{
    public function __construct(
        public string $bar,
        public \DateTimeInterface $date,
    ) {
    }
}

class DummyUnionType
{
    /**
     * @var \DateTimeImmutable|bool|null
     */
    public $changed = false;

    /**
     * @param \DateTimeImmutable|bool|null
     *
     * @return $this
     */
    public function setChanged($changed): static
    {
        $this->changed = $changed;

        return $this;
    }
}

class DummyATypeForUnion
{
    public $a = 0;
}

class DummyBTypeForUnion
{
    public $b = 1;
}

class DummyCTypeForUnion
{
    public $c = 2;

    public function __construct($c)
    {
        $this->c = $c;
    }
}

class DummyCard
{
    public function __construct(public string $number)
    {
    }
}

class DummyTransfer
{
    public function __construct(public string $iban)
    {
    }
}

class DummyPayment
{
    public function __construct(public DummyCard|DummyTransfer $method)
    {
    }
}

class DummyUnionWithAAndCAndB
{
    /** @var DummyATypeForUnion|DummyCTypeForUnion|DummyBTypeForUnion */
    public $v;

    /**
     * @param DummyATypeForUnion|DummyCTypeForUnion|DummyBTypeForUnion $v
     */
    public function __construct($v)
    {
        $this->v = $v;
    }
}

class DummyNestedUnionA
{
    public static $instances = 0;

    /** @var DummyNestedUnionA|DummyNestedUnionB|null */
    public $child;

    /** @var int */
    public $v = 0;

    public function __construct()
    {
        ++self::$instances;
    }
}

class DummyNestedUnionListA
{
    /** @var list<DummyNestedUnionListA|DummyNestedUnionListB>|list<DummyNestedUnionListA|DummyNestedUnionListC> */
    public array $items = [];

    public int $v = 0;

    public function __construct()
    {
        ++DummyNestedUnionA::$instances;
    }
}

class DummyNestedUnionListB extends DummyNestedUnionListA
{
}

class DummyNestedUnionListC extends DummyNestedUnionListA
{
}

class DummyNestedUnionB
{
    /** @var DummyNestedUnionA|DummyNestedUnionB|null */
    public $child;

    /** @var string */
    public $v = '';

    public function __construct()
    {
        ++DummyNestedUnionA::$instances;
    }
}

class Baz
{
    public $list;

    public $settings = [];

    public function __construct(array $list)
    {
        $this->list = new DummyList($list);
    }
}

class DummyList extends \ArrayObject
{
    public $list;

    public function __construct(array $list)
    {
        $this->list = $list;

        $this->setFlags(\ArrayObject::STD_PROP_LIST);
    }

    public function count(): int
    {
        return \count($this->list);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->list);
    }
}

abstract class DummyNormalizer implements NormalizerInterface, DenormalizerInterface
{
    abstract public function getSupportedTypes(?string $format): array;
}

interface NormalizerAwareNormalizer extends NormalizerInterface, NormalizerAwareInterface
{
}

interface DenormalizerAwareDenormalizer extends DenormalizerInterface, DenormalizerAwareInterface
{
}

enum SerializerTestBackedEnum: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
}

class SerializerTestRequestDto
{
    public function __construct(
        public int $id,
        public SerializerTestBackedEnum $status,
    ) {
    }
}

#[DiscriminatorMap('type', ['current' => DummyPassportDocument::class, 'previous' => DummyPassportDocument::class])]
abstract class DummyIdentityDocument
{
    public function __construct(public string $type)
    {
    }
}

class DummyPassportDocument extends DummyIdentityDocument
{
}
