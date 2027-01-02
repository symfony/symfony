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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Symfony\Component\DomCrawler\Field\TextareaFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\FormFieldRegistry;

class FormTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Ensure that the private helper class FormFieldRegistry is loaded
        class_exists(Form::class);
    }

    public function testSubmitButtonFollowsFieldOrder()
    {
        $form = $this->createForm('<form><input type="hidden" name="action" value="save"><button name="action" value="publish">Publish</button></form>');

        $this->assertSame(['action' => 'publish'], $form->getPhpValues());
    }

    public function testHiddenFieldAfterSubmitButtonWins()
    {
        $crawler = new Crawler('<form><button name="action" value="publish">Publish</button><input type="hidden" name="action" value="save"></form>', 'http://example.com/');

        $this->assertSame(['action' => 'save'], $crawler->selectButton('Publish')->form()->getPhpValues());
    }

    public function testSubmitButtonWithListNameIsOnlyAddedOnce()
    {
        $form = $this->createForm('<form><button name="actions[]" value="publish">Publish</button></form>');

        $this->assertSame(['actions' => ['publish']], $form->getPhpValues());
    }

    public function testImageButtonWithoutName()
    {
        $form = $this->createForm('<form><input type="image" /></form>');

        $this->assertSame(['x' => '0', 'y' => '0'], $form->getValues());
    }

    public function testImageButtonKeepsItsValue()
    {
        $form = $this->createForm('<form><input type="image" name="map" value="original" /></form>');

        $this->assertSame('original', $form->getNode()->firstChild->getAttribute('value'));
    }

    #[TestWith(['<input type="submit">'])]
    #[TestWith(['<button>Save</button>'])]
    public function testSubmitButtonWithoutFormAncestor(string $html)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not have a form ancestor');

        $this->createForm($html);
    }

    #[TestWith(['<form><input type="foo"></form>'])]
    #[TestWith(['<input type="text" form="nonexistent">'])]
    public function testCannotSubmitFromNonButtonInput(string $html)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to submit on');

        $this->createForm($html);
    }

    #[TestWith(['<form id="bar"><input type="submit" form="nonexistent"></form>'])]
    #[TestWith(['<button form="nonexistent">Save</button>'])]
    public function testSubmitButtonReferencesMissingForm(string $html)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('invalid form attribute (nonexistent)');

        $this->createForm($html);
    }

    public function testConstructorLoadsOnlyFieldsOfTheRightForm()
    {
        $dom = $this->createTestMultipleForm();

        $nodes = $dom->getElementsByTagName('form');
        $buttonElements = $dom->getElementsByTagName('button');

        $form = new Form($nodes->item(0), 'http://example.com');
        $this->assertCount(3, $form->all());

        $form = new Form($buttonElements->item(1), 'http://example.com');
        $this->assertCount(5, $form->all());
    }

    public function testConstructorLoadsFieldsOfAFormWithAnIdAtTheRootOfTheDocument()
    {
        $dom = new \DOMDocument();
        $dom->loadXML('<form id="foo"><input type="text" name="bar" value="baz"/><select name="qux"><option value="1" selected="selected"/></select><input type="submit"/></form>');

        $form = new Form($dom->documentElement, 'http://example.com');

        $this->assertSame(['bar' => 'baz', 'qux' => '1'], $form->getValues());
    }

    public function testConstructorHandlesFormAttribute()
    {
        $dom = $this->createTestHtml5Form();

        $inputElements = $dom->getElementsByTagName('input');
        $buttonElements = $dom->getElementsByTagName('button');

        // Tests if submit buttons are correctly assigned to forms
        $form1 = new Form($buttonElements->item(1), 'http://example.com');
        $this->assertSame($dom->getElementsByTagName('form')->item(0), $form1->getFormNode(), 'HTML5-compliant form attribute handled incorrectly');

        $form1 = new Form($inputElements->item(3), 'http://example.com');
        $this->assertSame($dom->getElementsByTagName('form')->item(0), $form1->getFormNode(), 'HTML5-compliant form attribute handled incorrectly');

        $form2 = new Form($buttonElements->item(0), 'http://example.com');
        $this->assertSame($dom->getElementsByTagName('form')->item(1), $form2->getFormNode(), 'HTML5-compliant form attribute handled incorrectly');
    }

    public function testConstructorHandlesFormValues()
    {
        $dom = $this->createTestHtml5Form();

        $inputElements = $dom->getElementsByTagName('input');
        $buttonElements = $dom->getElementsByTagName('button');

        $form1 = new Form($inputElements->item(3), 'http://example.com');
        $form2 = new Form($buttonElements->item(0), 'http://example.com');

        // Tests if form values are correctly assigned to forms
        $values1 = [
            'apples' => ['1', '2'],
            'form_name' => 'form-1',
            'button_1' => 'Capture fields',
            'outer_field' => 'success',
        ];
        $values2 = [
            'oranges' => ['1', '2', '3'],
            'form_name' => 'form_2',
            'button_2' => '',
            'app_frontend_form_type_contact_form_type' => ['contactType' => '', 'firstName' => 'John'],
        ];

        $this->assertEquals($values1, $form1->getPhpValues(), 'HTML5-compliant form attribute handled incorrectly');
        $this->assertEquals($values2, $form2->getPhpValues(), 'HTML5-compliant form attribute handled incorrectly');
    }

    public function testControlsInsideDatalistAreNotSubmitted()
    {
        $form = $this->createForm('<form><input name="city" list="cities" value="Paris"><datalist id="cities"><select name="legacy"><option>London</option></select></datalist><button>Save</button></form>');

        $this->assertSame(['city' => 'Paris'], $form->getPhpValues());
    }

    public function testSubmitButtonMustReferToAForm()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The selected node has an invalid form attribute (foo).');

        $this->createForm('<div id="foo"></div><form><button form="foo">Save</button></form>');
    }

    public function testConstructorLoadsFieldsOfADetachedForm()
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body><div id="tree"><input form="foo" name="a" value="1"><form id="foo"><input name="b" value="2"><input form="foo" name="c" value="3"><input form="bar" name="d" value="4"><template><input name="e" value="5"></template><textarea name="f">6</textarea></form><input form="foo" name="g" value="7"></div><input form="foo" name="h" value="8"></body></html>');

        $formNode = $dom->getElementById('foo');
        $tree = $dom->getElementById('tree');
        $tree->parentNode->removeChild($tree);

        $this->assertSame(['b' => '2', 'c' => '3', 'd' => '4', 'f' => '6'], (new Form($formNode, 'http://example.com'))->getValues());

        $formNode->removeAttribute('id');
        $this->assertSame(['b' => '2', 'c' => '3', 'd' => '4', 'f' => '6'], (new Form($formNode, 'http://example.com'))->getValues());
    }

    #[DataProvider('provideFormsWithAnAmbiguousId')]
    public function testFieldsBelongToOneFormOnly(string $html, array ...$expectedValues)
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>'.$html.'</body></html>');

        foreach ($expectedValues as $i => $values) {
            $this->assertSame($values, (new Form($dom->getElementsByTagName('form')->item($i), 'http://example.com'))->getValues());
        }
    }

    public static function provideFormsWithAnAmbiguousId(): iterable
    {
        yield 'same id' => [
            '<form id="foo"><input name="a" value="1"></form><form id="foo"><input name="b" value="2"><input form="foo" name="c" value="3"></form><input form="foo" name="d" value="4">',
            ['a' => '1', 'c' => '3', 'd' => '4'],
            ['b' => '2'],
        ];
        yield 'empty id' => [
            '<form id=""><input name="a" value="1"></form><form id=""><input name="b" value="2"></form><input form="" name="c" value="3">',
            ['a' => '1'],
            ['b' => '2'],
        ];
        yield 'id of another element' => [
            '<div id="foo"><form id="foo"><input name="a" value="1"></form></div><input form="foo" name="b" value="2">',
            ['a' => '1'],
        ];
        yield 'id of a form in a template' => [
            '<template><form id="foo"></form></template><form id="foo"><input name="a" value="1"></form><input form="foo" name="b" value="2">',
            [],
            ['a' => '1', 'b' => '2'],
        ];
    }

    public function testMultiValuedFields()
    {
        $form = $this->createForm('<form>
            <input type="text" name="foo[4]" value="foo" disabled="disabled" />
            <input type="text" name="foo" value="foo" disabled="disabled" />
            <input type="text" name="foo[2]" value="foo" disabled="disabled" />
            <input type="text" name="foo[]" value="foo" disabled="disabled" />
            <input type="text" name="bar[foo][]" value="foo" disabled="disabled" />
            <input type="text" name="bar[foo][foobar]" value="foo" disabled="disabled" />
            <input type="submit" />
        </form>
        ');

        $this->assertEquals(
            ['foo[2]', 'foo[3]', 'bar[foo][0]', 'bar[foo][foobar]'],
            array_keys($form->all())
        );

        $this->assertEquals('foo', $form->get('foo[2]')->getValue());
        $this->assertEquals('foo', $form->get('foo[3]')->getValue());
        $this->assertEquals('foo', $form->get('bar[foo][0]')->getValue());
        $this->assertEquals('foo', $form->get('bar[foo][foobar]')->getValue());

        $form['foo[2]'] = 'bar';
        $form['foo[3]'] = 'bar';

        $this->assertEquals('bar', $form->get('foo[2]')->getValue());
        $this->assertEquals('bar', $form->get('foo[3]')->getValue());

        $form['bar'] = ['foo' => ['0' => 'bar', 'foobar' => 'foobar']];

        $this->assertEquals('bar', $form->get('bar[foo][0]')->getValue());
        $this->assertEquals(
            'foobar',
            $form->get('bar[foo][foobar]')->getValue()
        );
    }

    #[DataProvider('provideInitializeValues')]
    public function testConstructor($message, $form, $values)
    {
        $form = $this->createForm('<form>'.$form.'</form>');
        $this->assertEquals(
            $values,
            \array_map(
                static function ($field) {
                    $class = $field::class;

                    return [substr($class, strrpos($class, '\\') + 1), $field->getValue()];
                },
                $form->all()
            ),
            '->getDefaultValues() '.$message
        );
    }

    public static function provideInitializeValues()
    {
        return [
            [
                'does not take into account input fields without a name attribute',
                '<input type="text" value="foo" />
                 <input type="submit" />',
                [],
            ],
            [
                'does not take into account input fields with an empty name attribute value',
                '<input type="text" name="" value="foo" />
                 <input type="submit" />',
                [],
            ],
            [
                'takes into account disabled input fields',
                '<input type="text" name="foo" value="foo" disabled="disabled" />
                 <input type="submit" />',
                ['foo' => ['InputFormField', 'foo']],
            ],
            [
                'appends the submitted button value',
                '<input type="submit" name="bar" value="bar" />',
                ['bar' => ['InputFormField', 'bar']],
            ],
            [
                'appends the submitted button value for Button element',
                '<button type="submit" name="bar" value="bar">Bar</button>',
                ['bar' => ['InputFormField', 'bar']],
            ],
            [
                'appends the submitted button value but not other submit buttons',
                '<input type="submit" name="bar" value="bar" />
                 <input type="submit" name="foobar" value="foobar" />',
                ['foobar' => ['InputFormField', 'foobar']],
            ],
            [
                'does not take into account reset and button inputs',
                '<input type="reset" name="foo" value="foo" />
                 <input type="button" name="bar" value="bar" />
                 <input type="submit" />',
                [],
            ],
            [
                'turns an image input into x and y fields',
                '<input type="image" name="bar" />',
                ['bar.x' => ['InputFormField', '0'], 'bar.y' => ['InputFormField', '0']],
            ],
            [
                'returns textareas',
                '<textarea name="foo">foo</textarea>
                 <input type="submit" />',
                ['foo' => ['TextareaFormField', 'foo']],
            ],
            [
                'returns inputs',
                '<input type="text" name="foo" value="foo" />
                 <input type="submit" />',
                ['foo' => ['InputFormField', 'foo']],
            ],
            [
                'returns checkboxes',
                '<input type="checkbox" name="foo" value="foo" checked="checked" />
                 <input type="submit" />',
                ['foo' => ['ChoiceFormField', 'foo']],
            ],
            [
                'returns not-checked checkboxes',
                '<input type="checkbox" name="foo" value="foo" />
                 <input type="submit" />',
                ['foo' => ['ChoiceFormField', false]],
            ],
            [
                'returns radio buttons',
                '<input type="radio" name="foo" value="foo" />
                 <input type="radio" name="foo" value="bar" checked="bar" />
                 <input type="submit" />',
                ['foo' => ['ChoiceFormField', 'bar']],
            ],
            [
                'returns file inputs',
                '<input type="file" name="foo" />
                 <input type="submit" />',
                ['foo' => ['FileFormField', ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]]],
            ],
        ];
    }

    public function testGetFormNode()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<html><form><input type="submit" /></form></html>');

        $form = new Form($dom->getElementsByTagName('input')->item(0), 'http://example.com');

        $this->assertSame($dom->getElementsByTagName('form')->item(0), $form->getFormNode(), '->getFormNode() returns the form node associated with this form');
    }

    public function testGetFormNodeFromNamedForm()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<html><form name="my_form"><input type="submit" /></form></html>');

        $form = new Form($dom->getElementsByTagName('form')->item(0), 'http://example.com');

        $this->assertSame($dom->getElementsByTagName('form')->item(0), $form->getFormNode(), '->getFormNode() returns the form node associated with this form');
    }

    #[TestWith(['<form><input type="submit"></form>', null, 'GET'])]
    #[TestWith(['<form method="post"><input type="submit"></form>', null, 'POST'])]
    #[TestWith(['<form method="post"><input type="button"></form>', null, 'POST'])]
    #[TestWith(['<form method="get"><input type="submit" formmethod="post"></form>', null, 'POST'])]
    #[TestWith(['<form method="post"><button formmethod="get">Search</button></form>', null, 'GET'])]
    #[TestWith(['<form method="post"><input type="submit"></form>', 'put', 'PUT'])]
    #[TestWith(['<form method="post"><input type="submit"></form>', 'delete', 'DELETE'])]
    #[TestWith(['<form method="post"><button formmethod="get">Save</button></form>', 'patch', 'PATCH'])]
    public function testGetMethod(string $html, ?string $method, string $expected)
    {
        $this->assertSame($expected, $this->createForm($html, $method)->getMethod());
    }

    public function testGetName()
    {
        $form = $this->createForm('<form name="foo"><input type="submit" /></form>');
        $this->assertSame('foo', $form->getName());
    }

    public function testGetNameOnFormWithoutName()
    {
        $form = $this->createForm('<form><input type="submit" /></form>');
        $this->assertSame('', $form->getName());
    }

    public function testGetSetValue()
    {
        $form = $this->createForm('<form><input type="text" name="foo" value="foo" /><input type="submit" /></form>');

        $this->assertEquals('foo', $form['foo']->getValue(), '->offsetGet() returns the value of a form field');

        $form['foo'] = 'bar';

        $this->assertEquals('bar', $form['foo']->getValue(), '->offsetSet() changes the value of a form field');

        try {
            $form['foobar'] = 'bar';
            $this->fail('->offsetSet() throws an \InvalidArgumentException exception if the field does not exist');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->offsetSet() throws an \InvalidArgumentException exception if the field does not exist');
        }

        try {
            $form['foobar'];
            $this->fail('->offsetSet() throws an \InvalidArgumentException exception if the field does not exist');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->offsetSet() throws an \InvalidArgumentException exception if the field does not exist');
        }
    }

    public function testDisableValidation()
    {
        $form = $this->createForm('<form>
            <select name="foo[bar]">
                <option value="bar">bar</option>
            </select>
            <select name="foo[baz]">
                <option value="foo">foo</option>
            </select>
            <input type="submit" />
        </form>');

        $form->disableValidation();

        $form['foo[bar]']->select('foo');
        $form['foo[baz]']->select('bar');
        $this->assertEquals('foo', $form['foo[bar]']->getValue(), '->disableValidation() disables validation of all ChoiceFormField.');
        $this->assertEquals('bar', $form['foo[baz]']->getValue(), '->disableValidation() disables validation of all ChoiceFormField.');
    }

    public function testOffsetUnset()
    {
        $form = $this->createForm('<form><input type="text" name="foo" value="foo" /><input type="submit" /></form>');
        unset($form['foo']);
        $this->assertArrayNotHasKey('foo', $form, '->offsetUnset() removes a field');
    }

    public function testOffsetUnsetPreservesRemainingFieldIndices()
    {
        $form = $this->createForm('<form>
            <input name="tags[]" value="first" />
            <input name="tags[]" value="second" />
            <input type="submit" />
        </form>');

        unset($form['tags[0]']);

        $this->assertArrayNotHasKey('tags[0]', $form);
        $this->assertSame(['tags[1]' => 'second'], $form->getValues());
    }

    public function testOffsetExists()
    {
        $form = $this->createForm('<form><input type="text" name="foo" value="foo" /><input type="submit" /></form>');

        $this->assertArrayHasKey('foo', $form, '->offsetExists() return true if the field exists');
        $this->assertArrayNotHasKey('bar', $form, '->offsetExists() return false if the field does not exist');
    }

    public function testGetValues()
    {
        $form = $this->createForm('<form><input type="text" name="foo[bar]" value="foo" /><input type="text" name="bar" value="bar" /><select multiple="multiple" name="baz[]"></select><input type="submit" /></form>');
        $this->assertEquals(['foo[bar]' => 'foo', 'bar' => 'bar', 'baz' => []], $form->getValues(), '->getValues() returns all form field values');

        $form = $this->createForm('<form><input type="checkbox" name="foo" value="foo" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['bar' => 'bar'], $form->getValues(), '->getValues() does not include not-checked checkboxes');

        $form = $this->createForm('<form><input type="file" name="foo" value="foo" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['bar' => 'bar'], $form->getValues(), '->getValues() does not include file input fields');

        $form = $this->createForm('<form><input type="text" name="foo" value="foo" disabled="disabled" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['bar' => 'bar'], $form->getValues(), '->getValues() does not include disabled fields');

        $form = $this->createForm('<form><fieldset disabled><input type="text" name="foo" value="foo" /><input type="checkbox" name="baz" checked /><input type="radio" name="qux" value="qux" checked /><select name="quux"><option>quux</option></select><textarea name="corge">corge</textarea></fieldset><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['bar' => 'bar'], $form->getValues(), '->getValues() does not include fields inside a disabled fieldset');

        $form = $this->createForm('<form><fieldset disabled><input type="radio" name="foo" /></fieldset><input type="radio" name="foo" checked /><input type="submit" /></form>');
        $this->assertEquals(['foo' => 'on'], $form->getValues(), '->getValues() includes a checked radio even if a radio with the same value is inside a disabled fieldset');

        $form = $this->createForm('<form><fieldset disabled><input type="radio" name="foo" value="foo" /></fieldset><input type="radio" name="foo" value="foo" /><input type="submit" /></form>');
        $form['foo']->select('foo');
        $this->assertEquals(['foo' => 'foo'], $form->getValues(), '->select() checks the enabled radio when a disabled one has the same value');

        $form = $this->createForm('<form><fieldset disabled><legend><input type="text" name="foo" value="foo" /></legend><legend><input type="text" name="baz" value="baz" /></legend></fieldset><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['foo' => 'foo', 'bar' => 'bar'], $form->getValues(), '->getValues() includes fields inside the first legend of a disabled fieldset');

        $form = $this->createForm('<form><template><input type="text" name="foo" value="foo" /></template><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['bar' => 'bar'], $form->getValues(), '->getValues() does not include template fields');
        $this->assertFalse($form->has('foo'));

        $form = $this->createForm('<turbo-stream><template><form><input type="text" name="foo[bar]" value="foo" /><input type="text" name="bar" value="bar" /><select multiple="multiple" name="baz[]"></select><input type="submit" /></form></template></turbo-stream>');
        $this->assertEquals(['foo[bar]' => 'foo', 'bar' => 'bar', 'baz' => []], $form->getValues(), '->getValues() returns all form field values from template field inside a turbo-stream');
    }

    public function testSelectDefaultSkipsDisabledOptions()
    {
        $form = $this->createForm('<form><select name="choice"><option disabled>foo</option><option>bar</option></select><input type="submit" /></form>');
        $this->assertSame(['choice' => 'bar'], $form->getValues());

        $form = $this->createForm('<form><select name="choice"><optgroup disabled><option>foo</option></optgroup><optgroup><option>bar</option></optgroup></select><input type="submit" /></form>');
        $this->assertSame(['choice' => 'bar'], $form->getValues());
    }

    public function testSelectDefaultPreservesExplicitSelection()
    {
        $form = $this->createForm('<form><select name="choice"><option selected disabled>foo</option><option>bar</option></select><input type="submit" /></form>');
        $this->assertSame([], $form->getValues());

        $form = $this->createForm('<form><select name="choice"><optgroup disabled><option selected>foo</option></optgroup><option>bar</option></select><input type="submit" /></form>');
        $this->assertSame([], $form->getValues());

        $form['choice']->select('bar');
        $this->assertSame(['choice' => 'bar'], $form->getValues());
        $form['choice']->select('foo');
        $this->assertSame([], $form->getValues());
    }

    public function testSelectDefaultWithAllOptionsDisabled()
    {
        $form = $this->createForm('<form><select name="choice"><option disabled>foo</option><optgroup disabled><option>bar</option></optgroup></select><input type="submit" /></form>');
        $this->assertSame([], $form->getValues());
    }

    public function testSelectWithSizeDoesNotChooseEnabledDefault()
    {
        $form = $this->createForm('<form><select name="choice" size="2"><option disabled>foo</option><option>bar</option></select><input type="submit" /></form>');
        $this->assertSame([], $form->getValues());
    }

    public function testRadioPrefersExactNumericStringValue()
    {
        $form = $this->createForm('<form><input type="radio" name="code" value="01" /><input type="radio" name="code" value="1" disabled /><input type="submit" /></form>');
        $form['code']->select('1');

        $this->assertSame([], $form->getValues());
    }

    public function testSelectRadioPreservesNumericValueValidation()
    {
        foreach ([['01', '1'], ['01', 1], ['01', true], ['00', 0], ['00', '0']] as [$option, $value]) {
            $form = $this->createForm('<form><input type="radio" name="r" value="'.$option.'" checked disabled /><input type="submit" /></form>');
            $form['r']->setValue($value);

            $this->assertSame((string) $value, $form['r']->getValue());
            $this->assertSame([], $form->getValues());
        }
    }

    public function testListboxWithoutSelectedOptionHasNoValue()
    {
        $form = $this->createForm('<form><select name="choice" size="2"><option>foo</option><option>bar</option></select><input type="submit" /></form>');
        $this->assertNull($form['choice']->getValue());
        $this->assertFalse($form['choice']->hasValue());
        $this->assertSame([], $form->getValues());

        $form['choice']->select('foo');
        $this->assertSame(['choice' => 'foo'], $form->getValues());

        $form = $this->createForm('<form><select name="choice" size="2"><option>foo</option><option selected>bar</option></select><input type="submit" /></form>');
        $this->assertSame(['choice' => 'bar'], $form->getValues());

        $form = $this->createForm('<form><select name="choice" size="2"><option selected value="">foo</option><option>bar</option></select><input type="submit" /></form>');
        $this->assertSame(['choice' => ''], $form->getValues());
    }

    public function testSelectPrefersExactNumericStringValue()
    {
        $form = $this->createForm('<form><select name="code"><option disabled value="01">A</option><option value="1">B</option></select><input type="submit" /></form>');
        $form['code']->select('1');

        $this->assertSame(['code' => '1'], $form->getValues());
    }

    public function testMultipleSelectPrefersExactNumericStringValue()
    {
        $form = $this->createForm('<form><select name="code" multiple><option disabled value="01">A</option><option value="1">B</option></select><input type="submit" /></form>');
        $form['code']->select(['1']);

        $this->assertSame(['code' => ['1']], $form->getValues());
    }

    public function testDisabledOptionsWithDuplicateValues()
    {
        $form = $this->createForm('<form><select name="choice"><option disabled>foo</option><option selected>foo</option></select><input type="submit" /></form>');
        $this->assertSame('foo', $form['choice']->getValue());
        $this->assertFalse($form['choice']->isDisabled());
        $this->assertSame(['choice' => 'foo'], $form->getValues());

        $form['choice']->select('foo');
        $this->assertSame('foo', $form['choice']->getValue());
        $this->assertTrue($form['choice']->isDisabled());
        $this->assertSame([], $form->getValues());

        $form = $this->createForm('<form><select name="choice"><option>foo</option><option disabled>foo</option></select><input type="submit" /></form>');
        $this->assertSame(['choice' => 'foo'], $form->getValues());
        $form['choice']->select('foo');
        $this->assertSame(['choice' => 'foo'], $form->getValues());

        $form = $this->createForm('<form><select name="choice"><option>foo</option><option selected disabled>foo</option></select><input type="submit" /></form>');
        $this->assertSame([], $form->getValues());
        $form['choice']->select('foo');
        $this->assertSame(['choice' => 'foo'], $form->getValues());
    }

    public function testMultipleSelectPreservesNestedListIndices()
    {
        $form = $this->createForm('<form>
            <select name="teams[][roles][]" multiple><option selected>admin</option></select>
            <select name="teams[][roles][]" multiple><option selected>user</option></select>
            <input type="submit" />
        </form>');

        $this->assertSame(['teams' => [['roles' => ['admin']], ['roles' => ['user']]]], $form->getPhpValues());
    }

    public function testMultipleSelectSkipsSelectedDisabledOptions()
    {
        $form = $this->createForm('<form><select name="choice[]" multiple><option selected disabled>foo</option><optgroup disabled><option selected>bar</option></optgroup><option selected>baz</option><option>qux</option></select><input type="submit" /></form>');
        $this->assertSame(['foo', 'bar', 'baz'], $form['choice']->getValue());
        $this->assertFalse($form['choice']->isDisabled());
        $this->assertSame(['choice' => ['baz']], $form->getValues());
        $this->assertSame(['choice' => ['baz']], $form->getPhpValues());
        $this->assertSame('http://example.com/?choice%5B0%5D=baz', $form->getUri());

        $form['choice']->select(['foo', 'qux']);
        $this->assertSame(['foo', 'qux'], $form['choice']->getValue());
        $this->assertSame(['choice' => ['qux']], $form->getPhpValues());

        $form['choice']->setValue('bar');
        $this->assertSame(['bar'], $form['choice']->getValue());
        $this->assertSame([], $form->getPhpValues());

        $form->setValues(['choice' => ['qux', 'foo', 'baz']]);
        $this->assertSame(['choice' => ['qux', 'baz']], $form->getPhpValues());

        $form->disableValidation();
        $form['choice']->select(['foo', 'unknown', 'baz']);
        $this->assertSame(['foo', 'unknown', 'baz'], $form['choice']->getValue());
        $this->assertSame(['choice' => ['unknown', 'baz']], $form->getPhpValues());
    }

    public function testMultipleSelectDisabledOptionsWithDuplicateValues()
    {
        $form = $this->createForm('<form><select name="choice[]" multiple><option selected disabled>foo</option><option selected>foo</option></select><input type="submit" /></form>');
        $this->assertSame(['foo', 'foo'], $form['choice']->getValue());
        $this->assertSame(['choice' => ['foo']], $form->getValues());

        $form['choice']->select(['foo']);
        $this->assertSame([], $form->getPhpValues());
        $form['choice']->select(['foo', 'foo']);
        $this->assertSame(['choice' => ['foo']], $form->getPhpValues());

        $form = $this->createForm('<form><select name="choice[]" multiple><option>foo</option><option selected disabled>foo</option></select><input type="submit" /></form>');
        $this->assertSame(['foo'], $form['choice']->getValue());
        $this->assertSame([], $form->getPhpValues());

        $form['choice']->select(['foo']);
        $this->assertSame(['choice' => ['foo']], $form->getPhpValues());
    }

    public function testMultipleSelectSkipsAddedDisabledOption()
    {
        $form = $this->createForm('<form><select name="choice[]" multiple><option selected>foo</option></select><input type="submit" /></form>');
        $option = $form->getFormNode()->ownerDocument->createElement('option', 'bar');
        $option->setAttribute('selected', 'selected');
        $option->setAttribute('disabled', 'disabled');
        $form['choice']->addChoice($option);

        $this->assertSame(['foo', 'bar'], $form['choice']->getValue());
        $this->assertSame(['choice' => ['foo']], $form->getValues());
    }

    public function testSetValues()
    {
        $form = $this->createForm('<form><input type="checkbox" name="foo" value="foo" checked="checked" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $form->setValues(['foo' => false, 'bar' => 'foo']);
        $this->assertEquals(['bar' => 'foo'], $form->getValues(), '->setValues() sets the values of fields');
    }

    public function testZeroAsFieldName()
    {
        $form = $this->createForm('<form><input type="text" name="0[a]" value="foo" /><input type="text" name="1" value="bar" /><input type="submit" /></form>');
        $this->assertSame(['0[a]' => 'foo', 1 => 'bar'], $form->getValues());
        $this->assertSame([0 => ['a' => 'foo'], 1 => 'bar'], $form->getPhpValues());

        $form->setValues([0 => ['a' => 'baz']]);
        $this->assertSame('baz', $form['0[a]']->getValue());

        $form = $this->createForm('<form><input type="text" name="0" value="foo" /><input type="submit" /></form>');
        $this->assertSame([0 => 'foo'], $form->getValues());

        $form = $this->createForm('<form><input type="text" name="foo" value="foo" /><input type="submit" name="0" value="bar" /></form>');
        $this->assertSame([0 => 'bar', 'foo' => 'foo'], $form->getValues());
    }

    public function testMultiselectSetValues()
    {
        $form = $this->createForm('<form><select multiple="multiple" name="multi"><option value="foo">foo</option><option value="bar">bar</option></select><input type="submit" /></form>');
        $form->setValues(['multi' => ['foo', 'bar']]);
        $this->assertEquals(['multi' => ['foo', 'bar']], $form->getValues(), '->setValue() sets the values of select');
    }

    public function testGetPhpValues()
    {
        $form = $this->createForm('<form><input type="text" name="foo[bar]" value="foo" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['foo' => ['bar' => 'foo'], 'bar' => 'bar'], $form->getPhpValues(), '->getPhpValues() converts keys with [] to arrays');

        $form = $this->createForm('<form><input type="text" name="fo.o[ba.r]" value="foo" /><input type="text" name="ba r" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['fo.o' => ['ba.r' => 'foo'], 'ba r' => 'bar'], $form->getPhpValues(), '->getPhpValues() preserves periods and spaces in names');

        $form = $this->createForm('<form><input type="text" name="fo.o[ba.r][]" value="foo" /><input type="text" name="fo.o[ba.r][ba.z]" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['fo.o' => ['ba.r' => ['foo', 'ba.z' => 'bar']]], $form->getPhpValues(), '->getPhpValues() preserves periods and spaces in names recursively');

        $form = $this->createForm('<form><input type="text" name=" foo" value="foo" /><input type="text" name="  ba.r[ba z]" value="bar" /><input type="text" name="[baz]" value="baz" /><input type="text" name=" [qux]" value="qux" /><input type="submit" /></form>');
        $this->assertSame([' foo' => 'foo', '  ba.r' => ['ba z' => 'bar'], '[baz]' => 'baz', ' [qux]' => 'qux'], $form->getPhpValues(), '->getPhpValues() preserves leading spaces and brackets in names');

        $form = $this->createForm('<form><input type="text" name="foo[bar]" value="foo" /><input type="text" name="bar" value="bar" /><select multiple="multiple" name="baz[]"></select><input type="submit" /></form>');
        $this->assertEquals(['foo' => ['bar' => 'foo'], 'bar' => 'bar'], $form->getPhpValues(), "->getPhpValues() doesn't return empty values");
    }

    public function testGetPhpValuesPreservesFlatStringFields()
    {
        $form = $this->createForm('<form><input name="item.code" value="0" /><input name="display name" value="A+B &amp; C" /><input name="empty" /><input type="submit" /></form>');

        $this->assertSame(['item.code' => '0', 'display name' => 'A+B & C', 'empty' => ''], $form->getPhpValues());
    }

    public function testGetPhpValuesExpandsNestedFieldsAfterFlatFields()
    {
        $form = $this->createForm('<form><input name="first" value="a" /><input name="second" value="b" /><input name="items[2]" value="c" /><input name="last" value="d" /><input type="submit" /></form>');

        $this->assertSame(['first' => 'a', 'second' => 'b', 'items' => [2 => 'c'], 'last' => 'd'], $form->getPhpValues());
    }

    public function testGetFiles()
    {
        $form = $this->createForm('<form><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals([], $form->getFiles(), '->getFiles() returns an empty array if method is get');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['foo[bar]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getFiles(), '->getFiles() only returns file fields for POST');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>', 'put');
        $this->assertEquals(['foo[bar]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getFiles(), '->getFiles() only returns file fields for PUT');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>', 'delete');
        $this->assertEquals(['foo[bar]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getFiles(), '->getFiles() only returns file fields for DELETE');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>', 'patch');
        $this->assertEquals(['foo[bar]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getFiles(), '->getFiles() only returns file fields for PATCH');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" disabled="disabled" /><input type="submit" /></form>');
        $this->assertEquals([], $form->getFiles(), '->getFiles() does not include disabled file fields');

        $form = $this->createForm('<form method="post"><template><input type="file" name="foo"/></template><input type="text" name="bar" value="bar"/><input type="submit"/></form>');
        $this->assertEquals([], $form->getFiles(), '->getFiles() does not include template file fields');
        $this->assertFalse($form->has('foo'));

        $form = $this->createForm('<turbo-stream><template><form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form></template></turbo-stream>');
        $this->assertEquals(['foo[bar]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getFiles(), '->getFiles() return files fields from template inside turbo-stream');
    }

    public function testGetPhpFiles()
    {
        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['foo' => ['bar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]]], $form->getPhpFiles(), '->getPhpFiles() converts keys with [] to arrays');

        $form = $this->createForm('<form method="post"><input type="file" name="f.o o[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['f.o o' => ['bar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]]], $form->getPhpFiles(), '->getPhpFiles() preserves periods and spaces in names');

        $form = $this->createForm('<form method="post"><input type="file" name="f.o o[bar][ba.z]" /><input type="file" name="f.o o[bar][]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $this->assertEquals(['f.o o' => ['bar' => ['ba.z' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0], ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]]]], $form->getPhpFiles(), '->getPhpFiles() preserves periods and spaces in names recursively');

        $form = $this->createForm('<form method="post"><input type="file" name=" foo[bar]" /><input type="file" name="[baz]" /><input type="submit" /></form>');
        $this->assertSame([' foo' => ['bar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], '[baz]' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]], $form->getPhpFiles(), '->getPhpFiles() preserves leading spaces and brackets in names');

        $form = $this->createForm('<form method="post"><input type="file" name="foo[bar]" /><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $files = $form->getPhpFiles();

        $this->assertSame(0, $files['foo']['bar']['size'], '->getPhpFiles() converts size to int');
        $this->assertSame(4, $files['foo']['bar']['error'], '->getPhpFiles() converts error to int');

        $form = $this->createForm('<form method="post"><input type="file" name="size[error]" /><input type="text" name="error" value="error" /><input type="submit" /></form>');
        $this->assertEquals(['size' => ['error' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]]], $form->getPhpFiles(), '->getPhpFiles() int conversion does not collide with file names');
    }

    public function testMultipleFileInputSendsEachUploadedFile()
    {
        $form = $this->createForm('<form method="post"><input type="file" name="album[photos][]" multiple><input type="file" name="album[cover]"><input type="submit"></form>');

        $form['album[photos][0]']->upload(__DIR__.'/Fixtures/no-extension');
        $form['album[photos][1]']->upload(__FILE__);

        $files = $form->getPhpFiles()['album'];
        $this->assertSame(['no-extension', 'FormTest.php'], array_column($files['photos'], 'name'));
        $this->assertSame([filesize(__DIR__.'/Fixtures/no-extension'), filesize(__FILE__)], array_column($files['photos'], 'size'));
        $this->assertSame('', $files['cover']['name']);
    }

    public function testSetValuesUploadsEachFileOfMultipleFileInput()
    {
        $form = $this->createForm('<form method="post"><input type="file" name="photos[]" multiple><input type="submit"></form>');

        $form->setValues(['photos' => [__FILE__, __DIR__.'/Fixtures/no-extension', __FILE__]]);

        $this->assertSame(['FormTest.php', 'no-extension', 'FormTest.php'], array_column($form->getPhpFiles()['photos'], 'name'));
    }

    #[TestWith(['<input type="file" name="photos[]">', 'photos[1]', '1'])]
    #[TestWith(['<input type="file" name="photos[]" multiple>', 'photos[2]', '2'])]
    #[TestWith(['<input type="file" name="photos[]" multiple>', 'photos[main]', 'main'])]
    #[TestWith(['<input type="file" name="photos[0]" multiple>', 'photos[1]', '1'])]
    #[TestWith(['<input type="file" name="photos[main]" multiple>', 'photos[1]', '1'])]
    #[TestWith(['<input type="file" name="photos" multiple>', 'photos[0]', '0'])]
    #[TestWith(['<input type="email" name="photos[]" multiple>', 'photos[1]', '1'])]
    public function testFilesThatTheInputDoesNotSendAreUnreachable(string $input, string $name, string $path)
    {
        $form = $this->createForm('<form method="post">'.$input.'<input type="submit"></form>');

        $this->assertFalse($form->has($name));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Unreachable field "%s".', $path));

        $form->get($name);
    }

    #[DataProvider('provideGetUriValues')]
    public function testGetUri($message, $form, $values, $uri, $method = null)
    {
        $form = $this->createForm($form, $method);
        $form->setValues($values);

        $this->assertEquals('http://example.com'.$uri, $form->getUri(), '->getUri() '.$message);
    }

    public function testGetBaseUri()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<form method="post" action="foo.php"><input type="text" name="bar" value="bar" /><input type="submit" /></form>');

        $nodes = $dom->getElementsByTagName('input');
        $form = new Form($nodes->item($nodes->length - 1), 'http://www.foo.com/');
        $this->assertEquals('http://www.foo.com/foo.php', $form->getUri());
    }

    public function testGetUriWithAnchor()
    {
        $form = $this->createForm('<form action="#foo"><input type="submit" /></form>', null, 'http://example.com/id/123');

        $this->assertEquals('http://example.com/id/123#foo', $form->getUri());
    }

    public function testGetUriActionAbsolute()
    {
        $formHtml = '<form id="login_form" action="https://login.foo.com/login.php?login_attempt=1" method="POST"><input type="text" name="foo" value="foo" /><input type="submit" /></form>';

        $form = $this->createForm($formHtml);
        $this->assertEquals('https://login.foo.com/login.php?login_attempt=1', $form->getUri(), '->getUri() returns absolute URIs set in the action form');

        $form = $this->createForm($formHtml, null, 'https://login.foo.com');
        $this->assertEquals('https://login.foo.com/login.php?login_attempt=1', $form->getUri(), '->getUri() returns absolute URIs set in the action form');

        $form = $this->createForm($formHtml, null, 'https://login.foo.com/bar/');
        $this->assertEquals('https://login.foo.com/login.php?login_attempt=1', $form->getUri(), '->getUri() returns absolute URIs set in the action form');

        // The action URI haven't the same domain Host have an another domain as Host
        $form = $this->createForm($formHtml, null, 'https://www.foo.com');
        $this->assertEquals('https://login.foo.com/login.php?login_attempt=1', $form->getUri(), '->getUri() returns absolute URIs set in the action form');

        $form = $this->createForm($formHtml, null, 'https://www.foo.com/bar/');
        $this->assertEquals('https://login.foo.com/login.php?login_attempt=1', $form->getUri(), '->getUri() returns absolute URIs set in the action form');
    }

    public function testGetUriAbsolute()
    {
        $form = $this->createForm('<form action="foo"><input type="submit" /></form>', null, 'http://localhost/foo/');
        $this->assertEquals('http://localhost/foo/foo', $form->getUri(), '->getUri() returns absolute URIs');

        $form = $this->createForm('<form action="/foo"><input type="submit" /></form>', null, 'http://localhost/foo/');
        $this->assertEquals('http://localhost/foo', $form->getUri(), '->getUri() returns absolute URIs');
    }

    public function testGetUriWithOnlyQueryString()
    {
        $form = $this->createForm('<form action="?get=param"><input type="submit" /></form>', null, 'http://localhost/foo/bar');
        $this->assertEquals('http://localhost/foo/bar?get=param', $form->getUri(), '->getUri() returns absolute URIs only if the host has been defined in the constructor');
    }

    public function testGetUriWithoutAction()
    {
        $form = $this->createForm('<form><input type="submit" /></form>', null, 'http://localhost/foo/bar');
        $this->assertEquals('http://localhost/foo/bar', $form->getUri(), '->getUri() returns path if no action defined');
    }

    public function testGetUriWithActionOverride()
    {
        $form = $this->createForm('<form action="/foo"><button type="submit" formaction="/bar" /></form>', null, 'http://localhost/foo/');
        $this->assertEquals('http://localhost/bar', $form->getUri(), '->getUri() returns absolute URIs');
    }

    #[TestWith(['<form><button formaction="preview">Preview</button></form>', 'https://example.com/shop/preview'])]
    #[TestWith(['<form action="save"><button formaction="">Preview</button></form>', 'https://example.com/account/edit'])]
    #[TestWith(['<form action="save"><button formaction="0">Preview</button></form>', 'https://example.com/shop/0'])]
    public function testGetUriWithActionOverrideAndBaseHref(string $html, string $expectedUri)
    {
        $crawler = new Crawler('<base href="/shop/">'.$html, 'https://example.com/account/edit');

        $this->assertSame($expectedUri, $crawler->selectButton('Preview')->form()->getUri());
    }

    public static function provideGetUriValues()
    {
        return [
            [
                'returns the URI of the form',
                '<form action="/foo"><input type="submit" /></form>',
                [],
                '/foo',
            ],
            [
                'appends the form values if the method is get',
                '<form action="/foo"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo?foo=foo',
            ],
            [
                'preserves numeric field names and query keys',
                '<form action="/foo?7=bar&amp;42=red"><input name="42" value="blue" /><input type="submit" /></form>',
                [],
                '/foo?7=bar&42=blue',
            ],
            [
                'appends the form values and merges the submitted values',
                '<form action="/foo"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                ['foo' => 'bar'],
                '/foo?foo=bar',
            ],
            [
                'does not append values if the method is post',
                '<form action="/foo" method="post"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo',
            ],
            [
                'does not append values if the method is patch',
                '<form action="/foo" method="post"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo',
                'PUT',
            ],
            [
                'does not append values if the method is delete',
                '<form action="/foo" method="post"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo',
                'DELETE',
            ],
            [
                'does not append values if the method is put',
                '<form action="/foo" method="post"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo',
                'PATCH',
            ],
            [
                'appends the form values to an existing query string',
                '<form action="/foo?bar=bar"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo?bar=bar&foo=foo',
            ],
            [
                'inserts the form values before the fragment',
                '<form action="/foo#section?details"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo?foo=foo#section?details',
            ],
            [
                'preserves the fragment when merging the form values with an existing query',
                '<form action="/foo?bar=bar#section"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/foo?bar=bar&foo=foo#section',
            ],
            [
                'replaces query values with the form values',
                '<form action="/foo?bar=bar"><input type="text" name="bar" value="foo" /><input type="submit" /></form>',
                [],
                '/foo?bar=foo',
            ],
            [
                'returns an empty URI if the action is empty',
                '<form><input type="submit" /></form>',
                [],
                '/',
            ],
            [
                'appends the form values even if the action is empty',
                '<form><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/?foo=foo',
            ],
            [
                'chooses the path if the action attribute value is a sharp (#)',
                '<form action="#" method="post"><input type="text" name="foo" value="foo" /><input type="submit" /></form>',
                [],
                '/#',
            ],
        ];
    }

    public function testHas()
    {
        $form = $this->createForm('<form method="post"><input type="text" name="bar" value="bar" /><input type="submit" /></form>');

        $this->assertFalse($form->has('foo'), '->has() returns false if a field is not in the form');
        $this->assertTrue($form->has('bar'), '->has() returns true if a field is in the form');
    }

    public function testRemoveMissingChildOfSimpleField()
    {
        $form = $this->createForm('<form><input name="user" value="Alice" /><input type="submit" /></form>');
        $form->remove('user[email]');

        $this->assertSame(['user' => 'Alice'], $form->getValues());
    }

    public function testRemove()
    {
        $form = $this->createForm('<form method="post"><input type="text" name="bar" value="bar" /><input type="submit" /></form>');
        $form->remove('bar');
        $this->assertFalse($form->has('bar'), '->remove() removes a field');
    }

    public function testRemovePreservesSiblingFields()
    {
        $form = $this->createForm('<form>
            <input name="user[name]" value="Alice" />
            <input name="user[email]" value="alice@example.com" />
            <input type="submit" />
        </form>');

        $form->remove('user[email]');

        $this->assertFalse($form->has('user[email]'));
        $this->assertSame(['user[name]' => 'Alice'], $form->getValues());
    }

    public function testRemoveCompoundFieldRemovesItsChildren()
    {
        $form = $this->createForm('<form>
            <input name="user[name]" value="Alice" />
            <input name="user[address][city]" value="Paris" />
            <input name="title" value="Profile" />
            <input type="submit" />
        </form>');

        $form->remove('user');

        $this->assertFalse($form->has('user'));
        $this->assertSame(['title' => 'Profile'], $form->getValues());
    }

    public function testRemoveDoesNotCreateMissingParentFields()
    {
        $form = $this->createForm('<form><input name="user[name]" value="Alice" /><input type="submit" /></form>');

        $form->remove('user[address][city]');

        $this->assertFalse($form->has('user[address]'));
        $this->assertSame(['user[name]' => 'Alice'], $form->getValues());
    }

    public function testGet()
    {
        $form = $this->createForm('<form method="post"><input type="text" name="bar" value="bar" /><input type="submit" /></form>');

        $this->assertInstanceOf(InputFormField::class, $form->get('bar'), '->get() returns the field object associated with the given name');

        try {
            $form->get('foo');
            $this->fail('->get() throws an \InvalidArgumentException if the field does not exist');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->get() throws an \InvalidArgumentException if the field does not exist');
        }
    }

    #[TestWith(['root[0]', '0'])]
    #[TestWith(['root[]', ''])]
    #[TestWith(['root[child][missing]', 'missing'])]
    #[TestWith(['missing', 'missing'])]
    public function testGetReportsUnreachablePath(string $name, string $path)
    {
        $form = $this->createForm('<form><input name="root[child]" value="value" /><input type="submit" /></form>');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Unreachable field "%s".', $path));

        $form->get($name);
    }

    public function testAll()
    {
        $form = $this->createForm('<form method="post"><input type="text" name="bar" value="bar" /><input type="submit" /></form>');

        $fields = $form->all();
        $this->assertCount(1, $fields, '->all() return an array of form field objects');
        $this->assertInstanceOf(InputFormField::class, $fields['bar'], '->all() return an array of form field objects');
    }

    public function testSubmitWithoutAFormButton()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <html>
                <form>
                    <input type="foo" />
                </form>
            </html>
        ');

        $nodes = $dom->getElementsByTagName('form');
        $form = new Form($nodes->item(0), 'http://example.com');
        $this->assertSame($nodes->item(0), $form->getFormNode(), '->getFormNode() returns the form node associated with this form');
    }

    public function testTypeAttributeIsCaseInsensitive()
    {
        $form = $this->createForm('<form method="post"><input type="IMAGE" name="example" /></form>');
        $this->assertTrue($form->has('example.x'), '->has() returns true if the image input was correctly turned into an x and a y fields');
        $this->assertTrue($form->has('example.y'), '->has() returns true if the image input was correctly turned into an x and a y fields');
    }

    public function testFormFieldRegistryAcceptAnyNames()
    {
        $field = $this->getFormFieldMock('[t:dbt%3adate;]data_daterange_enddate_value');

        $registry = new FormFieldRegistry();
        $registry->add($field);
        $this->assertEquals($field, $registry->get('[t:dbt%3adate;]data_daterange_enddate_value'));
        $registry->set('[t:dbt%3adate;]data_daterange_enddate_value', null);

        $form = $this->createForm('<form><input type="text" name="[t:dbt%3adate;]data_daterange_enddate_value" value="bar" /><input type="submit" /></form>');
        $form['[t:dbt%3adate;]data_daterange_enddate_value'] = 'bar';

        $registry->remove('[t:dbt%3adate;]data_daterange_enddate_value');
    }

    #[TestWith(['foo[bar]baz', 'foo[bar]'])]
    #[TestWith(['foo[bar].baz[qux]', 'foo[bar]'])]
    #[TestWith(['foo[bar][baz]]', 'foo[bar][baz]'])]
    #[TestWith(['foo[bar][baz', 'foo[bar]'])]
    #[TestWith(['foo[ba[r]baz]', 'foo[ba[r]'])]
    #[TestWith(['foo[]bar', 'foo[0]'])]
    public function testFieldNameIgnoresWhatFollowsTheBracketsLikePhpDoes(string $name, string $expectedName)
    {
        $form = $this->createForm('<form><input type="text" name="'.$name.'" value="qux" /><input type="submit" /></form>');

        parse_str(urlencode($name).'=qux', $expectedValues);

        $this->assertSame([$expectedName => 'qux'], $form->getValues());
        $this->assertSame($expectedValues, $form->getPhpValues());
    }

    public function testFieldNameWithoutClosingBracketIsNotAnArray()
    {
        $form = $this->createForm('<form><input type="text" name="foo[bar" value="baz" /><input type="submit" /></form>');

        $this->assertSame(['foo[bar' => 'baz'], $form->getValues());
        $this->assertSame('http://example.com/?foo%5Bbar=baz', $form->getUri());
    }

    public function testFormFieldRegistryGetThrowAnExceptionWhenTheFieldDoesNotExist()
    {
        $this->expectException(\InvalidArgumentException::class);
        $registry = new FormFieldRegistry();
        $registry->get('foo');
    }

    public function testFormFieldRegistrySetThrowAnExceptionWhenTheFieldDoesNotExist()
    {
        $this->expectException(\InvalidArgumentException::class);
        $registry = new FormFieldRegistry();
        $registry->set('foo', null);
    }

    public function testFormFieldRegistryHasReturnsTrueWhenTheFQNExists()
    {
        $registry = new FormFieldRegistry();
        $registry->add($this->getFormFieldMock('foo[bar]'));

        $this->assertTrue($registry->has('foo'));
        $this->assertTrue($registry->has('foo[bar]'));
        $this->assertFalse($registry->has('bar'));
        $this->assertFalse($registry->has('foo[foo]'));
    }

    public function testFormRegistryFieldsCanBeRemoved()
    {
        $registry = new FormFieldRegistry();
        $registry->add($this->getFormFieldMock('foo'));
        $registry->remove('foo');
        $this->assertFalse($registry->has('foo'));
    }

    public function testFormRegistrySupportsMultivaluedFields()
    {
        $registry = new FormFieldRegistry();
        $registry->add($this->getFormFieldMock('foo[]'));
        $registry->add($this->getFormFieldMock('foo[]'));
        $registry->add($this->getFormFieldMock('bar[5]'));
        $registry->add($this->getFormFieldMock('bar[]'));
        $registry->add($this->getFormFieldMock('bar[baz]'));

        $this->assertEquals(
            ['foo[0]', 'foo[1]', 'bar[5]', 'bar[6]', 'bar[baz]'],
            array_keys($registry->all())
        );
    }

    public function testFormRegistrySetValues()
    {
        $registry = new FormFieldRegistry();
        $registry->add($f2 = $this->getFormFieldMock('foo[2]'));
        $registry->add($f3 = $this->getFormFieldMock('foo[3]'));
        $registry->add($fbb = $this->getFormFieldMock('foo[bar][baz]'));

        $f2
            ->expects($this->exactly(2))
            ->method('setValue')
            ->with(2)
        ;

        $f3
            ->expects($this->exactly(2))
            ->method('setValue')
            ->with(3)
        ;

        $fbb
            ->expects($this->exactly(2))
            ->method('setValue')
            ->with('fbb')
        ;

        $registry->set('foo[2]', 2);
        $registry->set('foo[3]', 3);
        $registry->set('foo[bar][baz]', 'fbb');

        $registry->set('foo', [
            2 => 2,
            3 => 3,
            'bar' => [
                'baz' => 'fbb',
            ],
        ]);
    }

    public function testFormRegistrySetValueOnCompoundField()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set value on a compound field "foo[bar]".');
        $registry = new FormFieldRegistry();
        $registry->add($this->getFormFieldMock('foo[bar][baz]'));

        $registry->set('foo[bar]', 'fbb');
    }

    public function testFormRegistrySetArrayOnNotCompoundField()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unreachable field "0"');
        $registry = new FormFieldRegistry();
        $registry->add($this->getFormFieldMock('bar'));

        $registry->set('bar', ['baz']);
    }

    public function testHasChecksNestedFieldsWithoutChangingTheRegistry()
    {
        $registry = new FormFieldRegistry();
        $registry->add($field = $this->getFormFieldMock('answers[0]'));

        $this->assertTrue($registry->has('answers'));
        $this->assertTrue($registry->has('answers[0]'));
        $this->assertFalse($registry->has('answers[1]'));
        $this->assertFalse($registry->has('answers[0][missing]'));
        $this->assertFalse($registry->has('missing'));
        $this->assertSame(['answers[0]' => $field], $registry->all());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unreachable field "1".');
        $registry->get('answers[1]');
    }

    public function testRadioButtonsWithoutANonEmptyNameAreIgnored()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <form>
                <input type="radio" value="a" checked>
                <input type="radio" name="" value="b" checked>
                <input type="radio" name="0" value="c" checked>
            </form>
        ');
        $form = new Form($dom->getElementsByTagName('form')->item(0), 'http://example.com');

        $this->assertSame([0 => 'c'], $form->getValues());
    }

    public function testNestedRadioGroupsKeepTheirOwnChoices()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <form>
                <input type="radio" name="answers[0]" value="a">
                <input type="radio" name="answers[1]" value="b" checked>
                <input type="radio" name="answers[0]" value="c" checked>
            </form>
        ');
        $form = new Form($dom->getElementsByTagName('form')->item(0), 'http://example.com');

        $this->assertSame(['answers' => ['c', 'b']], $form->getPhpValues());
        $form['answers[0]']->select('a');
        $this->assertSame(['answers' => ['a', 'b']], $form->getPhpValues());
    }

    public function testRadioGroupsRespectOverriddenFieldLookup()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <form>
                <input type="radio" name="answer" value="a">
                <input type="radio" name="alias" value="b" checked>
            </form>
        ');
        $form = new class($dom->getElementsByTagName('form')->item(0), 'http://example.com') extends Form {
            public int $lookups = 0;

            public function has(string $name): bool
            {
                return 'alias' === $name || parent::has($name);
            }

            public function get(string $name): FormField|array
            {
                ++$this->lookups;

                return parent::get('alias' === $name ? 'answer' : $name);
            }
        };

        $this->assertSame(1, $form->lookups);
        $this->assertSame(['answer' => 'b'], $form->getValues());
    }

    public function testUncheckedCheckboxKeepsPrecedingHiddenValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="settings[active]" value="0"><input type="checkbox" name="settings[active]" value="1"><button>Save</button></form>');

        $this->assertSame(['settings' => ['active' => '0']], $form->getPhpValues());
        $form['settings[active]']->tick();
        $this->assertSame(['settings' => ['active' => '1']], $form->getPhpValues());
        $form['settings[active]']->untick();
        $this->assertSame(['settings' => ['active' => '0']], $form->getPhpValues());
    }

    public function testDisabledCheckboxKeepsPrecedingHiddenValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" checked disabled><button>Save</button></form>');

        $this->assertSame(['active' => '0'], $form->getPhpValues());
    }

    public function testEmptyMultipleSelectKeepsPrecedingHiddenValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="tags" value=""><select name="tags[]" multiple><option value="news">News</option></select><button>Save</button></form>');

        $this->assertSame(['tags' => ''], $form->getPhpValues());
    }

    public function testMultipleSelectWithOnlyDisabledSelectionKeepsPrecedingValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="tags" value="default"><select name="tags[]" multiple><option value="news">News</option></select><select name="tags[]" multiple><option value="sports" selected disabled>Sports</option></select><button>Save</button></form>');

        $this->assertSame(['tags' => 'default'], $form->getValues());
    }

    public function testClearedMultipleSelectKeepsPrecedingHiddenValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="tags" value=""><select name="tags[]" multiple><option value="news">News</option></select><button>Save</button></form>');

        $form['tags']->select(['news']);
        $this->assertSame(['tags' => ['news']], $form->getPhpValues());
        $form['tags']->select([]);
        $this->assertSame(['tags' => ''], $form->getPhpValues());
    }

    public function testEmptyMultipleSelectWithoutPrecedingValueKeepsEmptyArray()
    {
        $form = $this->createForm('<form><input type="checkbox" name="tags" value="news"><select name="tags[]" multiple><option value="sports">Sports</option></select><button>Save</button></form>');

        $this->assertSame(['tags' => []], $form->getValues());
    }

    public function testDisabledFieldsKeepPrecedingValue()
    {
        $form = $this->createForm('<form><input type="hidden" name="country" value="fr"><select name="country" disabled><option value="fr">France</option></select><input name="country" value="be" disabled><button>Save</button></form>');

        $this->assertSame(['country' => 'fr'], $form->getPhpValues());
    }

    public function testDifferentFieldTypesWithSameName()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <html>
                <body>
                    <form action="/">
                        <input type="hidden" name="option" value="default">
                        <input type="radio" name="option" value="A">
                        <input type="radio" name="option" value="B">
                        <input type="hidden" name="settings[1]" value="0">
                        <input type="checkbox" name="settings[1]" value="1" id="setting-1">
                        <button>klickme</button>
                    </form>
                </body>
            </html>
        ');
        $form = new Form($dom->getElementsByTagName('form')->item(0), 'http://example.com');

        $this->assertInstanceOf(ChoiceFormField::class, $form->get('option'));
    }

    protected function getFormFieldMock($name, $value = null)
    {
        $field = $this
            ->getMockBuilder(FormField::class)
            ->onlyMethods(['getName', 'getValue', 'setValue', 'initialize'])
            ->disableOriginalConstructor()
            ->getMock()
        ;

        $field
            ->expects($this->atLeastOnce())
            ->method('getName')
            ->willReturn($name)
        ;

        $field
            ->method('getValue')
            ->willReturn($value)
        ;

        return $field;
    }

    protected function createForm($form, $method = null, $currentUri = null)
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html>'.$form.'</html>');

        $xPath = new \DOMXPath($dom);
        $nodes = $xPath->query('//input | //button');

        $currentUri ??= 'http://example.com/';

        return new Form($nodes->item($nodes->length - 1), $currentUri, $method);
    }

    protected function createTestHtml5Form()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
        <html>
            <h1>Hello form</h1>
            <form id="form-1" action="" method="POST">
                <div><input type="checkbox" name="apples[]" value="1" checked /></div>
                <input form="form_2" type="checkbox" name="oranges[]" value="1" checked />
                <div><label></label><input form="form-1" type="hidden" name="form_name" value="form-1" /></div>
                <input form="form-1" type="submit" name="button_1" value="Capture fields" />
                <button form="form_2" type="submit" name="button_2">Submit form_2</button>
            </form>
            <input form="form-1" type="checkbox" name="apples[]" value="2" checked />
            <form id="form_2" action="" method="POST">
                <div><div><input type="checkbox" name="oranges[]" value="2" checked />
                <input type="checkbox" name="oranges[]" value="3" checked /></div></div>
                <input form="form_2" type="hidden" name="form_name" value="form_2" />
                <input form="form-1" type="hidden" name="outer_field" value="success" />
                <button form="form-1" type="submit" name="button_3">Submit from outside the form</button>
                <div>
                    <label for="app_frontend_form_type_contact_form_type_contactType">Message subject</label>
                    <div>
                        <select name="app_frontend_form_type_contact_form_type[contactType]" id="app_frontend_form_type_contact_form_type_contactType"><option selected="selected" value="">Please select subject</option><option id="1">Test type</option></select>
                    </div>
                </div>
                <div>
                    <label for="app_frontend_form_type_contact_form_type_firstName">Firstname</label>
                    <input type="text" name="app_frontend_form_type_contact_form_type[firstName]" value="John" id="app_frontend_form_type_contact_form_type_firstName"/>
                </div>
            </form>
            <button />
        </html>');

        return $dom;
    }

    protected function createTestMultipleForm()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
        <html>
            <h1>Hello form</h1>
            <form action="" method="POST">
                <div><input type="checkbox" name="apples[]" value="1" checked /></div>
                <input type="checkbox" name="oranges[]" value="1" checked />
                <div><label></label><input type="hidden" name="form_name" value="form-1" /></div>
                <input type="submit" name="button_1" value="Capture fields" />
                <button type="submit" name="button_2">Submit form_2</button>
            </form>
            <form action="" method="POST">
                <div><div><input type="checkbox" name="oranges[]" value="2" checked />
                <input type="checkbox" name="oranges[]" value="3" checked /></div></div>
                <input type="hidden" name="form_name" value="form_2" />
                <input type="hidden" name="outer_field" value="success" />
                <button type="submit" name="button_3">Submit from outside the form</button>
            </form>
            <button />
        </html>');

        return $dom;
    }

    public function testGetPhpValuesWithEmptyTextarea()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <html>
                <form>
                    <textarea name="example"></textarea>
                </form>
            </html>'
        );

        $nodes = $dom->getElementsByTagName('form');
        $form = new Form($nodes->item(0), 'http://example.com');
        $this->assertEquals(['example' => ''], $form->getPhpValues());
    }

    public function testFormWithManyNamespacesInScopeInLinearTime()
    {
        $xml = '<html';
        for ($i = 0; $i < 4000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '><form>';
        for ($i = 0; $i < 50; ++$i) {
            $xml .= '<label>Text '.$i.'<input name="text'.$i.'"/></label><select name="choice'.$i.'"><option>a</option><option>b</option></select>';
        }
        $xml .= '</form></html>';

        $start = microtime(true);
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $start = microtime(true);
        $form = new Form($dom->getElementsByTagName('form')->item(0), 'http://example.com');
        $labels = $options = [];
        foreach ($form->all() as $name => $field) {
            $labels[$name] = $field->getLabel()?->textContent;
            if ($field instanceof ChoiceFormField) {
                $options[$name] = $field->availableOptionValues();
            }
        }
        $filteringTime = microtime(true) - $start;

        $this->assertCount(100, $labels);
        $this->assertSame('Text 49', $labels['text49']);
        $this->assertNull($labels['choice49']);
        $this->assertSame(['a', 'b'], $options['choice49']);
        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testGetReturnTypes()
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('
            <html>
                <form>
                    <textarea name="foo[collection][0][bar]">item 0</textarea>
                </form>
            </html>'
        );

        $nodes = $dom->getElementsByTagName('form');
        $form = new Form($nodes->item(0), 'http://example.com');

        // FormField
        $this->assertInstanceOf(TextareaFormField::class, $textareaFormField = $form->get('foo[collection][0][bar]'));

        // Array of FormField
        $this->assertSame([
            'bar' => $textareaFormField,
        ], $form->get('foo[collection][0]'));

        // Array of array of FormField
        $this->assertSame([
            [
                'bar' => $textareaFormField,
            ],
        ], $form->get('foo[collection]'));
    }
}
