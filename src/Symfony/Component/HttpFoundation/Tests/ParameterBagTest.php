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
use Symfony\Component\HttpFoundation\Exception\UnexpectedValueException;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Tests\Fixtures\FooEnum;

class ParameterBagTest extends TestCase
{
    public function testConstructor()
    {
        $this->testAll();
    }

    public function testAll()
    {
        $bag = new ParameterBag(['foo' => 'bar']);
        $this->assertEquals(['foo' => 'bar'], $bag->all(), '->all() gets all the input');
    }

    public function testAllWithInputKey()
    {
        $bag = new ParameterBag(['foo' => ['bar', 'baz'], 'null' => null]);

        $this->assertEquals(['bar', 'baz'], $bag->all('foo'), '->all() gets the value of a parameter');
        $this->assertSame([], $bag->all('null'));
        $this->assertEquals([], $bag->all('unknown'), '->all() returns an empty array if a parameter is not defined');
    }

    public function testAllThrowsForNonArrayValues()
    {
        $this->expectException(BadRequestException::class);
        $bag = new ParameterBag(['foo' => 'bar', 'null' => null]);
        $bag->all('foo');
    }

    public function testKeys()
    {
        $bag = new ParameterBag(['foo' => 'bar']);
        $this->assertEquals(['foo'], $bag->keys());
    }

    public function testNumericKeysAreExposedAsStrings()
    {
        $bag = new ParameterBag(['foo' => 'bar', '123' => 'baz']);

        $this->assertSame(['foo', '123'], $bag->keys());

        $keys = [];
        foreach ($bag as $key => $value) {
            $keys[] = $key;
        }

        $this->assertSame(['foo', '123'], $keys);
    }

    public function testAdd()
    {
        $bag = new ParameterBag(['foo' => 'bar']);
        $bag->add(['bar' => 'bas']);
        $this->assertEquals(['foo' => 'bar', 'bar' => 'bas'], $bag->all());
    }

    public function testRemove()
    {
        $bag = new ParameterBag(['foo' => 'bar']);
        $bag->add(['bar' => 'bas']);
        $this->assertEquals(['foo' => 'bar', 'bar' => 'bas'], $bag->all());
        $bag->remove('bar');
        $this->assertEquals(['foo' => 'bar'], $bag->all());
    }

    public function testRemovingANullParameterRestoresTheDefault()
    {
        $bag = new ParameterBag(['foo' => null]);
        $bag->remove('foo');

        $this->assertSame('default', $bag->get('foo', 'default'));
    }

    public function testReplace()
    {
        $bag = new ParameterBag(['foo' => 'bar']);

        $bag->replace(['FOO' => 'BAR']);
        $this->assertEquals(['FOO' => 'BAR'], $bag->all(), '->replace() replaces the input with the argument');
        $this->assertFalse($bag->has('foo'), '->replace() overrides previously set the input');
    }

    public function testGet()
    {
        $bag = new ParameterBag(['foo' => 'bar', 'null' => null]);

        $this->assertEquals('bar', $bag->get('foo'), '->get() gets the value of a parameter');
        $this->assertEquals('default', $bag->get('unknown', 'default'), '->get() returns second argument as default if a parameter is not defined');
        $this->assertNull($bag->get('null', 'default'), '->get() returns null if null is set');
    }

    public function testGetDoesNotUseDeepByDefault()
    {
        $bag = new ParameterBag(['foo' => ['bar' => 'moo']]);

        $this->assertNull($bag->get('foo[bar]'));
    }

    public function testSet()
    {
        $bag = new ParameterBag([]);

        $bag->set('foo', 'bar');
        $this->assertEquals('bar', $bag->get('foo'), '->set() sets the value of parameter');

        $bag->set('foo', 'baz');
        $this->assertEquals('baz', $bag->get('foo'), '->set() overrides previously set parameter');
    }

    public function testHas()
    {
        $bag = new ParameterBag(['foo' => 'bar', 'null' => null]);

        $this->assertTrue($bag->has('foo'), '->has() returns true if a parameter is defined');
        $this->assertTrue($bag->has('null'));
        $this->assertFalse($bag->has('unknown'), '->has() return false if a parameter is not defined');
    }

    public function testGetAlpha()
    {
        $bag = new ParameterBag(['word' => 'foo_BAR_012', 'bool' => true, 'integer' => 123]);

        $this->assertSame('fooBAR', $bag->getAlpha('word'), '->getAlpha() gets only alphabetic characters');
        $this->assertSame('', $bag->getAlpha('unknown'), '->getAlpha() returns empty string if a parameter is not defined');
        $this->assertSame('abcDEF', $bag->getAlpha('unknown', 'abc_DEF_012'), '->getAlpha() returns filtered default if a parameter is not defined');
        $this->assertSame('', $bag->getAlpha('integer', 'abc_DEF_012'), '->getAlpha() returns empty string if a parameter is an integer');
        $this->assertSame('', $bag->getAlpha('bool', 'abc_DEF_012'), '->getAlpha() returns empty string if a parameter is a boolean');
    }

    public function testGetAlphaExceptionWithArray()
    {
        $bag = new ParameterBag(['word' => ['foo_BAR_012']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "word" cannot be converted to "string".');

        $bag->getAlpha('word');
    }

    public function testGetAlnum()
    {
        $bag = new ParameterBag(['word' => 'foo_BAR_012', 'bool' => true, 'integer' => 123]);

        $this->assertSame('fooBAR012', $bag->getAlnum('word'), '->getAlnum() gets only alphanumeric characters');
        $this->assertSame('', $bag->getAlnum('unknown'), '->getAlnum() returns empty string if a parameter is not defined');
        $this->assertSame('abcDEF012', $bag->getAlnum('unknown', 'abc_DEF_012'), '->getAlnum() returns filtered default if a parameter is not defined');
        $this->assertSame('123', $bag->getAlnum('integer', 'abc_DEF_012'), '->getAlnum() returns the number as string if a parameter is an integer');
        $this->assertSame('1', $bag->getAlnum('bool', 'abc_DEF_012'), '->getAlnum() returns 1 if a parameter is true');
    }

    public function testGetAlnumExceptionWithArray()
    {
        $bag = new ParameterBag(['word' => ['foo_BAR_012']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "word" cannot be converted to "string".');

        $bag->getAlnum('word');
    }

    public function testGetDigits()
    {
        $bag = new ParameterBag(['word' => 'foo_BAR_0+1-2', 'bool' => true, 'integer' => 123]);

        $this->assertSame('012', $bag->getDigits('word'), '->getDigits() gets only digits as string');
        $this->assertSame('', $bag->getDigits('unknown'), '->getDigits() returns empty string if a parameter is not defined');
        $this->assertSame('012', $bag->getDigits('unknown', 'abc_DEF_012'), '->getDigits() returns filtered default if a parameter is not defined');
        $this->assertSame('123', $bag->getDigits('integer', 'abc_DEF_012'), '->getDigits() returns the number as string if a parameter is an integer');
        $this->assertSame('1', $bag->getDigits('bool', 'abc_DEF_012'), '->getDigits() returns 1 if a parameter is true');
    }

    public function testGetDigitsExceptionWithArray()
    {
        $bag = new ParameterBag(['word' => ['foo_BAR_012']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "word" cannot be converted to "string".');

        $bag->getDigits('word');
    }

    public function testGetInt()
    {
        $bag = new ParameterBag(['digits' => '123', 'bool' => true]);

        $this->assertSame(123, $bag->getInt('digits', 0), '->getInt() gets a value of parameter as integer');
        $this->assertSame(0, $bag->getInt('unknown', 0), '->getInt() returns zero if a parameter is not defined');
        $this->assertSame(10, $bag->getInt('unknown', 10), '->getInt() returns the default if a parameter is not defined');
        $this->assertSame(1, $bag->getInt('bool', 0), '->getInt() returns 1 if a parameter is true');
    }

    public function testGetIntExceptionWithArray()
    {
        $bag = new ParameterBag(['digits' => ['123']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "digits" cannot be converted to "int".');

        $bag->getInt('digits');
    }

    public function testGetIntExceptionWithInvalid()
    {
        $bag = new ParameterBag(['word' => 'foo_BAR_012']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "word" cannot be converted to "int".');

        $bag->getInt('word');
    }

    public function testGetString()
    {
        $bag = new ParameterBag(['integer' => 123, 'bool_true' => true, 'bool_false' => false, 'string' => 'abc', 'stringable' => new class implements \Stringable {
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
        $bag = new ParameterBag(['key' => ['abc']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "key" cannot be converted to "string".');

        $bag->getString('key');
    }

    public function testGetStringExceptionWithObject()
    {
        $bag = new ParameterBag(['object' => $this]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "object" cannot be converted to "string".');

        $bag->getString('object');
    }

    public function testFilter()
    {
        $bag = new ParameterBag([
            'digits' => '0123ab',
            'email' => 'example@example.com',
            'url' => 'http://example.com/foo',
            'dec' => '256',
            'hex' => '0x100',
            'array' => ['bang'],
        ]);

        $this->assertSame('', $bag->filter('nokey'), '->filter() should return empty by default if no key is found');

        $this->assertEquals('0123', $bag->filter('digits', '', \FILTER_SANITIZE_NUMBER_INT), '->filter() gets a value of parameter as integer filtering out invalid characters');

        $this->assertEquals('example@example.com', $bag->filter('email', '', \FILTER_VALIDATE_EMAIL), '->filter() gets a value of parameter as email');

        $this->assertEquals('http://example.com/foo', $bag->filter('url', '', \FILTER_VALIDATE_URL, ['flags' => \FILTER_FLAG_PATH_REQUIRED]), '->filter() gets a value of parameter as URL with a path');

        // This test is repeated for code-coverage
        $this->assertEquals('http://example.com/foo', $bag->filter('url', '', \FILTER_VALIDATE_URL, \FILTER_FLAG_PATH_REQUIRED), '->filter() gets a value of parameter as URL with a path');

        $this->assertNull($bag->filter('dec', '', \FILTER_VALIDATE_INT, [
            'flags' => \FILTER_FLAG_ALLOW_HEX | \FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => 1, 'max_range' => 0xFF],
        ]), '->filter() gets a value of parameter as integer between boundaries');

        $this->assertNull($bag->filter('hex', '', \FILTER_VALIDATE_INT, [
            'flags' => \FILTER_FLAG_ALLOW_HEX | \FILTER_NULL_ON_FAILURE,
            'options' => ['min_range' => 1, 'max_range' => 0xFF],
        ]), '->filter() gets a value of parameter as integer between boundaries');

        $this->assertEquals(['bang'], $bag->filter('array', ''), '->filter() gets a value of parameter as an array');
    }

    public function testFilterArrayWithCycle()
    {
        $value = ['value' => '12'];
        $value['cycle'] = &$value;
        $calls = 0;
        $bag = new ParameterBag(['foo' => $value]);

        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static function ($value) use (&$calls) {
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
        $bag = new ParameterBag(['foo' => ['first' => &$value, 'second' => &$value]]);

        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static function ($value) use (&$calls) {
            ++$calls;

            return (int) $value;
        }]);

        $this->assertSame(2, $calls);
        $this->assertSame(['first' => 12, 'second' => 12], $result);
        $this->assertSame(12, $value);
        $result['first'] = 99;
        $this->assertSame(99, $result['second']);
    }

    public function testFilterWithZeroFlags()
    {
        $bag = new ParameterBag(['foo' => '42']);

        $this->assertSame(42, $bag->filter('foo', null, \FILTER_VALIDATE_INT, 0));
    }

    public function testFilterCallback()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A Closure must be passed to "Symfony\Component\HttpFoundation\ParameterBag::filter()" when FILTER_CALLBACK is used, "string" given.');

        $bag = new ParameterBag(['foo' => 'bar']);
        $bag->filter('foo', null, \FILTER_CALLBACK, ['options' => 'strtoupper']);
    }

    public function testFilterClosure()
    {
        $bag = new ParameterBag(['foo' => 'bar']);
        $result = $bag->filter('foo', null, \FILTER_CALLBACK, ['options' => strtoupper(...)]);

        $this->assertSame('BAR', $result);
    }

    public function testFilterCallbackMethod()
    {
        $bag = new ParameterBag(['foo' => 'bar']);

        $this->assertSame('BAR', $bag->filterCallback('foo', strtoupper(...)));
    }

    public function testFilterCallbackMethodCastsTheValueToString()
    {
        $bag = new ParameterBag(['foo' => 42]);

        $this->assertSame('42', $bag->filterCallback('foo', static fn (string $value): string => $value));
        $this->assertSame('', $bag->filterCallback('missing', static fn (string $value): string => $value), 'a missing key with a null default arrives as an empty string');
    }

    public function testFilterCallbackMethodAppliesTheCallbackToEachEntryOfAnArrayValue()
    {
        $bag = new ParameterBag(['foo' => ['a', 'b']]);

        $this->assertSame(['A', 'B'], $bag->filterCallback('foo', strtoupper(...)));
    }

    public function testFilterCallbackMethodAppliesTheCallbackToAnArrayDefault()
    {
        $bag = new ParameterBag([]);

        $this->assertSame(['A'], $bag->filterCallback('missing', strtoupper(...), ['a']));
    }

    public function testFilterCallbackMethodWithRequireArrayFlag()
    {
        $bag = new ParameterBag(['foo' => ['a'], 'bar' => 'scalar']);

        $this->assertSame(['A'], $bag->filterCallback('foo', strtoupper(...), flags: \FILTER_REQUIRE_ARRAY));

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "bar" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filterCallback('bar', strtoupper(...), flags: \FILTER_REQUIRE_ARRAY);
    }

    public function testFilterCallbackMethodDoesNotMapAnArrayValueWhenFlagsOmitRequireArray()
    {
        $bag = new ParameterBag(['foo' => ['a', 'b']]);

        $this->assertNull($bag->filterCallback('foo', strtoupper(...), flags: \FILTER_NULL_ON_FAILURE));
        $this->assertSame(['A', 'B'], $bag->filterCallback('foo', strtoupper(...), flags: \FILTER_REQUIRE_ARRAY | \FILTER_NULL_ON_FAILURE));
    }

    public function testFilterCallbackMethodReturnsNullOnFailure()
    {
        $bag = new ParameterBag(['foo' => 'bar']);

        $this->assertNull($bag->filterCallback('foo', static fn () => null, flags: \FILTER_NULL_ON_FAILURE));
    }

    public function testFilterCallbackMethodThrowsOnFailureByDefault()
    {
        $bag = new ParameterBag(['foo' => 'bar']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filterCallback('foo', static fn () => null);
    }

    public function testFilterCallbackMethodLetsCallbackExceptionsBubble()
    {
        $bag = new ParameterBag(['foo' => 'bar']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('from the callback');

        $bag->filterCallback('foo', static function (): never {
            throw new \DomainException('from the callback');
        });
    }

    #[DataProvider('provideInvalidFilterArrayValues')]
    public function testFilterArrayWithInvalidValue($value, int $filter, $options, array $expected)
    {
        $bag = new ParameterBag(['foo' => $value]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filter('foo', null, $filter, $options);
    }

    #[DataProvider('provideInvalidFilterArrayValues')]
    public function testFilterArrayWithNullOnFailure($value, int $filter, $options, array $expected)
    {
        if (!\is_array($options)) {
            $options = ['flags' => $options];
        }
        $options['flags'] |= \FILTER_NULL_ON_FAILURE;
        $bag = new ParameterBag(['foo' => $value]);

        $this->assertSame($expected, $bag->filter('foo', null, $filter, $options));
    }

    public static function provideInvalidFilterArrayValues(): iterable
    {
        yield 'flat integers' => [['valid' => '12', 'invalid' => 'bad'], \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY, ['valid' => 12, 'invalid' => null]];
        yield 'nested integers' => [['values' => ['valid' => '12', 'invalid' => 'bad']], \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY, ['values' => ['valid' => 12, 'invalid' => null]]];
        yield 'forced scalar integer' => ['bad', \FILTER_VALIDATE_INT, \FILTER_FORCE_ARRAY, [null]];

        $callback = static fn ($value) => 'bad' === $value ? null : (int) $value;
        yield 'flat callback' => [['valid' => '12', 'invalid' => 'bad'], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => $callback], ['valid' => 12, 'invalid' => null]];
        yield 'nested callback' => [['values' => ['valid' => '12', 'invalid' => 'bad']], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => $callback], ['values' => ['valid' => 12, 'invalid' => null]]];
        yield 'forced scalar callback' => ['bad', \FILTER_CALLBACK, ['flags' => \FILTER_FORCE_ARRAY, 'options' => $callback], [null]];
        yield 'nested object' => [['values' => [new \stdClass()]], \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY, ['values' => [null]]];
        yield 'nested object with callback' => [['values' => [new \stdClass()]], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static function () {
            throw new \LogicException('Non-stringable objects must not reach the callback.');
        }], ['values' => [null]]];
    }

    #[DataProvider('provideValidFilterArrayValues')]
    public function testFilterArrayWithValidValue($value, int $filter, $options, array $expected)
    {
        $bag = new ParameterBag(['foo' => $value]);

        $this->assertSame($expected, $bag->filter('foo', null, $filter, $options));
    }

    public static function provideValidFilterArrayValues(): iterable
    {
        yield 'false boolean' => [['false', 'true'], \FILTER_VALIDATE_BOOLEAN, \FILTER_REQUIRE_ARRAY, [false, true]];
        yield 'nested false boolean' => [[['false']], \FILTER_VALIDATE_BOOLEAN, \FILTER_REQUIRE_ARRAY, [[false]]];
        yield 'forced scalar false boolean' => ['false', \FILTER_VALIDATE_BOOLEAN, \FILTER_FORCE_ARRAY, [false]];
        yield 'empty array' => [[], \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY, []];
        yield 'false callback' => [['value'], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => static fn () => false], [false]];

        $callback = static fn () => ['optional' => null];
        yield 'callback returning array' => [['value'], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => $callback], [['optional' => null]]];
        yield 'nested callback returning array' => [[['value']], \FILTER_CALLBACK, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => $callback], [[['optional' => null]]]];
        yield 'forced scalar callback returning array' => ['value', \FILTER_CALLBACK, ['flags' => \FILTER_FORCE_ARRAY, 'options' => $callback], [['optional' => null]]];
        yield 'array default' => [['bad'], \FILTER_VALIDATE_INT, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => ['default' => ['optional' => null]]], [['optional' => null]]];
        yield 'nested array default' => [[['bad']], \FILTER_VALIDATE_INT, ['flags' => \FILTER_REQUIRE_ARRAY, 'options' => ['default' => ['optional' => null]]], [[['optional' => null]]]];
        yield 'forced scalar array default' => ['bad', \FILTER_VALIDATE_INT, ['flags' => \FILTER_FORCE_ARRAY, 'options' => ['default' => ['optional' => null]]], [['optional' => null]]];
    }

    public function testFilterArrayWithInvalidValueWithoutFlags()
    {
        $bag = new ParameterBag(['foo' => ['12', 'bad']]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "foo" is invalid and flag "FILTER_NULL_ON_FAILURE" was not set.');

        $bag->filter('foo', null, \FILTER_VALIDATE_INT);
    }

    public function testGetIterator()
    {
        $parameters = ['foo' => 'bar', 'hello' => 'world'];
        $bag = new ParameterBag($parameters);

        $i = 0;
        foreach ($bag as $key => $val) {
            ++$i;
            $this->assertEquals($parameters[$key], $val);
        }

        $this->assertSame(\count($parameters), $i);
    }

    public function testCount()
    {
        $parameters = ['foo' => 'bar', 'hello' => 'world'];
        $bag = new ParameterBag($parameters);

        $this->assertCount(\count($parameters), $bag);
    }

    public function testGetBoolean()
    {
        $parameters = ['string_true' => 'true', 'string_false' => 'false', 'string' => 'abc'];
        $bag = new ParameterBag($parameters);

        $this->assertTrue($bag->getBoolean('string_true'), '->getBoolean() gets the string true as boolean true');
        $this->assertFalse($bag->getBoolean('string_false'), '->getBoolean() gets the string false as boolean false');
        $this->assertFalse($bag->getBoolean('unknown'), '->getBoolean() returns false if a parameter is not defined');
        $this->assertTrue($bag->getBoolean('unknown', true), '->getBoolean() returns default if a parameter is not defined');
    }

    public function testGetBooleanExceptionWithInvalid()
    {
        $bag = new ParameterBag(['invalid' => 'foo']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter value "invalid" cannot be converted to "bool".');

        $bag->getBoolean('invalid');
    }

    public function testGetEnum()
    {
        $bag = new ParameterBag(['valid-value' => 1]);

        $this->assertSame(FooEnum::Bar, $bag->getEnum('valid-value', FooEnum::class));

        $this->assertNull($bag->getEnum('invalid-key', FooEnum::class));
        $this->assertSame(FooEnum::Bar, $bag->getEnum('invalid-key', FooEnum::class, FooEnum::Bar));
    }

    public function testGetEnumReturnsDefaultWhenStoredValueIsNull()
    {
        $bag = new ParameterBag(['stored-null' => null]);

        $this->assertNull($bag->getEnum('stored-null', FooEnum::class));
        $this->assertSame(FooEnum::Bar, $bag->getEnum('stored-null', FooEnum::class, FooEnum::Bar));
    }

    public function testGetEnumThrowsExceptionWithNotBackingValue()
    {
        $bag = new ParameterBag(['invalid-value' => 2]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter "invalid-value" cannot be converted to enum: 2 is not a valid backing value for enum Symfony\Component\HttpFoundation\Tests\Fixtures\FooEnum.');

        $this->assertNull($bag->getEnum('invalid-value', FooEnum::class));
    }

    public function testGetEnumThrowsExceptionWithInvalidValueType()
    {
        $bag = new ParameterBag(['invalid-value' => ['foo']]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Parameter "invalid-value" cannot be converted to enum: Symfony\Component\HttpFoundation\Tests\Fixtures\FooEnum::from(): Argument #1 ($value) must be of type int, array given.');

        $this->assertNull($bag->getEnum('invalid-value', FooEnum::class));
    }

    #[DataProvider('provideValidNumericEnumValues')]
    public function testGetEnumAcceptsValidNumericValues(string|float $value)
    {
        $bag = new ParameterBag(['valid-value' => $value]);

        $this->assertSame(FooEnum::Bar, $bag->getEnum('valid-value', FooEnum::class));
    }

    public static function provideValidNumericEnumValues(): iterable
    {
        yield 'int string' => ['1'];
        yield 'signed int string' => ['+1'];
        yield 'zero-padded int string' => ['01'];
        yield 'exact float' => [1.0];
    }

    #[DataProvider('provideInvalidNumericEnumValues')]
    public function testGetEnumThrowsExceptionOnNonIntegerNumericValue(string|float $value)
    {
        $bag = new ParameterBag(['invalid-value' => $value]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('Parameter "invalid-value" cannot be converted to enum: "%s" is not a valid backing value for enum "%s".', $value, FooEnum::class));

        $bag->getEnum('invalid-value', FooEnum::class);
    }

    public static function provideInvalidNumericEnumValues(): iterable
    {
        $max = (string) \PHP_INT_MAX;
        $min = (string) \PHP_INT_MIN;

        yield 'float with fraction' => ['1.5'];
        yield 'negative float with fraction' => ['-1.5'];
        yield 'float with zero fraction' => ['1.0'];
        yield 'scientific notation' => ['1e0'];
        yield 'fractional scientific notation' => ['15e-1'];
        yield 'leading whitespace' => [' 1'];
        yield 'trailing whitespace' => ['1 '];
        yield 'trailing newline' => ["1\n"];
        yield 'fractional float' => [1.5];
        yield 'negative fractional float' => [-1.5];
        yield 'float max overflow string' => [$max.'.0'];
        yield 'scientific notation overflow' => ['1e20'];
        yield 'PHP_INT_MAX + 1' => [substr_replace($max, (string) ((int) substr($max, -1) + 1), -1)];
        yield 'PHP_INT_MIN - 1' => [substr_replace($min, (string) ((int) substr($min, -1) + 1), -1)];
    }

    #[DataProvider('provideOutOfRangeFloatEnumValues')]
    public function testGetEnumThrowsExceptionOnOutOfRangeFloatValue(float $value)
    {
        $bag = new ParameterBag(['invalid-value' => $value]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('Parameter "invalid-value" cannot be converted to enum: %s::from(): Argument #1 ($value) must be of type int, float given.', FooEnum::class));

        $bag->getEnum('invalid-value', FooEnum::class);
    }

    public static function provideOutOfRangeFloatEnumValues(): iterable
    {
        yield 'float overflow' => [1e20];
        yield 'infinite float' => [\INF];
        yield 'nan float' => [\NAN];
    }
}
