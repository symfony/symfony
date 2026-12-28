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

use Doctrine\Common\Annotations\AnnotationReader;
use Doctrine\Persistence\Proxy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\PropertyInfo\Type;
use Symfony\Component\Serializer\Annotation\Context;
use Symfony\Component\Serializer\Annotation\DiscriminatorMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Serializer\Annotation\Ignore;
use Symfony\Component\Serializer\Annotation\SerializedName;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AnnotationLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\CustomNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Serializer\Tests\Fixtures\Annotations\AbstractDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Annotations\AbstractDummyFirstChild;
use Symfony\Component\Serializer\Tests\Fixtures\Annotations\AbstractDummySecondChild;
use Symfony\Component\Serializer\Tests\Fixtures\Annotations\SerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DummyFirstChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummySecondChildQuux;
use Symfony\Component\Serializer\Tests\Fixtures\DummyString;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithNotNormalizable;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectOrBool;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithObjectOrNull;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithStringObject;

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
        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo" is unknown).');
        $factory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
        $normalizer = new AbstractObjectNormalizerDummy($factory);
        $normalizer->denormalize(
            ['fooFoo' => 'foo'],
            Dummy::class,
            'any',
            ['allow_extra_attributes' => false]
        );
    }

    public function testDenormalizeWithExtraAttributes()
    {
        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo", "fooBar" are unknown).');
        $factory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
        $normalizer = new AbstractObjectNormalizerDummy($factory);
        $normalizer->denormalize(
            ['fooFoo' => 'foo', 'fooBar' => 'bar'],
            Dummy::class,
            'any',
            ['allow_extra_attributes' => false]
        );
    }

    public function testDenormalizeWithExtraAttributesAndNoGroupsWithMetadataFactory()
    {
        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('Extra attributes are not allowed ("fooFoo", "fooBar" are unknown).');
        $normalizer = new AbstractObjectNormalizerWithMetadata();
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
        $extractor = $this->createMock(PhpDocExtractor::class);
        $extractor->method('getTypes')
            ->willReturn(
                [new Type('array', false, null, true, new Type('int'), new Type('object', false, DummyChild::class))],
                null
            );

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
        $extractor = $this->createMock(PhpDocExtractor::class);
        $extractor->method('getTypes')
            ->willReturn(
                [new Type('array', false, null, true, new Type('int'), new Type('string'))],
                null
            );

        $denormalizer = new AbstractObjectNormalizerCollectionDummy(null, null, $extractor);
        $arrayDenormalizer = new ArrayDenormalizerDummy();
        $serializer = new SerializerCollectionDummy([$arrayDenormalizer, $denormalizer]);
        $arrayDenormalizer->setSerializer($serializer);
        $denormalizer->setSerializer($serializer);

        return $denormalizer;
    }

    public function testDenormalizeWithDiscriminatorMapUsesCorrectClassname()
    {
        $factory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));

        $loaderMock = new class() implements ClassMetadataFactoryInterface {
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

    public function testDenormalizeWithDiscriminatorMapAndObjectToPopulateUsesCorrectClassname()
    {
        $factory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));

        $loaderMock = new class() implements ClassMetadataFactoryInterface {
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
        $classDiscriminatorResolver = new class() implements ClassDiscriminatorResolverInterface {
            public function getMappingForClass(string $class): ?ClassDiscriminatorMapping
            {
                switch ($class) {
                    case AbstractDummy::class:
                        return new ClassDiscriminatorMapping('type', [
                            'foo' => AbstractDummyFirstChild::class,
                        ]);
                    case AbstractDummyFirstChild::class:
                        return new ClassDiscriminatorMapping('nested_type', [
                            'bar' => AbstractDummySecondChild::class,
                        ]);
                    default:
                        return null;
                }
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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
            $this->assertContains('verified', $e->getExtraAttributes());
            $this->assertContains('secret', $e->getExtraAttributes());
        }
    }

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
    public function testDenormalizeNestedDiscriminatorMapRespectsIgnoreOnTheMappedClass(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo', 'verified' => true];

        $object = $normalizer->denormalize($data, NestedRestrictedDiscriminatorBase::class);

        $this->assertInstanceOf(NestedRestrictedDiscriminatorLeaf::class, $object);
        $this->assertSame('foo', $object->getName());
        $this->assertFalse($object->getVerified());
    }

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
    public function testDenormalizeConcreteDiscriminatorMapRootIgnoresAttributesOfOtherMappedClasses(AbstractObjectNormalizer $normalizer)
    {
        $root = $normalizer->denormalize(['type' => 'root', 'role' => 'admin'], ConcreteRestrictedDiscriminatorRoot::class);

        $this->assertInstanceOf(ConcreteRestrictedDiscriminatorRoot::class, $root);
        $this->assertSame('user', $root->getRole());

        $other = $normalizer->denormalize(['type' => 'other', 'role' => 'admin'], ConcreteRestrictedDiscriminatorRoot::class);

        $this->assertInstanceOf(ConcreteRestrictedDiscriminatorOther::class, $other);
        $this->assertSame('admin', $other->getRole());
    }

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
    public function testDenormalizeObjectToPopulateIgnoresThePropertiesOfDoctrineProxies(AbstractObjectNormalizer $normalizer)
    {
        if (!interface_exists(Proxy::class)) {
            $this->markTestSkipped('The "doctrine/persistence" package is not installed.');
        }

        $proxy = new class() extends RestrictedDiscriminatorChild implements Proxy {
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

    /**
     * @dataProvider provideNormalizersWithObjectClassResolver
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
    public function testDenormalizeNestedDiscriminatorMapPassesTheTypePropertiesToTheConstructor(AbstractObjectNormalizer $normalizer)
    {
        $data = ['type' => 'middle', 'nested_type' => 'leaf', 'name' => 'foo'];

        $object = $normalizer->denormalize($data, NestedConstructorDiscriminatorBase::class, null, [AbstractNormalizer::GROUPS => ['write']]);

        $this->assertInstanceOf(NestedConstructorDiscriminatorLeaf::class, $object);
        $this->assertSame('middle', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
    public function testDenormalizeIntoAMappedClassIgnoresTheTypePropertiesOfOuterMaps(AbstractObjectNormalizer $normalizer)
    {
        $object = $normalizer->denormalize(['type' => 'client', 'name' => 'foo'], NestedRestrictedDiscriminatorLeafWithIgnoredType::class);

        $this->assertSame('server', $object->getType());
        $this->assertSame('foo', $object->getName());
    }

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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

    /**
     * @dataProvider provideDiscriminatorAwareNormalizers
     */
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
        $classMetadataFactory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);

        yield 'ObjectNormalizer' => [new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $discriminator)];
        yield 'PropertyNormalizer' => [new PropertyNormalizer($classMetadataFactory, null, $extractor, $discriminator)];
        yield 'GetSetMethodNormalizer' => [new GetSetMethodNormalizer($classMetadataFactory, null, $extractor, $discriminator)];
    }

    public static function provideNormalizersWithObjectClassResolver(): iterable
    {
        $classMetadataFactory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $objectClassResolver = static function ($object): string {
            return $object instanceof RestrictedDiscriminatorChildWithWritableRole ? RestrictedDiscriminatorChild::class : \get_class($object);
        };

        yield 'ObjectNormalizer' => [new ObjectNormalizer($classMetadataFactory, null, null, $extractor, $discriminator, $objectClassResolver)];
        yield 'PropertyNormalizer' => [new PropertyNormalizer($classMetadataFactory, null, $extractor, $discriminator, $objectClassResolver)];
        yield 'GetSetMethodNormalizer' => [new GetSetMethodNormalizer($classMetadataFactory, null, $extractor, $discriminator, $objectClassResolver)];
    }

    public function testDenormalizeBasicTypePropertiesFromXml()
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
            'xml'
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

    private function getDenormalizerForObjectWithBasicProperties()
    {
        $extractor = $this->createMock(PhpDocExtractor::class);
        $extractor->method('getTypes')
            ->willReturn(
                [new Type('bool')],
                [new Type('bool')],
                [new Type('bool')],
                [new Type('bool')],
                [new Type('int')],
                [new Type('int')],
                [new Type('float')],
                [new Type('float')],
                [new Type('float')],
                [new Type('float')],
                [new Type('float')],
                [new Type('float')]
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
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A class metadata factory must be provided in the constructor when setting "allow_extra_attributes" to false.');
        $normalizer = new ObjectNormalizer();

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

    public function testNormalizeBasedOnAllowedAttributes()
    {
        $normalizer = new class() extends AbstractObjectNormalizer {
            protected function getAllowedAttributes($classOrObject, array $context, bool $attributesAsString = false)
            {
                return ['foo'];
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
            {
                return $object->$attribute;
            }

            protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
            {
            }
        };

        $object = new Dummy();
        $object->foo = 'foo';
        $object->bar = 'bar';

        $this->assertSame(['foo' => 'foo'], $normalizer->normalize($object));
    }

    /**
     * @requires PHP 8
     */
    public function testDenormalizeUntypedFormat()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => ''], DummyWithObjectOrNull::class, 'xml');

        $this->assertEquals(new DummyWithObjectOrNull(null), $actual);
    }

    /**
     * @requires PHP 8
     */
    public function testDenormalizeUntypedFormatNotNormalizable()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Custom exception message');
        $serializer = new Serializer([new CustomNormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $serializer->denormalize(['value' => 'test'], DummyWithNotNormalizable::class, 'xml');
    }

    /**
     * @requires PHP 8
     */
    public function testDenormalizeUntypedFormatMissingArg()
    {
        $this->expectException(MissingConstructorArgumentsException::class);
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $serializer->denormalize(['value' => 'invalid'], DummyWithObjectOrNull::class, 'xml');
    }

    /**
     * @requires PHP 8
     */
    public function testDenormalizeUntypedFormatScalar()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => 'false'], DummyWithObjectOrBool::class, 'xml');

        $this->assertEquals(new DummyWithObjectOrBool(false), $actual);
    }

    /**
     * @requires PHP 8
     */
    public function testDenormalizeUntypedStringObject()
    {
        $serializer = new Serializer([new CustomNormalizer(), new ObjectNormalizer(null, null, null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]))]);
        $actual = $serializer->denormalize(['value' => ''], DummyWithStringObject::class, 'xml');

        $this->assertEquals(new DummyWithStringObject(new DummyString()), $actual);
        $this->assertEquals('', $actual->value->value);
    }

    public function testProvidingContextCacheKeyGeneratesSameChildContextCacheKey()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class() extends AbstractObjectNormalizerDummy {
            public $childContextCacheKey;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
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

    public function testChildContextKeepsOriginalContextCacheKey()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class() extends AbstractObjectNormalizerDummy {
            public $childContextCacheKey;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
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

        $this->assertSame('hardcoded-foo', $normalizer->childContextCacheKey);
    }

    public function testChildContextCacheKeyStaysFalseWhenOriginalCacheKeyIsFalse()
    {
        $foobar = new Dummy();
        $foobar->foo = new EmptyDummy();
        $foobar->bar = 'bar';
        $foobar->baz = 'baz';

        $normalizer = new class() extends AbstractObjectNormalizerDummy {
            public $childContextCacheKey;

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return array_keys((array) $object);
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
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

    /**
     * @dataProvider provideNormalizersWithMetadata
     */
    public function testAttributeContextIsPartOfTheCacheKeyOfChildren(string $normalizerClass)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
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

    /**
     * @dataProvider provideNormalizersWritingCaseVariants
     */
    public function testAttributeContextAppliesToOtherSpellingsOfTheAttribute(AbstractObjectNormalizer $normalizer, array $keys)
    {
        $serializer = new Serializer([$normalizer]);

        foreach ($keys as $key) {
            $order = $serializer->denormalize([$key => ['name' => 'Alice', 'vip' => true]], OrderWithCustomerContext::class);

            $this->assertSame('Alice', $order->getCustomer()->getName(), $key);
            $this->assertFalse($order->getCustomer()->isVip(), $key);
        }
    }

    /**
     * @dataProvider provideNormalizersWritingCaseVariants
     */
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

    /**
     * @dataProvider provideNormalizersWritingOtherSpellingsOfName
     */
    public function testCallbacksApplyToOtherSpellingsOfTheAttribute(AbstractObjectNormalizer $normalizer, array $keys)
    {
        $context = [AbstractNormalizer::CALLBACKS => ['name' => static function (string $name): string {
            return strtolower($name);
        }]];

        foreach ($keys as $key) {
            $customer = $normalizer->denormalize([$key => 'ALICE'], CustomerWithWriteGroups::class, null, $context);

            $this->assertSame('alice', $customer->getName(), $key);
        }
    }

    public static function provideNormalizersWritingCaseVariants(): iterable
    {
        $classMetadataFactory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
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
        $nameConverter = new class() implements NameConverterInterface {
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
        $classMetadataFactory = new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()));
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

        $caches = \Closure::bind(function () { return [$this->denormalizeCache, $this->attributesMetadataCache]; }, $nameConverter, MetadataAwareNameConverter::class)();

        foreach ($caches as $cache) {
            $this->assertCount(1, $cache);
        }
    }

    public function testAttributesCacheSizeLimit()
    {
        $createTree = function (int $depth) use (&$createTree) {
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

        $attributesCache = \Closure::bind(function () { return $this->attributesCache; }, $normalizer, AbstractObjectNormalizer::class)();

        $this->assertLessThanOrEqual(1001, \count($attributesCache));
    }

    public function testTypesCacheSizeLimit()
    {
        $object = new class() {
            public function __set(string $name, $value): void
            {
            }
        };
        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());

        for ($i = 0; $i < 2000; ++$i) {
            $normalizer->denormalize(['attribute'.$i => 'value'], \get_class($object), null, ['object_to_populate' => $object]);
        }

        $typesCache = \Closure::bind(function () { return $this->typesCache; }, $normalizer, AbstractObjectNormalizer::class)();

        $this->assertLessThanOrEqual(1001, \count($typesCache));
    }

    public function testDenormalizeXmlScalar()
    {
        $normalizer = new class() extends AbstractObjectNormalizer {
            public function __construct()
            {
                parent::__construct(null, new MetadataAwareNameConverter(new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader()))));
            }

            protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
            {
                return [];
            }

            protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
            {
                return null;
            }

            protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
            {
                $object->$attribute = $value;
            }
        };

        $this->assertSame('scalar', $normalizer->denormalize('scalar', XmlScalarDummy::class, 'xml')->value);
    }

    /**
     * @dataProvider provideBooleanTypesData
     */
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
}

class AbstractObjectNormalizerDummy extends AbstractObjectNormalizer
{
    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return [];
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
    {
        $object->$attribute = $value;
    }

    protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = []): bool
    {
        return \in_array($attribute, ['foo', 'baz', 'quux', 'value']);
    }

    public function instantiateObject(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, $allowedAttributes, ?string $format = null): object
    {
        return parent::instantiateObject($data, $class, $context, $reflectionClass, $allowedAttributes, $format);
    }
}

class ObjectToPopulateRecordingNormalizer extends AbstractObjectNormalizerDummy
{
    public $objectsToPopulate = [];

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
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

class AbstractObjectNormalizerWithMetadata extends AbstractObjectNormalizer
{
    public function __construct()
    {
        parent::__construct(new ClassMetadataFactory(new AnnotationLoader(new AnnotationReader())));
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
    {
        $object->$attribute = $value;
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

class DummyCollection
{
    /** @var DummyChild[] */
    public $children;
}

class DummyChild
{
    public $bar;
}

class XmlScalarDummy
{
    /** @SerializedName("#") */
    public $value;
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

class SerializerCollectionDummy implements SerializerInterface, DenormalizerInterface
{
    private $normalizers;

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

    public function deserialize($data, string $type, string $format, array $context = [])
    {
    }

    public function denormalize($data, string $type, ?string $format = null, array $context = [])
    {
        foreach ($this->normalizers as $normalizer) {
            if ($normalizer instanceof DenormalizerInterface && $normalizer->supportsDenormalization($data, $type, $format, $context)) {
                return $normalizer->denormalize($data, $type, $format, $context);
            }
        }

        return null;
    }

    public function supportsDenormalization($data, string $type, ?string $format = null): bool
    {
        return true;
    }
}

class AbstractObjectNormalizerCollectionDummy extends AbstractObjectNormalizer
{
    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
    {
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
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
    /**
     * @var SerializerInterface|DenormalizerInterface
     */
    private $serializer;

    /**
     * {@inheritdoc}
     *
     * @throws NotNormalizableValueException
     */
    public function denormalize($data, string $type, ?string $format = null, array $context = [])
    {
        $serializer = $this->serializer;
        $type = substr($type, 0, -2);

        foreach ($data as $key => $value) {
            $data[$key] = $serializer->denormalize($value, $type, $format, $context);
        }

        return $data;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsDenormalization($data, string $type, ?string $format = null, array $context = []): bool
    {
        return str_ends_with($type, '[]')
            && $this->serializer->supportsDenormalization($data, substr($type, 0, -2), $format, $context);
    }

    /**
     * {@inheritdoc}
     */
    public function setSerializer(SerializerInterface $serializer)
    {
        $this->serializer = $serializer;
    }
}

class NotSerializable
{
    public function __sleep(): array
    {
        throw new \Error('not serializable');
    }
}

class AbstractObjectNormalizerWithMetadataAndPropertyTypeExtractors extends AbstractObjectNormalizer
{
    public function __construct()
    {
        parent::__construct(new ClassMetadataFactory(new AnnotationLoader()), null, new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]));
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return [];
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
    {
        return null;
    }

    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = []): void
    {
        if (property_exists($object, $attribute)) {
            $object->$attribute = $value;
        }
    }
}

/**
 * @DiscriminatorMap(typeProperty="type", mapping={
 *     "restricted"=RestrictedDiscriminatorChild::class,
 *     "open"=OpenDiscriminatorChild::class,
 *     "admin_type"=AdminTypeDiscriminatorChild::class,
 *     "ungrouped_type"=UngroupedTypeDiscriminatorChild::class,
 * })
 */
abstract class RestrictedDiscriminatorBase
{
    /**
     * @Groups({"write"})
     */
    private $name = '';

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
    /**
     * @Ignore
     */
    private $verified = false;

    private $role = 'user';

    /**
     * @Ignore
     */
    private $secret;

    public function __construct(string $secret = 'default')
    {
        $this->secret = $secret;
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
    /**
     * @Groups({"write"})
     */
    public function setRole(string $role): void
    {
        parent::setRole($role);
    }
}

class OpenDiscriminatorChild extends RestrictedDiscriminatorBase
{
    /**
     * @Groups({"write"})
     */
    private $role = 'user';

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
    /**
     * @Groups({"admin"})
     */
    private $type = 'server';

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
    private $type = 'server';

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
    /**
     * @Ignore
     */
    private $verified = false;

    public function getVerified(): bool
    {
        return $this->verified;
    }

    public function setVerified(bool $verified): void
    {
        $this->verified = $verified;
    }
}

/**
 * @DiscriminatorMap(typeProperty="type", mapping={
 *     "middle"=NestedRestrictedDiscriminatorMiddle::class,
 * })
 */
abstract class NestedRestrictedDiscriminatorBase
{
    private $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

/**
 * @DiscriminatorMap(typeProperty="nested_type", mapping={
 *     "leaf"=NestedRestrictedDiscriminatorLeaf::class,
 *     "leaf_with_ignored_type"=NestedRestrictedDiscriminatorLeafWithIgnoredType::class,
 * })
 */
abstract class NestedRestrictedDiscriminatorMiddle extends NestedRestrictedDiscriminatorBase
{
}

class NestedRestrictedDiscriminatorLeaf extends NestedRestrictedDiscriminatorMiddle
{
    /**
     * @Ignore
     */
    private $verified = false;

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
    /**
     * @var RestrictedDiscriminatorBase|null
     */
    private $notification;

    public function getNotification(): ?RestrictedDiscriminatorBase
    {
        return $this->notification;
    }

    public function setNotification(?RestrictedDiscriminatorBase $notification): void
    {
        $this->notification = $notification;
    }
}

class NestedRestrictedDiscriminatorLeafWithIgnoredType extends NestedRestrictedDiscriminatorMiddle
{
    /**
     * @Ignore
     */
    private $type = 'server';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }
}

/**
 * @DiscriminatorMap(typeProperty="type", mapping={
 *     "middle"=NestedConstructorDiscriminatorMiddle::class,
 * })
 */
abstract class NestedConstructorDiscriminatorBase
{
}

/**
 * @DiscriminatorMap(typeProperty="nested_type", mapping={
 *     "leaf"=NestedConstructorDiscriminatorLeaf::class,
 * })
 */
abstract class NestedConstructorDiscriminatorMiddle extends NestedConstructorDiscriminatorBase
{
}

class NestedConstructorDiscriminatorLeaf extends NestedConstructorDiscriminatorMiddle
{
    private $type;

    /**
     * @Groups({"write"})
     */
    private $name;

    public function __construct(string $type, string $name = '')
    {
        $this->type = $type;
        $this->name = $name;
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

/**
 * @DiscriminatorMap(typeProperty="type", mapping={
 *     "root"=ConcreteRestrictedDiscriminatorRoot::class,
 *     "other"=ConcreteRestrictedDiscriminatorOther::class,
 * })
 */
class ConcreteRestrictedDiscriminatorRoot
{
    /**
     * @Ignore
     */
    private $role = 'user';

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
    private $role = 'user';

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): void
    {
        $this->role = $role;
    }
}

class ChildWithGroups
{
    /**
     * @Groups({"public", "owner"})
     */
    private $name;

    /**
     * @Groups({"owner"})
     */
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
    /**
     * @Groups({"public"})
     * @Context(normalizationContext={"groups"={"owner"}})
     */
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
    /**
     * @Groups({"public"})
     */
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
    /**
     * @Context(denormalizationContext={"groups"={"customer:write"}})
     */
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
    /**
     * @Groups({"customer:write"})
     */
    private $name = '';

    /**
     * @Groups({"admin:write"})
     */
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
