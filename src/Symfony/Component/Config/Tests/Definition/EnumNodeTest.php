<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\EnumNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum;
use Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum;
use Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum2;
use Symfony\Component\Config\Tests\Fixtures\TestEnum;
use Symfony\Component\Config\Tests\Fixtures\TestEnum2;

class EnumNodeTest extends TestCase
{
    public function testFinalizeValue()
    {
        $node = new EnumNode('foo', null, ['foo', 'bar', TestEnum::Bar]);
        $this->assertSame('foo', $node->finalize('foo'));
        $this->assertSame(TestEnum::Bar, $node->finalize(TestEnum::Bar));
    }

    public function testConstructionWithNoValues()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('$values must contain at least one element.');
        new EnumNode('foo', null, []);
    }

    public function testConstructionWithBothValuesAndEnumFqcn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('$values or $enumFqcn cannot be both set.');
        new EnumNode('foo', null, [1, 2], enumFqcn: StringBackedTestEnum::class);
    }

    public function testConstructionWithInvlaidEnumFqcn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Config\Tests\Definition\InvalidEnum" enum does not exist.');
        new EnumNode('foo', null, enumFqcn: InvalidEnum::class);
    }

    public function testConstructionWithOneValue()
    {
        $node = new EnumNode('foo', null, ['foo']);
        $this->assertSame('foo', $node->finalize('foo'));
    }

    public function testConstructionWithOneDistinctValue()
    {
        $node = new EnumNode('foo', null, ['foo', 'foo']);
        $this->assertSame('foo', $node->finalize('foo'));
    }

    public function testConstructionWithNullName()
    {
        $node = new EnumNode(null, null, ['foo']);
        $this->assertSame('foo', $node->finalize('foo'));
    }

    public function testFinalizeWithInvalidValue()
    {
        $node = new EnumNode('foo', null, ['foo', 'bar', TestEnum::Foo]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "foobar" is not allowed for path "foo". Permissible values: "foo", "bar", Symfony\Component\Config\Tests\Fixtures\TestEnum::Foo');

        $node->finalize('foobar');
    }

    public function testFinalizeUnitEnumFqcnWithInvalidValue()
    {
        $node = new EnumNode('foo', null, enumFqcn: TestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "foobar" is not allowed for path "foo". Permissible values: Symfony\Component\Config\Tests\Fixtures\TestEnum::Foo, Symfony\Component\Config\Tests\Fixtures\TestEnum::Bar, Symfony\Component\Config\Tests\Fixtures\TestEnum::Ccc (cases of the "Symfony\Component\Config\Tests\Fixtures\TestEnum" enum)');

        $node->finalize('foobar');
    }

    public function testFinalizeWithStringEnumFqcn()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->assertSame(StringBackedTestEnum::Foo, $node->finalize(StringBackedTestEnum::Foo));
    }

    public function testFinalizeWithIntegerEnumFqcn()
    {
        $node = new EnumNode('foo', null, enumFqcn: IntegerBackedTestEnum::class);

        $this->assertSame(IntegerBackedTestEnum::One, $node->finalize(IntegerBackedTestEnum::One));
    }

    public function testFinalizeWithUnitEnumFqcn()
    {
        $node = new EnumNode('foo', null, enumFqcn: TestEnum::class);

        $this->assertSame(TestEnum::Foo, $node->finalize(TestEnum::Foo));
    }

    public function testFinalizeAnotherEnumWithEnumFqcn()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value should be part of the "Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum" enum, got a value from the "Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum2" enum.');

        $node->finalize(StringBackedTestEnum2::Foo);
    }

    public function testFinalizeWithEnumFqcnWorksWithPlainString()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->assertSame(StringBackedTestEnum::Foo, $node->finalize('foo'));
    }

    public function testFinalizeWithEnumFqcnWorksWithInteger()
    {
        $node = new EnumNode('foo', null, enumFqcn: IntegerBackedTestEnum::class);

        $this->assertSame(IntegerBackedTestEnum::One, $node->finalize(1));
    }

    #[DataProvider('provideLosslessIntEnumStrings')]
    public function testFinalizeWithIntegerEnumFqcnAcceptsLosslessNumericString(string $value)
    {
        $node = new EnumNode('foo', null, [], '.', IntegerBackedTestEnum::class);

        $this->assertSame(IntegerBackedTestEnum::One, $node->finalize($value));
    }

    public static function provideLosslessIntEnumStrings(): iterable
    {
        yield 'int string' => ['1'];
        yield 'signed int string' => ['+1'];
        yield 'zero-padded int string' => ['01'];
        yield 'exact float string' => ['1.0'];
        yield 'exact scientific notation' => ['1e0'];
        yield 'whitespace padded' => [' 1 '];
        yield 'trailing newline' => ["1\n"];
    }

    #[DataProvider('provideInvalidNumericIntEnumStrings')]
    public function testFinalizeWithIntegerEnumFqcnRejectsFractionalOrOutOfRangeString(string $value)
    {
        $node = new EnumNode('foo', null, [], '.', IntegerBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('The value "%s" is not allowed for path "foo". Permissible values: 1, 2 (cases of the "%s" enum).', $value, IntegerBackedTestEnum::class));

        $node->finalize($value);
    }

    public static function provideInvalidNumericIntEnumStrings(): iterable
    {
        $max = (string) \PHP_INT_MAX;

        yield 'fractional float string' => ['1.5'];
        yield 'negative fractional float string' => ['-1.5'];
        yield 'fractional scientific notation' => ['15e-1'];
        yield 'unbacked scientific notation' => ['1e1'];
        yield 'float max overflow' => [$max.'.0'];
        yield 'scientific notation overflow' => ['1e20'];
        yield 'PHP_INT_MAX + 1' => [substr_replace($max, (string) ((int) substr($max, -1) + 1), -1)];
    }

    public function testFinalizeWithStringEnumFqcnWithWrongCase()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "qux" is not allowed for path "foo". Permissible values: "foo", "bar baz" (cases of the "Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum" enum)');

        $node->finalize('qux');
    }

    public function testFinalizeWithStringEnumFqcnWithIntegerCase()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value 1 is not allowed for path "foo". Permissible values: "foo", "bar baz" (cases of the "Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum" enum).');

        $node->finalize(1);
    }

    public function testFinalizeWithIntegerEnumFqcnWithWrongCase()
    {
        $node = new EnumNode('foo', null, enumFqcn: IntegerBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value 3 is not allowed for path "foo". Permissible values: 1, 2 (cases of the "Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum" enum).');

        $node->finalize(3);
    }

    public function testFinalizeWithIntegerEnumFqcnWithStringCase()
    {
        $node = new EnumNode('foo', null, enumFqcn: IntegerBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "my string" is not allowed for path "foo". Permissible values: 1, 2 (cases of the "Symfony\Component\Config\Tests\Fixtures\IntegerBackedTestEnum" enum).');

        $node->finalize('my string');
    }

    public function testFinalizeWithEnumFqcnWithWrongType()
    {
        $node = new EnumNode('foo', null, enumFqcn: StringBackedTestEnum::class);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Only strings and integers can be cast to a case of the "Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum" enum, got value of type "bool".');

        $node->finalize(true);
    }

    public function testWithPlaceHolderWithValidValue()
    {
        $node = new EnumNode('cookie_samesite', null, ['lax', 'strict', 'none']);
        EnumNode::setPlaceholder('custom', ['string' => 'lax']);
        $this->assertSame('custom', $node->finalize('custom'));
    }

    public function testWithPlaceHolderWithInvalidValue()
    {
        $node = new EnumNode('cookie_samesite', null, ['lax', 'strict', 'none']);
        EnumNode::setPlaceholder('custom', ['string' => 'foo']);
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "foo" is not allowed for path "cookie_samesite". Permissible values: "lax", "strict", "none"');
        $node->finalize('custom');
    }

    public function testFinalizeWithNonFiniteFloats()
    {
        $node = new EnumNode('foo', null, [1.5, \INF, -\INF]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value of type "float" is not allowed for path "foo". Permissible values: 1.5, INF, -INF.');

        $node->finalize(\NAN);
    }

    public function testFinalizeWithEnumCaseOfAnotherEnum()
    {
        $node = new EnumNode('foo', null, ['foo', TestEnum::Foo]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value of type "Symfony\Component\Config\Tests\Fixtures\TestEnum2" is not allowed for path "foo". Permissible values: "foo", Symfony\Component\Config\Tests\Fixtures\TestEnum::Foo.');

        $node->finalize(TestEnum2::Foo);
    }

    public function testSameStringCoercedValuesAreDifferent()
    {
        $node = new EnumNode('ccc', null, ['', false, null]);
        $this->assertSame('', $node->finalize(''));
        $this->assertFalse($node->finalize(false));
        $this->assertNull($node->finalize(null));
    }

    public function testNonScalarOrEnumOrNullValueThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"Symfony\Component\Config\Definition\EnumNode" only supports scalar, enum, or null values, "stdClass" given.');

        new EnumNode('ccc', null, [new \stdClass()]);
    }

    public function testTwoDifferentEnumsThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"Symfony\Component\Config\Definition\EnumNode" only supports one type of enum, "Symfony\Component\Config\Tests\Fixtures\TestEnum" and "Symfony\Component\Config\Tests\Fixtures\TestEnum2" passed.');

        new EnumNode('ccc', null, [...TestEnum::cases(), TestEnum2::Ccc]);
    }

    public function testFinalizeNullableBackedEnum()
    {
        $node = new EnumNode('status', null, enumFqcn: StringBackedTestEnum::class);
        $node->setAllowEmptyValue(true); // Equivalent to ->defaultNull() in the builder

        $this->assertNull($node->finalize(null));
    }

    public function testNullIsAcceptedWhenTheDefaultIsNull()
    {
        $node = new EnumNode('test', null, ['foo', 'bar']);
        $node->setDefaultValue(null);

        $this->assertNull($node->normalize(null));
        $this->assertNull($node->finalize(null));
    }

    public function testNullIsRejectedWhenTheDefaultIsNotNull()
    {
        $node = new EnumNode('test', null, ['foo', 'bar']);
        $node->setDefaultValue('foo');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value of type "null" is not allowed for path "test". Permissible values: "foo", "bar".');

        $node->finalize(null);
    }

    public function testNullIsRejectedWhenThereIsNoDefault()
    {
        $node = new EnumNode('test', null, ['foo', 'bar']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value of type "null" is not allowed for path "test". Permissible values: "foo", "bar".');

        $node->finalize(null);
    }
}
