<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\Tests\Visitor\Node;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlSanitizer\Visitor\Node\BlockedNode;
use Symfony\Component\HtmlSanitizer\Visitor\Node\DocumentNode;
use Symfony\Component\HtmlSanitizer\Visitor\Node\Node;
use Symfony\Component\HtmlSanitizer\Visitor\Node\TextNode;

class NodeTest extends TestCase
{
    public function testRenderNestedNodes()
    {
        $document = new DocumentNode();
        $document->addChild($b = new Node($document, 'b'));
        $b->setAttribute('title', 'x');
        $b->addChild(new TextNode($b, 'a'));
        $b->addChild($blocked = new BlockedNode($b));
        $blocked->addChild(new TextNode($blocked, "'"));
        $blocked->addChild(new Node($blocked, 'br'));
        $blocked->addChild($i = new Node($blocked, 'i'));
        $i->addChild(new TextNode($i, 'c'));
        $document->addChild(new TextNode($document, 'd'));

        $this->assertSame('<b title="x">a&#039;<br /><i>c</i></b>d', $document->render());
        $this->assertSame('<b title="x">a&#039;<br /><i>c</i></b>', $b->render());
        $this->assertSame('&#039;<br /><i>c</i>', $blocked->render());
    }

    public function testRenderDeeplyNestedNodesInLinearTime()
    {
        $flat = new DocumentNode();
        $nested = $parent = new DocumentNode();

        for ($i = 0; $i < 20000; ++$i) {
            $flat->addChild(new Node($flat, 'b'));
            $flat->addChild(new TextNode($flat, 'x'));

            $parent->addChild($node = new Node($parent, 'b'));
            $node->addChild($parent = new BlockedNode($node));
            $parent->addChild(new TextNode($parent, 'x'));
        }

        $text = str_repeat("'", 200000);
        $flat->addChild(new TextNode($flat, $text));
        $parent->addChild(new TextNode($parent, $text));

        $start = microtime(true);
        $flatOutput = $flat->render();
        $flatTime = microtime(true) - $start;

        $start = microtime(true);
        $nestedOutput = $nested->render();
        $nestedTime = microtime(true) - $start;

        $this->assertSame(str_repeat('<b></b>x', 20000).str_repeat('&#039;', 200000), $flatOutput);
        $this->assertSame(str_repeat('<b>x', 20000).str_repeat('&#039;', 200000).str_repeat('</b>', 20000), $nestedOutput);
        $this->assertLessThan(10 * $flatTime + 1, $nestedTime);
    }
}
