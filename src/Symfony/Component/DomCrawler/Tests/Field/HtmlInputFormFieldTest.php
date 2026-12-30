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
use Symfony\Component\DomCrawler\Field\HtmlInputFormField;

class HtmlInputFormFieldTest extends TestCase
{
    public function testButtonUsesValueAttribute()
    {
        $button = \Dom\HTMLDocument::createEmpty()->createElement('button');
        $button->textContent = 'Submit';
        $button->setAttribute('value', 'save');

        $this->assertSame('save', (new HtmlInputFormField($button))->getValue());
    }

    #[TestWith(['textarea', '', 'An HtmlInputFormField can only be created from an input or button tag (textarea given).'])]
    #[TestWith(['input', 'CheckBox', 'Checkboxes should be instances of HtmlChoiceFormField.'])]
    #[TestWith(['input', 'FILE', 'File inputs should be instances of HtmlFileFormField.'])]
    public function testRejectsInvalidNode(string $tag, string $type, string $message)
    {
        $node = \Dom\HTMLDocument::createEmpty()->createElement($tag);
        $node->setAttribute('type', $type);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        new HtmlInputFormField($node);
    }
}
