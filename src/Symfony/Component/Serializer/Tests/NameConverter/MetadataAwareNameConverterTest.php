<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\NameConverter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Dummy;
use Symfony\Component\Serializer\Tests\Fixtures\OtherSerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\ScalarDummy;

/**
 * @author Fabien Bourigault <bourigaultfabien@gmail.com>
 */
final class MetadataAwareNameConverterTest extends TestCase
{
    public function testInterface()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
        $this->assertInstanceOf(NameConverterInterface::class, $nameConverter);
    }

    #[DataProvider('attributeProvider')]
    public function testNormalize(string|int $propertyName, string|int $expected)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals($expected, $nameConverter->normalize($propertyName, SerializedNameDummy::class));
    }

    #[DataProvider('fallbackAttributeProvider')]
    public function testNormalizeWithFallback(string|int $propertyName, string|int $expected)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $fallback = $this->createStub(NameConverterInterface::class);
        $fallback
            ->method('normalize')
            ->willReturnCallback(static fn ($propertyName) => strtoupper($propertyName))
        ;

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory, $fallback);

        $this->assertEquals($expected, $nameConverter->normalize($propertyName, SerializedNameDummy::class));
    }

    public function testNormalizeCallsTheFallbackEachTime()
    {
        $fallback = $this->createStub(NameConverterInterface::class);
        $fallback
            ->method('normalize')
            ->willReturnCallback(static fn ($propertyName, $class, $format) => $propertyName.'_'.$format)
        ;

        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), $fallback);

        $this->assertSame('baz', $nameConverter->normalize('foo', SerializedNameDummy::class, 'json'));
        $this->assertSame('baz', $nameConverter->normalize('foo', SerializedNameDummy::class, 'xml'));
        $this->assertSame('quux_json', $nameConverter->normalize('quux', SerializedNameDummy::class, 'json'));
        $this->assertSame('quux_xml', $nameConverter->normalize('quux', SerializedNameDummy::class, 'xml'));
    }

    #[DataProvider('attributeProvider')]
    public function testDenormalize(string|int $expected, string|int $propertyName)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals($expected, $nameConverter->denormalize($propertyName, SerializedNameDummy::class));
    }

    #[DataProvider('fallbackAttributeProvider')]
    public function testDenormalizeWithFallback(string|int $expected, string|int $propertyName)
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $fallback = $this->createStub(NameConverterInterface::class);
        $fallback
            ->method('denormalize')
            ->willReturnCallback(static fn ($propertyName) => strtolower($propertyName))
        ;

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory, $fallback);

        $this->assertEquals($expected, $nameConverter->denormalize($propertyName, SerializedNameDummy::class));
    }

    public static function attributeProvider(): array
    {
        return [
            ['foo', 'baz'],
            ['bar', 'qux'],
            ['quux', 'quux'],
            ['duux', 'duxi'],
            [0, 0],
        ];
    }

    public static function fallbackAttributeProvider(): array
    {
        return [
            ['foo', 'baz'],
            ['bar', 'qux'],
            ['quux', 'QUUX'],
            ['duux', 'duxi'],
            [0, 0],
        ];
    }

    #[DataProvider('attributeAndContextProvider')]
    public function testNormalizeWithGroups(string $propertyName, string $expected, array $context = [])
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals($expected, $nameConverter->normalize($propertyName, OtherSerializedNameDummy::class, null, $context));
    }

    #[DataProvider('fallbackAttributeAndContextProvider')]
    public function testNormalizeWithGroupsAndFallback(string $propertyName, string $expected, array $context = [])
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $fallback = $this->createStub(NameConverterInterface::class);
        $fallback
            ->method('normalize')
            ->willReturnCallback(static fn ($propertyName) => strtoupper($propertyName))
        ;

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory, $fallback);

        $this->assertSame($expected, $nameConverter->normalize($propertyName, OtherSerializedNameDummy::class, null, $context));
    }

    #[DataProvider('attributeAndContextProvider')]
    public function testDenormalizeWithGroups(string $expected, string $propertyName, array $context = [])
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals($expected, $nameConverter->denormalize($propertyName, OtherSerializedNameDummy::class, null, $context));
    }

    public function testCachedNamesWithoutGroupsAreScopedToTheClass()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('baz', $nameConverter->normalize('foo', SerializedNameDummy::class));
        $this->assertSame('foo', $nameConverter->normalize('foo', Dummy::class));
        $this->assertSame('foo', $nameConverter->denormalize('baz', SerializedNameDummy::class));
        $this->assertSame('baz', $nameConverter->denormalize('baz', Dummy::class));
    }

    public function testCachedNamesWithAndWithoutGroups()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('duxi', $nameConverter->normalize('duux', OtherSerializedNameDummy::class));
        $this->assertSame('duxa', $nameConverter->normalize('duux', OtherSerializedNameDummy::class, null, ['groups' => ['a']]));
        $this->assertSame('duxi', $nameConverter->normalize('duux', OtherSerializedNameDummy::class, null, ['groups' => []]));

        $this->assertSame('duux', $nameConverter->denormalize('duxa', OtherSerializedNameDummy::class, null, ['groups' => ['a']]));
        $this->assertSame('duxa', $nameConverter->denormalize('duxa', OtherSerializedNameDummy::class));
        $this->assertSame('duux', $nameConverter->denormalize('duxi', OtherSerializedNameDummy::class, null, ['groups' => []]));
    }

    public function testDenormalizeWithAndWithoutDefaultGroups()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('renamedNoGroup', $nameConverter->denormalize('renamedNoGroup', OtherSerializedNameDummy::class, null, ['groups' => ['Default']]));
        $this->assertSame('noGroup', $nameConverter->denormalize('renamedNoGroup', OtherSerializedNameDummy::class, null, ['groups' => ['Default'], 'enable_default_groups' => true]));
    }

    #[DataProvider('denormalizeFallbackAttributeAndContextProvider')]
    public function testDenormalizeWithGroupsAndFallback(string $expected, string $propertyName, array $context = [])
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $fallback = $this->createStub(NameConverterInterface::class);
        $fallback
            ->method('denormalize')
            ->willReturnCallback(static fn ($propertyName) => strtolower($propertyName))
        ;

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory, $fallback);

        $this->assertSame($expected, $nameConverter->denormalize($propertyName, OtherSerializedNameDummy::class, null, $context));
    }

    public static function attributeAndContextProvider(): array
    {
        return [
            ['buz', 'buz', ['groups' => ['a']]],
            ['buzForExport', 'buz', ['groups' => ['b']]],
            ['buz', 'buz', ['groups' => 'a']],
            ['buzForExport', 'buz', ['groups' => 'b']],
            ['buz', 'buz', ['groups' => ['c']]],
            ['buz', 'buz', []],
            ['buzForExport', 'buz', ['groups' => ['*']]],
            ['duux', 'duxi', ['groups' => ['*']]],
            ['duux', 'duxa', ['groups' => ['a']]],
            ['puux', 'puux', []],
            ['puux', 'puux', ['groups' => ['*']]],
            ['puux', 'puxi', ['groups' => ['i']]],
            ['puux', 'puxa', ['groups' => ['a']]],
            ['puux', 'puux', ['groups' => ['z']]],
        ];
    }

    public static function fallbackAttributeAndContextProvider(): array
    {
        return [
            ['buz', 'BUZ', ['groups' => ['a']]],
            ['buzForExport', 'buz', ['groups' => ['b']]],
            ['buz', 'BUZ', ['groups' => 'a']],
            ['buzForExport', 'buz', ['groups' => 'b']],
            ['buz', 'BUZ', ['groups' => ['c']]],
            ['buz', 'BUZ', []],
            ['buzForExport', 'buz', ['groups' => ['*']]],
            ['duux', 'duxi', ['groups' => ['*']]],
            ['duux', 'duxa', ['groups' => ['a']]],
            ['puux', 'PUUX', []],
            ['puux', 'PUUX', ['groups' => ['*']]],
            ['puux', 'puxi', ['groups' => ['i']]],
            ['puux', 'puxa', ['groups' => ['a']]],
            ['puux', 'PUUX', ['groups' => ['z']]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => [], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['*'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['noGroupRenamedInClassGroup', 'NOGROUPRENAMEDINCLASSGROUP', ['groups' => ['custom'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroupRenamedInClassGroup', 'renamedInClassGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroupRenamedInClassGroup', 'renamedInClassGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
        ];
    }

    public static function denormalizeFallbackAttributeAndContextProvider(): array
    {
        return [
            ['buz', 'BUZ', ['groups' => ['a']]],
            ['buzForExport', 'buz', ['groups' => ['b']]],
            ['buz', 'BUZ', ['groups' => 'a']],
            ['buzForExport', 'buz', ['groups' => 'b']],
            ['buz', 'BUZ', ['groups' => ['c']]],
            ['buz', 'BUZ', []],
            ['buzForExport', 'buz', ['groups' => ['*']]],
            ['duux', 'duxi', ['groups' => ['*']]],
            ['duux', 'duxa', ['groups' => ['a']]],
            ['puux', 'PUUX', []],
            ['puux', 'PUUX', ['groups' => ['*']]],
            ['puux', 'puxi', ['groups' => ['i']]],
            ['puux', 'puxa', ['groups' => ['a']]],
            ['puux', 'PUUX', ['groups' => ['z']]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['customgroup', 'customGroup', ['groups' => [], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => [], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['*'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['*'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],
            ['customgroup', 'customGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],
            ['customgroup', 'customGroup', ['groups' => ['OtherSerializedNameDummy'], 'enable_default_groups' => true]],

            ['defaultgroup', 'defaultGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['classgroup', 'classGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['nogroup', 'noGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],
            ['renamedinclassgroup', 'renamedInClassGroup', ['groups' => ['custom'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroupRenamedInClassGroup', 'renamedInClassGroup', ['groups' => ['Default', 'custom'], 'enable_default_groups' => true]],
            ['noGroupRenamedInClassGroup', 'renamedInClassGroup', ['groups' => ['Default'], 'enable_default_groups' => true]],

            ['defaultGroup', 'renamedDefaultGroup', ['groups' => ['OtherSerializedNameDummy', 'custom'], 'enable_default_groups' => true]],
            ['classGroup', 'renamedClassGroup', ['groups' => ['OtherSerializedNameDummy', 'custom'], 'enable_default_groups' => true]],
            ['noGroup', 'renamedNoGroup', ['groups' => ['OtherSerializedNameDummy', 'custom'], 'enable_default_groups' => true]],
            ['customGroup', 'renamedCustomGroup', ['groups' => ['OtherSerializedNameDummy', 'custom'], 'enable_default_groups' => true]],
        ];
    }

    public function testDenormalizeSerializedNameOfGroupedAttributeWithoutContextGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertSame('quux', $nameConverter->normalize('qux', OtherSerializedNameDummy::class));
        $this->assertSame('qux', $nameConverter->denormalize('quux', OtherSerializedNameDummy::class));
    }

    public function testDenormalizeWithGroupsAndFalseCacheKey()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('buz', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['a'], 'cache_key' => false]));
        $this->assertSame('buzForExport', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['b'], 'cache_key' => false]));
    }

    public function testNormalizeWithGroupsAndFalseCacheKey()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('puxi', $nameConverter->normalize('puux', OtherSerializedNameDummy::class, null, ['groups' => ['i'], 'cache_key' => false]));
        $this->assertSame('puxa', $nameConverter->normalize('puux', OtherSerializedNameDummy::class, null, ['groups' => ['a'], 'cache_key' => false]));
    }

    public function testDenormalizeWithCacheContext()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals('buz', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['a']]));
        $this->assertEquals('buzForExport', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['b']]));
        $this->assertEquals('buz', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class));
    }

    public function testDenormalizeUngroupedSerializedNameWithStarGroup()
    {
        // BC: with the default-groups flag OFF, a property carrying SerializedName
        // but no #[Groups] must NOT be resolved when groups=['*']. Pre-feature, the
        // condition `$contextGroups && !$metadataGroups` skipped it; the rewrite
        // must preserve that.
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals('renamedNoGroup', $nameConverter->denormalize('renamedNoGroup', OtherSerializedNameDummy::class, null, ['groups' => ['*']]));
    }

    public function testDenormalizeWithNestedPathAndName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "foo" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndName".');
        $nameConverter->denormalize('five', NestedPathAndName::class);
    }

    public function testDenormalizeWithNestedPathAndNameSameGroup()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "bar" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndNameSameGroup".');
        $nameConverter->denormalize('eight', NestedPathAndNameSameGroup::class, null, ['groups' => 'a']);
    }

    public function testDenormalizeWithNestedPathAndNameDifferentGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->assertSame('baz', $nameConverter->denormalize('eleven', NestedPathAndNameDifferentGroups::class, null, ['groups' => 'a']));
    }

    public function testNormalizeWithNestedPathAndName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "foo" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndName".');
        $nameConverter->normalize('foo', NestedPathAndName::class);
    }

    public function testNormalizeWithNestedPathAndNameSameGroup()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "bar" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndNameSameGroup".');
        $nameConverter->normalize('bar', NestedPathAndNameSameGroup::class, null, ['groups' => 'a']);
    }

    public function testNormalizeWithNestedPathAndNameDifferentGroups()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->assertSame('eleven', $nameConverter->normalize('baz', NestedPathAndNameDifferentGroups::class, null, ['groups' => 'a']));
    }

    public function testNormalizeCacheSizeLimit()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), null, __METHOD__);

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('unknown'.$i, $nameConverter->normalize('unknown'.$i, OtherSerializedNameDummy::class));
        }
        $this->assertSame('quux', $nameConverter->normalize('qux', OtherSerializedNameDummy::class));

        $normalizeCache = (new \ReflectionProperty(MetadataAwareNameConverter::class, 'normalizeCache'))->getValue($nameConverter);
        $sharedNormalizeCache = (new \ReflectionProperty(MetadataAwareNameConverter::class, 'sharedNormalizeCache'))->getValue()[__METHOD__];

        foreach ([$normalizeCache, $sharedNormalizeCache] as $cache) {
            $this->assertCount(1, $cache);
            $this->assertLessThanOrEqual(1001, \count(current($cache)));
        }
    }

    public function testNormalizeAndDenormalizeAfterAConverterWithoutMapping()
    {
        $attributes = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
        $yaml = new MetadataAwareNameConverter(new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/serialized-name-mapping.yml')));

        $this->assertSame('foo', $attributes->normalize('foo', Dummy::class));
        $this->assertSame('yaml_foo', $attributes->denormalize('yaml_foo', Dummy::class));

        $this->assertSame('yaml_foo', $yaml->normalize('foo', Dummy::class));
        $this->assertSame('foo', $yaml->denormalize('yaml_foo', Dummy::class));
    }

    public function testNormalizeAndDenormalizeAfterAConverterWithMapping()
    {
        $yaml = new MetadataAwareNameConverter(new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/serialized-name-mapping.yml')));
        $attributes = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('yaml_foo', $yaml->normalize('foo', ScalarDummy::class));
        $this->assertSame('foo', $yaml->denormalize('yaml_foo', ScalarDummy::class));

        $this->assertSame('foo', $attributes->normalize('foo', ScalarDummy::class));
        $this->assertSame('yaml_foo', $attributes->denormalize('yaml_foo', ScalarDummy::class));
    }

    public function testConvertersCreatedWithTheSameSharedCacheKeyShareTheNamesTheyResolve()
    {
        $nameConverter = new MetadataAwareNameConverter($this->createYamlMetadataFactory(), null, __METHOD__);
        $nameConverter->normalize('foo', ScalarDummy::class);
        $nameConverter->denormalize('yaml_foo', ScalarDummy::class);

        $metadataFactory = $this->createMock(ClassMetadataFactoryInterface::class);
        $metadataFactory->expects($this->never())->method('hasMetadataFor');
        $nameConverter = new MetadataAwareNameConverter($metadataFactory, null, __METHOD__);

        $this->assertSame('yaml_foo', $nameConverter->normalize('foo', ScalarDummy::class));
        $this->assertSame('foo', $nameConverter->denormalize('yaml_foo', ScalarDummy::class));
    }

    public function testConvertersCreatedWithDifferentSharedCacheKeysDoNotShare()
    {
        (new MetadataAwareNameConverter($this->createYamlMetadataFactory(), null, __METHOD__.'1'))->normalize('foo', ScalarDummy::class);

        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), null, __METHOD__.'2');

        $this->assertSame('foo', $nameConverter->normalize('foo', ScalarDummy::class));
        $this->assertSame('yaml_foo', $nameConverter->denormalize('yaml_foo', ScalarDummy::class));
    }

    public function testConvertersCreatedWithoutSharedCacheKeyDoNotShare()
    {
        (new MetadataAwareNameConverter($this->createYamlMetadataFactory()))->normalize('foo', ScalarDummy::class);

        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        $this->assertSame('foo', $nameConverter->normalize('foo', ScalarDummy::class));
        $this->assertSame('yaml_foo', $nameConverter->denormalize('yaml_foo', ScalarDummy::class));
    }

    public function testCloningAConverterCreatedWithASharedCacheKey()
    {
        $nameConverter = new MetadataAwareNameConverter($this->createYamlMetadataFactory(), null, __METHOD__);
        $nameConverter->normalize('foo', ScalarDummy::class);
        $clone = clone $nameConverter;

        $this->assertSame('yaml_foo', $clone->normalize('foo', ScalarDummy::class));
        $this->assertSame('foo', $clone->denormalize('yaml_foo', ScalarDummy::class));
        $this->assertSame('yaml_foo', $nameConverter->normalize('foo', ScalarDummy::class));
        $this->assertSame('foo', $nameConverter->denormalize('yaml_foo', ScalarDummy::class));
    }

    public function testDenormalizeDoesNotCacheUnknownNames()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/serialized-name-mapping.yml')));

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('unknown'.$i, $nameConverter->denormalize('unknown'.$i, Dummy::class));
        }
        $this->assertSame('foo', $nameConverter->denormalize('yaml_foo', Dummy::class));
        $this->assertSame('foo', $nameConverter->denormalize('yaml_foo', Dummy::class));

        $denormalizeCache = \Closure::bind(fn () => $this->denormalizeCache, $nameConverter, MetadataAwareNameConverter::class)();

        $this->assertSame(1, array_sum(\array_map('count', $denormalizeCache)));
    }

    public function testNormalizeDoesNotCacheStdClassProperties()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/serialized-name-mapping.yml')));

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('property'.$i, $nameConverter->normalize('property'.$i, \stdClass::class));
        }

        $normalizeCache = \Closure::bind(fn () => $this->normalizeCache, $nameConverter, MetadataAwareNameConverter::class)();

        $this->assertSame([], $normalizeCache);
    }

    public function testNormalizeDoesNotCacheLongNames()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), new CamelCaseToSnakeCaseNameConverter(), __METHOD__);
        $name = str_repeat('a', 100000);

        $this->assertSame($name.'_foo', $nameConverter->normalize($name.'Foo', OtherSerializedNameDummy::class));

        [$normalizeCache, $sharedNormalizeCache] = \Closure::bind(fn () => [$this->normalizeCache, self::$sharedNormalizeCache], $nameConverter, MetadataAwareNameConverter::class)();

        $this->assertSame([], $normalizeCache);
        $this->assertArrayNotHasKey(__METHOD__, $sharedNormalizeCache);
    }

    #[TestWith([null])]
    #[TestWith(['many_groups'])]
    public function testCachesSizeLimitWithManyGroups(?string $sharedCacheKey)
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), null, $sharedCacheKey);

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('duxa', $nameConverter->normalize('duux', OtherSerializedNameDummy::class, null, ['groups' => ['a', 'group'.$i]]));
            $this->assertSame('duux', $nameConverter->denormalize('duxa', OtherSerializedNameDummy::class, null, ['groups' => ['a', 'group'.$i]]));
        }

        $caches = \Closure::bind(fn () => [
            $this->normalizeCache,
            $this->denormalizeCache,
            $this->attributesMetadataCache,
            self::$sharedNormalizeCache[$sharedCacheKey ?? ''] ?? [],
            self::$sharedAttributesMetadataCache[$sharedCacheKey ?? ''] ?? [],
        ], $nameConverter, MetadataAwareNameConverter::class)();

        foreach ($caches as $cache) {
            $this->assertLessThanOrEqual(1001, \count($cache));
        }
    }

    private function createYamlMetadataFactory(): ClassMetadataFactory
    {
        return new ClassMetadataFactory(new YamlFileLoader(__DIR__.'/../Fixtures/serialized-name-mapping.yml'));
    }
}

class NestedPathAndName
{
    #[SerializedName('five'), SerializedPath('[one][two][three]')]
    public $foo;
}

class NestedPathAndNameSameGroup
{
    #[Groups(['a']), SerializedName('eight', 'a'), SerializedPath('[four][five][six]', 'a')]
    public $bar;
}

class NestedPathAndNameDifferentGroups
{
    #[Groups(['a', 'b']), SerializedName('eleven', 'a'), SerializedPath('[seven][eight][nine]', 'b')]
    public $baz;
}
