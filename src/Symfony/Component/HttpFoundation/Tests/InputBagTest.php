<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Tests\Fixtures\FooEnum;

class InputBagTest extends TestCase
{
    public function testGet()
    {
        $bag = new InputBag(['foo' => 'bar', 'null' => null, 'int' => 1, 'float' => 1.0, 'bool' => false, 'stringable' => new class implements \Stringable {
            public function __toString(): string
            {
                return 'strval';
            }
        }]);

        $this->assertSame('bar', $bag->get('foo'), '->get() gets the value of a string parameter');
        $this->assertSame('default', $bag->get('unknown', 'default'), '->get() returns second argument as default if a parameter is not defined');
        $this->assertNull($bag->get('null', 'default'), '->get() returns null if null is set');
        $this->assertSame(1, $bag->get('int'), '->get() gets the value of an int parameter');
        $this->assertSame(1.0, $bag->get('float'), '->get() gets the value of a float parameter');
        $this->assertSame('strval', $bag->get('stringable'), '->get() gets the string value of a \Stringable parameter');
        $this->assertFalse($bag->get('bool'), '->get() gets the value of a bool parameter');
    }

    public function testGetIntError()
    {
        $bag = new InputBag(['foo' => 'bar']);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" cannot be converted to "int".');

        $bag->getInt('foo');
    }

    public function testGetBooleanError()
    {
        $bag = new InputBag(['foo' => 'bar']);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" cannot be converted to "bool".');

        $bag->getBoolean('foo');
    }

    public function testGetString()
    {
        $bag = new InputBag(['integer' => 123, 'bool_true' => true, 'bool_false' => false, 'string' => 'abc', 'stringable' => new class implements \Stringable {
            public function __toString(): string
            {
                return 'strval';
            }
        }]);

        $this->assertSame('123', $bag->getString('integer'), '->getString() gets a value of parameter as string');
        $this->assertSame('abc', $bag->getString('string'), '->getString() gets a value of parameter as string');
        $this->assertSame('', $bag->getString('unknown'), '->getString() returns zero if a parameter is not defined');
        $this->assertSame('foo', $bag->getString('unknown', 'foo'), '->getString() returns the default if a parameter is not defined');
        $this->assertSame('1', $bag->getString('bool_true'), '->getString() returns "1" if a parameter is true');
        $this->assertSame('', $bag->getString('bool_false', 'foo'), '->getString() returns an empty empty string if a parameter is false');
        $this->assertSame('strval', $bag->getString('stringable'), '->getString() gets a value of a stringable parameter as string');
    }

    public function testGetStringExceptionWithArray()
    {
        $bag = new InputBag(['key' => ['abc']]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "key" contains a non-scalar value.');

        $bag->getString('key');
    }

    public function testGetDoesNotUseDeepByDefault()
    {
        $bag = new InputBag(['foo' => ['bar' => 'moo']]);

        $this->assertNull($bag->get('foo[bar]'));
    }

    public function testFilterWithZeroFlags()
    {
        $bag = new InputBag(['foo' => '42']);

        $this->assertSame(42, $bag->filter('foo', null, \FILTER_VALIDATE_INT, 0));
    }

    public function testFilterWithZeroFlagsAndInvalidValue()
    {
        $bag = new InputBag(['foo' => 'invalid']);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filter('foo', null, \FILTER_VALIDATE_INT, 0);
    }

    public function testFilterArray()
    {
        $bag = new InputBag([
            'foo' => ['12', '8'],
        ]);

        $result = $bag->filter('foo', null, \FILTER_VALIDATE_INT, \FILTER_FORCE_ARRAY);
        $this->assertSame([12, 8], $result);
    }

    public function testFilterArrayWithCycle()
    {
        $value = ['value' => '12'];
        $value['cycle'] = &$value;
        $calls = 0;
        $bag = new InputBag(['foo' => $value]);

        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static function ($value) use (&$calls): int {
            ++$calls;

            return (int) $value;
        }]);

        $this->assertSame(2, $calls);
        $this->assertSame(12, $result['value']);
        $this->assertSame(12, $result['cycle']['value']);
        $result['cycle']['value'] = 99;
        $this->assertSame(99, $result['cycle']['cycle']['value']);
        $this->assertSame(12, $result['value']);
    }

    public function testFilterArrayWithSharedScalarReference()
    {
        $value = '12';
        $calls = 0;
        $bag = new InputBag(['foo' => ['first' => &$value, 'second' => &$value]]);

        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static function ($value) use (&$calls): int {
            ++$calls;

            return (int) $value;
        }]);

        $this->assertSame(2, $calls);
        $this->assertSame(['first' => 12, 'second' => 12], $result);
        $this->assertSame(12, $value);
        $result['first'] = 99;
        $this->assertSame(99, $result['second']);
    }

    public function testFilterCallback()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A Closure must be passed to "Symfony\Component\HttpFoundation\InputBag::filter()" when FILTER_CALLBACK is used, "string" given.');

        $bag = new InputBag(['foo' => 'bar']);
        $bag->filter('foo', null, \FILTER_CALLBACK, ['options' => 'strtoupper']);
    }

    public function testFilterClosure()
    {
        $bag = new InputBag(['foo' => 'bar']);
        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['options' => strtoupper(...)]);

        $this->assertSame('BAR', $result);
    }

    public function testFilterCallbackMethod()
    {
        $bag = new InputBag(['foo' => 'bar']);

        $this->assertSame('BAR', $bag->filterCallback('foo', strtoupper(...)));
    }

    public function testFilterCallbackMethodThrowsBadRequestOnFailure()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag = new InputBag(['foo' => 'bar']);
        $bag->filterCallback('foo', static fn () => null);
    }

    #[DataProvider('provideInvalidFilterArrayValues')]
    public function testFilterArrayWithInvalidValue($value, int $filter, $options, array $expected)
    {
        $bag = new InputBag(['foo' => $value]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filter('foo', null, $filter, $options);
    }

    #[DataProvider('provideInvalidFilterArrayValues')]
    public function testFilterArrayWithNullOnFailure($value, int $filter, $options, array $expected)
    {
        if (!\is_array($options)) {
            $options = ['flags' => $options];
        }
        $options['flags'] |= \FILTER_NULL_ON_FAILURE;
        $bag = new InputBag(['foo' => $value]);

        $this->assertSame($expected, $bag->filter('foo', null, $filter, $options));
    }

    public static function provideInvalidFilterArrayValues(): iterable
    {
        yield from ParameterBagTest::provideInvalidFilterArrayValues();
    }

    #[DataProvider('provideValidFilterArrayValues')]
    public function testFilterArrayWithValidValue($value, int $filter, $options, array $expected)
    {
        $bag = new InputBag(['foo' => $value]);

        $this->assertSame($expected, $bag->filter('foo', null, $filter, $options));
    }

    public static function provideValidFilterArrayValues(): iterable
    {
        yield from ParameterBagTest::provideValidFilterArrayValues();
    }

    public function testSetWithNonScalarOrArray()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a scalar, or an array as a 2nd argument to "Symfony\Component\HttpFoundation\InputBag::set()", "Symfony\Component\HttpFoundation\InputBag" given.');

        $bag = new InputBag();
        $bag->set('foo', new InputBag());
    }

    public function testGettingANonStringValue()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" contains a non-scalar value.');

        $bag = new InputBag(['foo' => ['a', 'b']]);
        $bag->get('foo');
    }

    public function testGetWithNonStringDefaultValue()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a scalar value as a 2nd argument to "Symfony\Component\HttpFoundation\InputBag::get()", "array" given.');

        $bag = new InputBag(['foo' => 'bar']);
        $bag->get('foo', ['a', 'b']);
    }

    public function testFilterArrayWithoutArrayFlag()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "foo" contains an array, but "FILTER_REQUIRE_ARRAY" or "FILTER_FORCE_ARRAY" flags were not set.');

        $bag = new InputBag(['foo' => ['bar', 'baz']]);
        $bag->filter('foo', \FILTER_VALIDATE_INT);
    }

    public function testAdd()
    {
        $bag = new InputBag(['foo' => 'bar']);
        $bag->add(['baz' => 'qux']);

        $this->assertSame('bar', $bag->get('foo'), '->add() does not remove existing parameters');
        $this->assertSame('qux', $bag->get('baz'), '->add() adds new parameters');
    }

    public function testReplace()
    {
        $bag = new InputBag(['foo' => 'bar']);
        $bag->replace(['baz' => 'qux']);

        $this->assertNull($bag->get('foo'), '->replace() removes existing parameters');
        $this->assertSame('qux', $bag->get('baz'), '->replace() adds new parameters');
    }

    public function testGetEnum()
    {
        $bag = new InputBag(['valid-value' => 1]);

        $this->assertSame(FooEnum::Bar, $bag->getEnum('valid-value', FooEnum::class));
    }

    public function testGetEnumThrowsExceptionWithInvalidValue()
    {
        $bag = new InputBag(['invalid-value' => 2]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Parameter "invalid-value" cannot be converted to enum: 2 is not a valid backing value for enum Symfony\Component\HttpFoundation\Tests\Fixtures\FooEnum.');

        $this->assertNull($bag->getEnum('invalid-value', FooEnum::class));
    }

    #[DataProvider('provideInvalidNumericEnumValues')]
    public function testGetEnumThrowsBadRequestOnNonIntegerNumericValue(string $value)
    {
        $bag = new InputBag(['invalid-value' => $value]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage(\sprintf('Parameter "invalid-value" cannot be converted to enum: "%s" is not a valid backing value for enum "%s".', $value, FooEnum::class));

        $bag->getEnum('invalid-value', FooEnum::class);
    }

    public static function provideInvalidNumericEnumValues(): iterable
    {
        yield 'float with fraction' => ['1.5'];
        yield 'float with zero fraction' => ['1.0'];
    }

    public function testGetAlnumExceptionWithArray()
    {
        $bag = new InputBag(['word' => ['foo_BAR_012']]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "word" contains a non-scalar value.');

        $bag->getAlnum('word');
    }

    public function testGetAlphaExceptionWithArray()
    {
        $bag = new InputBag(['word' => ['foo_BAR_012']]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "word" contains a non-scalar value.');

        $bag->getAlpha('word');
    }

    public function testGetDigitsExceptionWithArray()
    {
        $bag = new InputBag(['word' => ['foo_BAR_012']]);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Input value "word" contains a non-scalar value.');

        $bag->getDigits('word');
    }
}
