<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonPath\Tests\Tokenizer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonPath\Exception\InvalidJsonPathException;
use Symfony\Component\JsonPath\JsonPath;
use Symfony\Component\JsonPath\Tokenizer\JsonPathTokenizer;
use Symfony\Component\JsonPath\Tokenizer\TokenType;

class JsonPathTokenizerTest extends TestCase
{
    #[DataProvider('simplePathProvider')]
    public function testSimplePath(string $path, array $expectedTokens)
    {
        $jsonPath = new JsonPath($path);
        $tokens = JsonPathTokenizer::tokenize($jsonPath);

        $this->assertCount(\count($expectedTokens), $tokens);
        foreach ($tokens as $i => $token) {
            $this->assertSame($expectedTokens[$i][0], $token->type);
            $this->assertSame($expectedTokens[$i][1], $token->value);
        }
    }

    public static function simplePathProvider(): array
    {
        return [
            'root only' => [
                '$',
                [],
            ],
            'simple property' => [
                '$.store',
                [[TokenType::Name, 'store']],
            ],
            'wildcard' => [
                '$.*',
                [[TokenType::Name, '*']],
            ],
            'wildcard after whitespace' => [
                '$ .*',
                [[TokenType::Name, '*']],
            ],
            'nested property' => [
                '$.store.book',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                ],
            ],
            'recursive descent' => [
                '$..book',
                [
                    [TokenType::Recursive, '..'],
                    [TokenType::Name, 'book'],
                ],
            ],
            'nested properties with underscore and digit' => [
                '$._a1.b',
                [
                    [TokenType::Name, '_a1'],
                    [TokenType::Name, 'b'],
                ],
            ],
            'nested properties with non-ASCII characters' => [
                '$.ä.😀.b',
                [
                    [TokenType::Name, 'ä'],
                    [TokenType::Name, '😀'],
                    [TokenType::Name, 'b'],
                ],
            ],
            'nested property after wildcard' => [
                '$.*.b',
                [
                    [TokenType::Name, '*'],
                    [TokenType::Name, 'b'],
                ],
            ],
            'nested properties after whitespace' => [
                '$ .a .b',
                [
                    [TokenType::Name, 'a'],
                    [TokenType::Name, 'b'],
                ],
            ],
            'recursive descent after name' => [
                '$.a..b',
                [
                    [TokenType::Name, 'a'],
                    [TokenType::Recursive, '..'],
                    [TokenType::Name, 'b'],
                ],
            ],
            'recursive descent before bracket' => [
                '$.a..[0]',
                [
                    [TokenType::Name, 'a'],
                    [TokenType::Recursive, '..'],
                    [TokenType::Bracket, '0'],
                ],
            ],
        ];
    }

    #[DataProvider('bracketNotationProvider')]
    public function testBracketNotation(string $path, array $expectedTokens)
    {
        $jsonPath = new JsonPath($path);
        $tokens = JsonPathTokenizer::tokenize($jsonPath);

        $this->assertCount(\count($expectedTokens), $tokens);
        foreach ($tokens as $i => $token) {
            $this->assertSame($expectedTokens[$i][0], $token->type);
            $this->assertSame($expectedTokens[$i][1], $token->value);
        }
    }

    public static function bracketNotationProvider(): array
    {
        return [
            'bracket with quotes' => [
                "$['store']",
                [[TokenType::Bracket, "'store'"]],
            ],
            'multiple brackets' => [
                "$['store']['book']",
                [
                    [TokenType::Bracket, "'store'"],
                    [TokenType::Bracket, "'book'"],
                ],
            ],
            'mixed notation' => [
                "$.store['book'][0]",
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Bracket, "'book'"],
                    [TokenType::Bracket, '0'],
                ],
            ],
        ];
    }

    #[DataProvider('filterExpressionProvider')]
    public function testFilterExpressions(string $path, array $expectedTokens)
    {
        $jsonPath = new JsonPath($path);
        $tokens = JsonPathTokenizer::tokenize($jsonPath);

        $this->assertCount(\count($expectedTokens), $tokens);
        foreach ($tokens as $i => $token) {
            $this->assertSame($expectedTokens[$i][0], $token->type);
            $this->assertSame($expectedTokens[$i][1], $token->value);
        }
    }

    public static function filterExpressionProvider(): array
    {
        return [
            'existence filter on the current node' => [
                '$.store.book[ ? @ ]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '? @'],
                ],
            ],
            'simple filter' => [
                '$.store.book[?(@.price < 10)]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.price < 10)'],
                ],
            ],
            'nested filter' => [
                '$.store.book[?(@.price < 10 && @.category == "fiction")]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.price < 10 && @.category == "fiction")'],
                ],
            ],
            'filter with nested brackets' => [
                '$.store.book[?(@.authors[0] == "John Smith")]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.authors[0] == "John Smith")'],
                ],
            ],
            'filter after other selectors' => [
                '$.store.book[0, "a", ?(@.price < 10)]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '0, "a",?(@.price < 10)'],
                ],
            ],
            'invalid number in a string literal' => [
                '$[?@.a == \'==01==\']',
                [[TokenType::Bracket, '?@.a == \'==01==\'']],
            ],
            'non-singular query in a string literal' => [
                '$[?"x==@.*" == @.a]',
                [[TokenType::Bracket, '?"x==@.*" == @.a']],
            ],
            'bare literals in a string literal' => [
                '$[?@.a == "1 && 2" || "True" == @.a]',
                [[TokenType::Bracket, '?@.a == "1 && 2" || "True" == @.a']],
            ],
            'escaped quote in a string literal' => [
                '$[?"a\\"==01==" == @.a]',
                [[TokenType::Bracket, '?"a\\"==01==" == @.a']],
            ],
            'capitalized member name True' => [
                '$[?@.True == 1]',
                [[TokenType::Bracket, '?@.True == 1']],
            ],
            'capitalized member name False' => [
                '$[?@.False]',
                [[TokenType::Bracket, '?@.False']],
            ],
            'capitalized member name Null' => [
                '$[?@.Null]',
                [[TokenType::Bracket, '?@.Null']],
            ],
            'capitalized root member name True' => [
                '$[?$.True == 1]',
                [[TokenType::Bracket, '?$.True == 1']],
            ],
            'capitalized descendant member name True' => [
                '$[?@..True]',
                [[TokenType::Bracket, '?@..True']],
            ],
            'non-ASCII member name ending with True' => [
                '$[?@.éTrue]',
                [[TokenType::Bracket, '?@.éTrue']],
            ],
            'non-ASCII member name ending with Null' => [
                '$[?$.ñNull == 1]',
                [[TokenType::Bracket, '?$.ñNull == 1']],
            ],
        ];
    }

    #[DataProvider('provideInvalidFiltersNextToStringLiterals')]
    public function testInvalidFilterNextToStringLiteralThrows(string $path, string $message)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage($message);

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideInvalidFiltersNextToStringLiterals(): iterable
    {
        yield 'invalid number' => ['$[?@.a == "==1==" || @.b == 01]', 'Invalid number format "01" in filter expression.'];
        yield 'non-singular query' => ['$[?"@.a" == @.*]', 'Non-singular query is not comparable.'];
        yield 'bare literals' => ['$[?@.a == "&&" || 1 && 2]', 'Bare literals in logical expression - literals must be compared.'];
        yield 'capitalized literal True' => ['$[?@.a == True]', 'Incorrectly capitalized literal in filter expression.'];
        yield 'capitalized literal before dot' => ['$[?True.a == 1]', 'Incorrectly capitalized literal in filter expression.'];
    }

    #[DataProvider('complexPathProvider')]
    public function testComplexPaths(string $path, array $expectedTokens)
    {
        $jsonPath = new JsonPath($path);
        $tokens = JsonPathTokenizer::tokenize($jsonPath);

        $this->assertCount(\count($expectedTokens), $tokens);
        foreach ($tokens as $i => $token) {
            $this->assertSame($expectedTokens[$i][0], $token->type);
            $this->assertSame($expectedTokens[$i][1], $token->value);
        }
    }

    public static function complexPathProvider(): array
    {
        return [
            'mixed with recursive' => [
                '$..book[?(@.price < 10)].title',
                [
                    [TokenType::Recursive, '..'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.price < 10)'],
                    [TokenType::Name, 'title'],
                ],
            ],
            'multiple filters' => [
                '$.store.book[?(@.price < 10)][?(@.category == "fiction")]',
                [
                    [TokenType::Name, 'store'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.price < 10)'],
                    [TokenType::Bracket, '?(@.category == "fiction")'],
                ],
            ],
            'everything combined' => [
                '$..store[*].book[?(@.price < 10)].author["lastName"]',
                [
                    [TokenType::Recursive, '..'],
                    [TokenType::Name, 'store'],
                    [TokenType::Bracket, '*'],
                    [TokenType::Name, 'book'],
                    [TokenType::Bracket, '?(@.price < 10)'],
                    [TokenType::Name, 'author'],
                    [TokenType::Bracket, '"lastName"'],
                ],
            ],
        ];
    }

    public function testTokenizeThrowsExceptionForEmptyExpression()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error: empty JSONPath expression.');

        JsonPathTokenizer::tokenize(new JsonPath(''));
    }

    public function testTokenizeThrowsExceptionWhenNotStartingWithDollar()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error: expression must start with $');

        JsonPathTokenizer::tokenize(new JsonPath('store.book'));
    }

    public function testTokenizeThrowsExceptionForUnmatchedClosingBracket()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 7: unmatched closing bracket.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store]'));
    }

    public function testTokenizeThrowsExceptionForEmptyBrackets()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 8: empty brackets are not allowed.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[]'));
    }

    public function testTokenizeThrowsExceptionForUnexpectedCharsBeforeFilter()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 11: unexpected characters before filter expression.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[abc?(@.price > 10)]'));
    }

    public function testTokenizeThrowsExceptionForUnmatchedParenthesisInFilter()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 23: unmatched closing parenthesis in filter.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[?(@.price > 10))]'));
    }

    public function testTokenizeThrowsExceptionForPathEndingWithDot()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 7: path cannot end with a dot.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store.'));
    }

    #[DataProvider('provideBracketAfterSingleDot')]
    public function testTokenizeThrowsExceptionForBracketAfterSingleDot(string $path, int $position)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage(\sprintf('JSONPath syntax error at position %d: a dot must be followed by a member name or a wildcard.', $position));

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideBracketAfterSingleDot(): iterable
    {
        yield 'after root' => ['$.[0]', 2];
        yield 'after name' => ['$.a.[0]', 4];
        yield 'after descendant name' => ['$..a.["b"]', 5];
    }

    #[DataProvider('provideTrailingDescendantSegment')]
    public function testTokenizeThrowsExceptionForTrailingDescendantSegment(string $path)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error: descendant segment must be followed by a selector.');

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideTrailingDescendantSegment(): iterable
    {
        yield 'bald' => ['$..'];
        yield 'after name' => ['$.a..'];
        yield 'after bracket' => ['$[0]..'];
    }

    #[DataProvider('provideSelectorsWithoutDot')]
    public function testTokenizeThrowsExceptionForSelectorWithoutDot(string $path, int $position)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage(\sprintf('JSONPath syntax error at position %d: missing dot before selector.', $position));

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideSelectorsWithoutDot(): iterable
    {
        yield 'wildcard after root' => ['$*', 1];
        yield 'name after root' => ['$a', 1];
        yield 'name after bracket' => ['$["a"]b', 6];
        yield 'wildcard after filter' => ['$[?@.a]*', 7];
    }

    public function testTokenizeThrowsExceptionForUnclosedBracket()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 8: unclosed bracket.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[0'));
    }

    public function testTokenizeThrowsExceptionForUnclosedStringLiteral()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 16: unclosed string literal.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store["unclosed'));
    }

    public function testTokenizeThrowsExceptionForUnclosedSingleQuotedString()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 16: unclosed string literal.');

        JsonPathTokenizer::tokenize(new JsonPath("$.store['unclosed"));
    }

    public function testTokenizeThrowsExceptionForNestedUnmatchedBrackets()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 10: unclosed bracket.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[[0]'));
    }

    public function testTokenizeThrowsExceptionForMultipleUnmatchedClosingBrackets()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 10: unmatched closing bracket.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[0]]]'));
    }

    public function testTokenizeThrowsExceptionForInvalidFilterSyntax()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 22: unclosed parenthesis.');

        JsonPathTokenizer::tokenize(new JsonPath('$.store[?(@.price > 10]'));
    }

    public function testTokenizeThrowsExceptionForTooLongFilterExpression()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 10003: filter expression is too long.');

        JsonPathTokenizer::tokenize(new JsonPath('$[?'.implode('&&', array_fill(0, 20000, '@.a==1')).']'));
    }

    public function testTokenizeAcceptsFilterExpressionOfMaximumLength()
    {
        $filter = '?'.str_repeat('@.a==1&&', 1249).'@.a==12';

        $this->assertSame([$filter], \array_map(static fn ($token) => $token->value, JsonPathTokenizer::tokenize(new JsonPath('$['.$filter.']'))));
    }

    #[DataProvider('provideTooDeeplyNestedFilterExpressions')]
    public function testTokenizeThrowsExceptionForTooDeeplyNestedFilterExpression(string $filter, int $position)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage(\sprintf('JSONPath syntax error at position %d: filter expression is too deeply nested.', $position));

        JsonPathTokenizer::tokenize(new JsonPath('$['.$filter.']'));
    }

    public static function provideTooDeeplyNestedFilterExpressions(): iterable
    {
        yield 'parentheses' => ['?'.str_repeat('(', 101).'@'.str_repeat(')', 101), 103];
        yield 'function calls' => ['?'.str_repeat('value(', 101).'@'.str_repeat(')', 101).' == 1', 608];
        yield 'function calls in nested filters' => ['?'.str_repeat('count(@[?', 101).'@'.str_repeat(']) > 0', 101), 908];
    }

    #[DataProvider('provideFilterExpressionsOfMaximumDepth')]
    public function testTokenizeAcceptsFilterExpressionOfMaximumDepth(string $filter)
    {
        $this->assertSame([$filter], \array_map(static fn ($token) => $token->value, JsonPathTokenizer::tokenize(new JsonPath('$['.$filter.']'))));
    }

    public static function provideFilterExpressionsOfMaximumDepth(): iterable
    {
        yield 'parentheses' => ['?'.str_repeat('(', 100).'@'.str_repeat(')', 100)];
        yield 'function calls' => ['?'.str_repeat('value(', 100).'@'.str_repeat(')', 100).' == 1'];
        yield 'sibling groups' => ['?'.implode(' || ', array_fill(0, 40, str_repeat('(', 100).'@.a == 1'.str_repeat(')', 100)))];
        yield 'parentheses in a string' => ['?@.a == "'.str_repeat('(', 200).'"'];
    }

    #[DataProvider('provideLongFilterExpressions')]
    public function testTokenizeLongFilterExpressionUnderLowBacktrackLimit(string $filter)
    {
        // a pattern that backtracks over the whole filter exceeds this limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->assertSame([$filter], \array_map(static fn ($token) => $token->value, JsonPathTokenizer::tokenize(new JsonPath('$['.$filter.']'))));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public static function provideLongFilterExpressions(): iterable
    {
        yield 'literal compared after a run of spaces' => ['?@.a'.str_repeat(' ', 2000).'&&!@.b&&@.c==1&&@.d'];
        yield 'parenthesis after a run of spaces' => ['?@.a'.str_repeat(' ', 2000).'==1 && (@.b)'];
        yield 'long singular query compared' => ['?@.a'.str_repeat('[0]', 3000).'==1'];
    }

    #[DataProvider('provideInvalidLongFilterExpressions')]
    public function testTokenizeThrowsExceptionForInvalidLongFilterExpressionUnderLowBacktrackLimit(string $filter, string $message)
    {
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->expectException(InvalidJsonPathException::class);
            $this->expectExceptionMessage($message);

            JsonPathTokenizer::tokenize(new JsonPath('$['.$filter.']'));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public static function provideInvalidLongFilterExpressions(): iterable
    {
        yield 'bare literal after a run of spaces' => ['?@.a'.str_repeat(' ', 2000).'&&1', 'Bare literals in logical expression - literals must be compared.'];
        yield 'function name and parenthesis apart after a run of spaces' => ['?@.a'.str_repeat(' ', 2000).'==1 && length (@.b)==1', 'whitespace is not allowed between function name and parenthesis.'];
        yield 'long non-singular query compared' => ['?@.a[0:1]'.str_repeat('[0]', 3000).'==1', 'Non-singular query is not comparable.'];
    }

    public function testTokenizeThrowsExceptionForConsecutiveDotsWithoutRecursive()
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('JSONPath syntax error at position 9: invalid character "." in property name');

        JsonPathTokenizer::tokenize(new JsonPath('$.store...name'));
    }

    #[DataProvider('provideNonSingularRelativeQueryFunctionArguments')]
    public function testTokenizeThrowsExceptionForNonSingularRelativeQueryFunctionArgument(string $path)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage('the JsonPath function "length" argument must be a singular query.');

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideNonSingularRelativeQueryFunctionArguments(): array
    {
        return [
            ['$.store.book[?length(@.*) > 0]'],
            ['$.store.book[?length(@..author) > 0]'],
        ];
    }

    #[DataProvider('provideValidUtf8Chars')]
    public function testUtf8ValidChars(string $propertyName)
    {
        $jsonPath = new JsonPath(\sprintf('$.%s', $propertyName));
        $tokens = JsonPathTokenizer::tokenize($jsonPath);

        $this->assertCount(1, $tokens);
        $this->assertSame(TokenType::Name, $tokens[0]->type);
        $this->assertSame($propertyName, $tokens[0]->value);
    }

    public static function provideValidUtf8Chars(): array
    {
        return [
            'basic lowercase letter' => ['hello'],
            'basic uppercase letter' => ['Hello'],
            'underscore first' => ['_test123'],
            'numbers allowed after first char' => ['a123'],
            'asterisk alone' => ['*'],
            'french accents' => ['héllo'],
            'russian' => ['привет'],
            'chinese' => ['漢字'],
        ];
    }

    #[DataProvider('provideInvalidUtf8PropertyName')]
    public function testUtf8InvalidPropertyName(string $propertyName)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessageMatches('/JSONPath syntax error.*: invalid character in property name "(.*)"/');

        $jsonPath = new JsonPath(\sprintf('$.%s', $propertyName));
        JsonPathTokenizer::tokenize($jsonPath);
    }

    public static function provideInvalidUtf8PropertyName(): array
    {
        return [
            'special char first' => ['#test'],
            'start with digit' => ['123test'],
            'asterisk' => ['test*test'],
            'at sign not allowed' => ['@test'],
            'ending control char' => ["test\xFF\xFA"],
            'dash sign' => ['-test'],
            'wildcard followed by name' => ['*a.b'],
            'name followed by wildcard' => ['a*.b'],
            'dash sign in intermediate name' => ['a-b.c'],
            'quoted intermediate name' => ["'a'.b"],
            'quotes in intermediate name' => ["a'b'.c"],
            'invalid name before bracket' => ['a-b[0]'],
            'invalid name before whitespace' => ['a-b .c'],
        ];
    }

    #[DataProvider('provideWhitespaceAfterDot')]
    public function testTokenizeThrowsExceptionForWhitespaceAfterDot(string $path, int $position)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage(\sprintf('JSONPath syntax error at position %d: whitespace is not allowed after a dot.', $position));

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideWhitespaceAfterDot(): iterable
    {
        yield 'between segments' => ['$.a. .b', 4];
        yield 'before bracket' => ['$. [0]', 2];
        yield 'after descendant before bracket' => ['$.. [0]', 3];
    }

    public function testQuotedTrueFalseNullShouldNotThrow()
    {
        foreach (['True', 'False', 'Null'] as $value) {
            JsonPathTokenizer::tokenize(
                new JsonPath(\sprintf('$[?@.a=="%s"]', $value))
            );
            JsonPathTokenizer::tokenize(
                new JsonPath(\sprintf('$[?@.a==\'%s\']', $value))
            );
        }

        $this->expectNotToPerformAssertions();
    }

    #[DataProvider('provideInvalidEscapeSequences')]
    public function testInvalidEscapeSequenceThrows(string $path, string $expectedMessage)
    {
        $this->expectException(InvalidJsonPathException::class);
        $this->expectExceptionMessage($expectedMessage);

        JsonPathTokenizer::tokenize(new JsonPath($path));
    }

    public static function provideInvalidEscapeSequences(): iterable
    {
        yield 'truncated low surrogate' => ['$["\uD83D\u"]', 'Invalid Unicode surrogate pair.'];
        yield 'short low surrogate' => ['$["\uD83D\u12"]', 'Invalid Unicode surrogate pair.'];
        yield 'non-hex low surrogate' => ['$["\uD83D\uZZZZ"]', 'Invalid Unicode surrogate pair.'];
        yield 'lone low surrogate after escaped backslash' => ['$["\\\\uD83D\uDC00"]', 'Invalid Unicode surrogate pair.'];
        yield 'truncated unicode escape' => ['$["\u12"]', 'Invalid unicode escape sequence.'];
        yield 'non-hex unicode escape' => ['$["\uZZZZ"]', 'Invalid unicode escape sequence.'];
        yield 'invalid escape after escaped backslash' => ['$["\\\\\\q"]', 'Invalid escape sequence "\q" in double-quoted string.'];
        yield 'escaped single quote in double quotes' => ['$["\\\'"]', 'Invalid escape sequence "\\\'" in double-quoted string.'];
        yield 'escaped double quote in single quotes' => ["\$['\\\"']", 'Invalid escape sequence "\"" in single-quoted string.'];
    }

    public function testValidSurrogatePairAfterEscapedBackslash()
    {
        $tokens = JsonPathTokenizer::tokenize(new JsonPath('$["\\\\\uD83D\uDE00"]'));

        $this->assertCount(1, $tokens);
        $this->assertSame('"\\\\\uD83D\uDE00"', $tokens[0]->value);
    }

    public function testTokenizeLongRunOfEscapedBackslashes()
    {
        $start = hrtime(true);
        $tokens = JsonPathTokenizer::tokenize(new JsonPath('$["'.str_repeat('\\\\', 15000).'"]'));

        $this->assertLessThan(1, (hrtime(true) - $start) / 1e9);
        $this->assertSame(['"'.str_repeat('\\\\', 15000).'"'], \array_map(static fn ($token) => $token->value, $tokens));
    }
}
