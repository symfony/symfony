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

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\UnexpectedPropertyException;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\NameConverter\SnakeCaseToCamelCaseNameConverter;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Aurélien Pillevesse <aurelienpillevesse@hotmail.fr>
 */
class SnakeCaseToCamelCaseNameConverterTest extends TestCase
{
    public function testInterface()
    {
        $attributeMetadata = new SnakeCaseToCamelCaseNameConverter();
        $this->assertInstanceOf(NameConverterInterface::class, $attributeMetadata);
    }

    #[DataProviderExternal(CamelCaseToSnakeCaseNameConverterTest::class, 'attributeProvider')]
    public function testNormalize($underscored, $camelCased, $useLowerCamelCase)
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter(null, $useLowerCamelCase);
        $this->assertEquals($camelCased, $nameConverter->normalize($underscored));
    }

    #[DataProviderExternal(CamelCaseToSnakeCaseNameConverterTest::class, 'attributeProvider')]
    public function testDenormalize($underscored, $camelCased, $useLowerCamelCase)
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter(null, $useLowerCamelCase);
        $this->assertEquals($underscored, $nameConverter->denormalize($camelCased));
    }

    #[DataProviderExternal(CamelCaseToSnakeCaseNameConverterTest::class, 'provideNamesEndingWithSeparators')]
    public function testNormalizeNamesEndingWithSeparators(string $expected, string $propertyName)
    {
        $this->assertSame($expected, (new SnakeCaseToCamelCaseNameConverter())->normalize($propertyName));
    }

    public function testNormalizeKeepsConvertingAfterManyNames()
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter();

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('name'.$i.'Foo', $nameConverter->normalize('name'.$i.'_foo'));
        }

        $this->assertLessThanOrEqual(1001, \count((new \ReflectionProperty($nameConverter, 'normalizeCache'))->getValue($nameConverter)));
        $this->assertSame('fooBar', $nameConverter->normalize('foo_bar'));
        $this->assertSame('name1Foo', $nameConverter->normalize('name1_foo'));
    }

    public function testDenormalizeKeepsConvertingAfterManyNames()
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter();

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('name'.$i.'_foo', $nameConverter->denormalize('name'.$i.'Foo'));
        }

        $cache = (new \ReflectionProperty($nameConverter, 'denormalizeCache'))->getValue($nameConverter);
        $this->assertLessThanOrEqual(1001, \count($cache));
        $this->assertSame('name1999_foo', $cache['name1999Foo']);
        $this->assertSame('name1_foo', $nameConverter->denormalize('name1Foo'));
    }

    public function testDoesNotCacheLongNames()
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter();
        $name = str_repeat('a', 100000);

        $this->assertSame($name.'Foo', $nameConverter->normalize($name.'_foo'));
        $this->assertSame($name.'_foo', $nameConverter->denormalize($name.'Foo'));
        $this->assertSame([], (new \ReflectionProperty($nameConverter, 'normalizeCache'))->getValue($nameConverter));
        $this->assertSame([], (new \ReflectionProperty($nameConverter, 'denormalizeCache'))->getValue($nameConverter));
    }

    public function testDenormalizeWithContext()
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter(null, true);
        $denormalizedValue = $nameConverter->denormalize('lastName', null, null, [SnakeCaseToCamelCaseNameConverter::REQUIRE_CAMEL_CASE_PROPERTIES => true]);

        $this->assertSame('last_name', $denormalizedValue);
    }

    public function testErrorDenormalizeWithContext()
    {
        $nameConverter = new SnakeCaseToCamelCaseNameConverter(null, true);

        $this->expectException(UnexpectedPropertyException::class);
        $nameConverter->denormalize('last_name', null, null, [SnakeCaseToCamelCaseNameConverter::REQUIRE_CAMEL_CASE_PROPERTIES => true]);
    }
}
