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
use Symfony\Component\HttpFoundation\HeaderUtils;

class HeaderUtilsTest extends TestCase
{
    #[DataProvider('provideHeaderToSplit')]
    public function testSplit(array $expected, string $header, string $separator)
    {
        $this->assertSame($expected, HeaderUtils::split($header, $separator));
    }

    public static function provideHeaderToSplit(): array
    {
        return [
            [['foo=123', 'bar'], 'foo=123,bar', ','],
            [['foo=123', 'bar'], 'foo=123, bar', ','],
            [[['foo=123', 'bar']], 'foo=123; bar', ',;'],
            [[['foo=123'], ['bar']], 'foo=123, bar', ',;'],
            [['foo', '123, bar'], 'foo=123, bar', '='],
            [['foo', '123, bar'], ' foo = 123, bar ', '='],
            [[['foo', '123'], ['bar']], 'foo=123, bar', ',='],
            [[[['foo', '123']], [['bar'], ['foo', '456']]], 'foo=123, bar;; foo=456', ',;='],
            [[[['foo', 'a,b;c=d']]], 'foo="a,b;c=d"', ',;='],

            [['foo', 'bar'], 'foo,,,, bar', ','],
            [['foo', 'bar'], ',foo, bar,', ','],
            [['foo', 'bar'], ' , foo, bar, ', ','],
            [['foo', 'bar'], 'foo, "", bar', ','],
            [['foo', '0', 'bar'], 'foo, "0", bar', ','],
            [['foo', ' '], 'foo, " "', ','],
            [['foo'], 'foo=""', '='],
            [[['foo', '']], 'foo=""', ',='],
            [['foo bar'], 'foo "bar"', ','],
            [['foo bar'], '"foo" bar', ','],
            [['foo bar'], '"foo" "bar"', ','],
            [['foo', 'bar'], 'foo bar', ' '],
            [['foo', 'bar'], 'foo   bar', ' '],
            [[['foo', 'bar'], ['baz']], 'foo bar, baz', ', '],
            [['foo bar', 'baz'], "foo bar\tbaz", "\t"],

            [[['foo_cookie', 'foo=1&bar=2&baz=3'], ['expires', 'Tue, 22-Sep-2020 06:27:09 GMT'], ['path', '/']], 'foo_cookie=foo=1&bar=2&baz=3; expires=Tue, 22-Sep-2020 06:27:09 GMT; path=/', ';='],
            [[['foo_cookie', 'foo=='], ['expires', 'Tue, 22-Sep-2020 06:27:09 GMT'], ['path', '/']], 'foo_cookie=foo==; expires=Tue, 22-Sep-2020 06:27:09 GMT; path=/', ';='],
            [[['foo_cookie', 'foo='], ['expires', 'Tue, 22-Sep-2020 06:27:09 GMT'], ['path', '/']], 'foo_cookie=foo=; expires=Tue, 22-Sep-2020 06:27:09 GMT; path=/', ';='],
            [[['foo_cookie', 'foo=a=b'], ['expires', 'Tue, 22-Sep-2020 06:27:09 GMT'], ['path', '/']], 'foo_cookie=foo="a=b"; expires=Tue, 22-Sep-2020 06:27:09 GMT; path=/', ';='],

            // unquoted values keep the same semantics as quoted ones
            [[['a', 'b= '], ['c', 'd']], 'a=b= ; c=d', ';='],
            [[['a', 'b c'], ['d', 'e f']], 'a b c, d e f', ', '],
            [[['a'], ['b', 'c']], 'a;;b=c', ';='],
            [[['', ''], ['a', '']], '=,a=', ',='],
            [[[['a']], [['b', 'c']]], 'a,,;, ; ;,b=c;', ',;='],

            // These are not a valid header values. We test that they parse anyway,
            // and that both the valid and invalid parts are returned.
            [[], '', ','],
            [[], ',,,', ','],
            [[], '""', ','],
            [[], '"', ','],
            [[['', 'foo'], ['bar', '']], '=foo,bar=', ',='],
            [['foo', 'foobar', 'baz'], 'foo, foo"bar", "baz', ','],
            [['foo', 'bar, baz'], 'foo, "bar, baz', ','],
            [['foo', 'bar, baz\\'], 'foo, "bar, baz\\', ','],
            [['foo', 'bar, baz\\'], 'foo, "bar, baz\\\\', ','],
        ];
    }

    public function testCombine()
    {
        $this->assertSame(['foo' => '123'], HeaderUtils::combine([['foo', '123']]));
        $this->assertSame(['foo' => true], HeaderUtils::combine([['foo']]));
        $this->assertSame(['foo' => true], HeaderUtils::combine([['Foo']]));
        $this->assertSame(['foo' => '123', 'bar' => true], HeaderUtils::combine([['foo', '123'], ['bar']]));
    }

    public function testToString()
    {
        $this->assertSame('foo', HeaderUtils::toString(['foo' => true], ','));
        $this->assertSame('foo; bar', HeaderUtils::toString(['foo' => true, 'bar' => true], ';'));
        $this->assertSame('foo=123', HeaderUtils::toString(['foo' => '123'], ','));
        $this->assertSame('foo="1 2 3"', HeaderUtils::toString(['foo' => '1 2 3'], ','));
        $this->assertSame('foo="1 2 3", bar', HeaderUtils::toString(['foo' => '1 2 3', 'bar' => true], ','));
    }

    public function testQuote()
    {
        $this->assertSame('foo', HeaderUtils::quote('foo'));
        $this->assertSame('az09!#$%&\'*.^_`|~-', HeaderUtils::quote('az09!#$%&\'*.^_`|~-'));
        $this->assertSame('"foo bar"', HeaderUtils::quote('foo bar'));
        $this->assertSame('"foo [bar]"', HeaderUtils::quote('foo [bar]'));
        $this->assertSame('"foo \"bar\""', HeaderUtils::quote('foo "bar"'));
        $this->assertSame('"foo \\\\ bar"', HeaderUtils::quote('foo \\ bar'));
    }

    public function testUnquote()
    {
        $this->assertEquals('foo', HeaderUtils::unquote('foo'));
        $this->assertEquals('az09!#$%&\'*.^_`|~-', HeaderUtils::unquote('az09!#$%&\'*.^_`|~-'));
        $this->assertEquals('foo bar', HeaderUtils::unquote('"foo bar"'));
        $this->assertEquals('foo [bar]', HeaderUtils::unquote('"foo [bar]"'));
        $this->assertEquals('foo "bar"', HeaderUtils::unquote('"foo \"bar\""'));
        $this->assertEquals('foo "bar"', HeaderUtils::unquote('"foo \"\b\a\r\""'));
        $this->assertEquals('foo \\ bar', HeaderUtils::unquote('"foo \\\\ bar"'));
    }

    public function testMakeDispositionInvalidDisposition()
    {
        $this->expectException(\InvalidArgumentException::class);
        HeaderUtils::makeDisposition('invalid', 'foo.html');
    }

    #[DataProvider('provideMakeDisposition')]
    public function testMakeDisposition($disposition, $filename, $filenameFallback, $expected)
    {
        $this->assertEquals($expected, HeaderUtils::makeDisposition($disposition, $filename, $filenameFallback));
    }

    public static function provideMakeDisposition()
    {
        return [
            ['attachment', 'foo.html', 'foo.html', 'attachment; filename=foo.html'],
            ['attachment', 'foo.html', '', 'attachment; filename=foo.html'],
            ['attachment', 'foo bar.html', '', 'attachment; filename="foo bar.html"'],
            ['attachment', 'foo "bar".html', '', 'attachment; filename="foo \\"bar\\".html"'],
            ['attachment', 'foo%20bar.html', 'foo bar.html', 'attachment; filename="foo bar.html"; filename*=utf-8\'\'foo%2520bar.html'],
            ['attachment', 'föö.html', 'foo.html', 'attachment; filename=foo.html; filename*=utf-8\'\'f%C3%B6%C3%B6.html'],
        ];
    }

    #[DataProvider('provideMakeDispositionFail')]
    public function testMakeDispositionFail($disposition, $filename)
    {
        $this->expectException(\InvalidArgumentException::class);
        HeaderUtils::makeDisposition($disposition, $filename);
    }

    public static function provideMakeDispositionFail()
    {
        return [
            ['attachment', 'foo%20bar.html'],
            ['attachment', 'foo/bar.html'],
            ['attachment', '/foo.html'],
            ['attachment', 'foo\bar.html'],
            ['attachment', '\foo.html'],
            ['attachment', 'föö.html'],
        ];
    }

    public function testParseQueryWithPlainKeys()
    {
        $query = 'page=1&sort-by=price+asc&page=2&next_url=a%26b%3Dc&flag&0=zero';

        $this->assertSame(['page' => '2', 'sort-by' => 'price asc', 'next_url' => 'a&b=c', 'flag' => '', 0 => 'zero'], HeaderUtils::parseQuery($query));
        $this->assertSame(['page' => ['1', '2']], HeaderUtils::parseQuery('page=1&page=2', true));
    }

    public function testParseQueryWithSpecialCharactersAfterPlainKeys()
    {
        $this->assertSame(['a' => '1', 'b.c' => '2', 'd e' => '3'], HeaderUtils::parseQuery('a=1&b%2Ec=2&d+e=3'));
        $this->assertSame(['a' => '1', 'b' => '2'], HeaderUtils::parseQuery("a=1\0ignored&b=2"));
    }

    #[DataProvider('provideParseQuery')]
    public function testParseQuery(string $query, ?string $expected = null)
    {
        $this->assertSame($expected ?? $query, http_build_query(HeaderUtils::parseQuery($query), '', '&'));
    }

    public static function provideParseQuery()
    {
        return [
            ['a=b&c=d'],
            ['a.b=c'],
            ['a+b=c'],
            ["a\0b=c", 'a='],
            ['a%00b=c', 'a=c'],
            ['a[b=c', 'a%5Bb=c'],
            ['a]b=c', 'a%5Db=c'],
            ['a[b]=c', 'a%5Bb%5D=c'],
            ['a[b][c.d]=c', 'a%5Bb%5D%5Bc.d%5D=c'],
            ['a%5Bb%5D=c'],
            ['f[%2525][%26][%3D][p.c]=d', 'f%5B%2525%5D%5B%26%5D%5B%3D%5D%5Bp.c%5D=d'],
        ];
    }

    public function testParseQueryPreservesEncodedAmpersandsWithDefaultSeparator()
    {
        $this->assertSame(['a.b' => 'one&two', 'c' => 'three'], HeaderUtils::parseQuery('a.b=one%26two&c=three'));
    }

    #[DataProvider('provideParseQueryWithMorePairsThanMaxInputVars')]
    public function testParseQueryCountsPairsLikePhp(string $pair)
    {
        $query = 'a=1'.str_repeat('&'.$pair, (int) \ini_get('max_input_vars') - 1).'&a=2&b=3';

        @parse_str($query, $expected);

        $this->assertSame($expected, @HeaderUtils::parseQuery($query));
    }

    public static function provideParseQueryWithMorePairsThanMaxInputVars()
    {
        return [
            'space' => ['+'],
            'encoded space' => ['%20'],
            'NUL byte' => ['%00'],
            'name after a NUL byte' => ['%00x'],
            'spaces with a value' => ['+=x'],
            'value without name' => ['=x'],
            'parameter' => ['x=1'],
            'empty pair' => [''],
        ];
    }

    #[DataProvider('provideParseQueryWithAnotherArgSeparator')]
    public function testParseQuerySplitsPairsLikePhp(string $argSeparator, string $query, array $expected)
    {
        // arg_separator.input cannot be changed at run time
        $output = shell_exec(\sprintf('%s -d %s %s %s', escapeshellarg(\PHP_BINARY), escapeshellarg('arg_separator.input='.$argSeparator), escapeshellarg(__DIR__.'/Fixtures/parse_query.php'), bin2hex($query)));

        $this->assertSame([$expected, $expected], unserialize($output));
    }

    public static function provideParseQueryWithAnotherArgSeparator()
    {
        return [
            'default separator' => ['&', 'a=1;b=2&c=3', ['a' => '1;b=2', 'c' => '3']],
            'second separator' => [';&', 'a=1;b=2&c=3', ['a' => '1', 'b' => '2', 'c' => '3']],
            'name that looks like an encoded one' => [';&', 'lang=xx;6c616e67=fr', ['lang' => 'xx', '6c616e67' => 'fr']],
            'arrays' => [';&', 'a[]=1;a[]=2&a[k]=3;b', ['a' => ['1', '2', 'k' => '3'], 'b' => '']],
            'pair without name' => [';&', 'a=1;=x;;b=2', ['a' => '1', 'b' => '2']],
            'no ampersand' => [';', 'a=1&b=2;c=3', ['a' => '1&b=2', 'c' => '3']],
        ];
    }

    public function testParseCookie()
    {
        $query = 'a.b=c; def%5Bg%5D=h';
        $this->assertSame($query, http_build_query(HeaderUtils::parseQuery($query, false, ';'), '', '; '));
    }

    #[DataProvider('provideParseQueryWithCustomSeparatorAndArgSeparator')]
    public function testParseQueryWithCustomSeparatorAndAnotherArgSeparator(string $argSeparator, string $query, string $separator, array $expected)
    {
        $output = shell_exec(\sprintf('%s -d %s %s %s %s', escapeshellarg(\PHP_BINARY), escapeshellarg('arg_separator.input='.$argSeparator), escapeshellarg(__DIR__.'/Fixtures/parse_query.php'), bin2hex($query), bin2hex($separator)));

        $this->assertSame($expected, unserialize($output));
    }

    public static function provideParseQueryWithCustomSeparatorAndArgSeparator(): iterable
    {
        yield 'semicolon arg separator and semicolon separator' => [';', 'a.b=c; def%5Bg%5D=h', ';', ['a.b' => 'c', 'def' => ['g' => 'h']]];
        yield 'semicolon arg separator and multi-char separator' => [';', 'a=1;2; b=3', '; ', ['a' => '1;2', 'b' => '3']];
        yield 'multiple arg separators as the separator' => [';&', 'a=one;two;&b=three', ';&', ['a' => 'one;two', 'b' => 'three']];
        yield 'multiple arg separators and pipe separator' => [';&', 'a=one;two&three|b=four', '|', ['a' => 'one;two&three', 'b' => 'four']];
        yield 'multiple arg separators prevent key injection' => [';&', 'a[b]=x;646566=injected%3B1|a[c]=two&three', '|', ['a' => ['b' => 'x;646566=injected;1', 'c' => 'two&three']]];
        yield 'multiple arg separators and semicolon separator' => [';&', 'a=one&two; b=three', ';', ['a' => 'one&two', 'b' => 'three']];
        yield 'reversed arg separators and semicolon separator' => ['&;', 'a=one&two; b=three', ';', ['a' => 'one&two', 'b' => 'three']];
        yield 'ampersand arg separator and semicolon separator' => ['&', 'a=one&two; b=three', ';', ['a' => 'one&two', 'b' => 'three']];
    }

    #[DataProvider('provideParseQueryWithCustomSeparator')]
    public function testParseQueryWithCustomSeparator(string $query, string $separator, array $expected)
    {
        $this->assertSame($expected, HeaderUtils::parseQuery($query, false, $separator));
    }

    public static function provideParseQueryWithCustomSeparator(): iterable
    {
        yield ['a=one&two; b=three', ';', ['a' => 'one&two', 'b' => 'three']];
        yield ['a[b]=one&two; a[c]=three', ';', ['a' => ['b' => 'one&two', 'c' => 'three']]];
        yield ['a=one%26two; b=three', ';', ['a' => 'one&two', 'b' => 'three']];
        yield ['a=one%2526two; b=three', ';', ['a' => 'one%26two', 'b' => 'three']];
        yield ['a=one&two|b=three', '|', ['a' => 'one&two', 'b' => 'three']];
        yield ['a+b=one+two; b=three', ';', ['a b' => 'one two', 'b' => 'three']];
    }

    public function testParseQueryIgnoreBrackets()
    {
        $this->assertSame(['a.b' => ['A', 'B']], HeaderUtils::parseQuery('a.b=A&a.b=B', true));
        $this->assertSame(['a.b[]' => ['A']], HeaderUtils::parseQuery('a.b[]=A', true));
        $this->assertSame(['a.b[]' => ['A']], HeaderUtils::parseQuery('a.b%5B%5D=A', true));
    }

    /**
     * A run of whitespace before a separator must not make the parser give up: the token branch
     * of the pattern used to match that whitespace and hand it back one character at a time.
     */
    public function testSplitIsNotAmbiguousAboutWhitespaceBeforeSeparators()
    {
        $this->assertSame([['a'], ['b']], HeaderUtils::split('a'.str_repeat(' ', 25).',b', ',='));
        $this->assertSame([[['a']], [['b']]], HeaderUtils::split('a'.str_repeat(' ', 25).',b', ',;='));
        $this->assertSame([['x', '1'], ['y', '2']], HeaderUtils::split('x=1'.str_repeat(' ', 25).';y=2', ';='));

        $header = str_repeat('a'.str_repeat(' ', 25).',', 200);
        $this->assertCount(200, HeaderUtils::split($header, ',='));

        // whitespace inside a value is still part of it
        $this->assertSame([['a b  c']], HeaderUtils::split('a b  c', ',='));
    }

    public function testParseQueryDoesNotWarnAboutKeysNestedBeyondMaxInputNestingLevel()
    {
        $deepKey = 'a'.str_repeat('[b]', (int) \ini_get('max_input_nesting_level') + 1);

        // parse_str() only emits its warning when display_errors is off, which is the case in production
        $displayErrors = ini_set('display_errors', '0');
        // PHPUnit 10+ leaves E_WARNING out of error_reporting() while a test runs
        $errorReporting = error_reporting(-1);
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            if (!(error_reporting() & $type)) {
                return false;
            }

            $warnings[] = $message;

            return true;
        });

        try {
            $query = HeaderUtils::parseQuery($deepKey.'=1&x=2');
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
            ini_set('display_errors', $displayErrors);
        }

        $this->assertSame([], $warnings);
        $this->assertSame(['x' => '2'], $query);
    }

    public function testSplitParsesLongQuotedStrings()
    {
        $value = str_repeat('a', 100000);

        $this->assertSame([['a', $value], ['b', 'c']], HeaderUtils::split('a="'.$value.'", b=c', ',='));
    }

    public function testSplitReturnsNothingRatherThanAPartialResult()
    {
        $limit = ini_set('pcre.backtrack_limit', '100');

        try {
            // the quoted value forces the regexp path, which gives up rather than returning a partial result
            $this->assertSame([], HeaderUtils::split('a="b", c='.str_repeat('d ', 100).'d, e=f', ',='));

            // without quotes, splitting does not use the regexp and is not affected by the backtrack limit
            $this->assertSame([['a', 'b'], ['c', str_repeat('d ', 100).'d'], ['e', 'f']], HeaderUtils::split('a=b, c='.str_repeat('d ', 100).'d, e=f', ',='));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }
}
