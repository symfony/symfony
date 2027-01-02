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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Field\HtmlTextareaFormField;

class HtmlTextareaFormFieldTest extends TestCase
{
    #[TestWith(['foo bar', 'foo bar'])]
    #[TestWith(['', ''])]
    #[TestWith(['a&amp;b &amp;lt; &#48;', 'a&b &lt; 0'])]
    #[TestWith(['a<!--c-->b <h1>Baz</h2>', 'a<!--c-->b <h1>Baz</h2>'])]
    public function testInitialize(string $content, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<textarea>'.$content.'</textarea>', \LIBXML_NOERROR);

        $this->assertSame($expected, (new HtmlTextareaFormField($document->querySelector('textarea')))->getValue());
    }

    public function testRejectsInvalidNode()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('An HtmlTextareaFormField can only be created from a textarea tag (input given).');

        new HtmlTextareaFormField(\Dom\HTMLDocument::createEmpty()->createElement('input'));
    }
}
