<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Tests;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\HtmlLink;

class HtmlLinkTest extends TestCase
{
    #[DataProviderExternal(LinkTest::class, 'getGetUriTests')]
    public function testGetUri(string $href, string $currentUri, string $expected)
    {
        $this->assertSame($expected, (new HtmlLink($this->createNode('a', $href), $currentUri))->getUri());
    }

    #[TestWith(['a'])]
    #[TestWith(['area'])]
    #[TestWith(['link'])]
    public function testNodeAndMethod(string $tag)
    {
        $node = $this->createNode($tag, '/foo');
        $link = new HtmlLink($node, 'http://localhost/bar/', 'post');

        $this->assertSame($node, $link->getNode());
        $this->assertSame('POST', $link->getMethod());
        $this->assertSame('http://localhost/foo', $link->getUri());
        $this->assertSame('GET', (new HtmlLink($node, 'http://localhost/'))->getMethod());
    }

    public function testMissingHref()
    {
        $node = $this->createNode('a', '');
        $node->removeAttribute('href');

        $this->assertSame('http://localhost/bar', (new HtmlLink($node, 'http://localhost/bar'))->getUri());
    }

    public function testAbsoluteUriWithoutCurrentUri()
    {
        $this->assertSame('https://localhost/foo', (new HtmlLink($this->createNode('a', " https://localhost/foo\n")))->getUri());
    }

    public function testInvalidNode()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to navigate from a "div" tag.');

        new HtmlLink($this->createNode('div', '/foo'), 'http://localhost/');
    }

    public function testInvalidCurrentUri()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('define its base URI passing an absolute URL to the constructor of the "%s" class', HtmlLink::class));

        new HtmlLink($this->createNode('a', '/foo'), 'localhost');
    }

    private function createNode(string $tag, string $href): \Dom\Element
    {
        $node = \Dom\HTMLDocument::createEmpty()->createElement($tag);
        $node->setAttribute('href', $href);

        return $node;
    }
}
