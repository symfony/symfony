<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Extractor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyReadInfo;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;
use Symfony\Component\PropertyInfo\Tests\Fixtures\AdderRemoverDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\AsymmetricVisibility;
use Symfony\Component\PropertyInfo\Tests\Fixtures\ChildDummyWithSelfReturningAccessor;
use Symfony\Component\PropertyInfo\Tests\Fixtures\ConstructorDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DefaultValue;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithAccessorWithoutProperty;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithGetterSetter;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithHasser;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithMagicSet;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithNonAsciiStaticAccessor;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithSelfReturningAccessor;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithSingularAndPlural;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithStaticConstructorAndAccessor;
use Symfony\Component\PropertyInfo\Tests\Fixtures\DummyWithStaticMutator;
use Symfony\Component\PropertyInfo\Tests\Fixtures\LoneAdderDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\MultiParameterAdderDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\MultiParameterAdderParentDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\MultiParameterAdderValue;
use Symfony\Component\PropertyInfo\Tests\Fixtures\MutatorPrefixesDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\NotAnAccessorDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\NotInstantiable;
use Symfony\Component\PropertyInfo\Tests\Fixtures\ParentDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php71Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php71DummyExtended;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php71DummyExtended2;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php74Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php7Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php7ParentDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php80Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php81Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php82Dummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php84DummyWithMagicGet;
use Symfony\Component\PropertyInfo\Tests\Fixtures\Php84DummyWithMagicSet;
use Symfony\Component\PropertyInfo\Tests\Fixtures\ReadonlyPublicSet;
use Symfony\Component\PropertyInfo\Tests\Fixtures\SnakeCaseDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\UnderscoreDummy;
use Symfony\Component\PropertyInfo\Tests\Fixtures\VirtualProperties;
use Symfony\Component\PropertyInfo\Tests\Fixtures\VoidNeverReturnTypeDummy;
use Symfony\Component\PropertyInfo\Type as LegacyType;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\NullableType;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class ReflectionExtractorTest extends TestCase
{
    private ReflectionExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new ReflectionExtractor();
    }

    public function testGetProperties()
    {
        $this->assertSame(
            [
                'bal',
                'parent',
                'collection',
                'collectionAsObject',
                'nestedCollection',
                'mixedCollection',
                'B',
                'Guid',
                'g',
                'h',
                'i',
                'j',
                'nullableCollectionOfNonNullableElements',
                'nonNullableCollectionOfNullableElements',
                'nullableCollectionOfMultipleNonNullableElementTypes',
                'emptyVar',
                'iteratorCollection',
                'iteratorCollectionWithKey',
                'nestedIterators',
                'arrayWithKeys',
                'arrayWithKeysAndComplexValue',
                'arrayOfMixed',
                'noDocBlock',
                'listOfStrings',
                'parentAnnotation',
                'genericInterface',
                'nullableTypedCollection',
                'unionWithMixed',
                'foo',
                'foo2',
                'foo3',
                'foo4',
                'foo5',
                'files',
                'propertyTypeStatic',
                'parentAnnotationNoParent',
                'rootDummyItems',
                'rootDummyItem',
                'a',
                'DOB',
                'Id',
                '123',
                'self',
                'realParent',
                'xTotals',
                'YT',
                'date',
                'element',
                'c',
                'ct',
                'cf',
                'd',
                'dt',
                'df',
                'e',
                'f',
            ],
            $this->extractor->getProperties('Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy')
        );

        $this->assertNull($this->extractor->getProperties('Symfony\Component\PropertyInfo\Tests\Fixtures\NoProperties'));
    }

    public function testGetPropertiesWithCustomPrefixes()
    {
        $customExtractor = new ReflectionExtractor(['add', 'remove'], ['is', 'can']);

        $this->assertSame(
            [
                'bal',
                'parent',
                'collection',
                'collectionAsObject',
                'nestedCollection',
                'mixedCollection',
                'B',
                'Guid',
                'g',
                'h',
                'i',
                'j',
                'nullableCollectionOfNonNullableElements',
                'nonNullableCollectionOfNullableElements',
                'nullableCollectionOfMultipleNonNullableElementTypes',
                'emptyVar',
                'iteratorCollection',
                'iteratorCollectionWithKey',
                'nestedIterators',
                'arrayWithKeys',
                'arrayWithKeysAndComplexValue',
                'arrayOfMixed',
                'noDocBlock',
                'listOfStrings',
                'parentAnnotation',
                'genericInterface',
                'nullableTypedCollection',
                'unionWithMixed',
                'foo',
                'foo2',
                'foo3',
                'foo4',
                'foo5',
                'files',
                'propertyTypeStatic',
                'parentAnnotationNoParent',
                'rootDummyItems',
                'rootDummyItem',
                'date',
                'c',
                'ct',
                'cf',
                'd',
                'dt',
                'df',
                'e',
                'f',
            ],
            $customExtractor->getProperties('Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy')
        );
    }

    public function testGetPropertiesIgnoresMethodsThatOnlyLookLikeAccessors()
    {
        $this->assertSame(['real'], $this->extractor->getProperties(NotAnAccessorDummy::class));
    }

    public function testGetPropertiesWithNoPrefixes()
    {
        $noPrefixExtractor = new ReflectionExtractor([], [], []);

        $this->assertSame(
            [
                'bal',
                'parent',
                'collection',
                'collectionAsObject',
                'nestedCollection',
                'mixedCollection',
                'B',
                'Guid',
                'g',
                'h',
                'i',
                'j',
                'nullableCollectionOfNonNullableElements',
                'nonNullableCollectionOfNullableElements',
                'nullableCollectionOfMultipleNonNullableElementTypes',
                'emptyVar',
                'iteratorCollection',
                'iteratorCollectionWithKey',
                'nestedIterators',
                'arrayWithKeys',
                'arrayWithKeysAndComplexValue',
                'arrayOfMixed',
                'noDocBlock',
                'listOfStrings',
                'parentAnnotation',
                'genericInterface',
                'nullableTypedCollection',
                'unionWithMixed',
                'foo',
                'foo2',
                'foo3',
                'foo4',
                'foo5',
                'files',
                'propertyTypeStatic',
                'parentAnnotationNoParent',
                'rootDummyItems',
                'rootDummyItem',
            ],
            $noPrefixExtractor->getProperties('Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy')
        );
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyTypes')]
    public function testExtractorsLegacy($property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes('Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy', $property, []));
    }

    public static function provideLegacyTypes()
    {
        return [
            ['a', null],
            ['b', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, true, 'Symfony\Component\PropertyInfo\Tests\Fixtures\ParentDummy')]],
            ['c', [new LegacyType(LegacyType::BUILTIN_TYPE_BOOL)]],
            ['d', [new LegacyType(LegacyType::BUILTIN_TYPE_BOOL)]],
            ['e', null],
            ['f', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'DateTimeImmutable'))]],
            ['donotexist', null],
            ['staticGetter', null],
            ['staticSetter', null],
            ['self', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Symfony\Component\PropertyInfo\Tests\Fixtures\Dummy')]],
            ['realParent', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Symfony\Component\PropertyInfo\Tests\Fixtures\ParentDummy')]],
            ['date', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, \DateTimeImmutable::class)]],
            ['dates', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, \DateTimeImmutable::class))]],
        ];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyPhp7Types')]
    public function testExtractPhp7TypeLegacy(string $class, string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes($class, $property, []));
    }

    public static function provideLegacyPhp7Types()
    {
        return [
            [Php7Dummy::class, 'foo', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true)]],
            [Php7Dummy::class, 'bar', [new LegacyType(LegacyType::BUILTIN_TYPE_INT)]],
            [Php7Dummy::class, 'baz', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_STRING))]],
            [Php7Dummy::class, 'buz', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Symfony\Component\PropertyInfo\Tests\Fixtures\Php7Dummy')]],
            [Php7Dummy::class, 'biz', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, Php7ParentDummy::class)]],
            [Php7Dummy::class, 'donotexist', null],
            [Php7ParentDummy::class, 'parent', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, \stdClass::class)]],
        ];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyPhp71Types')]
    public function testExtractPhp71TypeLegacy($property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes('Symfony\Component\PropertyInfo\Tests\Fixtures\Php71Dummy', $property, []));
    }

    public static function provideLegacyPhp71Types()
    {
        return [
            ['foo', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, true, null, true)]],
            ['buz', [new LegacyType(LegacyType::BUILTIN_TYPE_NULL)]],
            ['bar', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, true)]],
            ['baz', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_STRING))]],
            ['donotexist', null],
        ];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyPhp80Types')]
    public function testExtractPhp80TypeLegacy(string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes('Symfony\Component\PropertyInfo\Tests\Fixtures\Php80Dummy', $property, []));
    }

    public static function provideLegacyPhp80Types()
    {
        return [
            ['foo', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, true, null, true)]],
            ['bar', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, true)]],
            ['timeout', [new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_FLOAT)]],
            ['optional', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, true), new LegacyType(LegacyType::BUILTIN_TYPE_FLOAT, true)]],
            ['string', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Stringable'), new LegacyType(LegacyType::BUILTIN_TYPE_STRING)]],
            ['payload', null],
            ['data', null],
            ['mixedProperty', null],
        ];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyPhp81Types')]
    public function testExtractPhp81TypeLegacy(string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes('Symfony\Component\PropertyInfo\Tests\Fixtures\Php81Dummy', $property, []));
    }

    public static function provideLegacyPhp81Types()
    {
        return [
            ['nothing', null],
            ['collection', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Traversable'), new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'Countable')]],
        ];
    }

    public function testExtractTypeFromPropertyDeclarationWhenAdderRequiresSeveralParameters()
    {
        $this->assertEquals(Type::nullable(Type::object(MultiParameterAdderValue::class)), $this->extractor->getType(MultiParameterAdderDummy::class, 'link'));
    }

    public function testIsNotWritableWhenAdderRequiresSeveralParameters()
    {
        $this->assertFalse($this->extractor->isWritable(MultiParameterAdderParentDummy::class, 'link'));
    }

    public function testReadonlyPropertiesAreNotWriteable()
    {
        $this->assertFalse($this->extractor->isWritable(Php81Dummy::class, 'foo'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyPhp82Types')]
    public function testExtractPhp82TypeLegacy(string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes('Symfony\Component\PropertyInfo\Tests\Fixtures\Php82Dummy', $property, []));
    }

    public static function provideLegacyPhp82Types(): iterable
    {
        yield ['nil', null];
        yield ['false', [new LegacyType(LegacyType::BUILTIN_TYPE_FALSE)]];
        yield ['true', [new LegacyType(LegacyType::BUILTIN_TYPE_TRUE)]];

        // Nesting intersection and union types is not supported yet,
        // but we should make sure this kind of composite types does not crash the extractor.
        yield ['someCollection', null];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyDefaultValue')]
    public function testExtractWithDefaultValueLegacy($property, $type)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals($type, $this->extractor->getTypes(DefaultValue::class, $property, []));
    }

    public static function provideLegacyDefaultValue()
    {
        return [
            ['defaultInt', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, false)]],
            ['defaultFloat', [new LegacyType(LegacyType::BUILTIN_TYPE_FLOAT, false)]],
            ['defaultString', [new LegacyType(LegacyType::BUILTIN_TYPE_STRING, false)]],
            ['defaultArray', [new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true)]],
            ['defaultNull', null],
        ];
    }

    #[DataProvider('getReadableProperties')]
    public function testIsReadable(string $class, string $property, bool $expected)
    {
        $this->assertSame($expected, $this->extractor->isReadable($class, $property, []));
    }

    public static function getReadableProperties()
    {
        return [
            [Dummy::class, 'bar', false],
            [Dummy::class, 'baz', false],
            [Dummy::class, 'parent', true],
            [Dummy::class, 'a', true],
            [Dummy::class, 'b', false],
            [Dummy::class, 'c', true],
            [Dummy::class, 'd', true],
            [Dummy::class, 'e', false],
            [Dummy::class, 'f', false],
            [Dummy::class, 'Id', true],
            [Dummy::class, 'id', true],
            [Dummy::class, 'Guid', true],
            [Dummy::class, 'guid', false],
            [Dummy::class, 'element', false],
            [UnderscoreDummy::class, '_', true],
            [UnderscoreDummy::class, '__', true],
            [UnderscoreDummy::class, '___', false],
        ];
    }

    #[DataProvider('getWritableProperties')]
    public function testIsWritable($property, $expected)
    {
        $this->assertSame(
            $expected,
            $this->extractor->isWritable(Dummy::class, $property, [])
        );
    }

    public static function getWritableProperties()
    {
        return [
            ['bar', false],
            ['baz', false],
            ['parent', true],
            ['a', false],
            ['b', true],
            ['c', false],
            ['d', false],
            ['e', true],
            ['f', true],
            ['Id', false],
            ['Guid', true],
            ['guid', false],
            ['privateMutator', false],
            ['protectedMutator', false],
        ];
    }

    public function testIsReadableSnakeCase()
    {
        $this->assertTrue($this->extractor->isReadable(SnakeCaseDummy::class, 'snake_property'));
        $this->assertTrue($this->extractor->isReadable(SnakeCaseDummy::class, 'snake_readonly'));
    }

    public function testIsWriteableSnakeCase()
    {
        $this->assertTrue($this->extractor->isWritable(SnakeCaseDummy::class, 'snake_property'));
        $this->assertFalse($this->extractor->isWritable(SnakeCaseDummy::class, 'snake_readonly'));
        // Ensure that it's still possible to write to the property using the (old) snake name
        $this->assertTrue($this->extractor->isWritable(SnakeCaseDummy::class, 'snake_method'));
    }

    public function testSingularize()
    {
        $this->assertTrue($this->extractor->isWritable(AdderRemoverDummy::class, 'analyses'));
        $this->assertTrue($this->extractor->isWritable(AdderRemoverDummy::class, 'feet'));
        $this->assertEquals(['analyses', 'feet'], $this->extractor->getProperties(AdderRemoverDummy::class));
    }

    public function testPrivatePropertyExtractor()
    {
        $privateExtractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PRIVATE | ReflectionExtractor::ALLOW_PROTECTED);
        $properties = $privateExtractor->getProperties(Dummy::class);

        $this->assertContains('bar', $properties);
        $this->assertContains('baz', $properties);

        $this->assertTrue($privateExtractor->isReadable(Dummy::class, 'bar'));
        $this->assertTrue($privateExtractor->isReadable(Dummy::class, 'baz'));

        $protectedExtractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED);
        $properties = $protectedExtractor->getProperties(Dummy::class);

        $this->assertNotContains('bar', $properties);
        $this->assertContains('baz', $properties);

        $this->assertFalse($protectedExtractor->isReadable(Dummy::class, 'bar'));
        $this->assertTrue($protectedExtractor->isReadable(Dummy::class, 'baz'));
    }

    #[DataProvider('getInitializableProperties')]
    public function testIsInitializable(string $class, string $property, bool $expected)
    {
        $this->assertSame($expected, $this->extractor->isInitializable($class, $property));
    }

    public static function getInitializableProperties(): array
    {
        return [
            [Php71Dummy::class, 'string', true],
            [Php71Dummy::class, 'intPrivate', true],
            [Php71Dummy::class, 'notExist', false],
            [Php71DummyExtended2::class, 'intWithAccessor', true],
            [Php71DummyExtended2::class, 'intPrivate', false],
            [NotInstantiable::class, 'foo', false],
        ];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyConstructorTypes')]
    public function testExtractTypeConstructorLegacy(string $class, string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        /* Check that constructor extractions works by default, and if passed in via context.
           Check that null is returned if constructor extraction is disabled */
        $this->assertEquals($type, $this->extractor->getTypes($class, $property, []));
        $this->assertEquals($type, $this->extractor->getTypes($class, $property, ['enable_constructor_extraction' => true]));
        $this->assertNull($this->extractor->getTypes($class, $property, ['enable_constructor_extraction' => false]));
    }

    public static function provideLegacyConstructorTypes(): array
    {
        return [
            // php71 dummy has following constructor: __construct(string $string, int $intPrivate)
            [Php71Dummy::class, 'string', [new LegacyType(LegacyType::BUILTIN_TYPE_STRING, false)]],
            [Php71Dummy::class, 'intPrivate', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, false)]],
            // Php71DummyExtended2 adds int $intWithAccessor
            [Php71DummyExtended2::class, 'intWithAccessor', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, false)]],
            [Php71DummyExtended2::class, 'intPrivate', [new LegacyType(LegacyType::BUILTIN_TYPE_INT, false)]],
            [DefaultValue::class, 'foo', null],
        ];
    }

    public function testNullOnPrivateProtectedAccessor()
    {
        $barAccessor = $this->extractor->getReadInfo(Dummy::class, 'bar');
        $barMutator = $this->extractor->getWriteInfo(Dummy::class, 'bar');
        $bazAccessor = $this->extractor->getReadInfo(Dummy::class, 'baz');
        $bazMutator = $this->extractor->getWriteInfo(Dummy::class, 'baz');

        $this->assertNull($barAccessor);
        $this->assertEquals(PropertyWriteInfo::TYPE_NONE, $barMutator->getType());
        $this->assertNull($bazAccessor);
        $this->assertEquals(PropertyWriteInfo::TYPE_NONE, $bazMutator->getType());
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTypedPropertiesLegacy()
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypes()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getType()" instead.');

        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, Dummy::class)], $this->extractor->getTypes(Php74Dummy::class, 'dummy'));
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_BOOL, true)], $this->extractor->getTypes(Php74Dummy::class, 'nullableBoolProp'));
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_STRING))], $this->extractor->getTypes(Php74Dummy::class, 'stringCollection'));
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_INT, true)], $this->extractor->getTypes(Php74Dummy::class, 'nullableWithDefault'));
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, false, null, true)], $this->extractor->getTypes(Php74Dummy::class, 'collection'));
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_ARRAY, true, null, true, new LegacyType(LegacyType::BUILTIN_TYPE_INT), new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, Dummy::class))], $this->extractor->getTypes(Php74Dummy::class, 'nullableTypedCollection'));
    }

    #[DataProvider('readAccessorProvider')]
    public function testGetReadAccessor($class, $property, $found, $type, $name, $visibility, $static)
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $readAccessor = $extractor->getReadInfo($class, $property);

        if (!$found) {
            $this->assertNull($readAccessor);

            return;
        }

        $this->assertNotNull($readAccessor);
        $this->assertSame($type, $readAccessor->getType());
        $this->assertSame($name, $readAccessor->getName());
        $this->assertSame($visibility, $readAccessor->getVisibility());
        $this->assertSame($static, $readAccessor->isStatic());
    }

    public static function readAccessorProvider(): array
    {
        return [
            [Dummy::class, 'bar', true, PropertyReadInfo::TYPE_PROPERTY, 'bar', PropertyReadInfo::VISIBILITY_PRIVATE, false],
            [Dummy::class, 'baz', true, PropertyReadInfo::TYPE_PROPERTY, 'baz', PropertyReadInfo::VISIBILITY_PROTECTED, false],
            [Dummy::class, 'bal', true, PropertyReadInfo::TYPE_PROPERTY, 'bal', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [Dummy::class, 'parent', true, PropertyReadInfo::TYPE_PROPERTY, 'parent', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [Dummy::class, 'static', true, PropertyReadInfo::TYPE_METHOD, 'getStatic', PropertyReadInfo::VISIBILITY_PUBLIC, true],
            [Dummy::class, 'foo', true, PropertyReadInfo::TYPE_PROPERTY, 'foo', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'foo', true, PropertyReadInfo::TYPE_METHOD, 'getFoo', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'buz', false, null, null, null, null],
            [UnderscoreDummy::class, '_', true, PropertyReadInfo::TYPE_METHOD, 'get_', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [UnderscoreDummy::class, '__', true, PropertyReadInfo::TYPE_METHOD, 'get__', PropertyReadInfo::VISIBILITY_PUBLIC, false],
            [UnderscoreDummy::class, 'foo_bar', false, null, null, null, null],
            [UnderscoreDummy::class, '_foo_', false, null, null, null, null],
        ];
    }

    public function testGetReadAccessorPrefersTheGetterSetterOverIsHasCanAccessors()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithGetterSetter::class, 'payments', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('payments', $readAccessor->getName());

        $readAccessor = $this->extractor->getReadInfo(DummyWithGetterSetter::class, 'payments');

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('hasPayments', $readAccessor->getName());
    }

    public function testGetReadAccessorDoesNotPreferTheStaticNamedConstructor()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithStaticConstructorAndAccessor::class, 'zero', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('isZero', $readAccessor->getName());
    }

    public function testGetReadAccessorTriesTheStaticMethodNamedAfterThePropertyLast()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithStaticConstructorAndAccessor::class, 'one', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('one', $readAccessor->getName());
        $this->assertTrue($readAccessor->isStatic());
    }

    public function testGetReadAccessorKeepsAConfiguredStaticAccessorWhenGetterSetterExtractionIsDisabled()
    {
        $extractor = new ReflectionExtractor(null, ['']);
        $readAccessor = $extractor->getReadInfo(DummyWithNonAsciiStaticAccessor::class, 'émail');

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('émail', $readAccessor->getName());
        $this->assertTrue($readAccessor->isStatic());
    }

    public function testGetReadAccessorPrefersThePropertyOverTheStaticMethodNamedAfterIt()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithStaticConstructorAndAccessor::class, 'positive', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_PROPERTY, $readAccessor->getType());
        $this->assertSame('positive', $readAccessor->getName());
    }

    #[DataProvider('selfReturningAccessorProvider')]
    public function testGetReadAccessorDoesNotPreferAMethodReturningTheDeclaringClass(string $class, string $property, string $expectedAccessor)
    {
        $readAccessor = $this->extractor->getReadInfo($class, $property, ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame($expectedAccessor, $readAccessor->getName());
    }

    public static function selfReturningAccessorProvider()
    {
        return [
            'self' => [DummyWithSelfReturningAccessor::class, 'negative', 'isNegative'],
            'static' => [DummyWithSelfReturningAccessor::class, 'positive', 'isPositive'],
            'implemented interface' => [DummyWithSelfReturningAccessor::class, 'halved', 'isHalved'],
            'union member' => [DummyWithSelfReturningAccessor::class, 'incremented', 'isIncremented'],
            'parent' => [ChildDummyWithSelfReturningAccessor::class, 'tripled', 'isTripled'],
            'unrelated class' => [DummyWithSelfReturningAccessor::class, 'truncated', 'truncated'],
        ];
    }

    public function testGetReadAccessorPrefersThePropertyOverTheMethodReturningTheDeclaringClass()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithSelfReturningAccessor::class, 'rounded', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_PROPERTY, $readAccessor->getType());
        $this->assertSame('rounded', $readAccessor->getName());
    }

    public function testGetReadAccessorTriesTheMethodReturningTheDeclaringClassLast()
    {
        $readAccessor = $this->extractor->getReadInfo(DummyWithSelfReturningAccessor::class, 'doubled', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyReadInfo::TYPE_METHOD, $readAccessor->getType());
        $this->assertSame('doubled', $readAccessor->getName());
        $this->assertFalse($readAccessor->isStatic());
    }

    #[DataProvider('writeMutatorProvider')]
    public function testGetWriteMutator($class, $property, $allowConstruct, $found, $type, $name, $addName, $removeName, $visibility, $static)
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $writeMutator = $extractor->getWriteInfo($class, $property, [
            'enable_constructor_extraction' => $allowConstruct,
            'enable_getter_setter_extraction' => true,
        ]);

        if (!$found) {
            $this->assertEquals(PropertyWriteInfo::TYPE_NONE, $writeMutator->getType());

            return;
        }

        $this->assertNotNull($writeMutator);
        $this->assertSame($type, $writeMutator->getType());

        if (PropertyWriteInfo::TYPE_ADDER_AND_REMOVER === $writeMutator->getType()) {
            $this->assertNotNull($writeMutator->getAdderInfo());
            $this->assertSame($addName, $writeMutator->getAdderInfo()->getName());
            $this->assertNotNull($writeMutator->getRemoverInfo());
            $this->assertSame($removeName, $writeMutator->getRemoverInfo()->getName());
        }

        if (PropertyWriteInfo::TYPE_CONSTRUCTOR === $writeMutator->getType()) {
            $this->assertSame($name, $writeMutator->getName());
        }

        if (PropertyWriteInfo::TYPE_PROPERTY === $writeMutator->getType()) {
            $this->assertSame($name, $writeMutator->getName());
            $this->assertSame($visibility, $writeMutator->getVisibility());
            $this->assertSame($static, $writeMutator->isStatic());
        }

        if (PropertyWriteInfo::TYPE_METHOD === $writeMutator->getType()) {
            $this->assertSame($name, $writeMutator->getName());
            $this->assertSame($visibility, $writeMutator->getVisibility());
            $this->assertSame($static, $writeMutator->isStatic());
        }
    }

    public static function writeMutatorProvider(): array
    {
        return [
            [Dummy::class, 'bar', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'bar', null, null, PropertyWriteInfo::VISIBILITY_PRIVATE, false],
            [Dummy::class, 'baz', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'baz', null, null, PropertyWriteInfo::VISIBILITY_PROTECTED, false],
            [Dummy::class, 'bal', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'bal', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Dummy::class, 'parent', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'parent', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Dummy::class, 'staticSetter', false, true, PropertyWriteInfo::TYPE_METHOD, 'staticSetter', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, true],
            [Dummy::class, 'foo', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'foo', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'bar', false, true, PropertyWriteInfo::TYPE_METHOD, 'setBar', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'string', false, false, '', '', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'string', true, true,  PropertyWriteInfo::TYPE_CONSTRUCTOR, 'string', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71Dummy::class, 'baz', false, true, PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, null, 'addBaz', 'removeBaz', PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended::class, 'bar', false, true, PropertyWriteInfo::TYPE_METHOD, 'setBar', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended::class, 'string', false, false, -1, '', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended::class, 'string', true, true, PropertyWriteInfo::TYPE_CONSTRUCTOR, 'string', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended::class, 'baz', false, true, PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, null, 'addBaz', 'removeBaz', PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended2::class, 'bar', false, true, PropertyWriteInfo::TYPE_METHOD, 'setBar', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended2::class, 'string', false, false, '', '', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended2::class, 'string', true, false,  '', '', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [Php71DummyExtended2::class, 'baz', false, true, PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, null, 'addBaz', 'removeBaz', PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [SnakeCaseDummy::class, 'snake_property', false, true, PropertyWriteInfo::TYPE_METHOD, 'setSnakeProperty', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [SnakeCaseDummy::class, 'snake_method', false, true, PropertyWriteInfo::TYPE_METHOD, 'setSnake_method', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [SnakeCaseDummy::class, 'snake_readonly', false, false, PropertyWriteInfo::TYPE_NONE, null, null, null, null, null],
            [DummyWithMagicSet::class, 'protected', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'protected', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
            [DummyWithMagicSet::class, 'private', false, true, PropertyWriteInfo::TYPE_PROPERTY, 'private', null, null, PropertyWriteInfo::VISIBILITY_PUBLIC, false],
        ];
    }

    public function testGetWriteInfoKeepsTheNonPublicPropertyWhenMagicSetIsDisabled()
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $writeMutator = $extractor->getWriteInfo(DummyWithMagicSet::class, 'private', ['enable_magic_methods_extraction' => ReflectionExtractor::DISALLOW_MAGIC_METHODS]);

        $this->assertSame(PropertyWriteInfo::TYPE_PROPERTY, $writeMutator->getType());
        $this->assertSame(PropertyWriteInfo::VISIBILITY_PRIVATE, $writeMutator->getVisibility());
    }

    public function testDisabledAdderAndRemoverReturnsError()
    {
        $writeMutator = $this->extractor->getWriteInfo(Php71Dummy::class, 'baz', [
            'enable_adder_remover_extraction' => false,
        ]);

        self::assertNotNull($writeMutator);
        self::assertSame(PropertyWriteInfo::TYPE_NONE, $writeMutator->getType());
        self::assertSame([\sprintf('The property "baz" in class "%s" can be defined with the methods "addBaz()", "removeBaz()" but the new value must be an array or an instance of \Traversable', Php71Dummy::class)], $writeMutator->getErrors());
    }

    public function testGetWriteMutatorPrefersTheSetterOverTheStaticMethodNamedAfterTheProperty()
    {
        $writeMutator = $this->extractor->getWriteInfo(DummyWithStaticMutator::class, 'quantity', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyWriteInfo::TYPE_METHOD, $writeMutator->getType());
        $this->assertSame('setQuantity', $writeMutator->getName());
    }

    public function testGetWriteMutatorPrefersThePropertyOverTheStaticMethodNamedAfterIt()
    {
        $writeMutator = $this->extractor->getWriteInfo(DummyWithStaticMutator::class, 'value', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyWriteInfo::TYPE_PROPERTY, $writeMutator->getType());
        $this->assertSame('value', $writeMutator->getName());
    }

    public function testGetWriteMutatorTriesTheStaticMethodNamedAfterThePropertyLast()
    {
        $writeMutator = $this->extractor->getWriteInfo(DummyWithStaticMutator::class, 'amount', ['enable_getter_setter_extraction' => true]);

        $this->assertSame(PropertyWriteInfo::TYPE_METHOD, $writeMutator->getType());
        $this->assertSame('amount', $writeMutator->getName());
        $this->assertTrue($writeMutator->isStatic());
    }

    public function testGetWriteInfoReadonlyProperties()
    {
        $writeMutatorConstructor = $this->extractor->getWriteInfo(Php81Dummy::class, 'foo', ['enable_constructor_extraction' => true]);
        $writeMutatorWithoutConstructor = $this->extractor->getWriteInfo(Php81Dummy::class, 'foo', ['enable_constructor_extraction' => false]);

        $this->assertSame(PropertyWriteInfo::TYPE_CONSTRUCTOR, $writeMutatorConstructor->getType());
        $this->assertSame(PropertyWriteInfo::TYPE_NONE, $writeMutatorWithoutConstructor->getType());
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideLegacyExtractConstructorTypes')]
    public function testExtractConstructorTypesLegacy(string $property, ?array $type = null)
    {
        $this->expectUserDeprecationMessage('Since symfony/property-info 7.3: The "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypesFromConstructor()" method is deprecated, use "Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor::getTypeFromConstructor()" instead.');

        $this->assertEquals($type, $this->extractor->getTypesFromConstructor('Symfony\Component\PropertyInfo\Tests\Fixtures\ConstructorDummy', $property));
    }

    public static function provideLegacyExtractConstructorTypes(): array
    {
        return [
            ['timezone', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'DateTimeZone')]],
            ['date', null],
            ['dateObject', null],
            ['dateTime', [new LegacyType(LegacyType::BUILTIN_TYPE_OBJECT, false, 'DateTimeImmutable')]],
            ['ddd', null],
        ];
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibility()
    {
        $this->assertTrue($this->extractor->isReadable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertTrue($this->extractor->isReadable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($this->extractor->isReadable(AsymmetricVisibility::class, 'protectedPrivate'));
        $this->assertFalse($this->extractor->isWritable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertFalse($this->extractor->isWritable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($this->extractor->isWritable(AsymmetricVisibility::class, 'protectedPrivate'));
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibilityAllowPublicOnly()
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC);

        $this->assertTrue($extractor->isReadable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertTrue($extractor->isReadable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'protectedPrivate'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'protectedPrivate'));
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibilityAllowProtectedOnly()
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PROTECTED);

        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertTrue($extractor->isReadable(AsymmetricVisibility::class, 'protectedPrivate'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertTrue($extractor->isWritable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'protectedPrivate'));
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibilityAllowPrivateOnly()
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PRIVATE);

        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertFalse($extractor->isReadable(AsymmetricVisibility::class, 'protectedPrivate'));
        $this->assertTrue($extractor->isWritable(AsymmetricVisibility::class, 'publicPrivate'));
        $this->assertFalse($extractor->isWritable(AsymmetricVisibility::class, 'publicProtected'));
        $this->assertTrue($extractor->isWritable(AsymmetricVisibility::class, 'protectedPrivate'));
    }

    #[RequiresPhp('>=8.4.0')]
    public function testVirtualProperties()
    {
        $this->assertTrue($this->extractor->isReadable(VirtualProperties::class, 'virtualNoSetHook'));
        $this->assertTrue($this->extractor->isReadable(VirtualProperties::class, 'virtualSetHookOnly'));
        $this->assertFalse($this->extractor->isReadable(VirtualProperties::class, 'virtualSetOnly'));
        $this->assertTrue($this->extractor->isReadable(VirtualProperties::class, 'virtualHook'));
        $this->assertFalse($this->extractor->isWritable(VirtualProperties::class, 'virtualNoSetHook'));
        $this->assertTrue($this->extractor->isWritable(VirtualProperties::class, 'virtualSetHookOnly'));
        $this->assertTrue($this->extractor->isWritable(VirtualProperties::class, 'virtualSetOnly'));
        $this->assertTrue($this->extractor->isWritable(VirtualProperties::class, 'virtualHook'));

        $allVisibilitiesExtractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $this->assertFalse($allVisibilitiesExtractor->isReadable(VirtualProperties::class, 'virtualSetOnly'));
        $this->assertFalse($allVisibilitiesExtractor->isWritable(VirtualProperties::class, 'virtualNoSetHook'));
    }

    #[DataProvider('provideAsymmetricVisibilityMutator')]
    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibilityMutator(string $property, string $readVisibility, string $writeVisibility)
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $readMutator = $extractor->getReadInfo(AsymmetricVisibility::class, $property);
        $writeMutator = $extractor->getWriteInfo(AsymmetricVisibility::class, $property, [
            'enable_getter_setter_extraction' => true,
        ]);

        $this->assertSame(PropertyReadInfo::TYPE_PROPERTY, $readMutator->getType());
        $this->assertSame(PropertyWriteInfo::TYPE_PROPERTY, $writeMutator->getType());
        $this->assertSame($readVisibility, $readMutator->getVisibility());
        $this->assertSame($writeVisibility, $writeMutator->getVisibility());
    }

    public static function provideAsymmetricVisibilityMutator(): iterable
    {
        yield ['publicPrivate', PropertyReadInfo::VISIBILITY_PUBLIC, PropertyWriteInfo::VISIBILITY_PRIVATE];
        yield ['publicProtected', PropertyReadInfo::VISIBILITY_PUBLIC, PropertyWriteInfo::VISIBILITY_PROTECTED];
        yield ['protectedPrivate', PropertyReadInfo::VISIBILITY_PROTECTED, PropertyWriteInfo::VISIBILITY_PRIVATE];
    }

    #[DataProvider('provideReadonlyPropertiesMutator')]
    #[RequiresPhp('>=8.4.0')]
    public function testReadonlyPropertiesMutator(string $property, string $type)
    {
        $writeMutator = $this->extractor->getWriteInfo(ReadonlyPublicSet::class, $property, [
            'enable_constructor_extraction' => false,
        ]);

        $this->assertSame($type, $writeMutator->getType());

        if (PropertyWriteInfo::TYPE_PROPERTY === $type) {
            $this->assertSame($property, $writeMutator->getName());
            $this->assertSame(PropertyWriteInfo::VISIBILITY_PUBLIC, $writeMutator->getVisibility());
        }
    }

    public static function provideReadonlyPropertiesMutator(): iterable
    {
        yield ['publicSet', PropertyWriteInfo::TYPE_PROPERTY];
        yield ['public', PropertyWriteInfo::TYPE_NONE];
        yield ['privateSet', PropertyWriteInfo::TYPE_NONE];
        yield ['promotedPublicSet', PropertyWriteInfo::TYPE_PROPERTY];
        yield ['promoted', PropertyWriteInfo::TYPE_NONE];
    }

    #[DataProvider('provideVirtualPropertiesMutator')]
    #[RequiresPhp('>=8.4.0')]
    public function testVirtualPropertiesMutator(string $property, string $readVisibility, string $writeVisibility)
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $readMutator = $extractor->getReadInfo(VirtualProperties::class, $property);
        $writeMutator = $extractor->getWriteInfo(VirtualProperties::class, $property, [
            'enable_getter_setter_extraction' => true,
        ]);

        $this->assertSame(PropertyReadInfo::TYPE_PROPERTY, $readMutator->getType());
        $this->assertSame(PropertyWriteInfo::TYPE_PROPERTY, $writeMutator->getType());
        $this->assertSame($readVisibility, $readMutator->getVisibility());
        $this->assertSame($writeVisibility, $writeMutator->getVisibility());
    }

    public static function provideVirtualPropertiesMutator(): iterable
    {
        yield ['virtualNoSetHook', PropertyReadInfo::VISIBILITY_PUBLIC, PropertyWriteInfo::VISIBILITY_PRIVATE];
        yield ['virtualSetHookOnly', PropertyReadInfo::VISIBILITY_PUBLIC, PropertyWriteInfo::VISIBILITY_PUBLIC];
        yield ['virtualSetOnly', PropertyReadInfo::VISIBILITY_PRIVATE, PropertyWriteInfo::VISIBILITY_PUBLIC];
        yield ['virtualHook', PropertyReadInfo::VISIBILITY_PUBLIC, PropertyWriteInfo::VISIBILITY_PUBLIC];
    }

    #[DataProvider('provideVirtualPropertiesWithMagicGet')]
    #[RequiresPhp('>=8.4.0')]
    public function testVirtualPropertiesWithMagicGet(string $property, string $readVisibility, bool $expectedReadable)
    {
        $readInfo = $this->extractor->getReadInfo(Php84DummyWithMagicGet::class, $property, [
            'enable_magic_methods_extraction' => ReflectionExtractor::ALLOW_MAGIC_GET,
        ]);

        $this->assertSame(PropertyReadInfo::TYPE_PROPERTY, $readInfo->getType());
        $this->assertSame($readVisibility, $readInfo->getVisibility());
        $this->assertSame($expectedReadable, $this->extractor->isReadable(Php84DummyWithMagicGet::class, $property, [
            'enable_magic_methods_extraction' => ReflectionExtractor::ALLOW_MAGIC_GET,
        ]));
    }

    public static function provideVirtualPropertiesWithMagicGet(): iterable
    {
        yield ['virtualSetOnly', PropertyReadInfo::VISIBILITY_PRIVATE, false];
        yield ['privateVirtualSetOnly', PropertyReadInfo::VISIBILITY_PUBLIC, true];
    }

    #[DataProvider('provideAsymmetricVisibilityAndVirtualPropertiesWithMagicSet')]
    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibilityAndVirtualPropertiesWithMagicSet(string $property, string $writeVisibility)
    {
        $extractor = new ReflectionExtractor(null, null, null, true, ReflectionExtractor::ALLOW_PUBLIC | ReflectionExtractor::ALLOW_PROTECTED | ReflectionExtractor::ALLOW_PRIVATE);
        $writeMutator = $extractor->getWriteInfo(Php84DummyWithMagicSet::class, $property);

        $this->assertSame(PropertyWriteInfo::TYPE_PROPERTY, $writeMutator->getType());
        $this->assertSame($writeVisibility, $writeMutator->getVisibility());
    }

    public static function provideAsymmetricVisibilityAndVirtualPropertiesWithMagicSet(): iterable
    {
        yield ['publicPrivate', PropertyWriteInfo::VISIBILITY_PRIVATE];
        yield ['publicProtected', PropertyWriteInfo::VISIBILITY_PROTECTED];
        yield ['protectedPrivate', PropertyWriteInfo::VISIBILITY_PUBLIC];
        yield ['virtualNoSetHook', PropertyWriteInfo::VISIBILITY_PRIVATE];
    }

    #[DataProvider('typesProvider')]
    public function testExtractors(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(Dummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function typesProvider(): iterable
    {
        yield ['a', null];
        yield ['b', Type::nullable(Type::object(ParentDummy::class))];
        yield ['e', null];
        yield ['f', Type::list(Type::object(\DateTimeImmutable::class))];
        yield ['donotexist', null];
        yield ['staticGetter', null];
        yield ['staticSetter', null];
        yield ['self', Type::object(Dummy::class)];
        yield ['realParent', Type::object(ParentDummy::class)];
        yield ['date', Type::object(\DateTimeImmutable::class)];
        yield ['dates', Type::list(Type::object(\DateTimeImmutable::class))];
    }

    #[DataProvider('php7TypesProvider')]
    public function testExtractPhp7Type(string $class, string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType($class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function php7TypesProvider(): iterable
    {
        yield [Php7Dummy::class, 'foo', Type::array()];
        yield [Php7Dummy::class, 'bar', Type::int()];
        yield [Php7Dummy::class, 'baz', Type::list(Type::string())];
        yield [Php7Dummy::class, 'buz', Type::object(Php7Dummy::class)];
        yield [Php7Dummy::class, 'biz', Type::object(Php7ParentDummy::class)];
        yield [Php7Dummy::class, 'donotexist', null];
        yield [Php7ParentDummy::class, 'parent', Type::object(\stdClass::class)];
    }

    #[DataProvider('php71TypesProvider')]
    public function testExtractPhp71Type(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(Php71Dummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function php71TypesProvider(): iterable
    {
        yield ['foo', Type::nullable(Type::array())];
        yield ['buz', Type::void()];
        yield ['bar', Type::nullable(Type::int())];
        yield ['baz', Type::list(Type::string())];
        yield ['donotexist', null];
    }

    #[DataProvider('php80TypesProvider')]
    public function testExtractPhp80Type(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(Php80Dummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function php80TypesProvider(): iterable
    {
        yield ['foo', Type::nullable(Type::array())];
        yield ['bar', Type::nullable(Type::int())];
        yield ['timeout', Type::union(Type::int(), Type::float())];

        // BC layer for type-info < 7.2
        if (!class_exists(NullableType::class)) {
            yield ['optional', Type::union(Type::nullable(Type::int()), Type::nullable(Type::float()))];
        } else {
            yield ['optional', Type::nullable(Type::union(Type::float(), Type::int()))];
        }

        yield ['string', Type::union(Type::string(), Type::object(\Stringable::class))];
        yield ['payload', Type::mixed()];
        yield ['data', Type::mixed()];
        yield ['mixedProperty', Type::mixed()];
    }

    #[DataProvider('php81TypesProvider')]
    public function testExtractPhp81Type(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(Php81Dummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function php81TypesProvider(): iterable
    {
        yield ['nothing', Type::never()];
        yield ['collection', Type::intersection(Type::object(\Traversable::class), Type::object(\Countable::class))];
    }

    #[DataProvider('php82TypesProvider')]
    public function testExtractPhp82Type(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(Php82Dummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function php82TypesProvider(): iterable
    {
        yield ['nil', Type::null()];
        yield ['false', Type::false()];
        yield ['true', Type::true()];
        yield ['someCollection', Type::union(Type::intersection(Type::object(\Traversable::class), Type::object(\Countable::class)), Type::null())];
    }

    #[DataProvider('defaultValueProvider')]
    public function testExtractWithDefaultValue(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(DefaultValue::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function defaultValueProvider(): iterable
    {
        yield ['defaultInt', Type::int()];
        yield ['defaultFloat', Type::float()];
        yield ['defaultString', Type::string()];
        yield ['defaultArray', Type::array()];
        yield ['defaultNull', null];
    }

    #[DataProvider('constructorTypesProvider')]
    public function testExtractTypeConstructor(string $class, string $property, ?Type $type)
    {
        /* Check that constructor extractions works by default, and if passed in via context.
           Check that null is returned if constructor extraction is disabled */
        $this->assertEquals($type, $this->extractor->getType($class, $property));
        $this->assertEquals($type, $this->extractor->getType($class, $property, ['enable_constructor_extraction' => true]));
        $this->assertNull($this->extractor->getType($class, $property, ['enable_constructor_extraction' => false]));
    }

    /**
     * @return iterable<array{0: class-string, 1: string, 1: ?Type}>
     */
    public static function constructorTypesProvider(): iterable
    {
        // php71 dummy has following constructor: __construct(string $string, int $intPrivate)
        yield [Php71Dummy::class, 'string', Type::string()];

        // Php71DummyExtended2 adds int $intWithAccessor
        yield [Php71DummyExtended2::class, 'intWithAccessor', Type::int()];

        yield [Php71Dummy::class, 'intPrivate', Type::int()];
        yield [Php71DummyExtended2::class, 'intPrivate', Type::int()];
        yield [DefaultValue::class, 'foo', null];
    }

    public function testTypedProperties()
    {
        $this->assertEquals(Type::object(Dummy::class), $this->extractor->getType(Php74Dummy::class, 'dummy'));
        $this->assertEquals(Type::nullable(Type::bool()), $this->extractor->getType(Php74Dummy::class, 'nullableBoolProp'));
        $this->assertEquals(Type::list(Type::string()), $this->extractor->getType(Php74Dummy::class, 'stringCollection'));
        $this->assertEquals(Type::nullable(Type::int()), $this->extractor->getType(Php74Dummy::class, 'nullableWithDefault'));
        $this->assertEquals(Type::array(), $this->extractor->getType(Php74Dummy::class, 'collection'));
        $this->assertEquals(Type::nullable(Type::list(Type::object(Dummy::class))), $this->extractor->getType(Php74Dummy::class, 'nullableTypedCollection'));
    }

    #[DataProvider('extractConstructorTypesProvider')]
    public function testExtractConstructorType(string $property, ?Type $type)
    {
        $this->assertEquals($type, $this->extractor->getTypeFromConstructor(ConstructorDummy::class, $property));
    }

    /**
     * @return iterable<array{0: string, 1: ?Type}>
     */
    public static function extractConstructorTypesProvider(): iterable
    {
        yield ['timezone', Type::object(\DateTimeZone::class)];
        yield ['date', null];
        yield ['dateObject', null];
        yield ['dateTime', Type::object(\DateTimeImmutable::class)];
        yield ['ddd', null];
    }

    #[DataProvider('camelizeProvider')]
    public function testCamelize(string $input, string $expected)
    {
        $reflection = new \ReflectionClass($this->extractor);
        $method = $reflection->getMethod('camelize');

        $this->assertSame($expected, $method->invoke($this->extractor, $input));
    }

    public static function camelizeProvider(): iterable
    {
        yield 'single underscore' => ['_', '_'];
        yield 'double underscore' => ['__', '__'];
        yield 'triple underscore' => ['___', '___'];

        yield 'snake case' => ['foo_bar', 'FooBar'];
        yield 'double snake case' => ['foo__bar', 'FooBar'];
        yield 'leading underscore' => ['_foo', 'Foo'];
        yield 'trailing underscore' => ['foo_', 'Foo'];
        yield 'leading and trailing' => ['_foo_bar_', 'FooBar'];
        yield 'empty string' => ['', ''];
        yield 'no underscore' => ['fooBar', 'FooBar'];
        yield 'pascal case' => ['FooBar', 'FooBar'];
    }

    public function testSkipVoidNeverReturnTypeAccessors()
    {
        $this->assertFalse($this->extractor->isReadable(VoidNeverReturnTypeDummy::class, 'voidProperty'));
        $this->assertFalse($this->extractor->isReadable(VoidNeverReturnTypeDummy::class, 'neverProperty'));
        $this->assertTrue($this->extractor->isReadable(VoidNeverReturnTypeDummy::class, 'normalProperty'));
        $this->assertNull($this->extractor->getReadInfo(VoidNeverReturnTypeDummy::class, 'voidProperty'));
        $this->assertNull($this->extractor->getReadInfo(VoidNeverReturnTypeDummy::class, 'neverProperty'));
    }

    public function testHasserDoesNotOverridePropertyType()
    {
        $this->assertEquals(Type::nullable(Type::string()), $this->extractor->getType(DummyWithHasser::class, 'url'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testHasserDoesNotOverridePropertyTypeLegacy()
    {
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_STRING, true)], $this->extractor->getTypes(DummyWithHasser::class, 'url'));
    }

    public function testIsserUsedForBoolPropertyWithoutOtherTypeSource()
    {
        $this->assertEquals(Type::bool(), $this->extractor->getType(DummyWithHasser::class, 'enabled'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testIsserUsedForBoolPropertyWithoutOtherTypeSourceLegacy()
    {
        $this->assertEquals([new LegacyType(LegacyType::BUILTIN_TYPE_BOOL)], $this->extractor->getTypes(DummyWithHasser::class, 'enabled'));
    }

    public function testAccessorWithoutProperty()
    {
        $this->assertEquals(Type::bool(), $this->extractor->getType(DummyWithAccessorWithoutProperty::class, 'url'));
        $this->assertEquals(Type::bool(), $this->extractor->getType(DummyWithAccessorWithoutProperty::class, 'view'));
        $this->assertEquals(Type::bool(), $this->extractor->getType(DummyWithAccessorWithoutProperty::class, 'active'));
        $this->assertEquals(Type::bool(), $this->extractor->getType(DummyWithAccessorWithoutProperty::class, 'fromConstructor'));
    }

    public function testTypeAndWriteInfoUseTheSameMutator()
    {
        $setFirstExtractor = new ReflectionExtractor(['set', 'with']);

        $this->assertEquals(Type::object(\stdClass::class), $setFirstExtractor->getType(MutatorPrefixesDummy::class, 'prop'));
        $this->assertSame('setProp', $setFirstExtractor->getWriteInfo(MutatorPrefixesDummy::class, 'prop')->getName());

        $withFirstExtractor = new ReflectionExtractor(['with', 'set']);

        $this->assertEquals(Type::string(), $withFirstExtractor->getType(MutatorPrefixesDummy::class, 'prop'));
        $this->assertSame('withProp', $withFirstExtractor->getWriteInfo(MutatorPrefixesDummy::class, 'prop')->getName());
    }

    public function testSingularPropertyTypeComesFromTheAdder()
    {
        $this->assertEquals(Type::list(Type::object(\DateTime::class)), $this->extractor->getType(MutatorPrefixesDummy::class, 'item'));
        $this->assertSame('addItem', $this->extractor->getWriteInfo(MutatorPrefixesDummy::class, 'item')->getAdderInfo()->getName());
    }

    #[DataProvider('provideLoneAdderTypes')]
    public function testLoneAdderDoesNotTurnTheTypeIntoAListWhenTheWriteTargetCannotHoldOne(string $property, Type $type)
    {
        $this->assertEquals($type, $this->extractor->getType(LoneAdderDummy::class, $property));
    }

    public static function provideLoneAdderTypes(): iterable
    {
        yield 'scalar setter' => ['points', Type::int()];
        yield 'object setter and remover' => ['parents', Type::nullable(Type::object(Dummy::class))];
        yield 'adder and remover with a plural name' => ['coins', Type::int()];
        yield 'scalar setter and constructor argument' => ['stocks', Type::int()];
        yield 'public property' => ['credits', Type::int()];
        yield 'array setter' => ['items', Type::list(Type::object(Dummy::class))];
        yield 'traversable setter' => ['children', Type::list(Type::object(Dummy::class))];
        yield 'untyped setter' => ['values', Type::list(Type::int())];
        yield 'union setter' => ['tags', Type::list(Type::string())];
        yield 'variadic setter' => ['dummies', Type::list(Type::object(Dummy::class))];
        yield 'public array property' => ['labels', Type::list(Type::string())];
        yield 'magic setter' => ['photos', Type::list(Type::string())];
        yield 'adder and remover' => ['votes', Type::list(Type::int())];
    }

    public function testGetWriteInfoPrefersTheSetterForASingularPropertyNextToItsPluralProperty()
    {
        $writeInfo = $this->extractor->getWriteInfo(DummyWithSingularAndPlural::class, 'network');

        $this->assertSame(PropertyWriteInfo::TYPE_METHOD, $writeInfo->getType());
        $this->assertSame('setNetwork', $writeInfo->getName());
    }

    public function testGetWriteInfoKeepsTheAdderAndRemoverForThePluralProperty()
    {
        $writeInfo = $this->extractor->getWriteInfo(DummyWithSingularAndPlural::class, 'networks');

        $this->assertSame(PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, $writeInfo->getType());
        $this->assertSame('addNetwork', $writeInfo->getAdderInfo()->getName());
        $this->assertSame('removeNetwork', $writeInfo->getRemoverInfo()->getName());
    }

    public function testGetWriteInfoKeepsTheAdderAndRemoverWhenASingularPropertyHasNoSetter()
    {
        $writeInfo = $this->extractor->getWriteInfo(DummyWithSingularAndPlural::class, 'tag');

        $this->assertSame(PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, $writeInfo->getType());
        $this->assertSame('addTag', $writeInfo->getAdderInfo()->getName());
        $this->assertSame('removeTag', $writeInfo->getRemoverInfo()->getName());
    }

    public function testGetWriteInfoKeepsTheAdderAndRemoverWhenTheSingularAndPluralAreTheSame()
    {
        $writeInfo = $this->extractor->getWriteInfo(DummyWithSingularAndPlural::class, 'aircraft');

        $this->assertSame(PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, $writeInfo->getType());
        $this->assertSame('addAircraft', $writeInfo->getAdderInfo()->getName());
        $this->assertSame('removeAircraft', $writeInfo->getRemoverInfo()->getName());
    }

    public function testGetWriteInfoKeepsTheAdderAndRemoverWhenNoDistinctPluralPropertyExists()
    {
        $writeInfo = $this->extractor->getWriteInfo(DummyWithSingularAndPlural::class, 'staff');

        $this->assertSame(PropertyWriteInfo::TYPE_ADDER_AND_REMOVER, $writeInfo->getType());
        $this->assertSame('addStaff', $writeInfo->getAdderInfo()->getName());
        $this->assertSame('removeStaff', $writeInfo->getRemoverInfo()->getName());
    }
}
