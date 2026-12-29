<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Yaml\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Inline;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Tests\Fixtures\FooBackedEnum;
use Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum;
use Symfony\Component\Yaml\Yaml;

class InlineTest extends TestCase
{
    protected function setUp(): void
    {
        Inline::initialize(0, 0);
    }

    #[DataProvider('getTestsForParse')]
    public function testParse(string $yaml, $value, $flags = 0)
    {
        $this->assertSame($value, Inline::parse($yaml, $flags), \sprintf('::parse() converts an inline YAML to a PHP structure (%s)', $yaml));
    }

    #[DataProvider('getNanRepresentations')]
    public function testParseNan(string $yaml)
    {
        $this->assertNan(Inline::parse($yaml));
    }

    public static function getNanRepresentations(): iterable
    {
        yield ['.nan'];
        yield ['.NaN'];
        yield ['.NAN'];
    }

    public function testDumpNan()
    {
        $this->assertSame('.NaN', Inline::dump(\NAN));
        $this->assertNan(Inline::parse(Inline::dump(\NAN)));
    }

    #[DataProvider('getTestsForParseWithMapObjects')]
    public function testParseWithMapObjects($yaml, $value, $flags = Yaml::PARSE_OBJECT_FOR_MAP)
    {
        $actual = Inline::parse($yaml, $flags);

        $this->assertSame(serialize($value), serialize($actual));
    }

    #[DataProvider('getTestsForParsePhpConstants')]
    public function testParsePhpConstants($yaml, $value)
    {
        $actual = Inline::parse($yaml, Yaml::PARSE_CONSTANT);

        $this->assertSame($value, $actual);
    }

    public static function getTestsForParsePhpConstants()
    {
        return [
            ['!php/const Symfony\Component\Yaml\Yaml::PARSE_CONSTANT', Yaml::PARSE_CONSTANT],
            ['!php/const PHP_INT_MAX', \PHP_INT_MAX],
            ['[!php/const PHP_INT_MAX]', [\PHP_INT_MAX]],
            ['{ foo: !php/const PHP_INT_MAX }', ['foo' => \PHP_INT_MAX]],
            ['{ !php/const PHP_INT_MAX: foo }', [\PHP_INT_MAX => 'foo']],
            ['!php/const NULL', null],
            ['{ !php/const Symfony\Component\Yaml\Yaml::PARSE_CONSTANT: foo }', [Yaml::PARSE_CONSTANT => 'foo']],
            ['[ foo: [ bar: baz, !php/const PHP_INT_MAX: qux ] ]', [['foo' => [['bar' => 'baz'], [\PHP_INT_MAX => 'qux']]]]],
        ];
    }

    public function testParsePhpConstantThrowsExceptionWhenUndefined()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The constant "WRONG_CONSTANT" is not defined');
        Inline::parse('!php/const WRONG_CONSTANT', Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpEnumThrowsExceptionWhenUndefined()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The enum "SomeEnum" is not defined');
        Inline::parse('!php/enum SomeEnum', Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpEnumThrowsExceptionWhenNameUndefined()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The string "Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::Foo" is not the name of a valid enum');
        Inline::parse('!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::Foo', Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpEnumThrowsExceptionWhenNotAnEnum()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The enum "PHP_INT_MAX" is not defined');
        Inline::parse('!php/enum PHP_INT_MAX', Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpEnumThrowsExceptionWhenNotBacked()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The enum "Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::BAR" defines no value next to its name');
        Inline::parse('!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::BAR->value', Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpConstantThrowsExceptionOnInvalidType()
    {
        $this->assertNull(Inline::parse('!php/const PHP_INT_MAX'));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('#The string "!php/const PHP_INT_MAX" could not be parsed as a constant.*#');
        Inline::parse('!php/const PHP_INT_MAX', Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    public function testParsePhpEnumThrowsExceptionOnInvalidType()
    {
        $this->assertNull(Inline::parse('!php/enum SomeEnum::Foo'));

        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('#The string "!php/enum SomeEnum::Foo" could not be parsed as an enum.*#');
        Inline::parse('!php/enum SomeEnum::Foo', Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    public function testParsePhpObjectThrowsExceptionOnNonStringScalar()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The "!php/object" tag only supports a string value, got "array"');
        Inline::parse('!php/object !php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum', Yaml::PARSE_OBJECT | Yaml::PARSE_CONSTANT);
    }

    #[DataProvider('getQuotedPhpTagArgumentsFollowedByUnexpectedCharacters')]
    public function testParseQuotedPhpTagArgumentFollowedByUnexpectedCharacters(string $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected characters near " bar"');

        Inline::parse($yaml, Yaml::PARSE_CONSTANT | Yaml::PARSE_OBJECT);
    }

    public static function getQuotedPhpTagArgumentsFollowedByUnexpectedCharacters(): iterable
    {
        yield 'constant' => ['!php/const "PHP_INT_MAX" bar'];
        yield 'constant in a sequence' => ["[!php/const 'PHP_INT_MAX' bar]"];
        yield 'constant as a mapping key' => ['{!php/const "PHP_INT_MAX" bar: foo}'];
        yield 'enum' => ["!php/enum 'Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::BAR' bar"];
        yield 'object' => ["!php/object 'O:8:\"stdClass\":0:{}' bar"];
    }

    public function testParseQuotedScalarFollowedByZero()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected characters near "0"');

        Inline::parse('"foo"0');
    }

    #[DataProvider('getTestsForDump')]
    public function testDump($yaml, $value, $parseFlags = 0)
    {
        $this->assertEquals($yaml, Inline::dump($value), \sprintf('::dump() converts a PHP structure to an inline YAML (%s)', $yaml));

        $this->assertSame($value, Inline::parse(Inline::dump($value), $parseFlags), 'check consistency');
    }

    public function testDumpNumericValueWithLocale()
    {
        $locale = setlocale(\LC_NUMERIC, 0);
        if (false === $locale) {
            $this->markTestSkipped('Your platform does not support locales.');
        }

        try {
            $requiredLocales = ['fr_FR.UTF-8', 'fr_FR.UTF8', 'fr_FR.utf-8', 'fr_FR.utf8', 'French_France.1252'];
            if (false === setlocale(\LC_NUMERIC, $requiredLocales)) {
                $this->markTestSkipped('Could not set any of required locales: '.implode(', ', $requiredLocales));
            }

            $this->assertEquals('1.2', Inline::dump(1.2));
            $this->assertStringContainsStringIgnoringCase('fr', setlocale(\LC_NUMERIC, 0));
        } finally {
            setlocale(\LC_NUMERIC, $locale);
        }
    }

    public function testHashStringsResemblingExponentialNumericsShouldNotBeChangedToINF()
    {
        $value = '686e444';

        $this->assertSame($value, Inline::parse(Inline::dump($value)));
    }

    public function testParseScalarWithNonEscapedBlackslashShouldThrowException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Found unknown escape character "\V".');
        Inline::parse('"Foo\Var"');
    }

    #[TestWith(['"\ud800"', '\ud800'])]
    #[TestWith(['"\udfff"', '\udfff'])]
    #[TestWith(['"\ude00\ud83d"', '\ude00'])]
    #[TestWith(['"\ud83d\u0041"', '\ud83d'])]
    #[TestWith(['"\ud83d\\\\ude00"', '\ud83d'])]
    #[TestWith(['"\U0000D800"', '\U0000D800'])]
    #[TestWith(['"\U00110000"', '\U00110000'])]
    #[TestWith(['"\U00200041"', '\U00200041'])]
    #[TestWith(['"\UFFFFFFFF"', '\UFFFFFFFF'])]
    public function testParseScalarWithInvalidUnicodeEscapeShouldThrowException(string $value, string $escape)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('Found invalid Unicode escape "%s".', $escape));
        Inline::parse($value);
    }

    public function testParseScalarWithNonEscapedBlackslashAtTheEndShouldThrowException()
    {
        $this->expectException(ParseException::class);
        Inline::parse('"Foo\\"');
    }

    public function testParseScalarWithIncorrectlyQuotedStringShouldThrowException()
    {
        $this->expectException(ParseException::class);
        $value = "'don't do somthin' like that'";
        Inline::parse($value);
    }

    public function testParseScalarWithIncorrectlyDoubleQuotedStringShouldThrowException()
    {
        $this->expectException(ParseException::class);
        $value = '"don"t do somthin" like that"';
        Inline::parse($value);
    }

    public function testParseInvalidMappingKeyShouldThrowException()
    {
        $this->expectException(ParseException::class);
        $value = '{ "foo " bar": "bar" }';
        Inline::parse($value);
    }

    public function testParseMappingKeyWithColonNotFollowedBySpace()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Colons must be followed by a space or an indication character (i.e. " ", ",", "[", "]", "{", "}")');
        Inline::parse('{foo:""}');
    }

    public function testParseInvalidMappingShouldThrowException()
    {
        $this->expectException(ParseException::class);
        Inline::parse('[foo] bar');
    }

    public function testParseLargeCollections()
    {
        $this->assertSame(array_fill(0, 50000, 'a'), Inline::parse('['.str_repeat('"a", ', 49999).'"a"]'));
        $this->assertSame(array_fill(0, 50000, 'a'), Inline::parse('['.str_repeat('a, ', 49999).'a]'));

        $mapping = [];
        for ($i = 0; $i < 50000; ++$i) {
            $mapping['k'.$i] = 'v';
        }
        $this->assertSame($mapping, Inline::parse(json_encode($mapping)));
    }

    public function testParseInvalidSequenceShouldThrowException()
    {
        $this->expectException(ParseException::class);
        Inline::parse('{ foo: bar } bar');
    }

    public function testParseEmbeddedMappingWithDuplicateKeysShouldThrowException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/Duplicate key "bar" detected/');

        Inline::parse('[ foo: { bar: 1, bar: 2 } ]');
    }

    public function testParseDeeplyNestedEmbeddedMappings()
    {
        $expected = [['a' => 'x'], 'x'];
        for ($i = 1; $i < 30; ++$i) {
            $expected = [['a' => $expected]];
        }

        $this->assertSame($expected, Inline::parse(str_repeat('[a: ', 30).'x, x'.str_repeat(']', 30)));
    }

    public function testParseInvalidDeeplyNestedEmbeddedMappingsShouldThrowException()
    {
        $this->expectException(ParseException::class);

        Inline::parse('![a'.str_repeat(':[a: {]', 30).str_repeat(']', 60));
    }

    public function testParseInvalidTaggedSequenceShouldThrowException()
    {
        $this->expectException(ParseException::class);
        Inline::parse('!foo { bar: baz } qux', Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testParseScalarWithCorrectlyQuotedStringShouldReturnString()
    {
        $value = "'don''t do somthin'' like that'";
        $expect = "don't do somthin' like that";

        $this->assertSame($expect, Inline::parseScalar($value));
    }

    #[DataProvider('getDataForParseReferences')]
    public function testParseReferences($yaml, $expected)
    {
        $references = ['var' => 'var-value'];
        $this->assertSame($expected, Inline::parse($yaml, 0, $references));
    }

    public static function getDataForParseReferences()
    {
        return [
            'scalar' => ['*var', 'var-value'],
            'list' => ['[ *var ]', ['var-value']],
            'list-in-list' => ['[[ *var ]]', [['var-value']]],
            'map-in-list' => ['[ { key: *var } ]', [['key' => 'var-value']]],
            'embedded-mapping-in-list' => ['[ key: *var ]', [['key' => 'var-value']]],
            'nested-embedded-mapping-in-list' => ['[ key: [ key: *var ] ]', [['key' => [['key' => 'var-value']]]]],
            'map' => ['{ key: *var }', ['key' => 'var-value']],
            'list-in-map' => ['{ key: [*var] }', ['key' => ['var-value']]],
            'map-in-map' => ['{ foo: { bar: *var } }', ['foo' => ['bar' => 'var-value']]],
            'map-followed-by-a-comment' => ['{ key: *var  # comment }', ['key' => 'var-value']],
        ];
    }

    #[DataProvider('getDataForParseReferencesToStringsContainingAColon')]
    public function testParseReferencesToStringsContainingAColon($yaml, $expected)
    {
        $references = ['var' => 'foo: bar'];
        $this->assertSame($expected, Inline::parse($yaml, 0, $references));
    }

    public static function getDataForParseReferencesToStringsContainingAColon()
    {
        return [
            'list' => ['[ *var ]', ['foo: bar']],
            'list-with-other-items' => ['[ baz, *var, qux: quux ]', ['baz', 'foo: bar', ['qux' => 'quux']]],
            'list-in-list' => ['[[ *var ]]', [['foo: bar']]],
            'embedded-mapping-in-list' => ['[ key: *var ]', [['key' => 'foo: bar']]],
            'anchor-in-the-same-list' => ['[ &anchor "baz: qux", *anchor ]', ['baz: qux', 'baz: qux']],
        ];
    }

    public function testParseMapReferenceInSequence()
    {
        $foo = [
            'a' => 'Steve',
            'b' => 'Clark',
            'c' => 'Brian',
        ];
        $references = ['foo' => $foo];
        $this->assertSame([$foo], Inline::parse('[*foo]', 0, $references));
    }

    public function testParseUnquotedAsterisk()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('A reference must contain at least one character at line 1.');
        Inline::parse('{ foo: * }');
    }

    public function testParseUnquotedAsteriskFollowedByAComment()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('A reference must contain at least one character at line 1.');
        Inline::parse('{ foo: * #foo }');
    }

    #[DataProvider('getReservedIndicators')]
    public function testParseUnquotedScalarStartingWithReservedIndicator($indicator)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('cannot start a plain scalar; you need to quote the scalar at line 1 (near "%sfoo").', $indicator));

        Inline::parse(\sprintf('{ foo: %sfoo }', $indicator));
    }

    public static function getReservedIndicators()
    {
        return [['@'], ['`']];
    }

    #[DataProvider('getScalarIndicators')]
    public function testParseUnquotedScalarStartingWithScalarIndicator($indicator)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage(\sprintf('cannot start a plain scalar; you need to quote the scalar at line 1 (near "%sfoo").', $indicator));

        Inline::parse(\sprintf('{ foo: %sfoo }', $indicator));
    }

    public static function getScalarIndicators()
    {
        return [['|'], ['>'], ['%']];
    }

    #[DataProvider('getDataForIsHash')]
    public function testIsHash($array, $expected)
    {
        $this->assertSame($expected, Inline::isHash($array));
    }

    public static function getDataForIsHash()
    {
        return [
            [[], false],
            [[1, 2, 3], false],
            [[2 => 1, 1 => 2, 0 => 3], true],
            [['foo' => 1, 'bar' => 2], true],
        ];
    }

    public static function getTestsForParse()
    {
        return [
            ['', ''],
            ['null', null],
            ['false', false],
            ['true', true],
            ['12', 12],
            ['-12', -12],
            ['+12', 12],
            ['1_2', 12],
            ['_12', '_12'],
            ['12_', 12],
            ['"quoted string"', 'quoted string'],
            ["'quoted string'", 'quoted string'],
            ['1234.0', 1234.0],
            ['12.30e+02', 12.30e+02],
            ['123.45_67', 123.4567],
            ['0x4D2', 0x4D2],
            ['0x_4_D_2_', 0x4D2],
            ['0X4D2', '0X4D2'],
            ['0o2333', 0o2333],
            ['0o_2_3_3_3', 0o2333],
            ['.Inf', -log(0)],
            ['+.inf', \INF],
            ['+.Inf', \INF],
            ['+.INF', \INF],
            ['-.Inf', log(0)],
            ["'686e444'", '686e444'],
            ['686e444', 646e444],
            ['123456789123456789123456789123456789', '123456789123456789123456789123456789'],
            ['"foo\r\nbar"', "foo\r\nbar"],
            ["'foo#bar'", 'foo#bar'],
            ["'foo # bar'", 'foo # bar'],
            ["'#cfcfcf'", '#cfcfcf'],
            ['::form_base.html.twig', '::form_base.html.twig'],

            // Pre-YAML-1.2 booleans
            ["'y'", 'y'],
            ["'n'", 'n'],
            ["'yes'", 'yes'],
            ["'no'", 'no'],
            ["'on'", 'on'],
            ["'off'", 'off'],

            ['2007-10-30', gmmktime(0, 0, 0, 10, 30, 2007)],
            ['2007-10-30T02:59:43Z', gmmktime(2, 59, 43, 10, 30, 2007)],
            ['2007-10-30 02:59:43 Z', gmmktime(2, 59, 43, 10, 30, 2007)],
            ['1960-10-30 02:59:43 Z', gmmktime(2, 59, 43, 10, 30, 1960)],
            ['1730-10-30T02:59:43Z', \PHP_INT_SIZE === 4 ? '-7547547617' : gmmktime(2, 59, 43, 10, 30, 1730)],

            ['"a \\"string\\" with \'quoted strings inside\'"', 'a "string" with \'quoted strings inside\''],
            ["'a \"string\" with ''quoted strings inside'''", 'a "string" with \'quoted strings inside\''],

            // sequences
            // urls are no key value mapping. see #3609. Valid yaml "key: value" mappings require a space after the colon
            ['[foo, http://urls.are/no/mappings, false, null, 12]', ['foo', 'http://urls.are/no/mappings', false, null, 12]],
            ['[  foo  ,   bar , false  ,  null     ,  12  ]', ['foo', 'bar', false, null, 12]],
            ['[\'foo,bar\', \'foo bar\']', ['foo,bar', 'foo bar']],

            // mappings
            ['{foo: bar,bar: foo,"false": false, "null": null,integer: 12}', ['foo' => 'bar', 'bar' => 'foo', 'false' => false, 'null' => null, 'integer' => 12]],
            ['{ foo  : bar, bar : foo, "false"  :   false,  "null"  :   null,  integer :  12  }', ['foo' => 'bar', 'bar' => 'foo', 'false' => false, 'null' => null, 'integer' => 12]],
            ['{foo: \'bar\', bar: \'foo: bar\'}', ['foo' => 'bar', 'bar' => 'foo: bar']],
            ['{\'foo\': \'bar\', "bar": \'foo: bar\'}', ['foo' => 'bar', 'bar' => 'foo: bar']],
            ['{\'foo\'\'\': \'bar\', "bar\"": \'foo: bar\'}', ['foo\'' => 'bar', 'bar"' => 'foo: bar']],
            ['{\'foo: \': \'bar\', "bar: ": \'foo: bar\'}', ['foo: ' => 'bar', 'bar: ' => 'foo: bar']],
            ['{"foo:bar": "baz"}', ['foo:bar' => 'baz']],
            ['{"foo":"bar"}', ['foo' => 'bar']],
            ['{foo bar: baz, foo qux: quux}', ['foo bar' => 'baz', 'foo qux' => 'quux']],
            ['{foo: :bar, "baz"::qux}', ['foo' => ':bar', 'baz' => ':qux']],

            // nested sequences and mappings
            ['[foo, [bar, foo]]', ['foo', ['bar', 'foo']]],
            ['[foo, {bar: foo}]', ['foo', ['bar' => 'foo']]],
            ['{ foo: {bar: foo} }', ['foo' => ['bar' => 'foo']]],
            ['{ foo: [bar, foo] }', ['foo' => ['bar', 'foo']]],
            ['{ foo:{bar: foo} }', ['foo' => ['bar' => 'foo']]],
            ['{ foo:[bar, foo] }', ['foo' => ['bar', 'foo']]],

            ['[  foo, [  bar, foo  ]  ]', ['foo', ['bar', 'foo']]],

            ['[{ foo: {bar: foo} }]', [['foo' => ['bar' => 'foo']]]],

            ['[foo, [bar, [foo, [bar, foo]], foo]]', ['foo', ['bar', ['foo', ['bar', 'foo']], 'foo']]],

            ['[foo, {bar: foo, foo: [foo, {bar: foo}]}, [foo, {bar: foo}]]', ['foo', ['bar' => 'foo', 'foo' => ['foo', ['bar' => 'foo']]], ['foo', ['bar' => 'foo']]]],

            ['[foo, bar: { foo: bar }]', ['foo', '1' => ['bar' => ['foo' => 'bar']]]],
            ['[foo, \'@foo.baz\', { \'%foo%\': \'foo is %foo%\', bar: \'%foo%\' }, true, \'@service_container\']', ['foo', '@foo.baz', ['%foo%' => 'foo is %foo%', 'bar' => '%foo%'], true, '@service_container']],

            ['[ foo: { bar: [ \'foobar\', 12 ] } ]', [['foo' => ['bar' => ['foobar', 12]]]]],
            ['[ foo: { bar: \'foobar\', baz: false } ]', [['foo' => ['bar' => 'foobar', 'baz' => false]]]],
            ['[ foo: { bar: [ \'foobar\', 12 ], baz: true } ]', [['foo' => ['bar' => ['foobar', 12], 'baz' => true]]]],
            ['[ foo: [ bar, \'baz, qux\' ], baz: ~ ]', [['foo' => ['bar', 'baz, qux']], ['baz' => null]]],
            ['[ foo: [ bar, ~ ] ]', [['foo' => ['bar', null]]]],
            ['[ foo: { bar: "baz, ]" }, qux ]', [['foo' => ['bar' => 'baz, ]']], 'qux']],
            ['[ foo: [ "bar, ]", \'baz, ]\', qux"quux\'s ] ]', [['foo' => ['bar, ]', 'baz, ]', 'qux"quux\'s']]]],
            ['[ foo: [ \'bar\'\'s, baz\', "qux\\", quux" ] ]', [['foo' => ["bar's, baz", 'qux", quux']]]],
            ['[ foo: [ bar: &anchor baz ], qux: *anchor ]', [['foo' => [['bar' => 'baz']]], ['qux' => 'baz']]],
            ['[ foo: [ '.str_repeat('bar:', 150).'baz"qux ] ]', [['foo' => [str_repeat('bar:', 150).'baz"qux']]]],
            ['[ foo: :bar, "baz"::qux ]', [['foo' => ':bar'], ['baz' => ':qux']]],

            // single pair mappings with a quoted key
            ['["foo": bar]', [['foo' => 'bar']]],
            ["['foo' : bar]", [['foo' => 'bar']]],
            ['["foo":bar]', [['foo' => 'bar']]],
            ['[ "foo" : bar, baz ]', [['foo' => 'bar'], 'baz']],
            ["[ 'foo': \"bar\", 'baz': 'qux' ]", [['foo' => 'bar'], ['baz' => 'qux']]],
            ["[ 'foo' : [ bar, baz ], qux ]", [['foo' => ['bar', 'baz']], 'qux']],
            ['[ "foo" : { bar: baz }, qux: quux ]', [['foo' => ['bar' => 'baz']], ['qux' => 'quux']]],
            ['[ "foo" : bar, ]', [['foo' => 'bar']]],
            ["[ 'foo, bar' : baz, [ 'qux' : quux ] ]", [['foo, bar' => 'baz'], [['qux' => 'quux']]]],
            ['[ "foo": &anchor bar, "baz": *anchor ]', [['foo' => 'bar'], ['baz' => 'bar']]],

            // Binary string not utf8-compliant but starting with and utf8-equivalent "&" character
            ['{ uid: !!binary Ju0Yh+uqSXOagJZFTlUt8g== }', ['uid' => hex2bin('26ed1887ebaa49739a8096454e552df2')]],
        ];
    }

    public static function getTestsForParseWithMapObjects()
    {
        return [
            ['', ''],
            ['null', null],
            ['false', false],
            ['true', true],
            ['12', 12],
            ['-12', -12],
            ['"quoted string"', 'quoted string'],
            ["'quoted string'", 'quoted string'],
            ['12.30e+02', 12.30e+02],
            ['0x4D2', 0x4D2],
            ['0o2333', 0o2333],
            ['.Inf', -log(0)],
            ['-.Inf', log(0)],
            ["'686e444'", '686e444'],
            ['686e444', 646e444],
            ['123456789123456789123456789123456789', '123456789123456789123456789123456789'],
            ['"foo\r\nbar"', "foo\r\nbar"],
            ["'foo#bar'", 'foo#bar'],
            ["'foo # bar'", 'foo # bar'],
            ["'#cfcfcf'", '#cfcfcf'],
            ['::form_base.html.twig', '::form_base.html.twig'],

            ['2007-10-30', gmmktime(0, 0, 0, 10, 30, 2007)],
            ['2007-10-30T02:59:43Z', gmmktime(2, 59, 43, 10, 30, 2007)],
            ['2007-10-30 02:59:43 Z', gmmktime(2, 59, 43, 10, 30, 2007)],
            ['1960-10-30 02:59:43 Z', gmmktime(2, 59, 43, 10, 30, 1960)],
            ['1730-10-30T02:59:43Z', \PHP_INT_SIZE === 4 ? '-7547547617' : gmmktime(2, 59, 43, 10, 30, 1730)],

            ['"a \\"string\\" with \'quoted strings inside\'"', 'a "string" with \'quoted strings inside\''],
            ["'a \"string\" with ''quoted strings inside'''", 'a "string" with \'quoted strings inside\''],

            // sequences
            // urls are no key value mapping. see #3609. Valid yaml "key: value" mappings require a space after the colon
            ['[foo, http://urls.are/no/mappings, false, null, 12]', ['foo', 'http://urls.are/no/mappings', false, null, 12]],
            ['[  foo  ,   bar , false  ,  null     ,  12  ]', ['foo', 'bar', false, null, 12]],
            ['[\'foo,bar\', \'foo bar\']', ['foo,bar', 'foo bar']],

            // mappings
            ['{foo: bar,bar: foo,"false": false,"null": null,integer: 12}', (object) ['foo' => 'bar', 'bar' => 'foo', 'false' => false, 'null' => null, 'integer' => 12], Yaml::PARSE_OBJECT_FOR_MAP],
            ['{ foo  : bar, bar : foo,  "false"  :   false,  "null"  :   null,  integer :  12  }', (object) ['foo' => 'bar', 'bar' => 'foo', 'false' => false, 'null' => null, 'integer' => 12], Yaml::PARSE_OBJECT_FOR_MAP],
            ['{foo: \'bar\', bar: \'foo: bar\'}', (object) ['foo' => 'bar', 'bar' => 'foo: bar']],
            ['{\'foo\': \'bar\', "bar": \'foo: bar\'}', (object) ['foo' => 'bar', 'bar' => 'foo: bar']],
            ['{\'foo\'\'\': \'bar\', "bar\"": \'foo: bar\'}', (object) ['foo\'' => 'bar', 'bar"' => 'foo: bar']],
            ['{\'foo: \': \'bar\', "bar: ": \'foo: bar\'}', (object) ['foo: ' => 'bar', 'bar: ' => 'foo: bar']],
            ['{"foo:bar": "baz"}', (object) ['foo:bar' => 'baz']],
            ['{"foo":"bar"}', (object) ['foo' => 'bar']],
            ['{foo bar: baz, foo qux: quux}', (object) ['foo bar' => 'baz', 'foo qux' => 'quux']],

            // nested sequences and mappings
            ['[foo, [bar, foo]]', ['foo', ['bar', 'foo']]],
            ['[foo, {bar: foo}]', ['foo', (object) ['bar' => 'foo']]],
            ['{ foo: {bar: foo} }', (object) ['foo' => (object) ['bar' => 'foo']]],
            ['{ foo: [bar, foo] }', (object) ['foo' => ['bar', 'foo']]],

            ['[  foo, [  bar, foo  ]  ]', ['foo', ['bar', 'foo']]],

            ['[{ foo: {bar: foo} }]', [(object) ['foo' => (object) ['bar' => 'foo']]]],

            ['[foo, [bar, [foo, [bar, foo]], foo]]', ['foo', ['bar', ['foo', ['bar', 'foo']], 'foo']]],

            ['[foo, {bar: foo, foo: [foo, {bar: foo}]}, [foo, {bar: foo}]]', ['foo', (object) ['bar' => 'foo', 'foo' => ['foo', (object) ['bar' => 'foo']]], ['foo', (object) ['bar' => 'foo']]]],

            ['[foo, bar: { foo: bar }]', ['foo', '1' => (object) ['bar' => (object) ['foo' => 'bar']]]],
            ['[foo, \'@foo.baz\', { \'%foo%\': \'foo is %foo%\', bar: \'%foo%\' }, true, \'@service_container\']', ['foo', '@foo.baz', (object) ['%foo%' => 'foo is %foo%', 'bar' => '%foo%'], true, '@service_container']],

            ['{}', new \stdClass()],
            ['{ foo  : bar, bar : {}  }', (object) ['foo' => 'bar', 'bar' => new \stdClass()]],
            ['{ foo  : [], bar : {}  }', (object) ['foo' => [], 'bar' => new \stdClass()]],
            ['{foo: \'bar\', bar: {} }', (object) ['foo' => 'bar', 'bar' => new \stdClass()]],
            ['{\'foo\': \'bar\', "bar": {}}', (object) ['foo' => 'bar', 'bar' => new \stdClass()]],
            ['{\'foo\': \'bar\', "bar": \'{}\'}', (object) ['foo' => 'bar', 'bar' => '{}']],

            ['[foo, [{}, {}]]', ['foo', [new \stdClass(), new \stdClass()]]],
            ['[foo, [[], {}]]', ['foo', [[], new \stdClass()]]],
            ['[foo, [[{}, {}], {}]]', ['foo', [[new \stdClass(), new \stdClass()], new \stdClass()]]],
            ['[foo, {bar: {}}]', ['foo', '1' => (object) ['bar' => new \stdClass()]]],

            ['[ foo: { bar: [ \'foobar\', 12 ] } ]', [(object) ['foo' => (object) ['bar' => ['foobar', 12]]]]],
            ['[ foo: { bar: \'foobar\', baz: false } ]', [(object) ['foo' => (object) ['bar' => 'foobar', 'baz' => false]]]],
            ['[ foo: { bar: [ \'foobar\', 12 ], baz: true } ]', [(object) ['foo' => (object) ['bar' => ['foobar', 12], 'baz' => true]]]],
        ];
    }

    public static function getTestsForDump()
    {
        return [
            ['null', null],
            ['false', false],
            ['true', true],
            ['12', 12],
            ["'1_2'", '1_2'],
            ['_12', '_12'],
            ["'12_'", '12_'],
            ["'+1_2'", '+1_2'],
            ["'1_2.5'", '1_2.5'],
            ["'+1_2.5'", '+1_2.5'],
            ["{ '1_2.5': foo }", ['1_2.5' => 'foo']],
            ["'quoted string'", 'quoted string'],
            ['1230.0', 12.30e+02],
            ['1.23E+45', 12.30e+44],
            ['0.30000000000000004', 0.1 + 0.2],
            ['1.2345678901234568E+17', 123456789012345678.0],
            ['1234', 0x4D2],
            ['1243', 0o2333],
            ["'0x_4_D_2_'", '0x_4_D_2_'],
            ['0X4D2', '0X4D2'],
            ["'0_2_3_3_3'", '0_2_3_3_3'],
            ["'0o2333'", '0o2333'],
            ["'+0o2333'", '+0o2333'],
            ["'0o_2_3_3_3'", '0o_2_3_3_3'],
            ['0O2333', '0O2333'],
            ['.Inf', -log(0)],
            ['-.Inf', log(0)],
            ["'.inf'", '.inf'],
            ["'.Inf'", '.Inf'],
            ["'.INF'", '.INF'],
            ["'+.inf'", '+.inf'],
            ["'+.Inf'", '+.Inf'],
            ["'+.INF'", '+.INF'],
            ['+.iNf', '+.iNf'],
            ["'.nan'", '.nan'],
            ["'.NaN'", '.NaN'],
            ["'.NAN'", '.NAN'],
            ["'686e444'", '686e444'],
            ['"foo\r\nbar"', "foo\r\nbar"],
            ["'foo#bar'", 'foo#bar'],
            ["'foo # bar'", 'foo # bar'],
            ["'#cfcfcf'", '#cfcfcf'],

            ["\"isn't it a nice single quote\"", "isn't it a nice single quote"],
            ['\'this is "double quoted"\'', 'this is "double quoted"'],
            ["\"one double, four single quotes: \\\"''''\"", 'one double, four single quotes: "\'\'\'\''],
            ['\'four double, one single quote: """"\'\'\'', 'four double, one single quote: """"\''],
            ["'a \"string\" with ''quoted strings inside'''", 'a "string" with \'quoted strings inside\''],

            ["'-dash'", '-dash'],
            ["'-'", '-'],
            ["'---'", '---'],
            ["'...'", '...'],

            // Pre-YAML-1.2 booleans
            ["'y'", 'y'],
            ["'n'", 'n'],
            ["'yes'", 'yes'],
            ["'no'", 'no'],
            ["'on'", 'on'],
            ["'off'", 'off'],

            // sequences
            ['[foo, bar, false, null, 12]', ['foo', 'bar', false, null, 12]],
            ['[\'foo,bar\', \'foo bar\']', ['foo,bar', 'foo bar']],

            // mappings
            ['{}', []],
            ['{ foo: {} }', ['foo' => []]],
            ['{ foo: bar, bar: foo, \'false\': false, \'null\': null, integer: 12 }', ['foo' => 'bar', 'bar' => 'foo', 'false' => false, 'null' => null, 'integer' => 12]],
            ['{ foo: bar, bar: \'foo: bar\' }', ['foo' => 'bar', 'bar' => 'foo: bar']],

            // nested sequences and mappings
            ['[foo, [bar, foo]]', ['foo', ['bar', 'foo']]],

            ['[foo, [bar, [foo, [bar, foo]], foo]]', ['foo', ['bar', ['foo', ['bar', 'foo']], 'foo']]],

            ['{ foo: { bar: foo } }', ['foo' => ['bar' => 'foo']]],

            ['[foo, { bar: foo }]', ['foo', ['bar' => 'foo']]],

            ['[foo, { bar: foo, foo: [foo, { bar: foo }] }, [foo, { bar: foo }]]', ['foo', ['bar' => 'foo', 'foo' => ['foo', ['bar' => 'foo']]], ['foo', ['bar' => 'foo']]]],

            ['[foo, \'@foo.baz\', { \'%foo%\': \'foo is %foo%\', bar: \'%foo%\' }, true, \'@service_container\']', ['foo', '@foo.baz', ['%foo%' => 'foo is %foo%', 'bar' => '%foo%'], true, '@service_container']],

            ['{ foo: { bar: { 1: 2, baz: 3 } } }', ['foo' => ['bar' => [1 => 2, 'baz' => 3]]]],

            // numeric strings with trailing whitespaces
            ["'0123 '", '0123 '],
            ['"0123\f"', "0123\f"],
            ['"0123\n"', "0123\n"],
            ['"0123\r"', "0123\r"],
            ['"0123\t"', "0123\t"],
            ['"0123\v"', "0123\v"],

            // whitespaces
            'ideographic space' => ["'　'", '　'],
            'ideographic space surrounded by characters' => ["'a　b'", 'a　b'],
        ];
    }

    #[DataProvider('getTimestampTests')]
    public function testParseTimestampAsUnixTimestampByDefault(string $yaml, int $year, int $month, int $day, int $hour, int $minute, int $second, int $microsecond, string $timezone)
    {
        $expectedDate = (new \DateTimeImmutable($yaml, new \DateTimeZone('UTC')))->format('U');
        $this->assertSame($microsecond ? (float) "$expectedDate.$microsecond" : (int) $expectedDate, Inline::parse($yaml));
    }

    #[DataProvider('getTimestampTests')]
    public function testParseTimestampAsDateTimeObject(string $yaml, int $year, int $month, int $day, int $hour, int $minute, int $second, int $microsecond, string $timezone)
    {
        $expected = (new \DateTimeImmutable($yaml))
            ->setTimeZone(new \DateTimeZone('UTC'))
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second, $microsecond);

        $date = Inline::parse($yaml, Yaml::PARSE_DATETIME);
        $this->assertEquals($expected, $date);
        $this->assertSame($timezone, $date->format('O'));
    }

    #[DataProvider('getTimestampTests')]
    public function testParseTimestampAsString(string $yaml, int $year, int $month, int $day, int $hour, int $minute, int $second, int $microsecond, string $timezone)
    {
        $this->assertSame($yaml, Inline::parse($yaml, Yaml::PARSE_DATETIME_AS_STRING));
        $this->assertSame(['nested' => [$yaml]], Inline::parse("{nested: [$yaml]}", Yaml::PARSE_DATETIME_AS_STRING));
    }

    public function testParseInvalidDateAsString()
    {
        $this->assertSame('2024-50-50', Inline::parse('2024-50-50', Yaml::PARSE_DATETIME_AS_STRING));
    }

    public function testParseTimestampBeforeUnixEpochAsUnixTimestamp()
    {
        $this->assertSame(-1.5, Inline::parse('1969-12-31T23:59:58.5Z'));
        $this->assertSame(-2, Inline::parse('1969-12-31T23:59:58Z'));
    }

    public static function getTimestampTests(): array
    {
        return [
            'canonical' => ['2001-12-15T02:59:43.1Z', 2001, 12, 15, 2, 59, 43, 100000, '+0000'],
            'ISO-8601' => ['2001-12-15t21:59:43.10-05:00', 2001, 12, 16, 2, 59, 43, 100000, '-0500'],
            'spaced' => ['2001-12-15 21:59:43.10 -5', 2001, 12, 16, 2, 59, 43, 100000, '-0500'],
            'positive half hour' => ['2024-03-01T00:15:00+05:30', 2024, 2, 29, 18, 45, 0, 0, '+0530'],
            'negative half hour' => ['2023-12-31T23:45:00-03:30', 2024, 1, 1, 3, 15, 0, 0, '-0330'],
            'quarter hour' => ['2024-01-01T05:30:00+05:45', 2023, 12, 31, 23, 45, 0, 0, '+0545'],
            'date' => ['2001-12-15', 2001, 12, 15, 0, 0, 0, 0, '+0000'],
        ];
    }

    #[DataProvider('getTimestampTests')]
    public function testParseNestedTimestampListAsDateTimeObject(string $yaml, int $year, int $month, int $day, int $hour, int $minute, int $second, int $microsecond, string $timezone)
    {
        $expected = (new \DateTimeImmutable($yaml))
            ->setTimeZone(new \DateTimeZone('UTC'))
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second, $microsecond);

        $expectedNested = ['nested' => [$expected]];
        $yamlNested = "{nested: [$yaml]}";

        $this->assertEquals($expectedNested, Inline::parse($yamlNested, Yaml::PARSE_DATETIME));
    }

    public function testParseInvalidDate()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/^The date "2024-50-50" could not be parsed as it is an invalid date.*/');

        Inline::parse('2024-50-50', Yaml::PARSE_DATETIME);
    }

    #[DataProvider('getDateTimeDumpTests')]
    public function testDumpDateTime($dateTime, $expected)
    {
        $this->assertSame($expected, Inline::dump($dateTime));
    }

    #[DataProvider('getNumericKeyData')]
    public function testDumpNumericKeyAsString(array|int $input, int $flags, string $expected)
    {
        $this->assertSame($expected, Inline::dump($input, $flags));
    }

    public static function getNumericKeyData()
    {
        yield 'Int with flag' => [
            200,
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            '200',
        ];

        yield 'Int key with flag' => [
            [200 => 'foo'],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '200': foo }",
        ];

        yield 'Int value with flag' => [
            [200 => 200],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '200': 200 }",
        ];

        yield 'String key with flag' => [
            ['200' => 'foo'],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '200': foo }",
        ];

        yield 'Mixed with flag' => [
            [42 => 'a', 'b' => 'c', 'd' => 43],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '42': a, b: c, d: 43 }",
        ];

        yield 'Auto-index with flag' => [
            ['a', 'b', 42],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            '[a, b, 42]',
        ];

        yield 'Complex mixed array with flag' => [
            [
                42 => [
                    'foo' => 43,
                    44 => 'bar',
                ],
                45 => 'baz',
                46,
            ],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            "{ '42': { foo: 43, '44': bar }, '45': baz, '46': 46 }",
        ];

        yield 'Int tagged value with flag' => [
            [
                'count' => new TaggedValue('number', 5),
            ],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            '{ count: !number 5 }',
        ];

        yield 'Array tagged value with flag' => [
            [
                'user' => new TaggedValue('metadata', [
                    'john',
                    42,
                ]),
            ],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            '{ user: !metadata [john, 42] }',
        ];

        $arrayObject = new \ArrayObject();
        $arrayObject['foo'] = 'bar';
        $arrayObject[42] = 'baz';
        $arrayObject['baz'] = 43;

        yield 'Object value with flag' => [
            [
                'user' => $arrayObject,
            ],
            Yaml::DUMP_NUMERIC_KEY_AS_STRING | Yaml::DUMP_OBJECT_AS_MAP,
            "{ user: { foo: bar, '42': baz, baz: 43 } }",
        ];
    }

    public function testDumpUnitEnum()
    {
        $this->assertSame("!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::BAR", Inline::dump(FooUnitEnum::BAR));
    }

    public function testParseUnitEnumCases()
    {
        $this->assertSame(FooUnitEnum::cases(), Inline::parse("!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum", Yaml::PARSE_CONSTANT));
    }

    public function testParseUnitEnum()
    {
        $this->assertSame(FooUnitEnum::BAR, Inline::parse("!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooUnitEnum::BAR", Yaml::PARSE_CONSTANT));
    }

    public function testParseBackedEnumValue()
    {
        $this->assertSame(FooBackedEnum::BAR->value, Inline::parse("!php/enum Symfony\Component\Yaml\Tests\Fixtures\FooBackedEnum::BAR->value", Yaml::PARSE_CONSTANT));
    }

    public function testParseEnumAsMappingKeyThrowsException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Non-string keys are not supported. Quote your evaluable mapping keys instead');

        Inline::parse("{!php/const Symfony\Component\Yaml\Tests\Fixtures\FooBackedEnum::BAR: 1}", Yaml::PARSE_CONSTANT);
    }

    public function testParsePhpConstantAndEnumAsMappingKeysInSequence()
    {
        $this->assertSame([[\PHP_INT_MAX => 'foo'], ['bar' => 'baz']], Inline::parse("[!php/const PHP_INT_MAX: foo, !php/enum Symfony\Component\Yaml\Tests\Fixtures\FooBackedEnum::BAR->value: baz]", Yaml::PARSE_CONSTANT));
    }

    public static function getDateTimeDumpTests()
    {
        $tests = [];

        $dateTime = new \DateTimeImmutable('2001-12-15 21:59:43', new \DateTimeZone('UTC'));
        $tests['date-time-utc'] = [$dateTime, '2001-12-15T21:59:43+00:00'];

        $dateTime = new \DateTimeImmutable('2001-07-15 21:59:43', new \DateTimeZone('Europe/Berlin'));
        $tests['immutable-date-time-europe-berlin'] = [$dateTime, '2001-07-15T21:59:43+02:00'];

        return $tests;
    }

    #[DataProvider('getBinaryData')]
    public function testParseBinaryData($data)
    {
        $this->assertSame('Hello world', Inline::parse($data));
    }

    public static function getBinaryData()
    {
        return [
            'enclosed with double quotes' => ['!!binary "SGVsbG8gd29ybGQ="'],
            'enclosed with single quotes' => ["!!binary 'SGVsbG8gd29ybGQ='"],
            'containing spaces' => ['!!binary  "SGVs bG8gd 29ybGQ="'],
        ];
    }

    #[DataProvider('getBinaryDataThatLooksLikeOtherScalars')]
    public function testParseBinaryDataThatLooksLikeOtherScalars(string $data, mixed $expected)
    {
        $this->assertSame($expected, Inline::parse($data));
    }

    public static function getBinaryDataThatLooksLikeOtherScalars(): iterable
    {
        yield 'boolean' => ['!!binary true', base64_decode('true')];
        yield 'null' => ['!!binary NULL', base64_decode('NULL')];
        yield 'hexadecimal' => ['!!binary 0x10', base64_decode('0x10')];
        yield 'octal' => ['!!binary 0o12', base64_decode('0o12')];
        yield 'exponent' => ['!!binary 1e10', base64_decode('1e10')];
        yield 'containing spaces' => ['!!binary tr ue', base64_decode('true')];
        yield 'quoted' => ['!!binary "null"', base64_decode('null')];
        yield 'in a sequence' => ['[!!binary true, !!binary null]', [base64_decode('true'), base64_decode('null')]];
        yield 'containing a colon in a sequence' => ['[!!binary Zm9vOiBiYXI=]', ['foo: bar']];
        yield 'in a mapping' => ['{ a: !!binary 0x10 }', ['a' => base64_decode('0x10')]];
        yield 'as a mapping key' => ['{ !!binary true: a }', [base64_decode('true') => 'a']];
    }

    #[DataProvider('getInvalidBinaryData')]
    public function testParseInvalidBinaryData($data, $expectedMessage)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches($expectedMessage);

        Inline::parse($data);
    }

    public static function getInvalidBinaryData()
    {
        return [
            'length not a multiple of four' => ['!!binary "SGVsbG8d29ybGQ="', '/The normalized base64 encoded data \(data without whitespace characters\) length must be a multiple of four \(\d+ bytes given\)/'],
            'invalid characters' => ['!!binary "SGVsbG8#d29ybGQ="', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'too many equals characters' => ['!!binary "SGVsbG8gd29yb==="', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'misplaced equals character' => ['!!binary "SGVsbG8gd29ybG=Q"', '/The base64 encoded data \(.*\) contains invalid characters/'],
            'unparsable scalar value' => ['!!binary !php/object a', '/The base64 encoded data \(!php\/objecta\) contains invalid characters/'],
            'not a number' => ['!!binary .nan', '/The base64 encoded data \(\.nan\) contains invalid characters/'],
            'characters after the closing quote' => ['!!binary "SGVsbG8=" d29ybGQ=', '/Unexpected characters near "d29ybGQ="/'],
        ];
    }

    public function testNotSupportedMissingValue()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "{this, is not, supported}" at line 1.');
        Inline::parse('{this, is not, supported}');
    }

    public function testNotSupportedMissingValueBeforeAKey()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "{foo, bar: baz}" at line 1.');
        Inline::parse('{foo, bar: baz}');
    }

    public function testNotSupportedMissingValueBeforeAMapping()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "[{foo}, {bar: baz}]" at line 1.');
        Inline::parse('[{foo}, {bar: baz}]');
    }

    public function testComplexMappingKeyThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 1 (near "{? foo: bar}").');
        Inline::parse('{? foo: bar}');
    }

    public function testSequenceAsMappingKeyThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 1 (near "{[foo]: bar}").');
        Inline::parse('{[foo]: bar}');
    }

    public function testMappingAsMappingKeyThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Complex mappings are not supported at line 1 (near "{&a {foo: bar}: baz}").');
        Inline::parse('{&a {foo: bar}: baz}');
    }

    public function testUnterminatedSequenceEndingWithTag()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "[!foo"');

        Inline::parse('[!foo', Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testUnterminatedMappingEndingWithTag()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "{foo: !bar"');

        Inline::parse('{foo: !bar', Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testUnterminatedSequenceEndingWithAnchor()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "[&:"');

        Inline::parse('[&:');
    }

    public function testUnterminatedMappingEndingWithAnchor()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "{foo: &bar"');

        Inline::parse('{foo: &bar');
    }

    public function testUnterminatedMappingEndingWithKeyAnchor()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Malformed inline YAML string: "{&foo"');

        Inline::parse('{&foo');
    }

    public function testVeryLongQuotedStrings()
    {
        $longStringWithQuotes = str_repeat("x\r\n\\\"x\"x", 1000);

        $yamlString = Inline::dump(['longStringWithQuotes' => $longStringWithQuotes]);
        $arrayFromYaml = Inline::parse($yamlString);

        $this->assertEquals($longStringWithQuotes, $arrayFromYaml['longStringWithQuotes']);
    }

    #[DataProvider('getLongNumberLikeStrings')]
    public function testDumpLongNumberLikeStrings(string $value)
    {
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame($value, Inline::dump($value));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    #[DataProvider('getLongNumberLikeStrings')]
    public function testParseLongNumberLikeStrings(string $value)
    {
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame($value, Inline::parse($value));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public static function getLongNumberLikeStrings(): iterable
    {
        yield 'integer part' => [str_repeat('1', 5000).'z'];
        yield 'underscores' => ['1'.str_repeat('_', 5000).'.z'];
        yield 'fractional part' => ['1.'.str_repeat('1', 5000).'z'];
        yield 'signed' => ['+'.str_repeat('1', 5000).'z'];
    }

    public function testParseTimestampLikeStringWithLongFraction()
    {
        $value = '2001-12-14t21:59:43.'.str_repeat('1', 5000).'z';
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame($value, Inline::parse($value));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public function testMappingKeysCannotBeOmitted()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing mapping key');
        Inline::parse('{: foo}');
    }

    #[DataProvider('getTestsForNullValues')]
    public function testParseMissingMappingValueAsNull($yaml, $expected)
    {
        $this->assertSame($expected, Inline::parse($yaml));
    }

    public static function getTestsForNullValues()
    {
        return [
            'null before closing curly brace' => ['{foo:}', ['foo' => null]],
            'null before comma' => ['{foo:, bar: baz}', ['foo' => null, 'bar' => 'baz']],
        ];
    }

    public function testTheEmptyStringIsAValidMappingKey()
    {
        $this->assertSame(['' => 'foo'], Inline::parse('{ "": foo }'));
    }

    #[DataProvider('getNotPhpCompatibleMappingKeyData')]
    public function testImplicitStringCastingOfMappingKeysThrowsException(string $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Implicit casting of incompatible mapping keys to strings is not supported. Quote your evaluable mapping keys instead');
        Inline::parse($yaml);
    }

    public static function getNotPhpCompatibleMappingKeyData()
    {
        return [
            'boolean-true' => ['{true: "foo"}'],
            'boolean-false' => ['{false: "foo"}'],
            'null' => ['{null: "foo"}'],
            'float' => ['{0.25: "foo"}'],
        ];
    }

    public function testBuiltInTagWithoutValueAsMappingKey()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Implicit casting of incompatible mapping keys to strings is not supported. Quote your evaluable mapping keys instead');

        Inline::parse('{!!str : foo}');
    }

    public function testBinaryMappingKey()
    {
        $value = ["a\x01b" => 'foo', "\xff" => ['bar' => "\xfe"]];

        $this->assertSame($value, Inline::parse('{ !!binary YQFi: foo, !!binary /w==: { bar: !!binary /g== } }'));
        $this->assertSame($value, Inline::parse(Inline::dump($value)));
        $this->assertSame(['<<' => ['k' => 'v']], Inline::parse('{ !!binary PDw=: { k: v } }'));
    }

    public function testParseBinaryKeyStartingWithNulByteWithMapObjectsThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Mapping keys starting with a NUL byte are not supported with the "Yaml::PARSE_OBJECT_FOR_MAP" flag');

        Inline::parse('{ !!binary AGE=: 1 }', Yaml::PARSE_OBJECT_FOR_MAP);
    }

    public function testTagWithoutValueInSequence()
    {
        $value = Inline::parse('[!foo]', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value[0]);
        $this->assertSame('foo', $value[0]->getTag());
        $this->assertSame('', $value[0]->getValue());
    }

    public function testTagWithEmptyValueInSequence()
    {
        $value = Inline::parse('[!foo ""]', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value[0]);
        $this->assertSame('foo', $value[0]->getTag());
        $this->assertSame('', $value[0]->getValue());
    }

    public function testTagWithoutValueInMapping()
    {
        $value = Inline::parse('{foo: !bar}', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value['foo']);
        $this->assertSame('bar', $value['foo']->getTag());
        $this->assertSame('', $value['foo']->getValue());
    }

    #[DataProvider('provideNonSpecificTagInMappingCases')]
    public function testNonSpecificTagInMappingIsNotWrappedInTaggedValue(string $yaml, array $expected, int $flags = 0)
    {
        $this->assertSame($expected, Inline::parse($yaml, $flags));
    }

    public static function provideNonSpecificTagInMappingCases(): iterable
    {
        yield 'scalar' => ['{ a: ! 123 }', ['a' => '123']];
        yield 'scalar with custom tags enabled' => ['{ a: ! 123 }', ['a' => '123'], Yaml::PARSE_CUSTOM_TAGS];
        yield 'nested sequence' => ['{ a: ! [1, 2] }', ['a' => [1, 2]]];
        yield 'nested mapping' => ['{ a: ! { b: 1 } }', ['a' => ['b' => 1]]];
        yield 'anchored null' => ['{ a: ! &ref }', ['a' => null]];
    }

    public function testTagWithEmptyValueInMapping()
    {
        $value = Inline::parse('{foo: !bar ""}', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value['foo']);
        $this->assertSame('bar', $value['foo']->getTag());
        $this->assertSame('', $value['foo']->getValue());
    }

    public function testTagWithQuotedInteger()
    {
        $value = Inline::parse('!number "5"', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value);
        $this->assertSame('number', $value->getTag());
        $this->assertSame('5', $value->getValue());
    }

    public function testTagWithUnquotedInteger()
    {
        $value = Inline::parse('!number 5', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertInstanceOf(TaggedValue::class, $value);
        $this->assertSame('number', $value->getTag());
        $this->assertSame(5, $value->getValue());
    }

    public function testTaggedScalarsInFlowSequence()
    {
        $values = Inline::parse('[!number 5, !number "5", !flag false, !empty, !value null]', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSame(5, $values[0]->getValue());
        $this->assertSame('5', $values[1]->getValue());
        $this->assertFalse($values[2]->getValue());
        $this->assertSame('', $values[3]->getValue());
        $this->assertNull($values[4]->getValue());
    }

    public function testTaggedScalarsInFlowMapping()
    {
        $values = Inline::parse('{count: !number 0, enabled: !flag false, label: !text "false", other: !value null}', Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSame(0, $values['count']->getValue());
        $this->assertFalse($values['enabled']->getValue());
        $this->assertSame('false', $values['label']->getValue());
        $this->assertNull($values['other']->getValue());
    }

    public function testUnfinishedInlineMap()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage("Unexpected end of line, expected one of \",}\n\" at line 1 (near \"{abc: 'def'\").");
        Inline::parse("{abc: 'def'");
    }

    public function testQuotedScalarFollowedByUnexpectedCharactersInSequence()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected characters ( b]) at line 1 (near "[\'a\' b]").');
        Inline::parse("['a' b]");
    }

    #[DataProvider('getTestsForOctalNumbers')]
    public function testParseOctalNumbers($expected, $yaml)
    {
        self::assertSame($expected, Inline::parse($yaml));
    }

    public static function getTestsForOctalNumbers()
    {
        return [
            'positive octal number' => [28, '0o34'],
            'positive octal number with sign' => [28, '+0o34'],
            'negative octal number' => [-28, '-0o34'],
        ];
    }

    #[DataProvider('getTestsForOctalNumbersYaml11Notation')]
    public function testParseOctalNumbersYaml11Notation(string $expected, string $yaml)
    {
        self::assertSame($expected, Inline::parse($yaml));
    }

    public static function getTestsForOctalNumbersYaml11Notation()
    {
        return [
            'positive octal number' => ['034', '034'],
            'positive octal number with separator' => ['02333', '0_2_3_3_3'],
            'negative octal number' => ['-034', '-034'],
            'invalid positive octal number' => ['0123456789', '0123456789'],
            'invalid negative octal number' => ['-0123456789', '-0123456789'],
        ];
    }

    #[DataProvider('phpObjectTagWithEmptyValueProvider')]
    public function testPhpObjectWithEmptyValue(string $value)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing value for tag "!php/object" at line 1 (near "!php/object").');

        Inline::parse($value, Yaml::PARSE_OBJECT);
    }

    public static function phpObjectTagWithEmptyValueProvider()
    {
        return [
            ['!php/object'],
            ['!php/object '],
            ['!php/object  '],
            ['[!php/object]'],
            ['[!php/object ]'],
            ['[!php/object  , foo]'],
        ];
    }

    #[DataProvider('phpConstTagWithEmptyValueProvider')]
    public function testPhpConstTagWithEmptyValue(string $value)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing value for tag "!php/const" at line 1 (near "!php/const").');

        Inline::parse($value, Yaml::PARSE_CONSTANT);
    }

    #[DataProvider('phpConstTagWithEmptyValueProvider')]
    public function testPhpEnumTagWithEmptyValue(string $value)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Missing value for tag "!php/enum" at line 1 (near "!php/enum").');

        Inline::parse(str_replace('!php/const', '!php/enum', $value), Yaml::PARSE_CONSTANT);
    }

    public static function phpConstTagWithEmptyValueProvider()
    {
        return [
            ['!php/const'],
            ['!php/const '],
            ['!php/const  '],
            ['[!php/const]'],
            ['[!php/const ]'],
            ['[!php/const  , foo]'],
            ['{!php/const: foo}'],
            ['{!php/const : foo}'],
            ['{!php/const  : foo, bar: ccc}'],
        ];
    }

    public function testParseCommentNotPrefixedBySpaces()
    {
        self::assertSame('foo', Inline::parse('"foo"#comment'));
    }

    public function testParseUnquotedStringContainingHashTagNotPrefixedBySpace()
    {
        self::assertSame('foo#nocomment', Inline::parse('foo#nocomment'));
    }

    #[DataProvider('unquotedExclamationMarkThrowsProvider')]
    public function testUnquotedExclamationMarkThrows(string $value)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/^Using the unquoted scalar value "!" is not supported\. You must quote it at line 1 \(near "/');

        Inline::parse($value);
    }

    public static function unquotedExclamationMarkThrowsProvider()
    {
        return [
            ['!'],
            ['! '],
            ['!  '],
            [' ! '],
            ['[!]'],
            ['[! ]'],
            ['[!  ]'],
            ['[!, "foo"]'],
            ['["foo", !, "ccc"]'],
            ['{foo: !}'],
            ['{foo:     !}'],
            ['{foo: !, bar: "ccc"}'],
            ['{bar: "ccc", foo: ! }'],
            ['!]]]'],
            ['!}'],
            ['!,}foo,]'],
            ['! [!]'],
        ];
    }

    #[DataProvider('quotedExclamationMarkProvider')]
    public function testQuotedExclamationMark($expected, string $value)
    {
        $this->assertSame($expected, Inline::parse($value));
    }

    // This provider should stay consistent with unquotedExclamationMarkThrowsProvider
    public static function quotedExclamationMarkProvider()
    {
        return [
            ['!', '"!"'],
            ['! ', '"! "'],
            [' !', '" !"'],
            [' ! ', '" ! "'],
            [['!'], '["!"]'],
            [['!  '], '["!  "]'],
            [['!', 'foo'], '["!", "foo"]'],
            [['foo', '!', 'ccc'], '["foo", "!", "ccc"]'],
            [['foo' => '!'], '{foo: "!"}'],
            [['foo' => '    !'], '{foo: "    !"}'],
            [['foo' => '!', 'bar' => 'ccc'], '{foo: "!", bar: "ccc"}'],
            [['bar' => 'ccc', 'foo' => '! '], '{bar: "ccc", foo: "! "}'],
            ['!]]]', '"!]]]"'],
            ['!}', '"!}"'],
            ['!,}foo,]', '"!,}foo,]"'],
            [['!'], '! ["!"]'],
        ];
    }

    #[DataProvider('ideographicSpaceProvider')]
    public function testParseIdeographicSpace(string $yaml, string $expected)
    {
        $this->assertSame($expected, Inline::parse($yaml));
    }

    public static function ideographicSpaceProvider(): array
    {
        return [
            ["\u{3000}", '　'],
            ["'\u{3000}'", '　'],
            ["'a　b'", 'a　b'],
        ];
    }

    #[DataProvider('parseYamlProvider')]
    public function testParseYaml(string $yaml, mixed $expected)
    {
        $this->assertSame($expected, Inline::parse($yaml));
    }

    public static function parseYamlProvider(): iterable
    {
        yield 'single quoted tagged string' => ["!!str 'foo'", 'foo'];
        yield 'double quoted tagged string' => ['!!str "foo"', 'foo'];
        yield 'plain tagged string' => ['!!str foo', 'foo'];
        yield 'tagged string from a number' => ['!!str 1', '1'];

        yield 'empty null' => ['!!null', null];
        yield 'canonical null' => ['!!null null', null];
        yield 'capitalized null' => ['!!null Null', null];
        yield 'uppercase null' => ['!!null NULL', null];
        yield 'tilde null' => ['!!null ~', null];
        yield 'quoted null' => ['!!null "null"', null];

        yield 'canonical true' => ['!!bool true', true];
        yield 'capitalized true' => ['!!bool True', true];
        yield 'uppercase true' => ['!!bool TRUE', true];
        yield 'canonical false' => ['!!bool false', false];
        yield 'capitalized false' => ['!!bool False', false];
        yield 'uppercase false' => ['!!bool FALSE', false];
        yield 'quoted bool' => ['!!bool "true"', true];

        yield 'int' => ['!!int 1', 1];
        yield 'quoted int' => ['!!int "1"', 1];
        yield 'signed int' => ['!!int -42', -42];
        yield 'explicitly positive int' => ['!!int +42', 42];
        yield 'octal int' => ['!!int 0o17', 15];
        yield 'hexadecimal int' => ['!!int 0x1F', 31];

        yield 'float' => ['!!float 0.01', 0.01];
        yield 'quoted float' => ['!!float "0.01"', 0.01];
        yield 'float without fractional part' => ['!!float 1', 1.0];
        yield 'float without integer part' => ['!!float .5', 0.5];
        yield 'float with exponent' => ['!!float 1.2e3', 1200.0];
        yield 'positive infinity' => ['!!float .inf', \INF];
        yield 'negative infinity' => ['!!float -.INF', -\INF];
    }

    #[DataProvider('parseInvalidTaggedValueProvider')]
    public function testParseInvalidTaggedValue(string $yaml, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        Inline::parse($yaml);
    }

    public static function parseInvalidTaggedValueProvider(): iterable
    {
        // the core schema resolves booleans from "true" and "false" only, not from
        // the integers or the YAML 1.1 spellings that PHP would happily cast
        yield 'bool from int' => ['!!bool 1', 'The value "1" is not a valid "!!bool" value'];
        yield 'bool from negative int' => ['!!bool -1', 'The value "-1" is not a valid "!!bool" value'];
        yield 'bool from yes' => ['!!bool yes', 'The value "yes" is not a valid "!!bool" value'];
        yield 'bool from on' => ['!!bool on', 'The value "on" is not a valid "!!bool" value'];
        yield 'bool with mixed case' => ['!!bool tRue', 'The value "tRue" is not a valid "!!bool" value'];

        yield 'null from a word' => ['!!null foo', 'The value "foo" is not a valid "!!null" value'];

        yield 'int from a word' => ['!!int foo', 'The value "foo" is not a valid "!!int" value'];
        yield 'int from a float' => ['!!int 1.22', 'The value "1.22" is not a valid "!!int" value'];
        yield 'int with underscores' => ['!!int 1_000', 'The value "1_000" is not a valid "!!int" value'];
        yield 'out of range int' => ['!!int 99999999999999999999', 'The integer "99999999999999999999" is out of range'];

        yield 'float from a word' => ['!!float foo', 'The value "foo" is not a valid "!!float" value'];
        yield 'float from an empty value' => ['!!float ""', 'The value "" is not a valid "!!float" value'];

        yield 'trailing characters after a quoted value' => ['!!int "1" 2', 'Unexpected characters near " 2"'];
    }

    public function testParseNanTaggedValue()
    {
        $this->assertNan(Inline::parse('!!float .NaN'));
    }

    #[DataProvider('getQuotedTaggedStringsFollowedByUnexpectedCharacters')]
    public function testParseQuotedTaggedStringFollowedByUnexpectedCharacters(string $yaml)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Unexpected characters near " bar"');

        Inline::parse($yaml);
    }

    public static function getQuotedTaggedStringsFollowedByUnexpectedCharacters(): iterable
    {
        yield 'scalar' => ['!!str "foo" bar'];
        yield 'in a sequence' => ["[!!str 'foo' bar]"];
        yield 'in a mapping' => ['{foo: !!str "foo" bar}'];
    }

    public function testParseQuotedReferenceLikeStringsInMapping()
    {
        $yaml = <<<YAML
            {foo: '&foo', bar: "&bar", baz: !!str '&baz'}
            YAML;

        $this->assertSame(['foo' => '&foo', 'bar' => '&bar', 'baz' => '&baz'], Inline::parse($yaml));
    }

    public function testParseQuotedReferenceLikeStringsInSequence()
    {
        $yaml = <<<YAML
            ['&foo', "&bar", !!str '&baz']
            YAML;

        $this->assertSame(['&foo', '&bar', '&baz'], Inline::parse($yaml));
    }

    public function testParseSequenceWithEmptyElement()
    {
        $this->assertSame(['foo', null, 'bar'], Inline::parse('[foo, , bar]'));
        $this->assertSame([null, 'foo', 'bar'], Inline::parse('[, foo, bar]'));
        $this->assertSame(['foo', 'bar'], Inline::parse('[foo, bar, ]'));
    }

    public function testFlowAndBlockProduceSameOutputForAmpersandPrefixedItems()
    {
        $this->assertSame([null], Inline::parse('[&string4]'));
        $this->assertSame(['foo' => null], Inline::parse('{foo: &string4}'));

        $this->assertSame(['&string3'], Inline::parse('[!!str &string3]'));
        $this->assertSame(['foo' => '&string3'], Inline::parse('{foo: !!str &string3}'));

        $yaml = <<<YAML
            block:
                - '&string1'
                - "&string2"
                - !!str &string3
                - &string4
            flow: ['&string1', "&string2", !!str &string3, &string4 ]
            YAML;
        $parsed = Yaml::parse($yaml);
        $this->assertSame(['&string1', '&string2', '&string3', null], $parsed['block']);
        $this->assertSame($parsed['block'], $parsed['flow']);
    }

    #[DataProvider('getAnchoredInlineValues')]
    public function testParseAnchoredInlineValues(string $yaml, array $expected)
    {
        $this->assertSame($expected, Inline::parse($yaml));
    }

    public static function getAnchoredInlineValues(): iterable
    {
        yield 'null in sequence' => ['[&a null, *a]', [null, null]];
        yield 'false in mapping' => ['{ foo: &a false, bar: *a }', ['foo' => false, 'bar' => false]];
        yield 'zero in sequence' => ['[&a 0, *a]', [0, 0]];
        yield 'empty string in mapping' => ['{ foo: &a "", bar: *a }', ['foo' => '', 'bar' => '']];
        yield 'double-quoted value in mapping' => [
            '{ foo: &a "FOO", bar: *a }',
            ['foo' => 'FOO', 'bar' => 'FOO'],
        ];
        yield 'single-quoted value in mapping' => [
            "{ foo: &a 'FOO', bar: *a }",
            ['foo' => 'FOO', 'bar' => 'FOO'],
        ];
        yield 'double-quoted value with braces in mapping' => [
            '{ foo: &a "${FOO}", bar: *a }',
            ['foo' => '${FOO}', 'bar' => '${FOO}'],
        ];
        yield 'double-quoted value with comma in mapping' => [
            '{ foo: &a "a,b", bar: *a }',
            ['foo' => 'a,b', 'bar' => 'a,b'],
        ];
        yield 'sequence value in mapping' => [
            '{ foo: &a [a, b], bar: *a }',
            ['foo' => ['a', 'b'], 'bar' => ['a', 'b']],
        ];
        yield 'mapping value in mapping' => [
            '{ foo: &a { k: v }, bar: *a }',
            ['foo' => ['k' => 'v'], 'bar' => ['k' => 'v']],
        ];
        yield 'double-quoted value in sequence' => [
            '[&a "FOO", *a]',
            ['FOO', 'FOO'],
        ];
        yield 'double-quoted value with braces in sequence' => [
            '[&a "${FOO}", *a]',
            ['${FOO}', '${FOO}'],
        ];
        yield 'sequence value in sequence' => [
            '[&a [a, b], *a]',
            [['a', 'b'], ['a', 'b']],
        ];
        yield 'plain scalar value in mapping' => [
            '{ foo: &a bar, baz: *a }',
            ['foo' => 'bar', 'baz' => 'bar'],
        ];
        yield 'plain key in mapping' => [
            '{ &a foo: bar, baz: *a }',
            ['foo' => 'bar', 'baz' => 'foo'],
        ];
        yield 'quoted key in mapping' => [
            '{ &a "foo bar": baz, qux: *a }',
            ['foo bar' => 'baz', 'qux' => 'foo bar'],
        ];
        yield 'key in mapping in sequence' => [
            '[{ &a foo: bar }, *a]',
            [['foo' => 'bar'], 'foo'],
        ];
        yield 'alias as key in mapping' => [
            '{ foo: &a bar, *a : baz }',
            ['foo' => 'bar', 'bar' => 'baz'],
        ];
    }

    public function testParseAnchoredMergeKey()
    {
        $this->assertSame(
            ['k' => 'v', 'bar' => 2],
            Inline::parse('{ <<: &a { k: v }, bar: 2 }'),
        );
    }

    public function testParseQuotedMergeKeyAsRegularKey()
    {
        $this->assertSame(['<<' => 'foo', 'bar' => 2], Inline::parse("{ '<<': foo, bar: 2 }"));
        $this->assertSame(['<<' => ['k' => 'v']], Inline::parse('{ "<<": { k: v } }'));
        $this->assertSame(['<<' => ['foo']], Inline::parse("{ '<<': [foo] }"));
    }

    public function testParseQuotedPhpConstAndEnumKeysAsRegularKeys()
    {
        $value = ['!php/const' => 'PHP_EOL', '!php/enum' => ['bar' => 'baz']];

        $this->assertSame($value, Inline::parse("{ '!php/const': PHP_EOL, \"!php/enum\": { bar: baz } }"));
        $this->assertSame($value, Inline::parse("{ '!php/const': PHP_EOL, \"!php/enum\": { bar: baz } }", Yaml::PARSE_CONSTANT));
        $this->assertSame($value, Inline::parse(Inline::dump($value), Yaml::PARSE_CONSTANT));
    }

    public function testParseMergeKeyWithScalarValueThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('YAML merge keys used with a scalar value instead of an array');

        Inline::parse('{ <<: foo }');
    }

    public function testParseMergeKeyWithSequenceOfScalarsThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Merge items must be arrays');

        Inline::parse('{ <<: [foo] }');
    }

    public function testParseAliasOfACollectionAsMappingKeyThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Non-string keys are not supported');

        Inline::parse('{ foo: &a [bar], *a : baz }');
    }

    public function testParseKeyStartingWithNulByteWithMapObjectsThrowsParseException()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Mapping keys starting with a NUL byte are not supported with the "Yaml::PARSE_OBJECT_FOR_MAP" flag');

        Inline::parse('{ foo: 1, "\0": 1 }', Yaml::PARSE_OBJECT_FOR_MAP);
    }
}
