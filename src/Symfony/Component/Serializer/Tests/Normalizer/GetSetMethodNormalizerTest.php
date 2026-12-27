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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ClassWithIgnoreAnnotation;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ClassWithIgnoreAttribute;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\CircularReferenceDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ScalarNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\SiblingHolder;
use Symfony\Component\Serializer\Tests\Fixtures\StdClassNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\VoidNeverReturnTypeDummy;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CacheableObjectAttributesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CallbacksTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\CircularReferenceTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ConstructorArgumentsTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\FilterBoolTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\GroupsTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\IgnoredAttributesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\MaxDepthTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectToPopulateTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\SkipUninitializedValuesTestTrait;
use Symfony\Component\Serializer\Tests\Normalizer\Features\TypedPropertiesObjectWithGetters;
use Symfony\Component\Serializer\Tests\Normalizer\Features\TypeEnforcementTestTrait;

class GetSetMethodNormalizerTest extends TestCase
{
    use CacheableObjectAttributesTestTrait;
    use CallbacksTestTrait;
    use CircularReferenceTestTrait;
    use ConstructorArgumentsTestTrait;
    use FilterBoolTestTrait;
    use GroupsTestTrait;
    use IgnoredAttributesTestTrait;
    use MaxDepthTestTrait;
    use ObjectToPopulateTestTrait;
    use SkipUninitializedValuesTestTrait;
    use TypeEnforcementTestTrait;

    private GetSetMethodNormalizer $normalizer;
    private SerializerInterface&NormalizerInterface $serializer;

    protected function setUp(): void
    {
        $this->createNormalizer();
    }

    private function createNormalizer(array $defaultContext = []): void
    {
        $this->normalizer = new GetSetMethodNormalizer(null, null, null, null, null, $defaultContext);
        $this->serializer = new Serializer([$this->normalizer, new StdClassNormalizer()]);
        $this->normalizer->setSerializer($this->serializer);
    }

    public function testInterface()
    {
        $this->assertInstanceOf(NormalizerInterface::class, $this->normalizer);
        $this->assertInstanceOf(DenormalizerInterface::class, $this->normalizer);
    }

    public function testNormalize()
    {
        $obj = new GetSetDummy();
        $object = new \stdClass();
        $obj->setFoo('foo');
        $obj->setBar('bar');
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');
        $obj->setObject($object);

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => 'string_object',
            ],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeWithoutSerializer()
    {
        $obj = new GetSetDummy();
        $obj->setFoo('foo');
        $obj->setBar('bar');
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');

        $this->normalizer = new GetSetMethodNormalizer();

        $this->assertEquals(
            [
                'foo' => 'foo',
                'bar' => 'bar',
                'baz' => true,
                'fooBar' => 'foobar',
                'camelCase' => 'camelcase',
                'object' => null,
            ],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testDenormalize()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => 'bar', 'baz' => true, 'fooBar' => 'foobar'],
            GetSetDummy::class,
            'any'
        );
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->getBar());
        $this->assertTrue($obj->isBaz());
    }

    public function testIgnoredAttributesInContext()
    {
        $ignoredAttributes = ['foo', 'bar', 'baz', 'object'];
        $obj = new GetSetDummy();
        $obj->setFoo('foo');
        $obj->setBar('bar');
        $obj->setCamelCase(true);
        $this->assertEquals(
            [
                'fooBar' => 'foobar',
                'camelCase' => true,
            ],
            $this->normalizer->normalize($obj, 'any', [AbstractNormalizer::IGNORED_ATTRIBUTES => $ignoredAttributes])
        );
    }

    public function testAliasesOfIgnoredAttributesFollowTheContext()
    {
        $data = ['FOO' => 'foo', 'BAR' => 'bar'];

        $obj = $this->normalizer->denormalize($data, GetSetDummy::class, 'any', [AbstractNormalizer::IGNORED_ATTRIBUTES => ['foo']]);
        $this->assertNull($obj->getFoo());
        $this->assertSame('bar', $obj->getBar());

        $obj = $this->normalizer->denormalize($data, GetSetDummy::class, 'any', [AbstractNormalizer::IGNORED_ATTRIBUTES => ['bar']]);
        $this->assertSame('foo', $obj->getFoo());
        $this->assertNull($obj->getBar());

        $obj = $this->normalizer->denormalize($data, GetSetDummy::class, 'any');
        $this->assertSame('foo', $obj->getFoo());
        $this->assertSame('bar', $obj->getBar());
    }

    public function testDenormalizeWithObject()
    {
        $data = new \stdClass();
        $data->foo = 'foo';
        $data->bar = 'bar';
        $data->fooBar = 'foobar';
        $obj = $this->normalizer->denormalize($data, GetSetDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->getBar());
    }

    public function testDenormalizeNull()
    {
        $this->assertEquals(new GetSetDummy(), $this->normalizer->denormalize(null, GetSetDummy::class));
    }

    public function testConstructorDenormalize()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => 'bar', 'baz' => true, 'fooBar' => 'foobar'],
            GetConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->getBar());
        $this->assertTrue($obj->isBaz());
    }

    public function testConstructorDenormalizeWithNullArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'foo', 'bar' => null, 'baz' => true],
            GetConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertNull($obj->getBar());
        $this->assertTrue($obj->isBaz());
    }

    public function testConstructorDenormalizeWithMissingOptionalArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => 'test', 'baz' => [1, 2, 3]],
            GetConstructorOptionalArgsDummy::class, 'any');
        $this->assertEquals('test', $obj->getFoo());
        $this->assertEquals([], $obj->getBar());
        $this->assertEquals([1, 2, 3], $obj->getBaz());
    }

    public function testConstructorDenormalizeWithOptionalDefaultArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['bar' => 'test'],
            GetConstructorArgsWithDefaultValueDummy::class, 'any');
        $this->assertEquals([], $obj->getFoo());
        $this->assertEquals('test', $obj->getBar());
    }

    public function testConstructorDenormalizeWithVariadicArgument()
    {
        $obj = $this->normalizer->denormalize(
            ['foo' => [1, 2, 3]],
            'Symfony\Component\Serializer\Tests\Fixtures\VariadicConstructorArgsDummy', 'any');
        $this->assertEquals([1, 2, 3], $obj->getFoo());
    }

    public function testConstructorDenormalizeWithMissingVariadicArgument()
    {
        $obj = $this->normalizer->denormalize(
            [],
            'Symfony\Component\Serializer\Tests\Fixtures\VariadicConstructorArgsDummy', 'any');
        $this->assertEquals([], $obj->getFoo());
    }

    public function testConstructorWithObjectDenormalize()
    {
        $data = new \stdClass();
        $data->foo = 'foo';
        $data->bar = 'bar';
        $data->baz = true;
        $data->fooBar = 'foobar';
        $obj = $this->normalizer->denormalize($data, GetConstructorDummy::class, 'any');
        $this->assertEquals('foo', $obj->getFoo());
        $this->assertEquals('bar', $obj->getBar());
    }

    public function testConstructorWArgWithPrivateMutator()
    {
        $obj = $this->normalizer->denormalize(['foo' => 'bar'], ObjectConstructorArgsWithPrivateMutatorDummy::class, 'any');
        $this->assertEquals('bar', $obj->getFoo());
    }

    protected function getNormalizerForCallbacksWithPropertyTypeExtractor(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new GetSetMethodNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), $this->getCallbackPropertyTypeExtractor());
    }

    protected function getNormalizerForCallbacks(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new GetSetMethodNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
    }

    protected function getNormalizerForCircularReference(array $defaultContext): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory), null, null, null, $defaultContext);
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getSelfReferencingModel()
    {
        return new CircularReferenceDummy();
    }

    protected function getDenormalizerForConstructArguments(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $denormalizer = new GetSetMethodNormalizer($classMetadataFactory, new MetadataAwareNameConverter($classMetadataFactory));
        new Serializer([$denormalizer]);

        return $denormalizer;
    }

    protected function getNormalizerForGroups(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new GetSetMethodNormalizer($classMetadataFactory);
    }

    protected function getDenormalizerForGroups(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new GetSetMethodNormalizer($classMetadataFactory);
    }

    protected function getNormalizerForFilterBool(): GetSetMethodNormalizer
    {
        return new GetSetMethodNormalizer();
    }

    public function testGroupsNormalizeWithNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new GetSetMethodNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());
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
            $this->normalizer->normalize($obj, null, [GetSetMethodNormalizer::GROUPS => ['name_converter']])
        );
    }

    public function testGroupsDenormalizeWithNameConverter()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $this->normalizer = new GetSetMethodNormalizer($classMetadataFactory, new CamelCaseToSnakeCaseNameConverter());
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
            ], GroupDummy::class, null, [GetSetMethodNormalizer::GROUPS => ['name_converter']])
        );
    }

    protected function getNormalizerForMaxDepth(): NormalizerInterface
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory);
        $serializer = new Serializer([$normalizer]);
        $normalizer->setSerializer($serializer);

        return $normalizer;
    }

    protected function getDenormalizerForObjectToPopulate(): DenormalizerInterface
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, new PhpDocExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getDenormalizerForTypeEnforcement(): DenormalizerInterface
    {
        $extractor = new PropertyInfoExtractor([], [new PhpDocExtractor(), new ReflectionExtractor()]);
        $normalizer = new GetSetMethodNormalizer(null, null, $extractor);
        $serializer = new Serializer([new ArrayDenormalizer(), $normalizer]);
        $normalizer->setSerializer($serializer);

        return $normalizer;
    }

    public function testRejectInvalidKey()
    {
        $this->markTestSkipped('This test makes no sense with the GetSetMethodNormalizer');
    }

    protected function getNormalizerForIgnoredAttributes(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, new PhpDocExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    protected function getDenormalizerForIgnoredAttributes(): GetSetMethodNormalizer
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, new PhpDocExtractor());
        new Serializer([$normalizer]);

        return $normalizer;
    }

    public function testUnableToNormalizeObjectAttribute()
    {
        $this->normalizer->setSerializer($this->createStub(SerializerInterface::class));

        $obj = new GetSetDummy();
        $object = new \stdClass();
        $obj->setObject($object);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot normalize attribute "object" because the injected serializer is not a normalizer');

        $this->normalizer->normalize($obj, 'any');
    }

    public function testSiblingReference()
    {
        $serializer = new Serializer([$this->normalizer]);
        $this->normalizer->setSerializer($serializer);

        $expected = [
            'sibling0' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
            'sibling1' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
            'sibling2' => ['coopTilleuls' => 'Les-Tilleuls.coop'],
        ];
        $this->assertEquals($expected, $this->normalizer->normalize(new SiblingHolder()));
    }

    public function testDenormalizeNonExistingAttribute()
    {
        $this->assertEquals(
            new GetSetDummy(),
            $this->normalizer->denormalize(['non_existing' => true], GetSetDummy::class)
        );
    }

    public function testDenormalizeShouldNotSetStaticAttribute()
    {
        $obj = $this->normalizer->denormalize(['staticObject' => true], GetSetDummy::class);

        $this->assertEquals(new GetSetDummy(), $obj);
        $this->assertNull(GetSetDummy::getStaticObject());
    }

    public function testNoTraversableSupport()
    {
        $this->assertFalse($this->normalizer->supportsNormalization(new \ArrayObject()));
    }

    public function testNoStaticGetSetSupport()
    {
        $this->assertFalse($this->normalizer->supportsNormalization(new ObjectWithJustStaticSetterDummy()));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('provideNotIgnoredMethodSupport')]
    public function testNotIgnoredMethodSupport(string $class)
    {
        $this->assertFalse($this->normalizer->supportsNormalization(new $class()));
    }

    public static function provideNotIgnoredMethodSupport(): iterable
    {
        return [
            [ClassWithIgnoreAttribute::class],
            [ClassWithIgnoreAnnotation::class],
        ];
    }

    public function testPrivateSetter()
    {
        $obj = $this->normalizer->denormalize(['foo' => 'foobar'], ObjectWithPrivateSetterDummy::class);
        $this->assertEquals('bar', $obj->getFoo());
    }

    public function testSetterCacheIgnoresCase()
    {
        foreach (['foo', 'Foo', 'FOO', 'fOo'] as $attribute) {
            $this->assertSame('bar', $this->normalizer->denormalize([$attribute => 'bar'], GetSetDummy::class)->getFoo());
        }

        $setterAccessibleCache = \Closure::bind(static fn () => self::$setterAccessibleCache, null, GetSetMethodNormalizer::class)();
        $keys = array_filter(array_keys($setterAccessibleCache), static fn ($key) => 0 === strcasecmp($key, GetSetDummy::class.':setFoo'));

        $this->assertCount(1, $keys);
    }

    public function testHasGetterDenormalize()
    {
        $obj = $this->normalizer->denormalize(['foo' => true], ObjectWithHasGetterDummy::class);
        $this->assertTrue($obj->hasFoo());
    }

    public function testHasGetterNormalize()
    {
        $obj = new ObjectWithHasGetterDummy();
        $obj->setFoo(true);

        $this->assertEquals(
            ['foo' => true],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testCallMagicMethodDenormalize()
    {
        $obj = $this->normalizer->denormalize(['active' => true], ObjectWithMagicMethod::class);
        $this->assertTrue($obj->isActive());
    }

    public function testCallMagicMethodNormalize()
    {
        $obj = new ObjectWithMagicMethod();

        $this->assertSame(
            ['active' => true],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    protected function getObjectCollectionWithExpectedArray(): array
    {
        return [[
            new TypedPropertiesObjectWithGetters(),
            (new TypedPropertiesObjectWithGetters())->setUninitialized('value2'),
        ], [
            ['initialized' => 'value', 'initialized2' => 'value'],
            ['unInitialized' => 'value2', 'initialized' => 'value', 'initialized2' => 'value'],
        ]];
    }

    protected function getNormalizerForCacheableObjectAttributesTest(): GetSetMethodNormalizer
    {
        return new GetSetMethodNormalizer();
    }

    protected function getNormalizerForSkipUninitializedValues(): GetSetMethodNormalizer
    {
        return new GetSetMethodNormalizer(new ClassMetadataFactory(new AttributeLoader()));
    }

    public function testUnrelatedErrorFromGetterIsNotSwallowed()
    {
        $normalizer = new GetSetMethodNormalizer();

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('intentional getter failure');

        $normalizer->normalize(new GetSetDummyWithThrowingGetter(), null, [
            'skip_uninitialized_values' => true,
        ]);
    }

    public function testNormalizeWithDiscriminator()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $this->assertSame(['type' => 'one', 'url' => 'URL_ONE'], $normalizer->normalize(new GetSetMethodDiscriminatedDummyOne()));
    }

    public function testNormalizeWithMethodNamesSimilarToAccessors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory);

        $this->assertSame(['class' => 'class', 123 => 123], $normalizer->normalize(new GetSetWithAccessorishMethod()));
    }

    public function testNormalizeWithScalarValueNormalizer()
    {
        $normalizer = new GetSetMethodNormalizer();
        $normalizer->setSerializer(new Serializer([$normalizer, new ScalarNormalizer()]));

        $obj = new GetSetDummy();
        $obj->setFoo('foo');
        $obj->setBar(10);
        $obj->setBaz(true);
        $obj->setCamelCase('camelcase');

        $this->assertSame(
            [
                'foo' => 'FOO',
                'bar' => '10',
                'baz' => '1',
                'fooBar' => 'FOO10',
                'camelCase' => 'CAMELCASE',
                'object' => null,
            ],
            $normalizer->normalize($obj, 'any')
        );
    }

    public function testDenormalizeWithDiscriminator()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $denormalized = new GetSetMethodDiscriminatedDummyTwo();
        $denormalized->setUrl('url');

        $this->assertEquals($denormalized, $normalizer->denormalize(['type' => 'two', 'url' => 'url'], GetSetMethodDummyInterface::class));
    }

    public function testSupportsAndNormalizeDiscriminatedObjectWithoutAccessors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $this->assertTrue($normalizer->supportsNormalization(new GetSetMethodDiscriminatedDummyThree()));
        $this->assertSame(['type' => 'three'], $normalizer->normalize(new GetSetMethodDiscriminatedDummyThree()));
    }

    public function testSupportsAndDenormalizeDiscriminatedObjectWithoutAccessors()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $this->assertTrue($normalizer->supportsDenormalization(['type' => 'three'], GetSetMethodDiscriminatedDummyThree::class));
        $this->assertInstanceOf(GetSetMethodDiscriminatedDummyThree::class, $normalizer->denormalize(['type' => 'three'], GetSetMethodDiscriminatedDummyThree::class));
    }

    public function testSupportsAndNormalizeWithOnlyParentGetter()
    {
        $obj = new GetSetDummyChild();
        $obj->setFoo('foo');

        $this->assertTrue($this->normalizer->supportsNormalization($obj));
        $this->assertSame(['foo' => 'foo'], $this->normalizer->normalize($obj));
    }

    public function testSupportsAndDenormalizeWithOnlyParentSetter()
    {
        $this->assertTrue($this->normalizer->supportsDenormalization(['foo' => 'foo'], GetSetDummyChild::class));

        $obj = $this->normalizer->denormalize(['foo' => 'foo'], GetSetDummyChild::class);
        $this->assertSame('foo', $obj->getFoo());
    }

    #[TestWith([['foo' => 'foo'], 'getFoo', 'foo'])]
    #[TestWith([['bar' => 'bar'], 'getBar', 'bar'])]
    public function testSupportsAndDenormalizeWithOptionalSetterArgument(array $data, string $method, string $expected)
    {
        $this->assertTrue($this->normalizer->supportsDenormalization($data, GetSetDummyWithOptionalAndMultipleSetterArgs::class));

        $obj = $this->normalizer->denormalize($data, GetSetDummyWithOptionalAndMultipleSetterArgs::class);
        $this->assertSame($expected, $obj->$method());
    }

    public function testSupportsAndDenormalizeConstructorOnlyObject()
    {
        $this->assertTrue($this->normalizer->supportsDenormalization(['x' => 1, 'y' => 2], ImmutableDummy::class));

        $obj = $this->normalizer->denormalize(['x' => 1, 'y' => 2], ImmutableDummy::class);
        $this->assertSame(1, $obj->getX());
        $this->assertSame(2, $obj->getY());
    }

    public function testDoesNotSupportDenormalizationOfNonPublicConstructorOnlyObject()
    {
        $this->assertFalse($this->normalizer->supportsDenormalization(['x' => 1], ImmutablePrivateConstructorDummy::class));
    }

    public function testDiscriminatorWithAllowExtraAttributesFalse()
    {
        // Discriminator type property should be allowed with allow_extra_attributes=false
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $obj = $normalizer->denormalize(
            ['type' => 'one'],
            GetSetMethodDummyInterface::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]
        );

        $this->assertInstanceOf(GetSetMethodDiscriminatedDummyOne::class, $obj);
    }

    public function testDenormalizeNestedDiscriminatorMapWithAllowExtraAttributesFalse()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $discriminator = new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        $normalizer = new GetSetMethodNormalizer($classMetadataFactory, null, null, $discriminator);

        $obj = $normalizer->denormalize(
            ['type' => 'sub', 'nested_type' => 'sub_sub', 'foo' => 'FOO', 'bar' => 'BAR', 'baz' => 'BAZ'],
            GetSetMethodNestedDiscriminatorBase::class,
            null,
            [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]
        );

        $this->assertInstanceOf(GetSetMethodNestedDiscriminatorSubSub::class, $obj);
        $this->assertSame('FOO', $obj->getFoo());
        $this->assertSame('BAR', $obj->getBar());
        $this->assertSame('BAZ', $obj->getBaz());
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

    public function testNormalizeWithCanPrefixMethods()
    {
        $obj = new GetSetDummyWithCanMethods();
        $obj->setName('Alice');

        $this->assertEquals(
            ['name' => 'Alice', 'edit' => true, 'delete' => false],
            $this->normalizer->normalize($obj, 'any')
        );
    }

    public function testNormalizeWithCanPrefixOnly()
    {
        $obj = new GetSetDummyWithCanOnly();

        $this->assertTrue($this->normalizer->supportsNormalization($obj));
        $this->assertEquals(
            ['read' => true, 'write' => false],
            $this->normalizer->normalize($obj, 'any')
        );
    }
}

class GetSetDummy
{
    protected $foo;
    private $bar;
    private $baz;
    protected $camelCase;
    protected $object;
    private static $staticObject;

    public function getFoo()
    {
        return $this->foo;
    }

    public function setFoo($foo)
    {
        $this->foo = $foo;
    }

    public function getBar()
    {
        return $this->bar;
    }

    public function setBar($bar)
    {
        $this->bar = $bar;
    }

    public function isBaz()
    {
        return $this->baz;
    }

    public function setBaz($baz)
    {
        $this->baz = $baz;
    }

    public function getFooBar()
    {
        return $this->foo.$this->bar;
    }

    public function getCamelCase()
    {
        return $this->camelCase;
    }

    public function setCamelCase($camelCase)
    {
        $this->camelCase = $camelCase;
    }

    public function otherMethod()
    {
        throw new \RuntimeException('Dummy::otherMethod() should not be called');
    }

    public function setObject($object)
    {
        $this->object = $object;
    }

    public function getObject()
    {
        return $this->object;
    }

    public static function getStaticObject()
    {
        return self::$staticObject;
    }

    public static function setStaticObject($object)
    {
        self::$staticObject = $object;
    }

    protected function getPrivate()
    {
        throw new \RuntimeException('Dummy::getPrivate() should not be called');
    }
}

class GetConstructorDummy
{
    protected $foo;
    private $bar;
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

    public function getBar()
    {
        return $this->bar;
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

class ImmutableDummy
{
    public function __construct(
        private int $x,
        private int $y,
    ) {
    }

    public function getX(): int
    {
        return $this->x;
    }

    public function getY(): int
    {
        return $this->y;
    }
}

class ImmutablePrivateConstructorDummy
{
    private function __construct(
        private int $x,
    ) {
    }

    public static function create(int $x): self
    {
        return new self($x);
    }

    public function getX(): int
    {
        return $this->x;
    }
}

class GetConstructorOptionalArgsDummy
{
    protected $foo;
    private $bar;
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

    public function getBar()
    {
        return $this->bar;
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

class GetSetDummyWithThrowingGetter
{
    public function getValue(): string
    {
        throw new \TypeError('intentional getter failure');
    }
}

class GetConstructorArgsWithDefaultValueDummy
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

class ObjectConstructorArgsWithPrivateMutatorDummy
{
    private $foo;

    public function __construct($foo)
    {
        $this->setFoo($foo);
    }

    public function getFoo()
    {
        return $this->foo;
    }

    private function setFoo($foo)
    {
        $this->foo = $foo;
    }
}

class ObjectWithPrivateSetterDummy
{
    private $foo = 'bar';

    public function getFoo()
    {
        return $this->foo;
    }

    private function setFoo($foo)
    {
    }
}

class ObjectWithJustStaticSetterDummy
{
    private static $foo = 'bar';

    public static function getFoo()
    {
        return self::$foo;
    }

    public static function setFoo($foo)
    {
        self::$foo = $foo;
    }
}

class ObjectWithHasGetterDummy
{
    private $foo;

    public function setFoo($foo)
    {
        $this->foo = $foo;
    }

    public function hasFoo()
    {
        return $this->foo;
    }
}

class ObjectWithMagicMethod
{
    private $active = true;

    public function isActive()
    {
        return $this->active;
    }

    public function __call($key, $value)
    {
        throw new \RuntimeException('__call should not be called. Called with: '.$key);
    }
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'one' => GetSetMethodDiscriminatedDummyOne::class,
    'two' => GetSetMethodDiscriminatedDummyTwo::class,
    'three' => GetSetMethodDiscriminatedDummyThree::class,
])]
interface GetSetMethodDummyInterface
{
}

class GetSetMethodDiscriminatedDummyOne implements GetSetMethodDummyInterface
{
    private $url = 'URL_ONE';

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }
}

class GetSetMethodDiscriminatedDummyTwo implements GetSetMethodDummyInterface
{
    private $url = 'URL_TWO';

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }
}

class GetSetMethodDiscriminatedDummyThree implements GetSetMethodDummyInterface
{
}

class GetSetDummyChild extends GetSetDummyParent
{
}

class GetSetDummyParent
{
    private $foo;

    public function getFoo()
    {
        return $this->foo;
    }

    public function setFoo($foo)
    {
        $this->foo = $foo;
    }
}

class GetSetDummyWithOptionalAndMultipleSetterArgs
{
    private $foo;
    private $bar;

    public function getFoo()
    {
        return $this->foo;
    }

    public function setFoo($foo = null)
    {
        $this->foo = $foo;
    }

    public function getBar()
    {
        return $this->bar;
    }

    public function setBar($bar = null, $other = true)
    {
        $this->bar = $bar;
    }
}

class GetSetWithAccessorishMethod
{
    public function cancel()
    {
        return 'cancel';
    }

    public function hash()
    {
        return 'hash';
    }

    public function getClass()
    {
        return 'class';
    }

    public function setClass()
    {
    }

    public function get123()
    {
        return 123;
    }

    public function set123()
    {
    }

    public function gettings()
    {
    }

    public function settings()
    {
    }

    public function isolate()
    {
    }
}

class GetSetDummyWithCanMethods
{
    private $name;

    public function getName()
    {
        return $this->name;
    }

    public function setName($name)
    {
        $this->name = $name;
    }

    public function canEdit(): bool
    {
        return true;
    }

    public function canDelete(): bool
    {
        return false;
    }
}

class GetSetDummyWithCanOnly
{
    public function canRead(): bool
    {
        return true;
    }

    public function canWrite(): bool
    {
        return false;
    }
}

#[DiscriminatorMap(typeProperty: 'type', mapping: [
    'base' => GetSetMethodNestedDiscriminatorBase::class,
    'sub' => GetSetMethodNestedDiscriminatorSub::class,
])]
class GetSetMethodNestedDiscriminatorBase
{
    private string $foo = 'foo';

    public function getFoo(): string
    {
        return $this->foo;
    }

    public function setFoo(string $foo): void
    {
        $this->foo = $foo;
    }
}

#[DiscriminatorMap(typeProperty: 'nested_type', mapping: [
    'sub' => GetSetMethodNestedDiscriminatorSub::class,
    'sub_sub' => GetSetMethodNestedDiscriminatorSubSub::class,
])]
class GetSetMethodNestedDiscriminatorSub extends GetSetMethodNestedDiscriminatorBase
{
    private string $bar = 'bar';

    public function getBar(): string
    {
        return $this->bar;
    }

    public function setBar(string $bar): void
    {
        $this->bar = $bar;
    }
}

class GetSetMethodNestedDiscriminatorSubSub extends GetSetMethodNestedDiscriminatorSub
{
    private string $baz = 'baz';

    public function getBaz(): string
    {
        return $this->baz;
    }

    public function setBaz(string $baz): void
    {
        $this->baz = $baz;
    }
}
