<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\Tests\Parser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlSanitizer\Parser\NativeParser;

#[RequiresPhp('>=8.4.0')]
class NativeParserTest extends TestCase
{
    public function testParseValid()
    {
        $node = (new NativeParser())->parse('<div></div>');
        $this->assertInstanceOf(\Dom\Node::class, $node);
        $this->assertSame('BODY', $node->nodeName);
        $this->assertCount(1, $node->childNodes);
        $this->assertSame('DIV', $node->childNodes->item(0)->nodeName);
    }

    public function testParseHtml()
    {
        $html = '<div><p>Hello <strong>World</strong>!</p></div>';
        $node = (new NativeParser())->parse($html);
        $this->assertInstanceOf(\Dom\Node::class, $node);
        $this->assertSame('BODY', $node->nodeName);
        $this->assertCount(1, $node->childNodes);
        $this->assertSame('DIV', $node->childNodes->item(0)->nodeName);
    }

    public function testParseDoesNotCreateUnclosedFormattingElementsAgain()
    {
        $html = '<p>';
        for ($i = 0; $i < 400; ++$i) {
            $html .= '<b id='.$i.'>';
        }

        $node = (new NativeParser())->parse($html.str_repeat('<p>x', 1000));

        $this->assertCount(400, $node->getElementsByTagName('b'));
        $this->assertCount(1001, $node->getElementsByTagName('p'));
    }

    public function testParseKeepsFormattingElements()
    {
        $node = (new NativeParser())->parse('<p><B class="a"><i title="<b>x</b>">y</i></B> <A href="/"><u>z</u></a><textarea><b></textarea></p>');

        $this->assertSame('<p><b class="a"><i title="<b>x</b>">y</i></b> <a href="/"><u>z</u></a><textarea>&lt;b&gt;</textarea></p>', $node->innerHTML);
    }

    public function testParseKeepsFormattingEndTagsInScripts()
    {
        $node = (new NativeParser())->parse('<p>a<script>"</b>" "</strong>"</script></p>');

        $this->assertSame('<p>a<script>"</b>" "</strong>"</script></p>', $node->innerHTML);
    }

    public function testParseIgnoresMetaCharset()
    {
        $node = (new NativeParser())->parse('<meta charset="Windows-1252"><p>§ü</p>');
        $this->assertInstanceOf(\Dom\Node::class, $node);
        $this->assertSame('§ü', $node->textContent);
    }

    public function testParseIgnoresFramesetInContext()
    {
        $node = (new NativeParser())->parse('<frameset><frame></frameset><p>Hello</p>', 'div');
        $this->assertInstanceOf(\Dom\Node::class, $node);
        $this->assertSame('DIV', $node->nodeName);
        $this->assertSame('<p>Hello</p>', $node->innerHTML);
    }

    #[DataProvider('provideContexts')]
    public function testParseReturnsANodeConnectedToItsDocument(string $context, string $html)
    {
        $parser = new NativeParser();

        $node = $parser->parse($html, $context);

        $this->assertTrue($node->isConnected);
    }

    public static function provideContexts(): iterable
    {
        foreach (['body', 'div', 'caption', 'col', 'image', 'plaintext', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'] as $context) {
            yield $context => [$context, '<b>Lorem</b>'];
        }

        yield 'colgroup' => ['colgroup', '<col>'];
    }

    public function testParseDeeplyNestedHtmlInATableCell()
    {
        $parser = new NativeParser();

        $node = $parser->parse(str_repeat('<div>', 40000), 'td');

        $this->assertSame(40000, $node->getElementsByTagName('div')->length);
    }
}
