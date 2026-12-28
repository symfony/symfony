<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonPath\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonPath\JsonPath;
use Symfony\Component\JsonPath\JsonPathUtils;
use Symfony\Component\JsonPath\Tokenizer\JsonPathToken;
use Symfony\Component\JsonPath\Tokenizer\JsonPathTokenizer;
use Symfony\Component\JsonPath\Tokenizer\TokenType;

class JsonPathUtilsTest extends TestCase
{
    public function testReduceWithArrayAccess()
    {
        $path = new JsonPath('$.store.book[0].title');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        fclose($resource);

        $this->assertSame('{"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95}', $reduced['json']);
        $this->assertEquals([new JsonPathToken(TokenType::Name, 'title')], $reduced['tokens']);
    }

    public function testReduceWithBasicProperty()
    {
        $path = new JsonPath('$.store.book');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        fclose($resource);

        $this->assertSame(<<<JSON
            {"book": [
                {"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95},
                {"category": "fiction", "author": "Evelyn Waugh", "title": "Sword", "price": 12.99}
            ]}
            JSON,
            $reduced['json']
        );
        $this->assertEquals([new JsonPathToken(TokenType::Name, 'book')], $reduced['tokens']);
    }

    public function testReduceUntilFilter()
    {
        $path = new JsonPath('$.store[?(@.book.author == "Nigel Rees")]');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        fclose($resource);

        $this->assertSame(<<<JSON
            {"book": [
                {"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95},
                {"category": "fiction", "author": "Evelyn Waugh", "title": "Sword", "price": 12.99}
            ]}
            JSON,
            $reduced['json']
        );
        $this->assertEquals([new JsonPathToken(TokenType::Bracket, '?(@.book.author == "Nigel Rees")')], $reduced['tokens']);
    }

    public function testDoesNotReduceOnRecursiveDescent()
    {
        $path = new JsonPath('$..book');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        rewind($resource);
        $fullJson = stream_get_contents($resource);
        fclose($resource);

        $this->assertSame($fullJson, $reduced['json']);
        $this->assertEquals([
            new JsonPathToken(TokenType::Recursive, '..'),
            new JsonPathToken(TokenType::Name, 'book'),
        ], $reduced['tokens']);
    }

    public function testDoesNotReduceOnArraySlice()
    {
        $path = new JsonPath('$.store.book[1:2]');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        fclose($resource);

        $this->assertSame(<<<JSON
            [
                {"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95},
                {"category": "fiction", "author": "Evelyn Waugh", "title": "Sword", "price": 12.99}
            ]
            JSON,
            $reduced['json'],
            'reduce to "book", but not further'
        );
        $this->assertEquals([
            new JsonPathToken(TokenType::Bracket, '1:2'),
        ], $reduced['tokens']);
    }

    public function testDoesNotReduceOnUnknownProperty()
    {
        $path = new JsonPath('$.unknown');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        rewind($resource);
        $fullJson = stream_get_contents($resource);
        fclose($resource);

        $this->assertSame($fullJson, $reduced['json']);
        $this->assertEquals([
            new JsonPathToken(TokenType::Name, 'unknown'),
        ], $reduced['tokens']);
    }

    public function testDoesNotReduceSinglePropertyOfLongStream()
    {
        // the property is found in the first chunk the stream is read by, but the document is longer
        $json = json_encode(['a' => 1, 'b' => str_repeat('x', 10000)]);
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, $json);
        rewind($resource);

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize(new JsonPath('$.a')),
            $resource
        );

        fclose($resource);

        $this->assertSame($json, $reduced['json']);
        $this->assertEquals([new JsonPathToken(TokenType::Name, 'a')], $reduced['tokens']);
    }

    #[DataProvider('provideCollectionsWithManyMembersBeforeTheRequestedOne')]
    public function testReducingDoesNotKeepTheMembersBeforeTheRequestedOne(string $json, string $path, int $maxMemory)
    {
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, $json);
        rewind($resource);

        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(JsonPathTokenizer::tokenize(new JsonPath($path)), $resource);

        $this->assertLessThan($maxMemory, memory_get_peak_usage() - $memory);

        fclose($resource);

        $this->assertSame('{"b":1}', $reduced['json']);
        $this->assertEquals([new JsonPathToken(TokenType::Name, 'b')], $reduced['tokens']);
    }

    public static function provideCollectionsWithManyMembersBeforeTheRequestedOne(): iterable
    {
        // the JsonStreamer keeps the keys of the dict it reads to reject duplicates
        yield 'dict' => [json_encode(array_fill(1, 20000, 0) + ['a' => ['b' => 1]]), '$.a.b', 5 * 1024 * 1024];
        yield 'list' => [json_encode([...array_fill(0, 20000, 0), ['b' => 1]]), '$[20000].b', 2 * 1024 * 1024];
    }

    public function testDoesNotReduceOnUnknownIndex()
    {
        $path = new JsonPath('$.store.book[123].title');
        $resource = self::provideJsonResource();

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize($path),
            $resource
        );

        fclose($resource);

        $this->assertSame(<<<JSON
            [
                {"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95},
                {"category": "fiction", "author": "Evelyn Waugh", "title": "Sword", "price": 12.99}
            ]
            JSON,
            $reduced['json'],
            'reduce to "book", but not further'
        );
        $this->assertEquals([
            new JsonPathToken(TokenType::Bracket, '123'),
            new JsonPathToken(TokenType::Name, 'title'),
        ], $reduced['tokens']);
    }

    public function testReducesByAtMost16Tokens()
    {
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, str_repeat('{"a":', 20).'[1,2]'.str_repeat('}', 20));
        rewind($resource);

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize(new JsonPath('$'.str_repeat('.a', 20).'[0]')),
            $resource
        );

        fclose($resource);

        $this->assertSame(str_repeat('{"a":', 4).'[1,2]'.str_repeat('}', 4), $reduced['json']);
        $this->assertEquals([
            ...array_fill(0, 4, new JsonPathToken(TokenType::Name, 'a')),
            new JsonPathToken(TokenType::Bracket, '0'),
        ], $reduced['tokens']);
    }

    public function testDoesNotReduceOnWildcardWhenLiteralAsteriskKeyExists()
    {
        $json = '{"*":{"b":1},"x":{"b":2}}';
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, $json);
        rewind($resource);

        $reduced = JsonPathUtils::findSmallestDeserializableStringAndPath(
            JsonPathTokenizer::tokenize(new JsonPath('$.*.b')),
            $resource
        );

        fclose($resource);

        $this->assertSame($json, $reduced['json']);
        $this->assertEquals([
            new JsonPathToken(TokenType::Name, '*'),
            new JsonPathToken(TokenType::Name, 'b'),
        ], $reduced['tokens']);
    }

    #[DataProvider('provideCommaSeparatedValues')]
    public function testParseCommaSeparatedValues(string $expr, array $expected)
    {
        $this->assertSame($expected, JsonPathUtils::parseCommaSeparatedValues($expr));
    }

    public static function provideCommaSeparatedValues(): iterable
    {
        yield 'empty input' => ['', []];
        yield 'single value' => ['a', ['a']];
        yield 'nested functions' => ['match(value(@.name), "a"), 2', ['match(value(@.name), "a")', '2']];
        yield 'selector in function' => ["match(@['a','b'], 'x'), 2", ["match(@['a','b'], 'x')", '2']];
        yield 'quoted closing bracket' => ["@['a]','b'], 2", ["@['a]','b']", '2']];
        yield 'trailing comma' => ['a,', ['a', '']];
        yield 'empty part' => ['a, ,b', ['a', '', 'b']];
        yield 'comma in brackets' => ["@['a','b'],1", ["@['a','b']", '1']];
        yield 'comma in parentheses' => ['?match(@.a, "b"),1', ['?match(@.a, "b")', '1']];
        yield 'comma and parenthesis in quotes' => ['"a,(",\'b)\'', ['"a,("', "'b)'"]];
        yield 'escaped quote' => ['"a\",(",b', ['"a\",("', 'b']];
    }

    /**
     * @return resource
     */
    private static function provideJsonResource(): mixed
    {
        $json = <<<'JSON'
            {"store": {"book": [
                {"category": "reference", "author": "Nigel Rees", "title": "Sayings", "price": 8.95},
                {"category": "fiction", "author": "Evelyn Waugh", "title": "Sword", "price": 12.99}
            ]}}
            JSON;

        $resource = fopen('php://memory', 'r+');
        fwrite($resource, $json);
        rewind($resource);

        return $resource;
    }
}
