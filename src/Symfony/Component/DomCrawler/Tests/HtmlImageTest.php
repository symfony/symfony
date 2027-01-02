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
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\HtmlImage;

class HtmlImageTest extends TestCase
{
    #[DataProviderExternal(ImageTest::class, 'getGetUriTests')]
    public function testGetUri(string $src, string $currentUri, string $expected)
    {
        $node = \Dom\HTMLDocument::createEmpty()->createElement('img');
        $node->setAttribute('src', $src);
        $image = new HtmlImage($node, $currentUri);

        $this->assertSame($expected, $image->getUri());
        $this->assertSame('GET', $image->getMethod());
        $this->assertSame($node, $image->getNode());
    }

    public function testInvalidNode()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to visualize a "div" tag.');

        new HtmlImage(\Dom\HTMLDocument::createEmpty()->createElement('div'), 'http://localhost/');
    }
}
