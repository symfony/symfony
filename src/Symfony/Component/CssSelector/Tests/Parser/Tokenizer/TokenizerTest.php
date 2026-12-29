<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests\Parser\Tokenizer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\Exception\SyntaxErrorException;
use Symfony\Component\CssSelector\Parser\Reader;
use Symfony\Component\CssSelector\Parser\Token;
use Symfony\Component\CssSelector\Parser\Tokenizer\Tokenizer;

class TokenizerTest extends TestCase
{
    #[DataProvider('provideTokenizeData')]
    public function testTokenize(string $source, array $expectedTokens)
    {
        $stream = (new Tokenizer())->tokenize(new Reader($source));

        $tokens = [];
        do {
            $token = $stream->getNext();
            $tokens[] = [$token->getType(), $token->getValue(), $token->getPosition()];
        } while (!$token->isFileEnd());

        $this->assertSame($expectedTokens, $tokens);
    }

    public static function provideTokenizeData(): iterable
    {
        yield 'whitespace' => [" \t\r\n\fa", [[Token::TYPE_WHITESPACE, " \t\r\n\f", 0], [Token::TYPE_IDENTIFIER, 'a', 5], [Token::TYPE_FILE_END, null, 6]]];
        yield 'form feed' => ["a\fb", [[Token::TYPE_IDENTIFIER, 'a', 0], [Token::TYPE_WHITESPACE, "\f", 1], [Token::TYPE_IDENTIFIER, 'b', 2], [Token::TYPE_FILE_END, null, 3]]];
        yield 'vertical tab' => ["a\vb", [[Token::TYPE_IDENTIFIER, 'a', 0], [Token::TYPE_DELIMITER, "\v", 1], [Token::TYPE_IDENTIFIER, 'b', 2], [Token::TYPE_FILE_END, null, 3]]];
        yield 'hash' => ['#foo', [[Token::TYPE_HASH, 'foo', 0], [Token::TYPE_FILE_END, null, 4]]];
        yield 'lone hash' => ['# a', [[Token::TYPE_DELIMITER, '#', 0], [Token::TYPE_WHITESPACE, ' ', 1], [Token::TYPE_IDENTIFIER, 'a', 2], [Token::TYPE_FILE_END, null, 3]]];
        yield 'single-quoted string' => ["'a'", [[Token::TYPE_STRING, 'a', 1], [Token::TYPE_FILE_END, null, 3]]];
        yield 'double-quoted string' => ['"a"', [[Token::TYPE_STRING, 'a', 1], [Token::TYPE_FILE_END, null, 3]]];
        yield 'comment' => ['/* c */a', [[Token::TYPE_IDENTIFIER, 'a', 7], [Token::TYPE_FILE_END, null, 8]]];
        yield 'unclosed comment' => ['a/* c', [[Token::TYPE_IDENTIFIER, 'a', 0], [Token::TYPE_FILE_END, null, 5]]];
        yield 'slash' => ['/a', [[Token::TYPE_DELIMITER, '/', 0], [Token::TYPE_IDENTIFIER, 'a', 1], [Token::TYPE_FILE_END, null, 2]]];
        yield 'delimiters' => ['[]():,>~*=^$|!', [
            [Token::TYPE_DELIMITER, '[', 0],
            [Token::TYPE_DELIMITER, ']', 1],
            [Token::TYPE_DELIMITER, '(', 2],
            [Token::TYPE_DELIMITER, ')', 3],
            [Token::TYPE_DELIMITER, ':', 4],
            [Token::TYPE_DELIMITER, ',', 5],
            [Token::TYPE_DELIMITER, '>', 6],
            [Token::TYPE_DELIMITER, '~', 7],
            [Token::TYPE_DELIMITER, '*', 8],
            [Token::TYPE_DELIMITER, '=', 9],
            [Token::TYPE_DELIMITER, '^', 10],
            [Token::TYPE_DELIMITER, '$', 11],
            [Token::TYPE_DELIMITER, '|', 12],
            [Token::TYPE_DELIMITER, '!', 13],
            [Token::TYPE_FILE_END, null, 14],
        ]];
        yield 'identifier starting with a dash' => ['-a', [[Token::TYPE_IDENTIFIER, '-a', 0], [Token::TYPE_FILE_END, null, 2]]];
        yield 'negative number' => ['-5', [[Token::TYPE_NUMBER, '-5', 0], [Token::TYPE_FILE_END, null, 2]]];
        yield 'positive number' => ['+5', [[Token::TYPE_NUMBER, '+5', 0], [Token::TYPE_FILE_END, null, 2]]];
        yield 'number starting with a dot' => ['.5', [[Token::TYPE_NUMBER, '.5', 0], [Token::TYPE_FILE_END, null, 2]]];
        yield 'dot before an identifier' => ['.a', [[Token::TYPE_DELIMITER, '.', 0], [Token::TYPE_IDENTIFIER, 'a', 1], [Token::TYPE_FILE_END, null, 2]]];
        yield 'plus before an identifier' => ['+a', [[Token::TYPE_DELIMITER, '+', 0], [Token::TYPE_IDENTIFIER, 'a', 1], [Token::TYPE_FILE_END, null, 2]]];
        yield 'plus and dot as delimiters' => ['a+.b', [[Token::TYPE_IDENTIFIER, 'a', 0], [Token::TYPE_DELIMITER, '+', 1], [Token::TYPE_DELIMITER, '.', 2], [Token::TYPE_IDENTIFIER, 'b', 3], [Token::TYPE_FILE_END, null, 4]]];
        yield 'lone dash' => ['- a', [[Token::TYPE_DELIMITER, '-', 0], [Token::TYPE_WHITESPACE, ' ', 1], [Token::TYPE_IDENTIFIER, 'a', 2], [Token::TYPE_FILE_END, null, 3]]];
        yield 'escaped identifier' => ['\31 23', [[Token::TYPE_IDENTIFIER, '123', 0], [Token::TYPE_FILE_END, null, 6]]];
        yield 'escaped dot' => ['a\.b', [[Token::TYPE_IDENTIFIER, 'a.b', 0], [Token::TYPE_FILE_END, null, 4]]];
        yield 'escaped hash value' => ['#\61 b', [[Token::TYPE_HASH, 'ab', 0], [Token::TYPE_FILE_END, null, 6]]];
        yield 'six-digit escape' => ['\000061b', [[Token::TYPE_IDENTIFIER, 'ab', 0], [Token::TYPE_FILE_END, null, 8]]];
        yield 'non-ASCII identifier' => ['é', [[Token::TYPE_IDENTIFIER, 'é', 0], [Token::TYPE_FILE_END, null, 2]]];
    }

    public function testUnclosedString()
    {
        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage('Unclosed/invalid string at 2.');

        (new Tokenizer())->tokenize(new Reader('a "b'));
    }
}
