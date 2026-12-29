<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Tests\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Field\TextareaFormField;

class TextareaFormFieldTest extends FormFieldTestCase
{
    #[TestWith(['foo bar'])]
    #[TestWith(['foo bar <h1>Baz</h1>'])]
    #[TestWith(['foo bar <h1>Baz</h2>'])]
    public function testInitialize(string $value)
    {
        $field = new TextareaFormField($this->createNode('textarea', $value));

        $this->assertSame($value, $field->getValue());
    }

    public function testRejectsInvalidNode()
    {
        $node = $this->createNode('input', '');

        $this->expectException(\LogicException::class);

        new TextareaFormField($node);
    }

    #[DataProvider('provideParsedContents')]
    public function testInitializeWithParsedContent(string $content, string $expected)
    {
        $field = new TextareaFormField($this->parseTextarea($content));

        $this->assertSame($expected, $field->getValue());
    }

    public static function provideParsedContents(): iterable
    {
        yield 'text' => ['foo bar', 'foo bar'];
        yield 'empty' => ['', ''];
        yield 'entity' => ['a&amp;b', 'a&b'];
        yield 'escaped entity' => ['&amp;lt;', '&lt;'];
        yield 'numeric zero' => ['&#48;', '0'];
        yield 'entities around a comment' => ['&lt;<!--c-->&gt;', '<>'];
        yield 'escaped markup' => ['foo bar &lt;h1&gt;Baz&lt;/h1&gt;', 'foo bar <h1>Baz</h1>'];
        yield 'comment' => ['a<!--c-->b', 'ab'];
        yield 'element' => ['foo bar <h1>Baz</h1>', 'foo bar Baz'];
        yield 'inline element' => ['a<b>c</b>', 'ac'];
        yield 'nested elements' => ['a<div><p>b</p></div>c', 'abc'];
    }

    public function testInitializeDoesNotRepeatAdjacentTextNodes()
    {
        $document = new \DOMDocument();
        $document->loadXML('<form><textarea name="name">a<![CDATA[x]]>b</textarea></form>');

        $field = new TextareaFormField($document->getElementsByTagName('textarea')->item(0));

        $this->assertSame('axb', $field->getValue());
    }

    /**
     * The content has to be parsed instead of passed to createElement(), which
     * always builds a single text child and never the other node types the
     * parser produces for markup inside a textarea.
     */
    private function parseTextarea(string $content): \DOMElement
    {
        $document = new \DOMDocument();
        $document->loadHTML('<html><body><form><textarea name="name">'.$content.'</textarea></form></body></html>', \LIBXML_NOERROR);

        return $document->getElementsByTagName('textarea')->item(0);
    }
}
