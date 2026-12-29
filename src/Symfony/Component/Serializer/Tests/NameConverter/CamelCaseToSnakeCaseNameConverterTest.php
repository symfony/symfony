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
use Symfony\Component\Serializer\Exception\UnexpectedPropertyException;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Aurélien Pillevesse <aurelienpillevesse@hotmail.fr>
 */
class CamelCaseToSnakeCaseNameConverterTest extends TestCase
{
    public function testInterface()
    {
        $attributeMetadata = new CamelCaseToSnakeCaseNameConverter();
        $this->assertInstanceOf(NameConverterInterface::class, $attributeMetadata);
    }

    #[DataProvider('attributeProvider')]
    public function testNormalize($underscored, $camelCased, $useLowerCamelCase)
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter(null, $useLowerCamelCase);
        $this->assertEquals($nameConverter->normalize($camelCased), $underscored);
    }

    #[DataProvider('attributeProvider')]
    public function testDenormalize($underscored, $camelCased, $useLowerCamelCase)
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter(null, $useLowerCamelCase);
        $this->assertEquals($nameConverter->denormalize($underscored), $camelCased);
    }

    public static function attributeProvider()
    {
        return [
            ['name', 'name', true],
            ['name', 'Name', false],
            ['coop_tilleuls', 'coopTilleuls', true],
            ['_kevin_dunglas', '_kevinDunglas', true],
            ['this_is_a_test', 'thisIsATest', true],
            ['coop_tilleuls', 'CoopTilleuls', false],
            ['_kevin_dunglas', '_kevinDunglas', false],
            ['this_is_a_test', 'ThisIsATest', false],
            ['version2_id', 'version2Id', true],
            ['version2_id', 'Version2Id', false],
            ['user_i_d2', 'userID2', true],
            ['user_i_d2', 'UserID2', false],
        ];
    }

    public function testNormalizeOnlyTheGivenAttributes()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter(['fooBar']);
        $otherNameConverter = new CamelCaseToSnakeCaseNameConverter(['barBaz']);

        $this->assertSame('foo_bar', $nameConverter->normalize('fooBar'));
        $this->assertSame('barBaz', $nameConverter->normalize('barBaz'));
        $this->assertSame('fooBar', $otherNameConverter->normalize('fooBar'));
        $this->assertSame('bar_baz', $otherNameConverter->normalize('barBaz'));

        $this->assertSame('foo_bar', $nameConverter->normalize('fooBar'));
        $this->assertSame('barBaz', $nameConverter->normalize('barBaz'));
    }

    public function testNormalizeKeepsConvertingAfterManyNames()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter();

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('name'.$i.'_foo', $nameConverter->normalize('name'.$i.'Foo'));
        }

        $this->assertLessThanOrEqual(1001, \count((new \ReflectionProperty($nameConverter, 'normalizeCache'))->getValue($nameConverter)));
        $this->assertSame('foo_bar', $nameConverter->normalize('fooBar'));
        $this->assertSame('name1_foo', $nameConverter->normalize('name1Foo'));
    }

    #[DataProvider('provideNamesEndingWithSeparators')]
    public function testDenormalizeNamesEndingWithSeparators(string $expected, string $propertyName)
    {
        $this->assertSame($expected, (new CamelCaseToSnakeCaseNameConverter())->denormalize($propertyName));
    }

    public static function provideNamesEndingWithSeparators(): iterable
    {
        $separators = str_repeat('_', 100000);

        yield 'at the end' => ['a'.$separators, 'a'.$separators];
        yield 'after a converted name' => ['fooBar'.$separators, 'foo_bar'.$separators];
        yield 'dots' => ['a'.str_repeat('_.', 50000), 'a'.str_repeat('_.', 50000)];
        yield 'only separators' => [$separators, $separators];
        yield 'before a line feed' => ['a'.$separators."\nFooBar", 'a'.$separators."\n_foo_bar"];
        yield 'short' => ['foo_Bar_._', 'foo.bar_._'];
    }

    public function testDenormalizeKeepsConvertingAfterManyNames()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter();

        for ($i = 0; $i < 2000; ++$i) {
            $this->assertSame('name'.$i.'Foo', $nameConverter->denormalize('name'.$i.'_foo'));
        }

        $cache = (new \ReflectionProperty($nameConverter, 'denormalizeCache'))->getValue($nameConverter);
        $this->assertLessThanOrEqual(1001, \count($cache));
        $this->assertSame('name1999Foo', $cache['name1999_foo']);
        $this->assertSame('name1Foo', $nameConverter->denormalize('name1_foo'));
    }

    public function testDoesNotCacheLongNames()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter();
        $name = str_repeat('a', 100000);

        $this->assertSame($name.'_foo', $nameConverter->normalize($name.'Foo'));
        $this->assertSame($name.'Foo', $nameConverter->denormalize($name.'_foo'));
        $this->assertSame([], (new \ReflectionProperty($nameConverter, 'normalizeCache'))->getValue($nameConverter));
        $this->assertSame([], (new \ReflectionProperty($nameConverter, 'denormalizeCache'))->getValue($nameConverter));
    }

    public function testDenormalizeSimpleNamesOnlyForGivenAttributes()
    {
        $converter = new CamelCaseToSnakeCaseNameConverter(['name']);

        $this->assertSame('name', $converter->denormalize('Name'));
        $this->assertSame('Email', $converter->denormalize('Email'));
    }

    public function testDenormalizeWithContext()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter(null, true);
        $denormalizedValue = $nameConverter->denormalize('last_name', null, null, [CamelCaseToSnakeCaseNameConverter::REQUIRE_SNAKE_CASE_PROPERTIES => true]);

        $this->assertSame('lastName', $denormalizedValue);
    }

    public function testErrorDenormalizeWithContext()
    {
        $nameConverter = new CamelCaseToSnakeCaseNameConverter(null, true);

        $this->assertSame('lastName', $nameConverter->denormalize('lastName'));

        $this->expectException(UnexpectedPropertyException::class);
        $nameConverter->denormalize('lastName', null, null, [CamelCaseToSnakeCaseNameConverter::REQUIRE_SNAKE_CASE_PROPERTIES => true]);
    }
}
