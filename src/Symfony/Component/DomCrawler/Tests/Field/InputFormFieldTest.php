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
use Symfony\Component\DomCrawler\Field\InputFormField;

class InputFormFieldTest extends FormFieldTestCase
{
    #[TestWith([['value' => 'save'], 'save'])]
    #[TestWith([[], ''])]
    #[TestWith([['value' => ''], ''])]
    #[TestWith([['value' => '0'], '0'])]
    public function testButtonUsesValueAttribute(array $attributes, string $expected)
    {
        $node = $this->createNode('button', 'Submit', $attributes);

        $this->assertSame($expected, (new InputFormField($node))->getValue());
    }

    #[TestWith(['textarea', []])]
    #[TestWith(['input', ['type' => 'checkbox']])]
    #[TestWith(['input', ['type' => 'file']])]
    #[TestWith(['input', ['type' => 'CheckBox']])]
    #[TestWith(['input', ['type' => 'FILE']])]
    public function testRejectsInvalidNode(string $tag, array $attributes)
    {
        $node = $this->createNode($tag, '', $attributes);

        $this->expectException(\LogicException::class);

        new InputFormField($node);
    }
}
