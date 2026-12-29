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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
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
            [0, 0],
        ];
    }

    public static function fallbackAttributeProvider(): array
    {
        return [
            ['foo', 'baz'],
            ['bar', 'qux'],
            ['quux', 'QUUX'],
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

    #[DataProvider('attributeAndContextProvider')]
    public function testDenormalizeWithGroups(string $expected, string $propertyName, array $context = [])
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals($expected, $nameConverter->denormalize($propertyName, OtherSerializedNameDummy::class, null, $context));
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

    public function testDenormalizeWithCacheContext()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());

        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);

        $this->assertEquals('buz', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['a']]));
        $this->assertEquals('buzForExport', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class, null, ['groups' => ['b']]));
        $this->assertEquals('buz', $nameConverter->denormalize('buz', OtherSerializedNameDummy::class));
    }

    public function testDenormalizeWithNestedPathAndName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "foo" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndName".');
        $nameConverter->denormalize('foo', NestedPathAndName::class);
    }

    public function testNormalizeWithNestedPathAndName()
    {
        $classMetadataFactory = new ClassMetadataFactory(new AttributeLoader());
        $nameConverter = new MetadataAwareNameConverter($classMetadataFactory);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Found SerializedName and SerializedPath attributes on property "foo" of class "Symfony\Component\Serializer\Tests\NameConverter\NestedPathAndName".');
        $nameConverter->normalize('foo', NestedPathAndName::class);
    }

    public function testNormalizeCacheSizeLimit()
    {
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('unknown'.$i, $nameConverter->normalize('unknown'.$i, OtherSerializedNameDummy::class));
        }
        $this->assertSame('quux', $nameConverter->normalize('qux', OtherSerializedNameDummy::class));

        $normalizeCache = (new \ReflectionProperty(MetadataAwareNameConverter::class, 'normalizeCache'))->getValue($nameConverter);

        $this->assertLessThanOrEqual(1001, \count($normalizeCache[OtherSerializedNameDummy::class]));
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
        $nameConverter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), new CamelCaseToSnakeCaseNameConverter());
        $name = str_repeat('a', 100000);

        $this->assertSame($name.'_foo', $nameConverter->normalize($name.'Foo', OtherSerializedNameDummy::class));

        $normalizeCache = \Closure::bind(fn () => $this->normalizeCache, $nameConverter, MetadataAwareNameConverter::class)();

        $this->assertSame([], $normalizeCache);
    }
}

class NestedPathAndName
{
    #[SerializedName('five'), SerializedPath('[one][two][three]')]
    public $foo;
}
