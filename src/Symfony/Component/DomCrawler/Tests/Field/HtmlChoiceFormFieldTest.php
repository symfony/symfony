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
use Symfony\Component\DomCrawler\Field\HtmlChoiceFormField;

class HtmlChoiceFormFieldTest extends TestCase
{
    #[TestWith(['<input type="RADIO">', 'radio', false])]
    #[TestWith(['<input type="checkbox">', 'checkbox', false])]
    #[TestWith(['<select></select>', 'select', false])]
    #[TestWith(['<select multiple></select>', 'select', true])]
    public function testGetTypeAndIsMultiple(string $html, string $type, bool $multiple)
    {
        $field = $this->createField($html);

        $this->assertSame($type, $field->getType());
        $this->assertSame($multiple, $field->isMultiple());
    }

    #[TestWith(['<textarea></textarea>', 'An HtmlChoiceFormField can only be created from an input or select tag (textarea given).'])]
    #[TestWith(['<input type="text">', 'An HtmlChoiceFormField can only be created from an input tag with a type of checkbox or radio (given type is "text").'])]
    public function testRejectsInvalidNode(string $html, string $message)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $this->createField($html);
    }

    #[TestWith(['<select><option>foo<option>bar</select>', 'foo'])]
    #[TestWith(['<select><option>foo<option selected>bar</select>', 'bar'])]
    #[TestWith(['<select></select>', null])]
    #[TestWith(['<select multiple><option>foo</select>', []])]
    #[TestWith(['<select multiple><option selected value="a">foo<option selected>bar</select>', ['a', 'bar']])]
    #[TestWith(['<input type="checkbox">', null])]
    #[TestWith(['<input type="checkbox" checked>', 'on'])]
    #[TestWith(['<input type="checkbox" checked value="">', ''])]
    #[TestWith(['<input type="radio" checked value="foo">', 'foo'])]
    public function testInitialValue(string $html, string|array|null $expected)
    {
        $field = $this->createField($html);

        $this->assertSame($expected, $field->getValue());
        $this->assertSame(null !== $expected, $field->hasValue());
    }

    public function testInitializeResetsTheState()
    {
        $node = $this->createNode('<input type="radio" checked disabled>');
        $field = new class($node) extends HtmlChoiceFormField {
            public function reset(): void
            {
                $this->initialize();
            }
        };
        $this->assertTrue($field->isDisabled());

        $node->removeAttribute('checked');
        $field->reset();

        $this->assertNull($field->getValue());
        $this->assertFalse($field->isDisabled());
    }

    public function testMultipleSelectDropsTheBracketsFromTheName()
    {
        $this->assertSame('foo', $this->createField('<select name="foo[]" multiple></select>')->getName());
        $this->assertSame('foo[]', $this->createField('<select name="foo[]"></select>')->getName());
    }

    public function testSelect()
    {
        $field = $this->createField('<select><option>foo<option>bar</select>');
        $field->select('bar');
        $this->assertSame('bar', $field->getValue());

        $field = $this->createField('<select multiple><option>foo<option>bar</select>');
        $field->select('bar');
        $this->assertSame(['bar'], $field->getValue());
        $field->select(['foo', 'bar']);
        $this->assertSame(['foo', 'bar'], $field->getValue());
    }

    #[TestWith(['<select name="a"><option>foo<option>bar</select>', 'baz', 'Input "a" cannot take "baz" as a value (possible values: "foo", "bar").'])]
    #[TestWith(['<select name="a"><option>foo</select>', ['foo'], 'The value for "a" cannot be an array.'])]
    #[TestWith(['<select name="a" multiple><option>foo</select>', ['foo', 'bar'], 'Input "a" cannot take "bar" as a value (possible values: "foo").'])]
    #[TestWith(['<input name="a" type="radio" value="foo">', 'bar', 'Input "a" cannot take "bar" as a value (possible values: "foo").'])]
    public function testSelectRejectsInvalidValue(string $html, string|array $value, string $message)
    {
        $field = $this->createField($html);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $field->select($value);
    }

    public function testDisableValidation()
    {
        $field = $this->createField('<select><option>foo</select>');
        $field->disableValidation()->select('bar');

        $this->assertSame('bar', $field->getValue());
    }

    public function testTickAndUntick()
    {
        $field = $this->createField('<input type="checkbox" value="foo">');

        $field->tick();
        $this->assertSame('foo', $field->getValue());

        $field->untick();
        $this->assertNull($field->getValue());
    }

    #[TestWith(['tick', '<select name="a"></select>', 'You cannot tick "a" as it is not a checkbox (select).'])]
    #[TestWith(['untick', '<input name="a" type="radio">', 'You cannot untick "a" as it is not a checkbox (radio).'])]
    public function testOnlyCheckboxesCanBeTickedOrUnticked(string $method, string $html, string $message)
    {
        $field = $this->createField($html);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $field->$method();
    }

    public function testAddChoice()
    {
        $field = $this->createField('<select><option>foo</select>');
        $field->addChoice($this->createNode('<select><option>bar</select>', 'option'));
        $this->assertSame('foo', $field->getValue());
        $field->addChoice($this->createNode('<select><option selected disabled> b<b>a</b><script>x</script>z </select>', 'option'));
        $this->assertSame('baz', $field->getValue());
        $this->assertTrue($field->isDisabled());
        $field->select('bar');
        $this->assertFalse($field->isDisabled());

        $field = $this->createField('<input type="radio" value="foo" checked>');
        $field->addChoice($this->createNode('<fieldset disabled><input type="radio" value="bar" checked></fieldset>'));
        $this->assertSame('bar', $field->getValue());
        $this->assertTrue($field->isDisabled());
    }

    #[TestWith(['<select name="a"></select>', '<input>', 'Unable to add a choice for "a": expected an "option" tag, got "input".'])]
    #[TestWith(['<input name="a" type="radio">', '<select></select>', 'Unable to add a choice for "a": expected an "input" tag, got "select".'])]
    #[TestWith(['<input name="a" type="checkbox">', '<input>', 'Unable to add a choice for "a" as it is neither multiple, a radio button nor a select field (type is "checkbox").'])]
    public function testAddChoiceRejectsInvalidNode(string $html, string $choice, string $message)
    {
        $field = $this->createField($html);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $field->addChoice($this->createNode($choice));
    }

    public function testSelectByText()
    {
        $field = $this->createField("<select><option value=1>foo<option value=2>\n foo \t bar\n<option value=3>foo bar<option value=4 disabled>1</select>");

        $field->selectByText('foo  bar');
        $this->assertSame('2', $field->getValue());

        $field->selectByText('1');
        $this->assertSame('4', $field->getValue());
        $this->assertTrue($field->isDisabled());

        $field = $this->createField('<select multiple><option value=1>foo<option value=2>bar</select>');
        $field->selectByText(['bar', 'foo']);
        $this->assertSame(['2', '1'], $field->getValue());
    }

    public function testSelectByTextTracksTheOptionAndNotItsValue()
    {
        $field = $this->createField('<select><option value=1>foo<option value=1 disabled>bar</select>');

        $field->selectByText('bar');
        $this->assertTrue($field->isDisabled());

        $field->selectByText('foo');
        $this->assertFalse($field->isDisabled());

        $field = $this->createField('<select multiple><option value=1>foo<option value=1 disabled>bar</select>');
        $field->selectByText(['bar']);
        $this->assertSame(['1'], $field->getValue());
        $this->assertSame([], $field->getSubmittedValue());
    }

    public function testSelectByTextRejectsUnknownText()
    {
        $field = $this->createField('<select name="a"><option value=1>foo<option value=2>bar</select>');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Input "a" has no option with text "1" (possible texts: "foo", "bar").');

        $field->selectByText('1');
    }

    public function testSelectByTextOnlySupportsSelects()
    {
        $field = $this->createField('<input name="a" type="radio">');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('You cannot call selectByText() on "a" as it is not a select (radio).');

        $field->selectByText('foo');
    }

    private function createField(string $html): HtmlChoiceFormField
    {
        return new HtmlChoiceFormField($this->createNode($html));
    }

    private function createNode(string $html, string $selector = 'input, select, textarea'): \Dom\Element
    {
        return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR)->querySelector($selector);
    }
}
