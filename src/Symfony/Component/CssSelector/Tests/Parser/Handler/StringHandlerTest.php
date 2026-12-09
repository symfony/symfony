<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests\Parser\Handler;

use Symfony\Component\CssSelector\Parser\Handler\StringHandler;
use Symfony\Component\CssSelector\Parser\Token;
use Symfony\Component\CssSelector\Parser\Tokenizer\TokenizerEscaping;
use Symfony\Component\CssSelector\Parser\Tokenizer\TokenizerPatterns;

class StringHandlerTest extends AbstractHandlerTestCase
{
    public static function getHandleValueTestData()
    {
        return [
            ['"hello"', new Token(Token::TYPE_STRING, 'hello', 1), ''],
            ['"1"', new Token(Token::TYPE_STRING, '1', 1), ''],
            ['" "', new Token(Token::TYPE_STRING, ' ', 1), ''],
            ['""', new Token(Token::TYPE_STRING, '', 1), ''],
            ["'hello'", new Token(Token::TYPE_STRING, 'hello', 1), ''],
            ['"\1F600"', new Token(Token::TYPE_STRING, "\u{1F600}", 1), ''],
            ['"\10FFFF"', new Token(Token::TYPE_STRING, "\u{10FFFF}", 1), ''],
            ['"\0"', new Token(Token::TYPE_STRING, "\u{FFFD}", 1), ''],
            ['"\D800"', new Token(Token::TYPE_STRING, "\u{FFFD}", 1), ''],
            ['"\DFFF"', new Token(Token::TYPE_STRING, "\u{FFFD}", 1), ''],
            ['"\110000"', new Token(Token::TYPE_STRING, "\u{FFFD}", 1), ''],
            ['"\200041"', new Token(Token::TYPE_STRING, "\u{FFFD}", 1), ''],
            ['"\\\\31"', new Token(Token::TYPE_STRING, '\31', 1), ''],
            ['"\5C 31"', new Token(Token::TYPE_STRING, '\31', 1), ''],
            ["'\\5C\\\n31'", new Token(Token::TYPE_STRING, '\31', 1), ''],

            ["'foo'bar", new Token(Token::TYPE_STRING, 'foo', 1), 'bar'],
        ];
    }

    public static function getDontHandleValueTestData()
    {
        return [
            ['hello'],
            ['>'],
            ['1'],
            [' '],
        ];
    }

    protected function generateHandler()
    {
        $patterns = new TokenizerPatterns();

        return new StringHandler($patterns, new TokenizerEscaping($patterns));
    }
}
