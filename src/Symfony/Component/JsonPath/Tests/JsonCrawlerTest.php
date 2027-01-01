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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonPath\Exception\InvalidArgumentException;
use Symfony\Component\JsonPath\Exception\InvalidJsonStringInputException;
use Symfony\Component\JsonPath\Exception\JsonCrawlerException;
use Symfony\Component\JsonPath\JsonCrawler;
use Symfony\Component\JsonPath\JsonCrawlerInterface;
use Symfony\Component\JsonPath\JsonPath;
use Symfony\Component\JsonPath\JsonPathCrawler;
use Symfony\Component\JsonPath\JsonPathCrawlerInterface;
use Symfony\Component\JsonPath\Tests\Fixtures\CountingStream;

class JsonCrawlerTest extends TestCase
{
    use FunctionsLocatorTrait;

    public function testNotStringOrResourceThrows()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected string or resource, got "int".');

        new JsonCrawler(42);
    }

    public function testInvalidInputJson()
    {
        $this->expectException(InvalidJsonStringInputException::class);
        $this->expectExceptionMessage('Invalid JSON input: Syntax error');

        (new JsonCrawler('invalid'))->find('$..*');
    }

    public function testJsonPathCrawlerCreatesJsonCrawler()
    {
        $jsonPathCrawler = new JsonPathCrawler($this->createFunctionsLocator([
            'upper' => static fn (mixed $value): ?string => \is_string($value) ? strtoupper($value) : null,
        ]));

        $this->assertInstanceOf(JsonPathCrawlerInterface::class, $jsonPathCrawler);

        $crawler = $jsonPathCrawler->crawl('{"items": [{"title": "hello"}, {"title": "world"}]}');

        $this->assertInstanceOf(JsonCrawlerInterface::class, $crawler);
        $this->assertSame([
            ['title' => 'hello'],
        ], $crawler->find('$.items[?upper(@.title) == "HELLO"]'));
    }

    #[TestWith(['$.items[*].id', [0, null, false, 0]])]
    #[TestWith(["$.items[*]['id','id']", [0, 0, null, null, false, false, 0, 0]])]
    #[TestWith(['$..["id","id"]', [0, 0, null, null, false, false, 0, 0]])]
    #[TestWith(['$.items[*].missing', []])]
    public function testSelectorsPreserveOrderAndDuplicatesAcrossNodes(string $query, array $expected)
    {
        $crawler = new JsonCrawler('{"items":[{"id":0},{"name":"missing"},{"id":null},{"id":false},{"id":0}]}');

        $this->assertSame($expected, $crawler->find($query));
        $this->assertSame($expected, $crawler->find($query));
    }

    public function testAllAuthors()
    {
        $result = self::getBookstoreCrawler()->find('$..author');

        $this->assertCount(4, $result);
        $this->assertSame([
            'Nigel Rees',
            'Evelyn Waugh',
            'Herman Melville',
            'J. R. R. Tolkien',
        ], $result);
    }

    public function testAllAuthorsWithBrackets()
    {
        $result = self::getBookstoreCrawler()->find('$..["author"]');

        $this->assertCount(4, $result);
        $this->assertSame([
            'Nigel Rees',
            'Evelyn Waugh',
            'Herman Melville',
            'J. R. R. Tolkien',
        ], $result);
    }

    public function testAllThingsInStore()
    {
        $result = self::getBookstoreCrawler()->find('$.store.*');

        $this->assertCount(2, $result);
        $this->assertCount(4, $result[0]);
        $this->assertArrayHasKey('color', $result[1]);
    }

    public function testAllThingsInStoreWithBrackets()
    {
        $result = self::getBookstoreCrawler()->find('$["store"][*]');

        $this->assertCount(2, $result);
        $this->assertCount(4, $result[0]);
        $this->assertArrayHasKey('color', $result[1]);
    }

    public function testEscapedDoubleQuotesInFieldName()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": {"b\\"c": 42}}
            JSON);

        $result = $crawler->find('$["a"]["b\"c"]');

        $this->assertSame(42, $result[0]);
    }

    public function testMultipleKeysAtOnce()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": {"b\\"c": 42}, "b": {"c": 43}}
            JSON);

        $result = $crawler->find("$['a', -1, 'b', 3]");

        $this->assertSame([
            ['b"c' => 42],
            ['c' => 43],
        ], $result);
    }

    public function testMultipleKeysAtOnceOnArray()
    {
        $crawler = new JsonCrawler(<<<JSON
            [{"a": 1}, {"b": 2}, {"c": 3}, {"a,b,c":  5}, {"d": 4}]
            JSON);

        $result = $crawler->find("$[0, 2, 'a,b,c', -1]");

        $this->assertSame([
            ['a' => 1],
            ['c' => 3],
            ['d' => 4],
        ], $result);
    }

    public function testNameSelectorsOnNestedArrays()
    {
        $crawler = new JsonCrawler('[["a", "b"]]');

        $this->assertSame([], $crawler->find('$["0","1"]'));
    }

    public function testBasicNameSelector()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book')[0];

        $this->assertCount(4, $result);
        $this->assertSame('Nigel Rees', $result[0]['author']);
    }

    public function testBasicNameSelectorWithBrackts()
    {
        $result = self::getBookstoreCrawler()->find('$["store"]["book"]')[0];

        $this->assertCount(4, $result);
        $this->assertSame('Nigel Rees', $result[0]['author']);
    }

    public function testAllPrices()
    {
        $result = self::getBookstoreCrawler()->find('$.store..price');

        $this->assertCount(5, $result);
        $this->assertSame([8.95, 12.99, 8.99, 22.99, 399], $result);
    }

    public function testSpecificBookByIndex()
    {
        $result = self::getBookstoreCrawler()->find('$..book[2]');

        $this->assertCount(1, $result);
        $this->assertSame('Moby Dick', $result[0]['title']);
    }

    public function testLastBookInOrder()
    {
        $result = self::getBookstoreCrawler()->find('$..book[-1]');

        $this->assertCount(1, $result);
        $this->assertSame('The Lord of the Rings', $result[0]['title']);
    }

    public function testFirstTwoBooks()
    {
        $result = self::getBookstoreCrawler()->find('$..book[0,1]');

        $this->assertCount(2, $result);
        $this->assertSame('Sayings of the Century', $result[0]['title']);
        $this->assertSame('Sword of Honour', $result[1]['title']);
    }

    public function testBooksWithIsbn()
    {
        $result = self::getBookstoreCrawler()->find('$..book[?(@.isbn)]');

        $this->assertCount(2, $result);
        $this->assertSame([
            '0-553-21311-3',
            '0-395-19395-8',
        ], [$result[0]['isbn'], $result[1]['isbn']]);
    }

    public function testBooksWithPublisherAddress()
    {
        $result = self::getBookstoreCrawler()->find('$..book[?(@.publisher.address)]');

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testBooksWithBracketsAndFilter()
    {
        $result = self::getBookstoreCrawler()->find('$..["book"][?(@.isbn)]');

        $this->assertCount(2, $result);
        $this->assertSame([
            '0-553-21311-3',
            '0-395-19395-8',
        ], [$result[0]['isbn'], $result[1]['isbn']]);
    }

    public function testBooksLessThanTenDollars()
    {
        $result = self::getBookstoreCrawler()->find('$..book[?(@.price < 10)]');

        $this->assertCount(2, $result);
        $this->assertSame([
            'Sayings of the Century',
            'Moby Dick',
        ], [$result[0]['title'], $result[1]['title']]);
    }

    #[TestWith(['$..id'])]
    #[TestWith(['$[*]..id'])]
    #[TestWith(['$[*]..["id"]'])]
    public function testRecursiveQueriesPreserveOrderAcrossNodesAndCalls(string $query)
    {
        $crawler = new JsonCrawler('[{"id":0,"children":[{"id":null}]},{"id":false,"children":[{"id":0}]}]');

        $this->assertSame([0, null, false, 0], $crawler->find($query));
        $this->assertSame([0, null, false, 0], $crawler->find($query));
        $this->assertSame([], $crawler->find('$..missing'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRecursiveNameSelectsParentsBeforeChildrenAndPreservesRepeatedRoots(bool $stream)
    {
        $json = '{"rows":[{"child":{"id":null},"id":0},{"id":false,"children":[{"id":"a"},{"id":"b"}]}]}';
        $crawler = new JsonCrawler($stream ? self::createStream($json) : $json);

        $this->assertSame([false, 'a', 'b', 0, null, false, 'a', 'b'], $crawler->find('$.rows[1,0,1]..id'));
    }

    public function testRecursiveNameContinuesIntoMatchingMembers()
    {
        $crawler = new JsonCrawler('{"item":{"name":"outer","item":{"name":"inner"}},"other":[{"item":{"name":"last"}}]}');

        $this->assertSame(['outer', 'inner', 'last'], $crawler->find('$..item.name'));
        $this->assertSame(['inner'], $crawler->find('$..item..item.name'));
    }

    public function testRecursiveNameChargesMissesToTheNodeBudget()
    {
        $crawler = new JsonCrawler(json_encode([array_fill(0, 100, new \stdClass())]));
        $query = '$['.implode(',', array_fill(0, 400, '0')).']..missing';

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        $crawler->find($query);
    }

    public function testRecursiveDescentTraversesListsAndObjectsButSkipsScalars()
    {
        $crawler = new JsonCrawler('[null, 1, false, "text", [{"id":1}], {"children":{"id":2}}]');

        $this->assertSame([1, 2], $crawler->find('$..id'));
        $this->assertSame([1, 2], $crawler->find('$..["id"]'));
    }

    public function testRecursiveWildcard()
    {
        $result = self::getBookstoreCrawler()->find('$..*');

        $this->assertNotEmpty($result);
    }

    public function testDescendantFilterWithStringLiteral()
    {
        $result = self::getBookstoreCrawler()->find("$..[?@.category == 'reference']");

        $this->assertSame(['Sayings of the Century'], array_column($result, 'title'));
    }

    public function testDescendantSelectorListOnArrays()
    {
        $crawler = new JsonCrawler('{"x": [{"a": 1}]}');

        $this->assertSame([['a' => 1], 1], $crawler->find("$..['a', 0]"));
    }

    public function testSliceWithStep()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": [3, 5, 1, 2, 4, 6, {"b": "j"}, {"b": "k"}, {"b": {}}, {"b": "kilo"}]}
            JSON);

        $result = $crawler->find('$.a[1:5:2]');
        $this->assertSame([5, 2], $result);
    }

    public function testNegativeSlice()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": [3, 5, 1, 2, 4, 6, {"b": "j"}, {"b": "k"}, {"b": {}}, {"b": "kilo"}]}
            JSON);

        $result = $crawler->find('$.a[-3:]');

        $this->assertCount(3, $result);
    }

    public function testBooleanAndNullValues()
    {
        $crawler = new JsonCrawler('{"a": true, "b": false, "c": null}');

        $result = $crawler->find('$.*');
        $this->assertSame([true, false, null], $result);
    }

    #[DataProvider('provideNullArrayElementSelectors')]
    public function testNullArrayElementsAreSelected(string $path, array $expected)
    {
        $crawler = new JsonCrawler('["first", null, "third"]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideNullArrayElementSelectors(): iterable
    {
        yield 'index' => ['$[1]', [null]];
        yield 'negative index' => ['$[-2]', [null]];
        yield 'multiple indices' => ['$[0,1]', ['first', null]];
        yield 'multiple indices with negative index' => ['$[-2,-1]', [null, 'third']];
        yield 'slice' => ['$[0:3]', ['first', null, 'third']];
        yield 'reverse slice' => ['$[::-1]', ['third', null, 'first']];
        yield 'out of bounds index' => ['$[3]', []];
    }

    public function testFullArraySlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[:]');
        $this->assertSame([3, 5, 1, 2, 4, 6], $result);
    }

    public function testReverseArraySlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[::-1]');
        $this->assertSame([6, 4, 2, 1, 5, 3], $result);
    }

    public function testLastTwoElementsSlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[-2:]');
        $this->assertSame([4, 6], $result);
    }

    public function testAllButLastTwoElementsSlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[:-2]');
        $this->assertSame([3, 5, 1, 2], $result);
    }

    public function testEverySecondElementSlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[::2]');
        $this->assertSame([3, 1, 4], $result);
    }

    public function testEverySecondElementReverseSlice()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[::-2]');
        $this->assertSame([6, 2, 5], $result);
    }

    public function testEverySecondElementReverseSliceAndBrackets()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$["a"][::-2]');
        $this->assertSame([6, 2, 5], $result);
    }

    #[DataProvider('provideSlicesInSelectorLists')]
    public function testSliceInSelectorList(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideSlicesInSelectorLists(): iterable
    {
        yield 'empty step' => ['$.a[0,1::]', [1, 2, 3]];
        yield 'empty step before an index' => ['$.a[:-2:,0]', [1, 1]];
        yield 'only colons' => ['$.a[::,0]', [1, 2, 3, 1]];
        yield 'empty step and whitespace' => ['$.a[0, 1 : : ]', [1, 2, 3]];
    }

    #[DataProvider('provideSlicesWithASignWithoutDigits')]
    public function testSliceWithASignWithoutDigitsThrows(string $path)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3]}');

        $this->expectException(JsonCrawlerException::class);

        $crawler->find($path);
    }

    public static function provideSlicesWithASignWithoutDigits(): iterable
    {
        yield 'start' => ['$.a[-:]'];
        yield 'end' => ['$.a[:-]'];
        yield 'step' => ['$.a[::-]'];
        yield 'step in a selector list' => ['$.a[0,::-]'];
        yield 'start in a selector list' => ['$.a[-:,0]'];
        yield 'step in a selector list with a filter' => ['$.a[?@==1,::-]'];
        yield 'end in a selector list with a filter' => ['$.a[:-,?@==1]'];
    }

    public function testEmptyResults()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $this->assertEmpty($crawler->find('$.a[::0]'));
        $this->assertEmpty($crawler->find('$.a[10:20]'));
        $this->assertEmpty($crawler->find('$.a[5:2]'));
    }

    public function testNegativeIndicesEdgeCases()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $result = $crawler->find('$.a[-4:-2]');
        $this->assertSame([1, 2], $result);

        $result = $crawler->find('$.a[-3:5]');
        $this->assertSame([2, 4], $result);

        $result = $crawler->find('$.a[-2:-5:-1]');
        $this->assertSame([4, 2, 1], $result);
    }

    public function testNegativeStepSliceStartingBeforeFirstElement()
    {
        $crawler = self::getSimpleCollectionCrawler();

        $this->assertSame([], $crawler->find('$.a[-7::-1]'));
        $this->assertSame([], $crawler->find('$.a[-10:-20:-2]'));
        $this->assertSame([3], $crawler->find('$.a[-6::-1]'));
    }

    #[DataProvider('provideInvalidSliceSelectors')]
    public function testInvalidSliceSelectorThrowsOnObject(string $path, string $message)
    {
        $crawler = new JsonCrawler('{"a": {"b": 1}}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideInvalidSliceSelectors(): iterable
    {
        yield 'leading zero' => ['$.a[01:]', 'slice selector numbers cannot have leading zeros'];
        yield 'negative zero' => ['$.a[-0:]', 'slice selector cannot contain negative zero'];
        yield 'integer overflow' => ['$.a[0:9007199254740992]', 'slice selector integer overflow'];
        yield 'root object' => ['$[1::01]', 'slice selector numbers cannot have leading zeros'];
    }

    #[DataProvider('provideEmptySelectorsAndArguments')]
    public function testEmptySelectorsAndArgumentsThrow(string $path, string $message)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3], "b": {"c": 1, "d": 2}}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideEmptySelectorsAndArguments(): iterable
    {
        yield 'empty index selector' => ['$.a[0,,1]', 'Expression cannot have empty selectors'];
        yield 'empty index selector with whitespace' => ['$.a[0, ,1]', 'Expression cannot have empty selectors'];
        yield 'empty name selector' => ['$.b["c",,"d"]', 'Expression cannot have empty selectors'];
        yield 'empty selector after a filter selector' => ['$.a[?@>1,,0]', 'Expression cannot have empty selectors'];
        yield 'empty filter expression' => ['$.a[?]', 'empty filter expressions are not allowed.'];
        yield 'empty filter expression with whitespace' => ['$.a[ ? ]', 'empty filter expressions are not allowed.'];
        yield 'empty filter expression after another selector' => ['$.a[0,?]', 'empty filter expressions are not allowed.'];
        yield 'empty filter expression before another selector' => ['$.a[?,0]', 'empty filter expressions are not allowed.'];
        yield 'empty filter expression after another filter' => ['$.a[?@>1,?]', 'empty filter expressions are not allowed.'];
        yield 'trailing comma in function arguments' => ['$.a[?length("abc", )==3]', 'the JsonPath function "length" requires exactly 1 argument(s).'];
        yield 'empty function argument' => ['$.a[?match("a", )]', 'the JsonPath function "match" cannot have an empty argument.'];
    }

    #[DataProvider('provideInvalidSelectorsInSelectorLists')]
    public function testInvalidSelectorInSelectorListThrows(string $json, string $path, string $message)
    {
        $crawler = new JsonCrawler($json);

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideInvalidSelectorsInSelectorLists(): iterable
    {
        yield 'member name' => ['[1, 2, 3]', '$[0,foo]', 'Unsupported bracket expression "foo"'];
        yield 'slice with too many colons' => ['[1, 2, 3]', '$[0,1:2:3:4]', 'Unsupported bracket expression "1:2:3:4"'];
        yield 'plus sign' => ['[1, 2, 3]', '$[0,+1]', 'Unsupported bracket expression "+1"'];
        yield 'decimal number' => ['[1, 2, 3]', '$[0,1.0]', 'Unsupported bracket expression "1.0"'];
        yield 'literal' => ['[1, 2, 3]', '$[0,true]', 'Unsupported bracket expression "true"'];
        yield 'two indexes without a comma' => ['[1, 2, 3]', '$[0,1 2]', 'Unsupported bracket expression "1 2"'];
        yield 'member name after a filter' => ['[1, 2, 3]', '$[0,?@==2,foo]', 'Unsupported bracket expression "foo"'];
        yield 'member name on an object' => ['{"a": 1}', '$[0,foo]', 'Unsupported bracket expression "foo"'];
        yield 'leading zero after a name' => ['{"a": 1}', "\$['a',01]", 'invalid index selector'];
        yield 'negative zero after a name' => ['{"a": 1}', "\$['a',-0]", 'invalid index selector'];
        yield 'integer overflow after a name' => ['{"a": 1}', "\$['a',9007199254740992]", 'invalid index selector'];
        yield 'member name after a name' => ['{"a": 1}', "\$['a',foo]", 'Unsupported bracket expression "foo"'];
        yield 'two indexes without a comma after a name' => ['{"a": 1}', "\$['a',1 2]", 'Unsupported bracket expression "1 2"'];
    }

    #[DataProvider('provideAdjacentStringLiterals')]
    public function testAdjacentStringLiteralsAreNotOneName(string $path)
    {
        $crawler = new JsonCrawler('{"a": 1, "b\' \'c": 2, "b\\" \\"c": 3, "bc": 4}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('Unsupported bracket expression');

        $crawler->find($path);
    }

    public static function provideAdjacentStringLiterals(): iterable
    {
        yield 'single quotes' => ["\$['b' 'c']"];
        yield 'double quotes' => ['$["b" "c"]'];
        yield 'no whitespace' => ["\$['b''c']"];
        yield 'in a selector list' => ["\$['a','b' 'c']"];
        yield 'in a selector list with a filter' => ["\$[?@,'b' 'c']"];
    }

    #[DataProvider('provideControlCharactersThatAreNotWhitespace')]
    public function testControlCharacterThatIsNotWhitespaceThrows(string $path, string $message)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3], "l": [{"x": 1}]}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideControlCharactersThatAreNotWhitespace(): iterable
    {
        yield 'vertical tab before an index' => ["\$.a[\x0B1]", 'control character U+000B is not allowed'];
        yield 'NUL after an index' => ["\$.a[1\x00]", 'control character U+0000 is not allowed'];
        yield 'vertical tab in a selector list' => ["\$.a[0,\x0B1]", 'control character U+000B is not allowed'];
        yield 'form feed in a slice' => ["\$.a[1:\f2]", 'control character U+000C is not allowed'];
        yield 'NUL in a filter' => ["\$.l[?@.x==\x001]", 'control character U+0000 is not allowed'];
        yield 'vertical tab after a member name' => ["\$.a\x0B", 'control character U+000B is not allowed'];
    }

    #[DataProvider('provideErrorMessageEndings')]
    public function testErrorMessageEndsWithASinglePeriod(string $path, string $ending)
    {
        $crawler = new JsonCrawler('{"a": 1}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessageMatches('/": '.preg_quote($ending, '/').'$/');

        $crawler->find($path);
    }

    public static function provideErrorMessageEndings(): iterable
    {
        yield 'tokenizer error' => ['$.a.', 'JSONPath syntax error at position 3: path cannot end with a dot.'];
        yield 'bracket error' => ['$[foo]', 'JSONPath syntax error: Unsupported bracket expression "foo".'];
        yield 'invalid escape sequence' => ["\$['\\q']", 'JSONPath syntax error at position 4: Invalid escape sequence "\q" in single-quoted string.'];
        yield 'invalid unicode escape sequence' => ["\$['\\uZZZZ']", 'JSONPath syntax error at position 4: Invalid unicode escape sequence.'];
    }

    public function testFilterWithFunctionCallAndIndexSelectors()
    {
        $crawler = new JsonCrawler('{"o": [{"s": "abc"}, {"s": "xy"}]}');

        $this->assertSame([['s' => 'abc'], ['s' => 'xy']], $crawler->find('$.o[?match(@.s, "a.*"),1]'));
    }

    #[DataProvider('provideIntegerLiteralsBeyondIntMax')]
    public function testFilterWithIntegerLiteralBeyondIntMax(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[9223372036854775807, 1e19, 1e20, -1e20]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideIntegerLiteralsBeyondIntMax(): iterable
    {
        yield 'equal' => ['$[?@ == 100000000000000000000]', [1.0E+20]];
        yield 'greater' => ['$[?@ > 100000000000000000000]', []];
        yield 'less' => ['$[?@ < 100000000000000000000]', [9223372036854775807, 1.0E+19, -1.0E+20]];
        yield 'negative' => ['$[?@ == -100000000000000000000]', [-1.0E+20]];
        yield 'int max' => ['$[?@ == 9223372036854775807]', [9223372036854775807]];
    }

    #[DataProvider('provideInvalidEscapesInFilters')]
    public function testInvalidEscapeSequenceInUnevaluatedFilterThrows(string $path, string $expectedMessage)
    {
        $crawler = new JsonCrawler('[]');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($expectedMessage);

        $crawler->find($path);
    }

    public static function provideInvalidEscapesInFilters(): iterable
    {
        yield 'invalid escape sequence' => ['$[?@.a == "\q"]', 'Invalid escape sequence "\q" in double-quoted string.'];
        yield 'escaped single quote in double quotes' => ['$[?@.a == "\\\'"]', 'Invalid escape sequence "\\\'" in double-quoted string.'];
        yield 'escaped double quote in single quotes' => ["\$[?@.a == '\\\"']", 'Invalid escape sequence "\"" in single-quoted string.'];
        yield 'truncated unicode escape' => ['$[?@.a == "\u12"]', 'Invalid unicode escape sequence.'];
        yield 'non-hex unicode escape' => ['$[?@.a == "\uZZZZ"]', 'Invalid unicode escape sequence.'];
        yield 'truncated low surrogate' => ['$[?@.a == "\uD83D\u"]', 'Invalid Unicode surrogate pair.'];
        yield 'short low surrogate' => ['$[?@.a == "\uD83D\u12"]', 'Invalid Unicode surrogate pair.'];
        yield 'non-hex low surrogate' => ['$[?@.a == "\uD83D\uZZZZ"]', 'Invalid Unicode surrogate pair.'];
        yield 'lone low surrogate after escaped backslash' => ['$[?@.a == "\\\\uD83D\uDC00"]', 'Invalid Unicode surrogate pair.'];
    }

    #[DataProvider('provideFiltersAfterOtherSelectors')]
    public function testFilterAfterOtherSelectors(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3], "b": {"c": 1, "d": 2}}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideFiltersAfterOtherSelectors(): iterable
    {
        yield 'index' => ['$.a[0,?@>1]', [1, 2, 3]];
        yield 'current node only' => ['$.a[0,?@]', [1, 1, 2, 3]];
        yield 'index after a name selector' => ['$["a"][0,?@>1]', [1, 2, 3]];
        yield 'index and whitespace' => ['$.a[0 , ?@>1]', [1, 2, 3]];
        yield 'slice' => ['$.a[1:,?@==1]', [2, 3, 1]];
        yield 'slice with an empty step' => ['$.a[1::,?@==1]', [2, 3, 1]];
        yield 'slice with an empty step after the filter' => ['$.a[?@==1,::]', [1, 1, 2, 3]];
        yield 'slice and whitespace' => ['$.a[1 : 2 , ?@==1]', [2, 1]];
        yield 'name' => ['$.b["c",?@==2]', [1, 2]];
        yield 'name with a question mark' => ['$.b["?",?@==2]', [2]];
        yield 'two filters' => ['$.a[0,?@>2,?@<2]', [1, 3, 1]];
        yield 'index after the filter' => ['$.a[0,?@>2,1]', [1, 3, 2]];
    }

    #[DataProvider('provideFiltersWithQuestionMarkInSelectorList')]
    public function testFilterWithQuestionMarkInSelectorList(string $path)
    {
        $crawler = new JsonCrawler('[{"s": "?", "c": [1]}, {"s": "x", "c": []}]');

        $this->assertSame([['s' => 'x', 'c' => []], ['s' => '?', 'c' => [1]]], $crawler->find($path));
    }

    public static function provideFiltersWithQuestionMarkInSelectorList(): iterable
    {
        yield 'string literal' => ['$[1, ?@.s=="?"]'];
        yield 'nested filter' => ['$[1, ?@.c[?@==1]]'];
    }

    #[DataProvider('provideInvalidFiltersAfterOtherSelectors')]
    public function testInvalidFilterAfterOtherSelectorsThrows(string $path, string $message)
    {
        $crawler = new JsonCrawler('{"a": [1, 2, 3]}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideInvalidFiltersAfterOtherSelectors(): iterable
    {
        yield 'capitalized literal' => ['$.a[0,?@==True]', 'Incorrectly capitalized literal in filter expression.'];
        yield 'non-singular query' => ['$.a[0,?@.*==1]', 'Non-singular query is not comparable.'];
        yield 'function arguments' => ['$.a[0,?length(@, @)==1]', 'the JsonPath function "length" requires exactly 1 argument(s).'];
        yield 'missing comma' => ['$.a[0 ?@>1]', 'unexpected characters before filter expression.'];
        yield 'root' => ['$[0,?@.*==1]', 'Non-singular query is not comparable.'];
        yield 'root, filter first' => ['$[?@.*==1,0]', 'Non-singular query is not comparable.'];
    }

    public function testFilterInSelectorListIsValidatedWithoutNodesToFilter()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('non-singular query is not comparable');

        (new JsonCrawler('[]'))->find('$[0, ?$.*==1]');
    }

    #[DataProvider('provideInvalidFunctionCallsAfterValidOnes')]
    public function testEveryFunctionCallIsValidated(string $path, string $message)
    {
        $crawler = new JsonCrawler('{"o": [{"s": "abc", "t": "x"}, {"s": "xy"}]}');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideInvalidFunctionCallsAfterValidOnes(): iterable
    {
        yield 'second length()' => ['$.o[?length(@.s) == 3 && length(@.s, @.t) == 3]', 'the JsonPath function "length" requires exactly 1 argument(s).'];
        yield 'count() after length()' => ['$.o[?length(@.s) == 3 && count(@.s, @.t) == 1]', 'the JsonPath function "count" requires exactly 1 argument(s).'];
        yield 'count() of a literal after count()' => ['$.o[?count(@.s) == 1 && count(1) == 1]', 'the JsonPath function "count" requires a query argument, not a literal.'];
        yield 'second match()' => ['$.o[?match(@.s, "a.*") && match(@.t,)]', 'the JsonPath function "match" cannot have an empty argument.'];
        yield 'match() after search()' => ['$.o[?search(@.s, "a") || match(@.s)]', 'the JsonPath function "match" requires exactly 2 argument(s).'];
        yield 'nested value()' => ['$.o[?length(value(@.s, )) == 3]', 'the JsonPath function "value" requires exactly 1 argument(s).'];
        yield 'nested value() after length()' => ['$.o[?length(@.s) == 3 && length(value(@.s, @.t)) == 3]', 'the JsonPath function "value" requires exactly 1 argument(s).'];
    }

    public function testFunctionCallsInStringLiteralsAreNotValidated()
    {
        $crawler = new JsonCrawler('{"o": [{"s": "length(a, b)"}, {"s": "match(a)"}]}');

        $this->assertSame([['s' => 'length(a, b)']], $crawler->find('$.o[?@.s == "length(a, b)"]'));
        $this->assertSame([['s' => 'match(a)']], $crawler->find('$.o[?@.s == \'match(a)\']'));
    }

    public function testBoundaryConditions()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": [3, 5, 1, 2, 4, 6]}
            JSON);

        $result = $crawler->find('$.a[0:6]');
        $this->assertSame([3, 5, 1, 2, 4, 6], $result);

        $result = $crawler->find('$.a[-10:10]');
        $this->assertSame([3, 5, 1, 2, 4, 6], $result);

        $result = $crawler->find('$.a[2:3]');
        $this->assertSame([1], $result);
    }

    public function testFilterComparisonIgnoresOperatorsInsideQuotedStrings()
    {
        $crawler = new JsonCrawler('[{"a==b":1,"label":"x>y"}, {"a==b":2,"label":"x>y"}, {"a==b":3,"label":"xyz"}]');

        $this->assertSame([['a==b' => 2, 'label' => 'x>y']], $crawler->find('$[?(@["a==b"] >= 2 && @.label == "x>y")]'));
    }

    public function testNestedMemberFilterDistinguishesMissingPathsFromNullAndFalse()
    {
        $crawler = new JsonCrawler(<<<JSON
            [
                {"id":1,"vendor":{"address":{"city":null}}},
                {"id":2,"vendor":{"address":{"city":false}}},
                {"id":3,"vendor":{"address":{"city":"Rome"}}},
                {"id":4,"vendor":{"address":{}}},
                {"id":5,"vendor":{"address":null}},
                {"id":6,"vendor":[]},
                {"id":7,"vendor.address.city":"Rome"}
            ]
            JSON);

        $this->assertSame([1, 2, 3], $crawler->find('$[?(@.vendor.address.city)].id'));
        $this->assertSame([1], $crawler->find('$[?(@.vendor.address.city == null)].id'));
        $this->assertSame([3], $crawler->find('$[?(@.vendor.address.city == "Rome")].id'));
    }

    public function testNestedMemberFilterWithArrayIndex()
    {
        $crawler = new JsonCrawler('[{"id":1,"a":{"b":[{"c":42}]}}, {"id":2,"a":{"b":[]}}]');

        $this->assertSame([1], $crawler->find('$[?(@.a.b[0].c == 42)].id'));
    }

    public function testFunctionArgumentDistinguishesMissingMembersFromNull()
    {
        $crawler = new JsonCrawler('[{"id":1,"item":{"price":null}}, {"id":2,"item":{}}, {"id":3,"item":{"price":0}}, {"id":4,"item":null}]');

        $this->assertSame([1, 3], $crawler->find('$[?count(@.item.price) == 1].id'));
        $this->assertSame([1], $crawler->find('$[?value(@.item.price) == null].id'));
        $this->assertSame([2, 4], $crawler->find('$[?count(@.item.price) == 0].id'));
    }

    public function testFilterByIndexedMemberChargesTheContainer()
    {
        $crawler = new JsonCrawler(json_encode([[['prices' => range(1, 1000)]]]));
        $query = '$['.implode(',', array_fill(0, 150, '0')).'][?(@.prices[0] == 0)]';

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        $crawler->find($query);
    }

    public function testCountWildcardChargesBothVisitsAndMatches()
    {
        $crawler = new JsonCrawler(json_encode([[['items' => range(1, 1000)]]]));
        $query = '$['.implode(',', array_fill(0, 80, '0')).'][?count(@.items[*]) == 0]';

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        $crawler->find($query);
    }

    public function testNameSelectionPreservesNullsAndDuplicatesButSkipsMissingMembers()
    {
        $crawler = new JsonCrawler('[{}, {"item":{"price":null}}, {"item":{}}, {"item":{"price":0}}, null]');

        $this->assertSame([0, null, 0], $crawler->find('$[0,3,1,2,3,4].item.price'));
        $this->assertSame([], $crawler->find('$[*].missing.price'));
    }

    public function testFilterAcrossMultipleContainersPreservesOrderAndDuplicates()
    {
        $crawler = new JsonCrawler(<<<JSON
            [
                [{"sku":"a","unit-count":2}, {"sku":"b","unit-count":1}],
                [],
                null,
                {"first":{"sku":"c","unit-count":3}},
                [{"sku":"d","unit-count":4}]
            ]
            JSON);

        $this->assertSame(['d', 'a', 'c', 'a'], $crawler->find('$[4,0,1,2,3,0][?(@["unit-count"] > 1)].sku'));
        $this->assertSame(['a', 'b', 'c', 'd'], $crawler->find('$[*][?length(@.sku) == 1].sku'));
    }

    public function testQuotedFilterMemberDistinguishesNullFalseAndMissingValues()
    {
        $crawler = new JsonCrawler('[{"id":1,"unit-price":null}, {"id":2,"unit-price":false}, {"id":3}, {"id":4,"unit-price":12}]');

        $this->assertSame([1, 2, 4], $crawler->find('$[?(@["unit-price"])].id'));
        $this->assertSame([1], $crawler->find("$[?(@['unit-price'] == null)].id"));
        $this->assertSame([4], $crawler->find('$[?(@["unit-price"] > 10)].id'));
    }

    public function testQuotedFilterMemberPreservesLiteralDotsAndEscapedNames()
    {
        $crawler = new JsonCrawler('[{"id":1,"a.b":42}, {"id":2,"a":{"b":42}}, {"id":3,"a.b":0}]');

        $this->assertSame([1], $crawler->find('$[?(@["a.b"] == 42)].id'));
        $this->assertSame([1], $crawler->find('$[?(@["a\u002eb"] == 42)].id'));
    }

    public function testFilterByNegativeIndexUsesEachNestedListLength()
    {
        $crawler = new JsonCrawler('[{"id":1,"offer":{"prices":[1, 2, 3]}}, {"id":2,"offer":{"prices":[2]}}, {"id":3,"offer":{"prices":[]}}]');

        $this->assertSame([2], $crawler->find('$[?(@.offer.prices[-1] == 2)].id'));
        $this->assertSame([1], $crawler->find('$[?(@.offer.prices[-2] == 2)].id'));
    }

    public function testFilterByIndexedMemberPreservesNullAndSkipsMissingIndexes()
    {
        $crawler = new JsonCrawler(<<<JSON
            [
                {"id":1,"prices":[null, 5]},
                {"id":2,"prices":[]},
                {"id":3,"prices":{"0":null}},
                {"id":4,"prices":null},
                {"id":5},
                {"id":6,"prices":[0]}
            ]
            JSON);

        $this->assertSame([1], $crawler->find('$[?(@.prices[0] == null)].id'));
        $this->assertSame([6], $crawler->find('$[?(@.prices[0] == 0)].id'));
        $this->assertSame([], $crawler->find('$[?(@.prices[2] == null)].id'));
    }

    public function testQuotedNumericMemberDoesNotSelectArrayIndexes()
    {
        $crawler = new JsonCrawler('[["array value"], {"0":"object value"}, {"0":null}]');

        $this->assertSame(['object value', null], $crawler->find('$[*]["0"]'));
    }

    public function testFilterByValue()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"a": [3, 5, 1, 2, 4, 6, {"b": "j"}, {"b": "k"}, {"b": {}}, {"b": "kilo"}]}
            JSON);

        $result = $crawler->find("$.a[?(@.b == 'kilo')]");

        $this->assertCount(1, $result);
        $this->assertSame('kilo', $result[0]['b']);
    }

    public function testMultipleConditions()
    {
        $result = self::getBookstoreCrawler()->find("$..book[?(@.price < 10 && @.category == 'reference')]");

        $this->assertCount(1, $result);
        $this->assertSame('Sayings of the Century', $result[0]['title']);
    }

    #[DataProvider('provideComparisonsWithNothing')]
    public function testNothingIsNotEqualToNull(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"items": [{"a": null}, {}, 5]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideComparisonsWithNothing(): iterable
    {
        yield 'absolute query' => ['$.items[?$.missing == null]', []];
        yield 'absolute query compared with a missing member' => ['$.items[?@.a == $.missing]', [[], 5]];
        yield 'member of a primitive value' => ['$.items[?@.a == null]', [['a' => null]]];
        yield 'member of a primitive value, not equal' => ['$.items[?@.a != null]', [[], 5]];
        yield 'value() of a missing member' => ['$.items[?value(@.a) == null]', [['a' => null]]];
        yield 'value() of an absolute query' => ['$.items[?value($.missing) == null]', []];
    }

    #[DataProvider('provideLessOrGreaterThanOrEqualComparisons')]
    public function testLessOrGreaterThanOrEqualMatchesEqualValues(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"id": 1, "a": [1], "b": [1]}, {"id": 2, "a": {"x": 1}, "b": {"x": 1}}, {"id": 3}, {"id": 4, "a": [1], "b": [2]}, {"id": 5, "a": 1, "b": 2}, {"id": 6, "a": "b", "b": "b"}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideLessOrGreaterThanOrEqualComparisons(): iterable
    {
        yield 'less than or equal' => ['$[?@.a <= @.b].id', [1, 2, 3, 5, 6]];
        yield 'greater than or equal' => ['$[?@.a >= @.b].id', [1, 2, 3, 6]];
        yield 'less than' => ['$[?@.a < @.b].id', [5]];
        yield 'greater than' => ['$[?@.b > @.a].id', [5]];
    }

    #[DataProvider('provideBooleanComparisons')]
    public function testBooleansAreNotOrdered(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"id": 1, "a": false}, {"id": 2, "a": true}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideBooleanComparisons(): iterable
    {
        yield 'less than' => ['$[?@.a < true].id', []];
        yield 'greater than' => ['$[?@.a > false].id', []];
        yield 'less than or equal' => ['$[?@.a <= true].id', [2]];
        yield 'greater than or equal' => ['$[?@.a >= false].id', [1]];
    }

    #[DataProvider('provideNestedParenthesesFilters')]
    public function testFilterWithNestedParentheses(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"a": 1, "b": 2}, {"a": 2, "b": 2}, {"a": 3, "b": 4}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideNestedParenthesesFilters(): iterable
    {
        $first = ['a' => 1, 'b' => 2];
        $second = ['a' => 2, 'b' => 2];
        $third = ['a' => 3, 'b' => 4];

        yield 'no parentheses' => ['$[?@.a == 1]', [$first]];
        yield 'one pair' => ['$[?(@.a == 1)]', [$first]];
        yield 'two pairs' => ['$[?((@.a == 1))]', [$first]];
        yield 'three pairs' => ['$[?(((@.a == 1)))]', [$first]];
        yield 'four pairs' => ['$[?((((@.a == 1))))]', [$first]];
        yield 'five pairs' => ['$[?(((((@.a == 1)))))]', [$first]];

        yield 'sibling groups' => ['$[?((@.a == 1) && (@.b == 2))]', [$first]];
        yield 'sibling groups with or' => ['$[?((@.a == 1) || (@.a == 3))]', [$first, $third]];
        yield 'wrapped sibling groups' => ['$[?(((@.a == 1) && (@.b == 2)))]', [$first]];
        yield 'nested sibling groups' => ['$[?(((@.a == 1)) && ((@.b == 2)))]', [$first]];
        yield 'sibling groups with nested or' => ['$[?(((@.a == 1) || (@.a == 2)) && (@.b == 2))]', [$first, $second]];

        yield 'negated group' => ['$[?(!(@.a == 1))]', [$second, $third]];
        yield 'negated nested group' => ['$[?(!((@.a == 1)))]', [$second, $third]];
        yield 'negated deeply nested group' => ['$[?(!(((@.a == 1))))]', [$second, $third]];
        yield 'wrapped negated group' => ['$[?((!(@.a == 1)))]', [$second, $third]];
        yield 'negated group with and' => ['$[?(!((@.a == 1)) && (@.b == 2))]', [$second]];
        yield 'negation binds tighter than and' => ['$[?(!(@.a == 1) && (@.b == 2))]', [$second]];
        yield 'negation binds tighter than or' => ['$[?(!(@.b == 2) || (@.a == 1))]', [$first, $third]];
        yield 'negation of a whole group' => ['$[?(!((@.a == 1) && (@.b == 2)))]', [$second, $third]];
        yield 'negated negated group' => ['$[?!(!(@.a == 1))]', [$first]];
        yield 'negated negated existence' => ['$[? ! ( ! @.a ) ]', [$first, $second, $third]];
        yield 'negated negated non-existence' => ['$[?!(!@.c)]', []];

        yield 'nested function call' => ['$[?((length(@) == 2))]', [$first, $second, $third]];

        yield 'literal on the left' => ['$[?(1 == @.a)]', [$first]];
        yield 'existence test group next to a comparison' => ['$[?(@.a) && (@.b == 2)]', [$first, $second]];
    }

    #[DataProvider('provideNestedParenthesesNonSingularFilters')]
    public function testNonSingularQueryIsRejectedWhateverTheNesting(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessageMatches('/non-singular query/i');

        (new JsonCrawler('[{"a": 1}]'))->find($path);
    }

    public static function provideNestedParenthesesNonSingularFilters(): iterable
    {
        yield ['$[?(@.* == 1)]'];
        yield ['$[?((@.* == 1))]'];
        yield ['$[?(((@.* == 1)))]'];
        yield ['$[?(!(@.* == 1))]'];
        yield ['$[?((@.* == 1) && (@.a == 1))]'];
    }

    #[DataProvider('provideInvalidDotNotationSegments')]
    public function testInvalidDotNotationSegmentThrows(string $path, string $message)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        (new JsonCrawler('{"a": {"b": 1}, "a-b": {"c": 1}, "x": [{"a-b": {"c": 1}}]}'))->find($path);
    }

    public static function provideInvalidDotNotationSegments(): iterable
    {
        yield 'dash sign' => ['$.a-b.c', 'invalid character in property name "a-b"'];
        yield 'relative query' => ['$.x[?@.a-b.c]', 'invalid character in property name "a-b"'];
        yield 'whitespace after dot' => ['$.a. .b', 'whitespace is not allowed after a dot.'];
        yield 'trailing whitespace after a name' => ['$.a ', 'whitespace is not allowed at the end of the query.'];
        yield 'trailing whitespace after a bracket' => ["\$['a']\n", 'whitespace is not allowed at the end of the query.'];
        yield 'trailing whitespace after the root' => ['$ ', 'whitespace is not allowed at the end of the query.'];
        yield 'bracket after dot in relative query' => ['$.x[?@.[0]]', 'a dot must be followed by a member name or a wildcard.'];
        yield 'trailing descendant in relative query' => ['$.x[?@.a..]', 'descendant segment must be followed by a selector.'];
    }

    #[DataProvider('provideValidDotNotationSegments')]
    public function testValidDotNotationSegments(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"x": [{"a": {"b": 1}}]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideValidDotNotationSegments(): iterable
    {
        yield 'name after index' => ['$.x[0].a.b', [1]];
        yield 'relative query' => ['$.x[?@.a.b==1]', [['a' => ['b' => 1]]]];
        yield 'descendant after name in relative query' => ['$.x[?@.a..b]', [['a' => ['b' => 1]]]];
    }

    #[DataProvider('provideParenthesizedComparisonOperands')]
    public function testParenthesizedComparisonOperandThrows(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('parenthesized expression is not comparable');

        (new JsonCrawler('[{"a": 1, "b": 2}]'))->find($path);
    }

    public static function provideParenthesizedComparisonOperands(): iterable
    {
        yield 'left' => ['$[?(@.a)==1]'];
        yield 'right' => ['$[?1==(@.a)]'];
        yield 'with whitespace' => ['$[? ( @.a ) == 1 ]'];
        yield 'wrapped' => ['$[?((@.a)==1)]'];
        yield 'negated' => ['$[?!(@.a)==1]'];
        yield 'next to a valid comparison' => ['$[?@.b==2 && (@.a)<1]'];
    }

    #[DataProvider('provideRepeatedLogicalNotOperators')]
    public function testRepeatedLogicalNotOperatorIsRejected(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('logical NOT operator cannot be repeated');

        (new JsonCrawler('[{"a": 1}, {"b": 2}]'))->find($path);
    }

    public static function provideRepeatedLogicalNotOperators(): iterable
    {
        yield 'existence' => ['$[?!!@.a]'];
        yield 'blank space between' => ['$[?! !@.a]'];
        yield 'inside a group' => ['$[?!(!!@.a)]'];
        yield 'right operand' => ['$[?@.b || !!@.a]'];
    }

    #[DataProvider('provideChainedComparisons')]
    public function testChainedComparisonIsRejected(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('comparison operator cannot be chained');

        (new JsonCrawler('[{"s": ")", "n": 1}]'))->find($path);
    }

    public static function provideChainedComparisons(): iterable
    {
        yield 'same operator' => ['$[?@.n==1==1]'];
        yield 'different operators' => ['$[?@.n<1<=2]'];
        yield 'around a string literal with a parenthesis' => ['$[?@.s==\')\'==@.s]'];
    }

    #[DataProvider('provideStringLiteralsWithOperators')]
    public function testOperatorsInStringLiteralsAreNotEvaluated(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"s": "x==(y"}, {"s": "a)b"}, {"s": "&& !!y"}, {"s": "||"}, {"s": "a\\"==b"}, {"s": "!=<=>=<>"}, {"s": "a\'==b"}, {"s": "?"}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideStringLiteralsWithOperators(): iterable
    {
        yield 'opening parenthesis on the left' => ['$[?\'x==(y\' == @.s].s', ['x==(y']];
        yield 'opening parenthesis on the right' => ['$[?@.s == "x==(y"].s', ['x==(y']];
        yield 'closing parenthesis on the left' => ['$[?"a)b" == @.s].s', ['a)b']];
        yield 'closing parenthesis on the right' => ['$[?@.s == \'a)b\'].s', ['a)b']];
        yield 'logical operators on the left' => ['$[?"&& !!y" == @.s].s', ['&& !!y']];
        yield 'logical operators on the right' => ['$[?@.s == "&& !!y"].s', ['&& !!y']];
        yield 'or operator on the left' => ['$[?\'||\' == @.s].s', ['||']];
        yield 'or operator on the right' => ['$[?@.s == "||"].s', ['||']];
        yield 'comparison operators on the left' => ['$[?\'!=<=>=<>\' == @.s].s', ['!=<=>=<>']];
        yield 'comparison operators on the right' => ['$[?@.s >= "!=<=>=<>" && @.s < "&"].s', ['!=<=>=<>']];
        yield 'escaped double quote' => ['$[?"a\\"==b" == @.s].s', ['a"==b']];
        yield 'unescaped double quote in single quotes' => ['$[?\'a"==b\' == @.s].s', ['a"==b']];
        yield 'escaped single quote' => ['$[?\'a\\\'==b\' == @.s].s', ["a'==b"]];
        yield 'unescaped single quote in double quotes' => ['$[?"a\'==b" == @.s].s', ["a'==b"]];
        yield 'next to a logical operator' => ['$[?@.s == \'(\' || @.s == "a)b" || @.s == \'||\'].s', ['a)b', '||']];
        yield 'wrapped in parentheses' => ['$[?(@.s == "a)b")].s', ['a)b']];
        yield 'in a negated group' => ['$[?!(@.s != \')(\' && @.s != "a)b")].s', ['a)b']];
        yield 'question mark in a filter before an index' => ['$[?@.s == \'?\', 0].s', ['?', 'x==(y']];
        yield 'question mark in a filter after an index' => ['$[0, ?@.s == "?"].s', ['x==(y', '?']];
    }

    #[DataProvider('provideMissingOrInvalidFilterOperands')]
    public function testMissingOrInvalidFilterOperandIsRejected(string $path, string $message)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        (new JsonCrawler('[{"a": 1, "b": 2}]'))->find($path);
    }

    public static function provideMissingOrInvalidFilterOperands(): iterable
    {
        yield 'negation without operand' => ['$[?!]', 'JSON path "!": empty expressions are not allowed'];
        yield 'negated empty group' => ['$[?!()]', 'JSON path "()": empty expressions are not allowed'];
        yield 'empty group' => ['$[?()]', 'JSON path "?()": empty expressions are not allowed'];
        yield 'blank group' => ['$[?( )]', 'JSON path "?( )": empty expressions are not allowed'];
        yield 'and without right operand' => ['$[?@.a&&]', 'JSON path "@.a&&": empty expressions are not allowed'];
        yield 'or without left operand' => ['$[?||@.a]', 'JSON path "||@.a": empty expressions are not allowed'];
        yield 'comparison without right operand' => ['$[?@.a==]', 'comparison operand is missing'];
        yield 'comparison without left operand' => ['$[?==1]', 'comparison operand is missing'];
        yield 'not-equal comparison without left operand' => ['$[?!=1]', 'comparison operand is missing'];
        yield 'negated comparison' => ['$[?!@.a==1]', 'logical NOT operator cannot apply to a comparison'];
        yield 'negated comparison as right operand' => ['$[?@.b || !@.a<1]', 'logical NOT operator cannot apply to a comparison'];
        yield 'negated comparison with a parenthesis in a string' => ["\$[?!'('==@.a]", 'logical NOT operator cannot apply to a comparison'];
        yield 'negated group as comparison operand' => ['$[?@.a==!(1)]', 'operand is not comparable'];
        yield 'negated query as comparison operand' => ['$[?@.a==!@.b]', 'operand is not comparable'];
        yield 'minus sign before a group' => ['$[?@.a==-(1)]', 'operand is not comparable'];
        yield 'minus sign before a group on the left' => ['$[?-(1)==@.a]', 'operand is not comparable'];
        yield 'string literal followed by text' => ["\$[?@.a=='x'y]", 'operand is not comparable'];
        yield 'function call followed by text' => ['$[?@.a==length(@.a)x]', 'operand is not comparable'];
        yield 'negated comparison next to another selector' => ['$[0,?!@.a==1]', 'logical NOT operator cannot apply to a comparison'];
        yield 'missing operand next to another selector' => ['$[?@.a&&,0]', 'JSON path "@.a&&": empty expressions are not allowed'];
    }

    #[DataProvider('provideValidFilterOperands')]
    public function testValidFilterOperands(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"a": 1, "b": 2}, {"a": "x"}, {"b": 1}, {"a": -1}, {"a": -50}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideValidFilterOperands(): iterable
    {
        $first = ['a' => 1, 'b' => 2];
        $second = ['a' => 'x'];
        $third = ['b' => 1];
        $fourth = ['a' => -1];
        $fifth = ['a' => -50];

        yield 'negated comparison group' => ['$[?!(@.a==1)]', [$second, $third, $fourth, $fifth]];
        yield 'negated existence' => ['$[?!@.a]', [$third]];
        yield 'negative integer' => ['$[?@.a==-1]', [$fourth]];
        yield 'negative number with fraction and exponent' => ['$[?@.a==-0.5e2]', [$fifth]];
        yield 'negated function' => ["\$[?!match(@.a, 'x')]", [$first, $third, $fourth, $fifth]];
        yield 'existence group' => ['$[?(@.a)]', [$first, $second, $fourth, $fifth]];
        yield 'comparison and existence' => ['$[?@.a==1&&@.b]', [$first]];
        yield 'nested existence groups' => ['$[?(((@.a)))]', [$first, $second, $fourth, $fifth]];
    }

    #[DataProvider('provideOperatorsInStringLiterals')]
    public function testOperatorsInStringLiteralsAreNotSplit(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"a": "a&&b"}, {"a": "x!=y"}, {"a": "("}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideOperatorsInStringLiterals(): iterable
    {
        yield 'and in the left literal' => ["\$[?'a&&b'==@.a]", [['a' => 'a&&b']]];
        yield 'not-equal in the right literal' => ["\$[?@.a=='x!=y']", [['a' => 'x!=y']]];
        yield 'parenthesis in a literal after or' => ["\$[?@.b || '('==@.a]", [['a' => '(']]];
        yield 'or in a negated group' => ['$[?!(@.a=="a||b")]', [['a' => 'a&&b'], ['a' => 'x!=y'], ['a' => '(']]];
    }

    #[DataProvider('provideInvalidQueriesOnDocumentsTheyDoNotReach')]
    public function testInvalidQueryThrowsWhateverTheDocument(string $path, string $json, string $message)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        (new JsonCrawler($json))->find($path);
    }

    #[DataProvider('provideInvalidQueriesOnDocumentsTheyDoNotReach')]
    public function testInvalidQueryThrowsWhateverTheStreamedDocument(string $path, string $json, string $message)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        (new JsonCrawler(self::createStream($json)))->find($path);
    }

    public static function provideInvalidQueriesOnDocumentsTheyDoNotReach(): iterable
    {
        foreach ([
            'non-singular absolute query in a comparison' => ['[?$.*==1]', 'non-singular query is not comparable'],
            'leading zero in a slice' => ['[0:01]', 'slice selector numbers cannot have leading zeros'],
            'leading zero in an index' => ['[01]', 'invalid index selector'],
            'unknown function in a test' => ['[?foo(@)]', 'invalid function "foo"'],
            'unknown function in a comparison' => ['[?foo(@)==1]', 'invalid function "foo"'],
            'non-singular argument of length()' => ['[?length(@..a)==1]', 'the JsonPath function "length" argument must be a singular query'],
            'non-singular second argument of match()' => ['[?match(@.b, @..b)]', 'non-singular query is not allowed as argument to "match" function'],
            'filter before another selector' => ['[?$.*==1,0]', 'non-singular query is not comparable'],
            'leading zero in a relative query' => ['[?@[01]]', 'invalid index selector'],
            'leading zero in an absolute comparison operand' => ['[?@.a==$[01]]', 'invalid index selector'],
            'leading zero in an absolute existence test' => ['[?$[01]]', 'invalid index selector'],
            'non-singular comparison in a nested filter' => ['[?count(@[?$.*==1])==1]', 'non-singular query is not comparable'],
            'unknown function as an argument' => ['[?length(foo(@))==1]', 'invalid function "foo"'],
            'blank space around an index in a comparison' => ['[?@[ 0 ]==1]', 'non-singular query is not comparable'],
            'blank space around a name in a comparison' => ['[?@["a" ]==1]', 'non-singular query is not comparable'],
            'line feed after an index in a comparison' => ["[?1==@[0\n]]", 'non-singular query is not comparable'],
            'filter in an absolute comparison operand' => ['[?$[?@.a]==1]', 'non-singular query is not comparable'],
        ] as $name => [$selector, $message]) {
            yield $name.', scalar root' => ['$'.$selector, '1', $message];
            yield $name.', missing parent' => ['$.x'.$selector, '{}', $message];
        }
    }

    #[DataProvider('provideValidQueriesOnAnyDocument')]
    public function testValidQueryIsEvaluatedWhateverTheDocument(string $path, string $json, array $expected)
    {
        $this->assertSame($expected, (new JsonCrawler($json))->find($path));
        $this->assertSame($expected, (new JsonCrawler(self::createStream($json)))->find($path));
    }

    public static function provideValidQueriesOnAnyDocument(): iterable
    {
        foreach ([
            'logical NOT' => ['[?!@.a]', [['b' => 'a']]],
            'parenthesized comparison' => ['[?(@.a==1)]', [['a' => 1]]],
            'singular absolute query in a comparison' => ['[?$[0].a==1]', [['a' => 1], ['b' => 'a']]],
            'slice' => ['[0:1]', [['a' => 1]]],
            'index' => ['[1]', [['b' => 'a']]],
            'function in a test' => ['[?match(@.b, "a")]', [['b' => 'a']]],
            'function in a comparison' => ['[?length(@)==1]', [['a' => 1], ['b' => 'a']]],
            'singular argument of length()' => ['[?length(@.b)==1]', [['b' => 'a']]],
            'singular second argument of match()' => ['[?match(@.b, @.b)]', [['b' => 'a']]],
            'filter before another selector' => ['[?!@.a,0]', [['b' => 'a'], ['a' => 1]]],
            'index in an absolute comparison operand' => ['[?@.a==$[0].a]', [['a' => 1]]],
            'index in an absolute existence test' => ['[?$[0]]', [['a' => 1], ['b' => 'a']]],
            'nested filter' => ['[?count(@[?!@.a])==1]', [['a' => 1], ['b' => 'a']]],
            'function as an argument' => ['[?length(value(@.b))==1]', [['b' => 'a']]],
            'filter in an absolute existence test' => ['[?$[?@.a]]', [['a' => 1], ['b' => 'a']]],
            'more nested filters than the parse cache holds' => [str_repeat('[?@', 100).str_repeat(']', 100), []],
        ] as $name => [$selector, $expected]) {
            yield $name.', scalar root' => ['$'.$selector, '1', []];
            yield $name.', missing parent' => ['$.x'.$selector, '{}', []];
            yield $name.', matching document' => ['$'.$selector, '[{"a": 1}, {"b": "a"}]', $expected];
        }
    }

    public function testEmptyResult()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?(@.price > 1000)]');

        $this->assertEmpty($result);
    }

    public function testDirectRecursion()
    {
        $result = self::getBookstoreCrawler()->find('$..price');

        $this->assertCount(5, $result);
    }

    public function testCombinedFilters()
    {
        $result = self::getBookstoreCrawler()->find("$..book[?(@.price > 20 && @.category == 'fiction')]");

        $this->assertCount(1, $result);
        $this->assertSame('The Lord of the Rings', $result[0]['title']);
    }

    public function testMatchFunction()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?match(@.title, 'Sw[a-z]rd of Honour')]");

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testMatchFunctionDoesNotMatchSubstring()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?match(@.title, 'Sw[a-z]rd')]");

        $this->assertCount(0, $result);
    }

    public function testMatchFunctionWithOuterParentheses()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?(match(@.title, 'Sw[a-z]rd of Honour'))]");

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testSearchFunctionMatchSubstring()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?search(@.title, 'of H[ou]nour')]");

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testSearchFunctionWithOuterParentheses()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?(search(@.title, 'of Hon.{2}r'))]");

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testMatchFunctionAnchorsWholeAlternation()
    {
        $crawler = new JsonCrawler(json_encode(['abc', 'xb', 'a', 'b']));

        $this->assertSame(['a', 'b'], $crawler->find("$[?match(@, 'a|b')]"));
    }

    public function testMatchFunctionDoesNotMatchBeforeTrailingNewline()
    {
        $crawler = new JsonCrawler(json_encode(['a', "a\n"]));

        $this->assertSame(['a'], $crawler->find("$[?match(@, 'a')]"));
    }

    public function testMatchAndSearchFunctionsWithSlash()
    {
        $crawler = new JsonCrawler(json_encode(['a/b', 'ab']));

        $this->assertSame(['a/b'], $crawler->find("$[?match(@, 'a/b')]"));
        $this->assertSame(['a/b'], $crawler->find("$[?search(@, '/')]"));
    }

    #[DataProvider('provideCaretsAndDollars')]
    public function testMatchAndSearchFunctionsHaveNoAnchors(string $path, array $expected)
    {
        $crawler = new JsonCrawler('["abc", "^abc", "abc$", "a^b", "$100", "100"]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideCaretsAndDollars(): iterable
    {
        yield 'match() with a caret' => ['$[?match(@, "^ab.*")]', ['^abc']];
        yield 'match() with a dollar' => ['$[?match(@, ".*bc$")]', ['abc$']];
        yield 'match() with a price' => ['$[?match(@, "$[0-9]+")]', ['$100']];
        yield 'match() with a caret in the middle' => ['$[?match(@, "a^b")]', ['a^b']];
        yield 'search() with a caret' => ['$[?search(@, "^a")]', ['^abc']];
        yield 'search() with a dollar' => ['$[?search(@, "c$")]', ['abc$']];
        yield 'escaped' => ['$[?search(@, "\\\\^a|c\\\\$")]', ['^abc', 'abc$']];
        yield 'negated character class' => ['$[?match(@, "[^a^]+")]', ['$100', '100']];
        yield 'character class' => ['$[?search(@, "[$^]b")]', ['a^b']];
    }

    public function testValueFunction()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?value(@.price) == 8.95]');

        $this->assertCount(1, $result);
        $this->assertSame('Sayings of the Century', $result[0]['title']);
    }

    #[DataProvider('provideFunctionArguments')]
    public function testFunctionArgumentIsTheSelectedNode(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"list": [1, 2], "items": [{"a": [1, 2]}, {"a": "abc"}]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideFunctionArguments(): iterable
    {
        yield 'value() of an array' => ['$.items[?value(@.a) == 1]', []];
        yield 'value() of an array compared with the array' => ['$.items[?value(@.a) == @.a]', [['a' => [1, 2]], ['a' => 'abc']]];
        yield 'value() of an absolute query that selects an array' => ['$.items[?value($.list) == @.a]', [['a' => [1, 2]]]];
        yield 'value() of a bracket query' => ['$.items[?value(@["a"]) == @.a]', [['a' => [1, 2]], ['a' => 'abc']]];
        yield 'length() of a bracket query' => ['$.items[?length(@["a"]) == 3]', [['a' => 'abc']]];
        yield 'match() of a bracket query' => ['$.items[?match(@["a"], "a.c")]', [['a' => 'abc']]];
        yield 'search() of a bracket query' => ['$.items[?search(@["a"], "b")]', [['a' => 'abc']]];
    }

    public function testSearchFunctionFailsClosedOnPathologicalRegex()
    {
        $crawler = new JsonCrawler(json_encode(['items' => [str_repeat('a', 40).'!']]));

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('Error while crawling JSON with JSON path "(a+)+[^a!]": the regular expression needs more backtracking than allowed.');

        $crawler->find('$.items[?search(@, "(a+)+[^a!]")]');
    }

    public function testSearchFunctionIsBoundedOnLongStrings()
    {
        // this pattern stays under the backtracking limit at every starting position, but PCRE
        // restarts its counter at each of them, so the cost is paid once per character
        $crawler = new JsonCrawler(json_encode(['items' => [str_repeat('a', 100000)]]));

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the regular expression needs more backtracking than allowed');

        $crawler->find('$.items[?search(@, "(a?){11}[^a]")]');
    }

    public function testSearchFunctionAcceptsLongStrings()
    {
        $crawler = new JsonCrawler(json_encode(['items' => [str_repeat('lorem ipsum ', 600000)]]));

        $this->assertSame([], $crawler->find('$.items[?search(@, "foo")]'));
    }

    public function testRegexBudgetIsSharedByAllTheCallsOfOneQuery()
    {
        $crawler = new JsonCrawler(json_encode(['items' => array_fill(0, 100, str_repeat('lorem ipsum ', 2520))]));
        $query = '$.items[?'.implode(' || ', array_fill(0, 10, 'search(@, "zz")')).']';

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the regular expression needs more backtracking than allowed');

        $crawler->find($query);
    }

    public function testExistenceTestFailsClosedOnPathologicalRegex()
    {
        $crawler = new JsonCrawler(json_encode(['items' => [1, 2], 'data' => [str_repeat('a', 40).'!']]));

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the regular expression needs more backtracking than allowed');

        $crawler->find('$.items[?$.data[?search(@, "(a+)+[^a!]")]]');
    }

    public function testDeeplyNestedFilterExpressionIsRejected()
    {
        // a hostile query of nested logical-NOT operators would otherwise drive
        // unbounded recursion while validating the filter and exhaust memory (CWE-674)
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('filter expression is too deeply nested');

        (new JsonCrawler('[1]'))->find('$[?'.str_repeat('!(', 1000).'@.a'.str_repeat(')', 1000).']');
    }

    #[DataProvider('provideFiltersWithTooDeeplyNestedParentheses')]
    public function testFilterWithTooDeeplyNestedParenthesesIsRejectedWhileParsing(string $json, string $query)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('filter expression is too deeply nested.');

        (new JsonCrawler($json))->find($query);
    }

    public static function provideFiltersWithTooDeeplyNestedParentheses(): iterable
    {
        yield 'function calls' => ['[0]', '$.x[?'.str_repeat('length(', 1000).'@'.str_repeat(')', 1000).' == 1]'];
        yield 'function calls in a relative query' => ['[[], []]', '$[?@.x[?'.str_repeat('value(', 1400).'@'.str_repeat(')', 1400).' == 1]]'];
        yield 'wrapping parentheses' => ['[0]', '$[?'.str_repeat('(', 4990).'@'.str_repeat(')', 4990).']'];
        yield 'wrapping parentheses in a union' => ['[0]', '$[?'.str_repeat('(', 4990).'@'.str_repeat(')', 4990).',0]'];
    }

    #[DataProvider('provideQueriesInFilterOperands')]
    public function testQueriesInFilterOperandsAreTokenizedOncePerQuery(string $query)
    {
        $cpuTimeOfFind = static function (int $items) use ($query): float {
            $crawler = new JsonCrawler(json_encode(array_fill(0, $items, ['a' => 1])));
            $start = getrusage();
            $crawler->find($query);
            $end = getrusage();

            return $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6;
        };

        $oneItemTime = $cpuTimeOfFind(1);
        $time = $cpuTimeOfFind(20);

        $this->assertLessThan(2 * $oneItemTime + 0.1, $time, \sprintf('Filtering 20 items took %.2fs, against %.2fs for 1 item.', $time, $oneItemTime));
    }

    public static function provideQueriesInFilterOperands(): iterable
    {
        // calls nested about as deeply as allowed, in a query that selects nothing
        $filter = '[?('.implode(' || ', array_fill(0, 6, str_repeat('value(', 98).'@'.str_repeat(')', 98).' == 1')).')]';

        yield 'existence test' => ['$[?@.x'.$filter.']'];
        yield 'function argument' => ['$[?count(@.x'.$filter.') > 0]'];
    }

    public function testTooLongFilterExpressionIsRejectedWhileParsing()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 10003: filter expression is too long.');

        (new JsonCrawler('[1]'))->find('$[?'.implode('&&', array_fill(0, 2000, '@.a==1')).']');
    }

    #[DataProvider('provideTooLongQueries')]
    public function testTooLongQueryIsRejectedBeforeBeingParsed(string|JsonPath $query)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query is longer than 100000 bytes');

        (new JsonCrawler('{"a":1}'))->find($query);
    }

    public static function provideTooLongQueries(): iterable
    {
        yield 'whitespace' => ['$.a'.str_repeat(' ', 1000000)];
        yield 'union of filters' => ['$['.implode(',', array_fill(0, 30000, '?@.a')).']'];
        yield 'one byte too many' => ['$.a'.str_repeat(' ', 99998)];
        yield 'JsonPath' => [(new JsonPath())->key(str_repeat('a', 100000))];
    }

    public function testLongestQueryIsAccepted()
    {
        $this->assertSame([1], (new JsonCrawler('{"a":1}'))->find('$'.str_repeat(' ', 99997).'.a'));
    }

    #[DataProvider('provideLongFilterExpressions')]
    public function testLongFilterExpressionsAreEvaluatedCorrectly(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"items": [{"x": 1}, {"x": 2}, {"x": 3}]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideLongFilterExpressions(): iterable
    {
        $chain = static fn (string $clause, string $operator) => implode($operator, array_fill(0, 100, $clause));

        yield 'conjunction' => ['$.items[?'.$chain('@.x == 1', ' && ').']', [['x' => 1]]];
        yield 'disjunction' => ['$.items[?'.$chain('@.x == 1', ' || ').']', [['x' => 1]]];
        yield 'negated conjunction' => ['$.items[?'.$chain('!(@.x == 1)', ' && ').']', [['x' => 2], ['x' => 3]]];
        yield 'parenthesized conjunction' => ['$.items[?'.$chain('(@.x < 3)', ' && ').']', [['x' => 1], ['x' => 2]]];
        yield 'function calls' => ['$.items[?'.$chain('length(@) == 1', ' && ').']', [['x' => 1], ['x' => 2], ['x' => 3]]];
    }

    #[DataProvider('provideQueriesWithManyDistinctFilters')]
    public function testManyDistinctFiltersAreEvaluatedCorrectly(string $json, string $path)
    {
        $crawler = new JsonCrawler($json);
        $expected = json_decode($json, true);

        $this->assertSame($expected, $crawler->find($path));
        $this->assertSame($expected, $crawler->find($path));
        $this->assertSame([$expected[0]], $crawler->find('$[?@ == 1 || @[?@ == 1]]'));
        $this->assertSame([$expected[0]], $crawler->find('$[?@ == 1 || @[?@ == 1]]'));
    }

    public static function provideQueriesWithManyDistinctFilters(): iterable
    {
        $filters = static fn (string $filter) => \array_map(static fn (int $i) => \sprintf($filter, $i), range(1, 100));

        yield 'union' => [json_encode(range(1, 100)), '$['.implode(',', $filters('?@ == %d')).']'];
        yield 'nested filters' => [json_encode(\array_map(static fn (int $i) => [$i], range(1, 100))), '$[?'.implode(' || ', $filters('@[?@ == %d]')).']'];
    }

    public function testFiltersAreParsedOncePerQueryWhateverTheirNumber()
    {
        $cpuTimeOfFind = static function (string $query): float {
            $crawler = new JsonCrawler(json_encode(array_fill(0, 40, [])));
            $start = getrusage();
            $crawler->find($query);
            $end = getrusage();

            return $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6;
        };

        // a filter about as slow to parse as a filter can be, next to 64 short ones
        $filters = \array_map(static fn (int $i) => '?@.b'.$i, range(1, 64));
        $filters[] = '?'.implode(' && ', array_fill(0, 99, '@.'.str_repeat('a', 85)));
        $query = '$[*]['.implode(',', $filters).']';
        $filters[0] = $filters[1];

        $fewerFiltersTime = $cpuTimeOfFind('$[*]['.implode(',', $filters).']');
        $time = $cpuTimeOfFind($query);

        $this->assertLessThan(3 * $fewerFiltersTime + 0.1, $time, \sprintf('Evaluating 65 distinct filters took %.2fs, against %.2fs for 64 of them.', $time, $fewerFiltersTime));
    }

    public function testDeepExpressionInFilter()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?(@.publisher.address.city == "Springfield")]');

        $this->assertCount(1, $result);
        $this->assertSame('Sword of Honour', $result[0]['title']);
    }

    public function testWildcardInFilterComparisonThrows()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessageMatches('/non-singular query is not comparable/');

        self::getBookstoreCrawler()->find('$.store.book[?(@.publisher.* == "my-publisher")]');
    }

    public function testWildcardInFunctionThrows()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('non-singular query is not allowed as argument to "match" function');

        self::getBookstoreCrawler()->find('$.store.book[?match(@.publisher.*.city, "Spring.+")]');
    }

    public function testUseAtSymbolReturnsAll()
    {
        $result = self::getBookstoreCrawler()->find('$.store.bicycle[?(@ == @)]');

        $this->assertSame([
            'red',
            399,
        ], $result);
    }

    public function testUseAtSymbolAloneReturnsAll()
    {
        $result = self::getBookstoreCrawler()->find('$.store.bicycle[?(@)]');

        $this->assertSame([
            'red',
            399,
        ], $result);
    }

    public function testValueFunctionWithOuterParentheses()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?(value(@.price) == 8.95)]');

        $this->assertCount(1, $result);
        $this->assertSame('Sayings of the Century', $result[0]['title']);
    }

    public function testLengthFunction()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?length(@.author) > 12]');

        $this->assertCount(2, $result);
        $this->assertSame('Herman Melville', $result[0]['author']);
        $this->assertSame('J. R. R. Tolkien', $result[1]['author']);
    }

    public function testLengthFunctionWithOuterParentheses()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?(length(@.author) > 12)]');

        $this->assertCount(2, $result);
        $this->assertSame('Herman Melville', $result[0]['author']);
        $this->assertSame('J. R. R. Tolkien', $result[1]['author']);
    }

    public function testMatchFunctionWithMultipleSpacesTrimmed()
    {
        $result = self::getBookstoreCrawler()->find("$.store.book[?(match(@.title, 'Sword   of  Honour'))]");

        $this->assertSame([], $result);
    }

    public function testFilterMultiline()
    {
        $result = self::getBookstoreCrawler()->find(
            '$
                    .store
                    .book[?
                      length(@.author)>12
                    ]'
        );

        $this->assertCount(2, $result);
        $this->assertSame('Herman Melville', $result[0]['author']);
        $this->assertSame('J. R. R. Tolkien', $result[1]['author']);
    }

    public function testCountFunction()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?count(@.extra) != 0]');

        $this->assertCount(1, $result);
        $this->assertSame([42], $result[0]['extra']);
    }

    public function testCountFunctionWithOuterParentheses()
    {
        $result = self::getBookstoreCrawler()->find('$.store.book[?(count(@.extra) != 0)]');

        $this->assertCount(1, $result);
        $this->assertSame([42], $result[0]['extra']);
    }

    #[DataProvider('provideNonSingularRelativeQueryFunctionArguments')]
    public function testNonSingularRelativeQueryFunctionArgument(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the JsonPath function "length" argument must be a singular query');

        self::getBookstoreCrawler()->find($path);
    }

    public static function provideNonSingularRelativeQueryFunctionArguments(): array
    {
        return [
            ['$.store.book[?length(@.*) > 0]'],
            ['$.store.book[?length(@..author) > 0]'],
        ];
    }

    #[DataProvider('provideNestedFiltersCombiningConditions')]
    public function testNestedFilterCombiningConditions(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"l": [{"t": [{"a": 1}, {"b": 2}]}, {"t": [{"a": 3}]}]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideNestedFiltersCombiningConditions(): iterable
    {
        $first = ['t' => [['a' => 1], ['b' => 2]]];
        $second = ['t' => [['a' => 3]]];

        yield 'or' => ['$.l[?@.t[?@.a == 3 || @.b]]', [$first, $second]];
        yield 'and' => ['$.l[?@.t[?@.a && @.a > 2]]', [$second]];
        yield 'negated' => ['$.l[?!@.t[?@.a && @.a > 2]]', [$first]];
        yield 'next to another condition' => ['$.l[?@.t[?@.a == 3 || @.b] && @.t[1]]', [$first]];
        yield 'in a function argument' => ['$.l[?count(@.t[?@.a || @.b]) == 2]', [$first]];
        yield 'followed by a wildcard' => ['$.l[?@.t[?3 == @.a].*]', [$second]];
        yield 'followed by descendants' => ['$.l[?@.t[?@.a == @.a]..a]', [$first, $second]];
    }

    public function testUnknownFunction()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('invalid function "unknown"');

        self::getBookstoreCrawler()->find('$.store.book[?unknown(@.extra) != 0]');
    }

    #[DataProvider('provideLiteralArgumentsOfFunctionsExpectingNodes')]
    public function testLiteralArgumentOfFunctionExpectingNodesThrows(string $path, string $message)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        self::getBookstoreCrawler()->find($path);
    }

    public static function provideLiteralArgumentsOfFunctionsExpectingNodes(): iterable
    {
        yield 'count() of a number' => ['$.store.book[?count(1) == 1]', 'the JsonPath function "count" requires a query argument, not a literal.'];
        yield 'value() of a number' => ['$.store.book[?value(1) == 1]', 'the JsonPath function "value" requires a query argument, not a literal.'];
        yield 'value() of zero' => ['$.store.book[?value(0) == 0]', 'the JsonPath function "value" requires a query argument, not a literal.'];
        yield 'value() of a string' => ['$.store.book[?value("a") == "a"]', 'the JsonPath function "value" requires a query argument, not a literal.'];
        yield 'value() of null' => ['$.store.book[?value(null) == null]', 'the JsonPath function "value" requires a query argument, not a literal.'];
    }

    #[DataProvider('provideFiltersCombiningComparisons')]
    public function testFilterCombiningComparisons(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"l": [{"a": 1, "b": true}, {"a": 2, "c": [0]}], "x,y": 1}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideFiltersCombiningComparisons(): iterable
    {
        $first = ['a' => 1, 'b' => true];
        $second = ['a' => 2, 'c' => [0]];

        yield 'number on the left after a number on the right' => ['$.l[?@.a > 0 && 1 == @.a]', [$first]];
        yield 'number on the left after a number on the right, or' => ['$.l[?@.a == 5 || 2 == @.a]', [$second]];
        yield 'boolean on the left' => ['$.l[?@.a == 1 && true == @.b]', [$first]];
        yield 'two literals' => ['$.l[?@.a == 1 && 1 < 2]', [$first]];
        yield 'non-singular query next to a comparison' => ['$.l[?@.a == @.b || @.c[*]]', [$second]];
        yield 'non-singular query in another filter' => ['$.l[?@.a == @.d, ?@.c[*]]', [$second]];
        yield 'comma in a name' => ["\$.l[?@.a == \$['x,y']]", [$first]];
        yield 'value() and a boolean' => ['$.l[?value(@.b) == true]', [$first]];
        yield 'boolean and value()' => ['$.l[?false != value(@.b)]', [$first, $second]];
        yield 'count() and a boolean' => ['$.l[?count(@.*) == true]', []];
        yield 'length() and a boolean' => ['$.l[?length(@.c) != false]', [$first, $second]];
    }

    #[DataProvider('provideFiltersWithUnexpectedOperands')]
    public function testFilterWithUnexpectedOperandThrows(string $path, string $message)
    {
        $crawler = new JsonCrawler('[{"a": 1}]');

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage($message);

        $crawler->find($path);
    }

    public static function provideFiltersWithUnexpectedOperands(): iterable
    {
        yield 'number after a comparison' => ['$[?@.a == 1 && 1]', 'literals must be compared'];
        yield 'negative number after a comparison' => ['$[?@.a == 1 || -1]', 'literals and function results must be compared'];
        yield 'literal in parentheses' => ['$[?@.a == 1 || (true)]', 'literals must be compared'];
        yield 'count() after a comparison' => ['$[?@.a == 1 && count(@.*)]', 'literals and function results must be compared'];
        yield 'name without a query' => ['$[?.a]', 'literals and function results must be compared'];
        yield 'single equals sign' => ['$[?1 = 1]', 'literals and function results must be compared'];
        yield 'match() and a boolean' => ['$[?match(@.a, "a") == true]', 'the result of match() and search() is not comparable'];
        yield 'number and search()' => ['$[?1 < search(@.a, "a")]', 'the result of match() and search() is not comparable'];
    }

    #[DataProvider('provideNonSingularComparisonOperands')]
    public function testNonSingularQueryInComparisonThrows(string $jsonPath)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessageMatches('/[Nn]on-singular query is not comparable/');

        (new JsonCrawler('[{"a": 1, "b": {"a": 1}}, {"a": 2}]'))->find($jsonPath);
    }

    public static function provideNonSingularComparisonOperands(): iterable
    {
        foreach ([
            '@..a',
            '@[*]',
            '@.*',
            '@.b.*',
            '@.b[*]',
            '@.b..a',
            '@[0,1]',
            '@[0:1]',
            '@[?@.a]',
            '@.b[*].a',
        ] as $operand) {
            yield [\sprintf('$[?%s == 1]', $operand)];
            yield [\sprintf('$[?(%s == 1)]', $operand)];
            yield [\sprintf('$[?1 == %s]', $operand)];
            yield [\sprintf('$[?(1 == %s)]', $operand)];
        }
    }

    #[DataProvider('provideSingularComparisonOperands')]
    public function testSingularQueryInComparisonIsAccepted(string $jsonPath, array $expected)
    {
        $this->assertSame($expected, (new JsonCrawler('[{"a": 1, "b": {"a": 1}}, {"a": 2}]'))->find($jsonPath));
    }

    public static function provideSingularComparisonOperands(): iterable
    {
        yield ['$[?@.a == 1]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?(@.a == 1)]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?@["a"] == 1]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?(@[\'a\'] == 1)]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?@.b.a == 1]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?(@.b["a"] == 1)]', [['a' => 1, 'b' => ['a' => 1]]]];
        yield ['$[?@.a == 2]', [['a' => 2]]];
        yield ['$[?@ == 1]', []];
    }

    public function testNonSingularQueryAsFunctionArgumentIsStillAllowed()
    {
        $crawler = new JsonCrawler('[{"a": 1, "b": {"a": 1}}, {"a": 2}]');

        $this->assertSame([['a' => 1, 'b' => ['a' => 1]]], $crawler->find('$[?count(@..a) == 2]'));
        $this->assertSame([['a' => 1, 'b' => ['a' => 1]]], $crawler->find('$[?(count(@[*]) == 2)]'));
    }

    #[DataProvider('provideRelativeQueriesWithBracketsInFilters')]
    public function testRelativeQueryWithBracketsInFilter(string $path, array $expected)
    {
        $crawler = new JsonCrawler('{"o": [{"a": {"b": 1}}, {"a": {"b": 2}}], "l": [[[1, 2]], [[3, 4]], []]}');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideRelativeQueriesWithBracketsInFilters(): iterable
    {
        yield 'several names' => ["\$.o[?@['a']['b']]", [['a' => ['b' => 1]], ['a' => ['b' => 2]]]];
        yield 'several names in a comparison' => ["\$.o[?@['a']['b'] == 2]", [['a' => ['b' => 2]]]];
        yield 'several names in a function argument' => ["\$.o[?count(@['a']['b']) == 1]", [['a' => ['b' => 1]], ['a' => ['b' => 2]]]];
        yield 'brackets around a dotted name' => ["\$.o[?value(@['a'].*) == 1]", [['a' => ['b' => 1]]]];
        yield 'several indexes' => ['$.l[?@[0][1]]', [[[1, 2]], [[3, 4]]]];
        yield 'several indexes in a comparison' => ['$.l[?@[0][1] > 2]', [[[3, 4]]]];
        yield 'negated' => ['$.l[?!@[0][1]]', [[]]];
        yield 'whitespace before a bracket' => ['$.l[?@ [0]]', [[[1, 2]], [[3, 4]]]];
        yield 'whitespace before a dot' => ['$.o[?@ .a]', [['a' => ['b' => 1]], ['a' => ['b' => 2]]]];
        yield 'negated with whitespace' => ['$.l[?!@ [0]]', [[]]];
    }

    #[DataProvider('provideAbsoluteQueriesInFilters')]
    public function testAbsoluteQueryInFilter(string $path, array $expected)
    {
        // longer than the chunks a stream is read by, with most members queried in the first one
        $json = json_encode([
            'target' => 250,
            'max' => 3,
            'tag' => 't12',
            'items' => \array_map(static fn (int $i) => ['id' => $i, 'tag' => 't'.$i], range(0, 499)),
            'total' => 500,
        ]);

        $this->assertSame($expected, (new JsonCrawler($json))->find($path));
        $this->assertSame($expected, (new JsonCrawler(self::createStream($json)))->find($path));
    }

    public static function provideAbsoluteQueriesInFilters(): iterable
    {
        yield 'no filter' => ['$.target', [250]];
        yield 'comparison' => ['$.items[?@.id == $.target].tag', ['t250']];
        yield 'comparison with the absolute query first' => ['$.items[?$.max > @.id].id', [0, 1, 2]];
        yield 'existence' => ['$.items[?$.max && @.id < 2].id', [0, 1]];
        yield 'existence of nothing' => ['$.items[?$.missing].id', []];
        yield 'existence of a non-singular query' => ['$.items[?$..id && @.id < 2].id', [0, 1]];
        yield 'match()' => ['$.items[?match(@.tag, $.tag)].id', [12]];
        yield 'search()' => ['$.items[?search(@.tag, $.tag)].id', [12, 120, 121, 122, 123, 124, 125, 126, 127, 128, 129]];
        yield 'length()' => ['$.items[?length($.items) == $.total && @.id < 2].id', [0, 1]];
        yield 'two spellings of the same large node' => ['$.items[?@.id < 2 && length($.items) == $.total && length($["items"]) == $.total].id', [0, 1]];
        yield 'count() of a non-singular query' => ['$.items[?count($..tag) == 501 && @.id < 2].id', [0, 1]];
        yield 'value()' => ['$.items[?value($.target) == @.id].id', [250]];
        yield 'nested filter' => ['$.items[?$.items[?@.id == $.target] && @.id < 2].id', [0, 1]];
    }

    #[DataProvider('provideAbsoluteQueriesSelectingContainers')]
    public function testAbsoluteQuerySelectingContainerInComparison(string $path, array $expected)
    {
        $json = '{"object": {"x": 1}, "list": [{"x": 1}], "empty": {}, "items": [{"id": 1, "a": {"x": 1}}, {"id": 2, "a": {"x": 2}}, {"id": 3, "a": [{"x": 1}]}, {"id": 4, "a": {}}, {"id": 5, "a": []}]}';

        $this->assertSame($expected, (new JsonCrawler($json))->find($path));
        $this->assertSame($expected, (new JsonCrawler(self::createStream($json)))->find($path));
    }

    public static function provideAbsoluteQueriesSelectingContainers(): iterable
    {
        yield 'object' => ['$.items[?@.a == $.object].id', [1]];
        yield 'object, absolute query first' => ['$.items[?$.object == @.a].id', [1]];
        yield 'list of objects' => ['$.items[?@.a == $.list].id', [3]];
        yield 'item of the same document' => ['$.items[?@.a == $.items[0].a].id', [1]];
        yield 'not equal to an object' => ['$.items[?@.a != $.object].id', [2, 3, 4, 5]];
        yield 'empty object' => ['$.items[?@.a == $.empty].id', [4]];
        yield 'value() of a query with several selectors' => ['$.items[?@.a == value($[?@.missing, "object"])].id', [1]];
    }

    #[DataProvider('provideObjectsToCompare')]
    public function testObjectsAreEqualWhenTheyHaveTheSameMembers(string $object, bool $equal)
    {
        $json = '{"ref": {"a": 1, "": null, "10": {"b": [1, {}]}}, "items": ['.$object.']}';

        $this->assertCount((int) $equal, (new JsonCrawler($json))->find('$.items[?@ == $.ref]'));
        $this->assertCount((int) $equal, (new JsonCrawler($json))->find('$.items[?$.ref == @]'));
        $this->assertCount((int) !$equal, (new JsonCrawler($json))->find('$.items[?@ != $.ref]'));
    }

    public static function provideObjectsToCompare(): iterable
    {
        yield 'same members' => ['{"a": 1, "": null, "10": {"b": [1, {}]}}', true];
        yield 'same members in another order' => ['{"10": {"b": [1, {}]}, "": null, "a": 1}', true];
        yield 'one member less' => ['{"a": 1, "": null}', false];
        yield 'one member more' => ['{"a": 1, "": null, "10": {"b": [1, {}]}, "c": 1}', false];
        yield 'no members' => ['{}', false];
        yield 'another name' => ['{"a": 1, "": null, "010": {"b": [1, {}]}}', false];
        yield 'another value' => ['{"a": 1, "": 0, "10": {"b": [1, {}]}}', false];
        yield 'another nested value' => ['{"a": 1, "": null, "10": {"b": [1, {"c": 1}]}}', false];
    }

    public function testComparingObjectsOfDifferentSizesDoesNotCostTheSizeOfTheLargestOne()
    {
        // these names become integer keys that share a hash bucket when an object is converted to an array
        $ref = array_fill_keys(\array_map(static fn (int $i) => $i * 65536, range(1, 1500)), 0);
        $crawler = new JsonCrawler(json_encode(['ref' => $ref, 'items' => array_fill(0, 3000, new \stdClass())]));

        $start = microtime(true);

        $this->assertSame([], $crawler->find('$.items[?@ == $.ref]'));
        $this->assertSame([], $crawler->find('$.items[?$.ref == @]'));
        $this->assertLessThan(1, microtime(true) - $start);
    }

    public function testNonSingularAbsoluteQueryInComparisonThrows()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('Error while crawling JSON with JSON path "$..id": non-singular query is not comparable.');

        (new JsonCrawler('{"items": [{"id": 1}, {"id": 2}]}'))->find('$.items[?@.id == $..id, 0]');
    }

    #[DataProvider('provideNonSingularRightOperands')]
    public function testNonSingularRightOperandIsNamedInError(string $path)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('Error while crawling JSON with JSON path "$..a": non-singular query is not comparable.');

        (new JsonCrawler('[{"a": 1}]'))->find($path);
    }

    public static function provideNonSingularRightOperands(): iterable
    {
        yield 'alone' => ['$[?1==$..a]'];
        yield 'in a selector list' => ['$[0, ?1==$..a]'];
        yield 'after another filter in a selector list' => ['$[?@.b, ?@.b && 1==$..a]'];
        yield 'with a nested filter in a selector list' => ['$[0, ?@.a[?@==1] && 1==$..a]'];
        yield 'next to a question mark literal in a selector list' => ['$[0, ?@.a=="?" && 1==$..a]'];
    }

    #[DataProvider('provideNonSingularAbsoluteQueriesAsFunctionArguments')]
    public function testNonSingularAbsoluteQueryAsFunctionArgumentThrows(string $path, string $function)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage(\sprintf('non-singular query is not allowed as argument to "%s" function', $function));

        (new JsonCrawler('{"o": [{"s": "abc"}, {"s": "xy"}]}'))->find($path);
    }

    public static function provideNonSingularAbsoluteQueriesAsFunctionArguments(): iterable
    {
        yield 'length()' => ['$.o[?length($..s) == 3]', 'length'];
        yield 'match()' => ['$.o[?match($.o[*].s, "a.*")]', 'match'];
        yield 'search()' => ['$.o[?search($..s, "a")]', 'search'];
        yield 'second argument of match()' => ['$.o[?match(@.s, $..s)]', 'match'];
    }

    public function testLongFunctionArgumentUnderLowBacktrackLimit()
    {
        // a pattern that backtracks over the whole argument exceeds this limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame([], (new JsonCrawler('[{"a": 1}]'))->find('$[?length(@.a'.str_repeat('[0]', 3000).') == 1]'));

            $this->expectException(JsonCrawlerException::class);
            $this->expectExceptionMessageMatches('/singular query/');

            (new JsonCrawler('[{"a": 1}]'))->find('$[?length(@[0:1]'.str_repeat('[0]', 3000).') == 1]');
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public function testAbsoluteQueryInFilterIsEvaluatedByEachFind()
    {
        $resource = self::createStream('{"target": 1, "items": [{"id": 1}, {"id": 2}]}');
        $crawler = new JsonCrawler($resource);

        $this->assertSame([['id' => 1]], $crawler->find('$.items[?@.id == $.target]'));

        rewind($resource);
        fwrite($resource, '{"target": 2, "items": [{"id": 1}, {"id": 2}]}');

        $this->assertSame([['id' => 2]], $crawler->find('$.items[?@.id == $.target]'));
    }

    public function testAbsoluteQueryInFilterDoesNotReadTheStreamForEachNode()
    {
        CountingStream::$data = $json = json_encode(['target' => 1, 'items' => array_fill(0, 100, ['id' => 1])]);
        CountingStream::$bytesRead = 0;

        stream_wrapper_register('jsonpath-counting', CountingStream::class);
        try {
            $result = (new JsonCrawler(fopen('jsonpath-counting://', 'r')))->find('$.items[?@.id == $.target]');
        } finally {
            stream_wrapper_unregister('jsonpath-counting');
        }

        $this->assertCount(100, $result);
        // one scan to locate the items, one read of them, one read of the whole document for $.target,
        // and one more scan with the JsonStreamer of 8.2
        $this->assertLessThanOrEqual(5 * \strlen($json), CountingStream::$bytesRead);
    }

    #[DataProvider('provideStreamedValuesOfAnotherType')]
    public function testSelectorOnAStreamedValueOfAnotherType(string $path, string $json)
    {
        $this->assertSame([], (new JsonCrawler($json))->find($path));
        $this->assertSame([], (new JsonCrawler(self::createStream($json)))->find($path));
    }

    public static function provideStreamedValuesOfAnotherType(): iterable
    {
        yield 'name on null' => ['$.a.b', '{"a": null}'];
        yield 'name on a null document' => ['$.a.b', 'null'];
        yield 'index on null' => ['$.a[0][1]', '{"a": null}'];
        yield 'name on a list that contains it' => ['$.a[*]', '["a", "b"]'];
        yield 'name on a nested list that contains it' => ['$.l.a[*]', '{"l": [ "a", "b" ]}'];
        yield 'indexes after a name on a list that contains it' => ['$.a[0][0]', '[[1, 2], "a", 0]'];
        yield 'index on an object' => ['$[0][*]', '{"a": {"b": 1}}'];
        yield 'index on an object with several members' => ['$[0][*]', '{"a": {"b": 1}, "c": 2}'];
        yield 'name on a string' => ['$.a.b.c', '{"a": "b"}'];
    }

    #[TestWith(['{"data":"%s","id":42}', '$.id'])]
    #[TestWith(['["%s",42]', '$[1]'])]
    public function testSingleSelectorReadsTheStreamOnce(string $template, string $query)
    {
        CountingStream::$data = $json = \sprintf($template, str_repeat('x', 100000));
        CountingStream::$bytesRead = 0;

        stream_wrapper_register('jsonpath-counting', CountingStream::class);
        try {
            $result = (new JsonCrawler(fopen('jsonpath-counting://', 'r')))->find($query);
        } finally {
            stream_wrapper_unregister('jsonpath-counting');
            CountingStream::$data = '';
        }

        $this->assertSame([42], $result);
        $this->assertSame(\strlen($json), CountingStream::$bytesRead);
    }

    public function testLastSelectorOfAPathIsNotLookedUpInTheStream()
    {
        CountingStream::$data = $json = \sprintf('{"a":{"data":"%s","id":42}}', str_repeat('x', 100000));
        CountingStream::$bytesRead = 0;

        stream_wrapper_register('jsonpath-counting', CountingStream::class);
        try {
            $result = (new JsonCrawler(fopen('jsonpath-counting://', 'r')))->find('$.a.id');
        } finally {
            stream_wrapper_unregister('jsonpath-counting');
            CountingStream::$data = '';
        }

        $this->assertSame([42], $result);
        // one scan to locate "a" and one read of its value
        $this->assertLessThan(3 * \strlen($json), CountingStream::$bytesRead);
    }

    public function testSingleSelectorStillValidatesTheWholeStream()
    {
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, '{"id":42,"bad":}');

        $this->expectException(InvalidJsonStringInputException::class);

        (new JsonCrawler($stream))->find('$.id');
    }

    public function testStreamIsNotScannedOnceForEachSegmentOfTheQuery()
    {
        CountingStream::$data = $json = str_repeat('{"a":', 200).json_encode(array_fill(0, 1000, [])).str_repeat('}', 200);
        CountingStream::$bytesRead = 0;

        stream_wrapper_register('jsonpath-counting', CountingStream::class);
        try {
            $result = (new JsonCrawler(fopen('jsonpath-counting://', 'r')))->find('$'.str_repeat('.a', 200).'[0]');
        } finally {
            stream_wrapper_unregister('jsonpath-counting');
        }

        $this->assertSame([[]], $result);
        // 16 scans at most, one read of what they reduced the document to, and as many peeks with the JsonStreamer of 8.2
        $this->assertLessThanOrEqual(40 * \strlen($json), CountingStream::$bytesRead);
    }

    public function testAbsoluteQueriesInFilterKeepAtMostAsManyValuesAsTheDocument()
    {
        // commas inside a string are not values
        $crawler = new JsonCrawler(json_encode(['pad' => str_repeat(',', 200000), 'items' => array_fill(0, 1000, ['a' => 1]), 'x' => [1]]));
        $query = '$.x[?'.implode(' && ', \array_map(static fn (int $i) => 'length($['.str_repeat(' ', $i).'"items"]) == 1000', range(0, 49))).']';

        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $this->assertSame([1], $crawler->find($query));
        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    public function testNodesSelectedSeveralTimesAreConvertedToArraysOnce()
    {
        $crawler = new JsonCrawler(self::createNestedJson(40));

        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $this->assertCount(19760, $crawler->find('$..*..*..*'));
        $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    #[DataProvider('provideQueriesVisitingTooManyNodes')]
    public function testQueryVisitingTooManyNodesThrows(string $query)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage(\sprintf('Error while crawling JSON with JSON path "%s": the query visits more nodes than allowed.', $query));

        (new JsonCrawler(self::createNestedJson(40)))->find($query);
    }

    public static function provideQueriesVisitingTooManyNodes(): iterable
    {
        yield 'chained descents' => ['$..*..*..*..*'];
        yield 'chained descents in an existence test' => ['$[?$..*..*..*..*]'];
        yield 'chained relative descents in an existence test' => ['$[?@..*..*..*..*]'];
        yield 'chained descents in a function argument' => ['$[?count($..*..*..*..*) > 0]'];
        yield 'long union after descents' => ['$..*..*['.implode(',', array_fill(0, 2500, "'x'")).']'];
        yield 'long filter after descents' => ['$..*..*[?@'.str_repeat('.x', 2000).']'];
        yield 'deep comparisons after a descent' => ['$..*[?'.implode(' && ', array_fill(0, 100, '@ == value(@)')).']'];
        yield 'nested function calls' => ['$..*[?'.str_repeat('length(', 100).'@.a'.str_repeat(')', 100).' == 1]'];
    }

    public function testConversionOfTheNodesToArraysIsBounded()
    {
        // unlike objects, an array is converted again each time the query selects it
        $crawler = new JsonCrawler(json_encode([range(1, 100000)]));

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        $crawler->find('$['.implode(',', array_fill(0, 2500, '0')).']');
    }

    public function testValidationOfNestedFiltersIsBounded()
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        (new JsonCrawler('1'))->find('$'.str_repeat('[?@', 2400).str_repeat(']', 2400));
    }

    public function testListsHoldingNoObjectAreNotCopied()
    {
        // a descent selects each of these lists by itself and within each of its ancestors
        $crawler = new JsonCrawler('['.str_repeat('[', 500).'0'.str_repeat(']', 500).','.implode(',', array_fill(0, 5000, '0')).']');

        memory_reset_peak_usage();
        $memory = memory_get_usage();

        $this->assertCount(5501, $crawler->find('$..*'));
        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    public function testListsHoldingObjectsAreCopiedOnce()
    {
        // a descent selects each of these lists by itself and within each of its ancestors
        $crawler = new JsonCrawler('['.implode(',', array_fill(0, 50, str_repeat('[', 500).'{}'.str_repeat(']', 500))).']');

        memory_reset_peak_usage();
        $memory = memory_get_usage();

        try {
            $crawler->find('$..*');
            $this->fail('The query should visit more nodes than allowed.');
        } catch (JsonCrawlerException $e) {
            $this->assertStringContainsString('the query visits more nodes than allowed', $e->getMessage());
        }

        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $memory);
    }

    public function testListsHoldingObjectsAreConverted()
    {
        $json = '[[[1, [2]], [[{"a": [{"b": []}, [3]]}], []]], {"c": [[4], [{}]]}]';
        $crawler = new JsonCrawler($json);

        $this->assertSame([json_decode($json, true)], $crawler->find('$'));
        $this->assertSame([[[4], [[]]], [4], [[]], 4, []], $crawler->find('$[1]..*'));

        $crawler = new JsonCrawler('[[[{"a": [1]}], [{"a": [2]}]], [[{"a": [1]}, []]]]');
        $expected = '[[{"a":[1]}],[{"a":[2]}],{"a":[1]},[1],1,{"a":[2]},[2],2,[{"a":[1]}],[{"a":[2]}],{"a":[1]},[1],1,{"a":[2]},[2],2,[{"a":[1]},[]],{"a":[1]},[],[1],1]';

        $this->assertSame(json_decode($expected, true), $crawler->find('$[0,0,1]..*'));
    }

    public function testRegularExpressionsTakenFromTheDocumentAreBounded()
    {
        $crawler = new JsonCrawler(json_encode(['items' => \array_map(static fn (int $i) => ['s' => 'a', 'p' => str_repeat('a', 10000).$i], range(1, 1000))]));

        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        $crawler->find('$.items[?match(@.s, @.p)]');
    }

    #[DataProvider('provideQueriesRepeatingWorkForEachNode')]
    public function testQueryRepeatingWorkForEachNodeThrows(string $json, string $query)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        (new JsonCrawler($json))->find($query);
    }

    public static function provideQueriesRepeatingWorkForEachNode(): iterable
    {
        yield 'long name' => [json_encode(array_fill(0, 16000, ['a' => 1])), '$[*][\''.str_repeat('x', 10000).'\']'];
        yield 'repeated indexes' => ['[[[[[[[[[[0]]]]]]]]]]', '$'.str_repeat('[0,0,0,0,0]', 8)];

        $zeros = json_encode(array_fill(0, 2000, 0));

        yield 'wildcards in a union' => ['['.$zeros.']', '$[?@['.implode(',', array_fill(0, 100, '*')).']]'];
        yield 'filters in a union' => [$zeros, '$['.implode(',', array_fill(0, 200, '?1==2')).']'];
        yield 'operands that do not depend on the node' => [$zeros, '$[?'.implode('||', array_fill(0, 10, '('.implode('||', array_fill(0, 10, '$.a')).')')).']'];
    }

    #[DataProvider('provideOperandsThatDoNotDependOnTheNode')]
    public function testOperandsThatDoNotDependOnTheNodeAreEvaluatedOnce(string $json, string $query, int $count)
    {
        $this->assertCount($count, (new JsonCrawler($json))->find($query));
    }

    public static function provideOperandsThatDoNotDependOnTheNode(): iterable
    {
        // each of these would take more from the budgets than allowed if evaluated for each item
        $json = json_encode(['text' => str_repeat('lorem ipsum ', 2520), 'a' => array_fill(0, 2000, ['x' => 1]), 'items' => array_fill(0, 3000, 1)]);

        yield 'regular expression' => [$json, '$.items[?search($.text, "zz")]', 0];
        yield 'two spellings of a large node' => [$json, '$.items[?$.a && $[\'a\']]', 3000];
        yield 'function of a large node' => [$json, '$.items[?length($.a) > @ && length($[\'a\']) > @]', 3000];
        yield 'comparison of the document with itself' => [json_encode(array_fill(0, 8000, ['a' => 1])), '$[?$ == $]', 8000];
    }

    public function testOperandComparedWithItselfIsNotComparedDeeply()
    {
        $this->assertCount(78, (new JsonCrawler(self::createNestedJson(40)))->find('$..*[?'.implode(' && ', array_fill(0, 100, '@ == @')).']'));
    }

    #[DataProvider('provideLongRegularExpressions')]
    public function testRegularExpressionIsTransformedOncePerQuery(string $pattern)
    {
        $crawler = new JsonCrawler(json_encode(['pattern' => $pattern, 'items' => array_fill(0, 2000, 'b')]));

        $this->assertSame([], $crawler->find('$.items[?match(@, $.pattern)]'));
        $this->assertSame([], $crawler->find('$.items[?search(@, $.pattern)]'));
    }

    public static function provideLongRegularExpressions(): iterable
    {
        yield 'compiled' => [str_repeat('a', 10000)];
        yield 'too large to be compiled' => [str_repeat('a', 100000)];
    }

    public function testLengthOfAValueIsComputedOncePerQuery()
    {
        $crawler = new JsonCrawler(json_encode(['s' => ['text' => str_repeat('é', 250000), 'object' => array_fill_keys(range('a', 'z'), 1)]]));
        $query = '$['.implode(',', array_fill(0, 1000, "'s'")).'][?length(@) > 1]';

        $this->assertCount(2000, $crawler->find($query));
    }

    #[DataProvider('provideQueriesVisitingTooManyNodesOfAStream')]
    public function testQueryVisitingTooManyNodesOfAStreamThrows(string $query)
    {
        $this->expectException(JsonCrawlerException::class);
        $this->expectExceptionMessage('the query visits more nodes than allowed');

        (new JsonCrawler(self::createStream(self::createNestedJson(40))))->find($query);
    }

    public static function provideQueriesVisitingTooManyNodesOfAStream(): iterable
    {
        yield 'whole document' => ['$..*..*..*..*'];
        yield 'part of the document' => ['$.a..*..*..*..*'];
        yield 'absolute query in a filter' => ['$.a[?$..*..*..*..*]'];
    }

    public function testNodeBudgetGrowsWithTheDocument()
    {
        $this->assertCount(300000, (new JsonCrawler(json_encode(range(1, 300000))))->find('$..*'));
        $this->assertCount(60000, (new JsonCrawler(self::createStream(json_encode(['a' => range(1, 60000)]))))->find('$.a..*'));
    }

    #[DataProvider('provideQueriesOnLargeDocuments')]
    public function testQueriesOnLargeDocumentsStayUnderTheNodeBudget(string $query, int $count)
    {
        $books = \array_map(static fn (int $i) => ['title' => 't'.$i, 'price' => $i % 50, 'tags' => ['a', 'b'], 'author' => ['name' => 'a'.$i, 'born' => 1900 + $i % 100]], range(0, 4999));
        $crawler = new JsonCrawler(json_encode(['store' => ['book' => $books, 'bicycle' => ['color' => 'red', 'price' => 399]]]));

        $this->assertCount($count, $crawler->find($query));
    }

    public static function provideQueriesOnLargeDocuments(): iterable
    {
        yield 'recursive wildcard' => ['$..*', 45005];
        yield 'nested descents' => ['$..book..price', 5000];
        yield 'descent from all nodes' => ['$..*..name', 20000];
        yield 'filter' => ['$..book[?@.price < 10 && @.author.born >= 1950].title', 500];
        yield 'existence tests' => ['$.store.book[?@..name && $..bicycle].title', 5000];
        yield 'union of wildcards' => ['$.store.book[*,*]', 10000];
        yield 'union of filters' => ['$.store.book[?@.price < 10, ?@.price >= 40]', 2000];
    }

    public function testAcceptsJsonPath()
    {
        $bicyclePath = new JsonPath('$.store.bicycle');

        $result = self::getBookstoreCrawler()->find($bicyclePath);

        $this->assertCount(1, $result);
        $this->assertSame('red', $result[0]['color']);
    }

    public function testStarAsKey()
    {
        $crawler = new JsonCrawler(<<<JSON
            {"*": {"a": 1, "b": 2}, "something else": {"c": 3}}
            JSON);

        $result = $crawler->find('$["*"]');

        $this->assertCount(1, $result);
        $this->assertSame(['a' => 1, 'b' => 2], $result[0]);
    }

    #[DataProvider('provideUnicodeEscapeSequencesProvider')]
    public function testUnicodeEscapeSequences(string $jsonPath, array $expected)
    {
        $this->assertSame($expected, self::getUnicodeDocumentCrawler()->find($jsonPath));
    }

    public static function provideUnicodeEscapeSequencesProvider(): array
    {
        return [
            [
                '$["caf\u00e9"]',
                ['coffee'],
            ],
            [
                '$["\u65e5\u672c"]',
                ['Japan'],
            ],
            [
                '$["M\u00fcller"]',
                [],
            ],
            [
                '$["emoji\ud83d\ude00"]',
                ['smiley'],
            ],
            [
                '$["tab\there"]',
                ['with tab'],
            ],
            [
                '$["quote\"here"]',
                ['with quote'],
            ],
            [
                '$["backslash\\\\here"]',
                ['with backslash'],
            ],
            [
                '$["apostrophe\'here"]',
                ['with apostrophe'],
            ],
            [
                '$["control\u0001char"]',
                ['with control char'],
            ],
            [
                '$["\u0063af\u00e9"]',
                ['coffee'],
            ],
        ];
    }

    #[DataProvider('provideSingleQuotedStringProvider')]
    public function testSingleQuotedStrings(string $jsonPath, array $expected)
    {
        $this->assertSame($expected, self::getUnicodeDocumentCrawler()->find($jsonPath));
    }

    public static function provideSingleQuotedStringProvider(): array
    {
        return [
            [
                "$['caf\\u00e9']",
                ['coffee'],
            ],
            [
                "$['\\u65e5\\u672c']",
                ['Japan'],
            ],
            [
                "$['M\\u00fcller']",
                [],
            ],
            [
                "$['emoji\\ud83d\\ude00']",
                ['smiley'],
            ],
            [
                "$['tab\\there']",
                ['with tab'],
            ],
            [
                "$['quote\"here']",
                ['with quote'],
            ],
            [
                "$['backslash\\\\here']",
                ['with backslash'],
            ],
            [
                "$['apostrophe\\'here']",
                ['with apostrophe'],
            ],
            [
                "$['control\\u0001char']",
                ['with control char'],
            ],
            [
                "$['\\u0063af\\u00e9']",
                ['coffee'],
            ],
        ];
    }

    #[DataProvider('provideFilterWithUnicodeProvider')]
    public function testFilterWithUnicodeStrings(string $jsonPath, int $expectedCount, string $expectedCountry)
    {
        $result = self::getUnicodeDocumentCrawler()->find($jsonPath);

        $this->assertCount($expectedCount, $result);

        if ($expectedCount > 0) {
            $this->assertSame($expectedCountry, $result[0]['country']);
        }
    }

    public static function provideFilterWithUnicodeProvider(): array
    {
        return [
            [
                '$.users[?(@.name == "caf\u00e9")]',
                1,
                'France',
            ],
            [
                '$.users[?(@.name == "\u65e5\u672c\u592a\u90ce")]',
                1,
                'Japan',
            ],
            [
                '$.users[?(@.name == "Jos\u00e9")]',
                1,
                'Spain',
            ],
            [
                '$.users[?(@.name == "John")]',
                1,
                'USA',
            ],
            [
                '$.users[?(@.name == "NonExistent\u0020Name")]',
                0,
                '',
            ],
        ];
    }

    #[DataProvider('provideComplexUnicodePath')]
    public function testComplexUnicodePaths(string $jsonPath, array $expected)
    {
        $complexJson = [
            'データ' => [
                'ユーザー' => [
                    ['名前' => 'テスト', 'ID' => 1],
                    ['名前' => 'サンプル', 'ID' => 2],
                ],
            ],
            'special🔑' => [
                'value💎' => 'treasure',
            ],
        ];

        $crawler = new JsonCrawler(json_encode($complexJson));

        $this->assertSame($expected, $crawler->find($jsonPath));
    }

    public static function provideComplexUnicodePath(): array
    {
        return [
            [
                '$["\u30c7\u30fc\u30bf"]["\u30e6\u30fc\u30b6\u30fc"][0]["\u540d\u524d"]',
                ['テスト'],
            ],
            [
                '$["special\ud83d\udd11"]["value\ud83d\udc8e"]',
                ['treasure'],
            ],
            [
                '$["\u30c7\u30fc\u30bf"]["\u30e6\u30fc\u30b6\u30fc"][*]["\u540d\u524d"]',
                ['テスト', 'サンプル'],
            ],
        ];
    }

    public function testSurrogatePairHandling()
    {
        $json = ['𝒽𝑒𝓁𝓁𝑜' => 'mathematical script hello'];
        $crawler = new JsonCrawler(json_encode($json));

        // mathematical script "hello" requires surrogate pairs for each character
        $result = $crawler->find('$["\ud835\udcbd\ud835\udc52\ud835\udcc1\ud835\udcc1\ud835\udc5c"]');
        $this->assertSame(['mathematical script hello'], $result);
    }

    public function testMixedQuoteTypes()
    {
        $json = ['key"with"quotes' => 'value1', "key'with'apostrophes" => 'value2'];
        $crawler = new JsonCrawler(json_encode($json));

        $result = $crawler->find('$[\'key"with"quotes\']');
        $this->assertSame(['value1'], $result);

        $result = $crawler->find('$["key\'with\'apostrophes"]');
        $this->assertSame(['value2'], $result);
    }

    #[DataProvider('provideComparisonsWithZero')]
    public function testComparisonWithZero(string $path, array $expected)
    {
        $crawler = new JsonCrawler('[{"id": 1, "a": null}, {"id": 2, "a": 0}, {"id": 3, "a": "0"}, {"id": 4, "a": false}, {"id": 5}, {"id": 6, "a": [0]}]');

        $this->assertSame($expected, $crawler->find($path));
    }

    public static function provideComparisonsWithZero(): iterable
    {
        yield 'equals zero' => ['$[?@.a == 0].id', [2]];
        yield 'zero equals' => ['$[?0 == @.a].id', [2]];
        yield 'not equals zero' => ['$[?@.a != 0].id', [1, 3, 4, 5, 6]];
        yield 'equals null' => ['$[?@.a == null].id', [1]];
        yield 'absent member equals zero' => ['$[?@.missing == 0].id', []];
        yield 'length of a value without one equals zero' => ['$[?length(@.a) == 0].id', []];
        yield 'length of a value without one does not equal zero' => ['$[?length(@.a) != 0].id', [1, 2, 3, 4, 5, 6]];
        yield 'length of zero equals one' => ['$[?length(0) == 1].id', []];
        yield 'length of zero does not equal one' => ['$[?length( 0 ) != 1].id', [1, 2, 3, 4, 5, 6]];
        yield 'length of zero equals the length of a number' => ['$[?length(0) == length(@.id)].id', [1, 2, 3, 4, 5, 6]];
    }

    public function testEmptyLengthFunction()
    {
        $crawler = new JsonCrawler('{"choices": [{"message": {"content": null}}]}');
        $result = $crawler->find('$.choices[?length(@.message.content) >= 0].message.content');

        $this->assertSame([], $result);
    }

    #[DataProvider('provideWildcardWithLiteralAsteriskKey')]
    public function testWildcardOnStreamWithLiteralAsteriskKey(string $json, string $path, array $expected)
    {
        $stream = self::createStream($json);

        try {
            $this->assertSame($expected, (new JsonCrawler($stream))->find($path));
        } finally {
            fclose($stream);
        }
    }

    public static function provideWildcardWithLiteralAsteriskKey(): iterable
    {
        yield 'wildcard at root with matching asterisk key' => ['{"*":{"b":1},"x":{"b":2}}', '$.*.b', [1, 2]];
        yield 'wildcard at root with non-matching object asterisk key' => ['{"*":{"c":1},"x":{"b":2}}', '$.*.b', [2]];
        yield 'wildcard at root with scalar asterisk key' => ['{"*":"scalar","x":{"b":2}}', '$.*.b', [2]];
        yield 'wildcard after named key with asterisk key' => ['{"routes":{"*":{"handler":"fallback"},"home":{"handler":"index"}}}', '$.routes.*.handler', ['fallback', 'index']];
    }

    private static function getBookstoreCrawler(): JsonCrawler
    {
        return new JsonCrawler(<<<JSON
            {
                "store": {
                    "book": [
                        {
                            "category": "reference",
                            "author": "Nigel Rees",
                            "title": "Sayings of the Century",
                            "price": 8.95
                        },
                        {
                            "category": "fiction",
                            "author": "Evelyn Waugh",
                            "title": "Sword of Honour",
                            "price": 12.99,
                            "publisher": {
                                "name": "my-publisher",
                                "address": {
                                    "street": "1234 Elm St",
                                    "city": "Springfield",
                                    "state": "IL"
                                }
                            }
                        },
                        {
                            "category": "fiction",
                            "author": "Herman Melville",
                            "title": "Moby Dick",
                            "isbn": "0-553-21311-3",
                            "price": 8.99,
                            "extra": [42]
                        },
                        {
                            "category": "fiction",
                            "author": "J. R. R. Tolkien",
                            "title": "The Lord of the Rings",
                            "isbn": "0-395-19395-8",
                            "price": 22.99
                        }
                    ],
                    "bicycle": {
                        "color": "red",
                        "price": 399
                    }
                }
            }
            JSON);
    }

    private static function getSimpleCollectionCrawler(): JsonCrawler
    {
        return new JsonCrawler(<<<JSON
            {"a": [3, 5, 1, 2, 4, 6]}
            JSON);
    }

    private static function getUnicodeDocumentCrawler(): JsonCrawler
    {
        $json = [
            'café' => 'coffee',
            '日本' => 'Japan',
            'emoji😀' => 'smiley',
            'tab	here' => 'with tab',
            "new\nline" => 'with newline',
            'quote"here' => 'with quote',
            'backslash\\here' => 'with backslash',
            'apostrophe\'here' => 'with apostrophe',
            "control\x01char" => 'with control char',
            'users' => [
                ['name' => 'café', 'country' => 'France'],
                ['name' => '日本太郎', 'country' => 'Japan'],
                ['name' => 'John', 'country' => 'USA'],
                ['name' => 'Müller', 'country' => 'Germany'],
                ['name' => 'José', 'country' => 'Spain'],
            ],
        ];

        return new JsonCrawler(json_encode($json));
    }

    /**
     * Nests objects of two members, the first one holding the next level.
     */
    private static function createNestedJson(int $depth): string
    {
        $json = 'null';
        for ($i = 0; $i < $depth; ++$i) {
            $json = '{"a":'.$json.',"b":1}';
        }

        return $json;
    }

    /**
     * @return resource
     */
    private static function createStream(string $json): mixed
    {
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, $json);
        rewind($resource);

        return $resource;
    }
}
