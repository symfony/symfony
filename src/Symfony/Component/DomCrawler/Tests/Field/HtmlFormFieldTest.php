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

class HtmlFormFieldTest extends TestCase
{
    public function testNameAndValue()
    {
        $field = $this->createField('<input name="foo" value="bar">');

        $this->assertSame('foo', $field->getName());
        $this->assertSame('bar', $field->getValue());
        $this->assertTrue($field->hasValue());

        $field->setValue('baz');
        $this->assertSame('baz', $field->getValue());

        $field->setValue(null);
        $this->assertSame('', $field->getValue());
    }

    public function testMissingNameAndValue()
    {
        $field = $this->createField('<input>');

        $this->assertSame('', $field->getName());
        $this->assertSame('', $field->getValue());
    }

    #[TestWith(['<input>', false])]
    #[TestWith(['<input disabled>', true])]
    #[TestWith(['<fieldset disabled><div><input></div></fieldset>', true])]
    #[TestWith(['<fieldset disabled><legend><b><input></b></legend></fieldset>', false])]
    #[TestWith(['<fieldset disabled><p></p><legend></legend><legend><input></legend></fieldset>', true])]
    #[TestWith(['<fieldset disabled><div><legend><input></legend></div></fieldset>', true])]
    #[TestWith(['<fieldset disabled><legend></legend><fieldset><legend><input></legend></fieldset></fieldset>', true])]
    #[TestWith(['<fieldset disabled><legend><fieldset><input></fieldset></legend></fieldset>', false])]
    public function testIsDisabled(string $html, bool $expected)
    {
        $this->assertSame($expected, $this->createField($html)->isDisabled());
    }

    #[TestWith(['<label>foo</label><input id="a">', null])]
    #[TestWith(['<label for="a">foo</label><label for="a">bar</label><input id="a">', 'foo'])]
    #[TestWith(['<label for="b">foo</label><label>bar<input id="a"></label>', 'bar'])]
    #[TestWith(['<label for="a">foo</label><label>bar<input id="a"></label>', 'foo'])]
    #[TestWith(['<label for="">foo</label><input id="">', null])]
    #[TestWith(['<label for="0">foo</label><input id="0">', 'foo'])]
    #[TestWith(['<label for="a&quot;\'b">foo</label><input id="a&quot;\'b">', 'foo'])]
    public function testGetLabel(string $html, ?string $expected)
    {
        $this->assertSame($expected, $this->createField($html)->getLabel()?->textContent);
    }

    private function createField(string $html): HtmlInputFormField
    {
        return new HtmlInputFormField(\Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR)->querySelector('input'));
    }
}
