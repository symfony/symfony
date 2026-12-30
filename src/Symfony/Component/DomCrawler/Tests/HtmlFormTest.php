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
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\HtmlChoiceFormField;
use Symfony\Component\DomCrawler\Field\HtmlFileFormField;
use Symfony\Component\DomCrawler\Field\HtmlFormField;
use Symfony\Component\DomCrawler\Field\HtmlInputFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\HtmlCrawler;
use Symfony\Component\DomCrawler\HtmlForm;

class HtmlFormTest extends TestCase
{
    private const NO_FILE = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0];

    /**
     * @param \Closure(Form|HtmlForm): mixed $read
     */
    #[DataProvider('provideCommonBehaviors')]
    public function testBehavesLikeForm(string $html, \Closure $read, mixed $expected)
    {
        foreach ([Crawler::class, HtmlCrawler::class] as $class) {
            $crawler = new $class($html, 'http://example.com/dir/page');
            $buttons = $crawler->filter('.submit');

            $this->assertSame($expected, $read((\count($buttons) ? $buttons : $crawler->filter('form'))->form()), $class);
        }
    }

    public static function provideCommonBehaviors(): iterable
    {
        $values = static fn (Form|HtmlForm $form) => $form->getValues();
        $phpValues = static fn (Form|HtmlForm $form) => $form->getPhpValues();
        $names = static fn (Form|HtmlForm $form) => array_keys($form->all());

        yield 'every kind of field' => ['<form method="post"><input name="t" value="v"><textarea name="ta">hello</textarea><select name="s"><option value="a">A</option><option value="b" selected>B</option></select><input type="checkbox" name="c" checked><input type="radio" name="r" value="1"><input type="radio" name="r" value="2" checked><input type="file" name="f"></form>', $values, ['t' => 'v', 'ta' => 'hello', 's' => 'b', 'c' => 'on', 'r' => '2']];
        yield 'method and name' => ['<form method="post" name="foo"></form>', static fn ($form) => [$form->getMethod(), $form->getName(), $form->getFormNode()->localName], ['POST', 'foo', 'form']];
        yield 'default method and name' => ['<form></form>', static fn ($form) => [$form->getMethod(), $form->getName()], ['GET', '']];
        yield 'formmethod' => ['<form method="post"><button class="submit" formmethod="get"></button></form>', static fn ($form) => $form->getMethod(), 'GET'];
        yield 'formaction' => ['<base href="/shop/"><form action="save"><button class="submit" formaction="preview"></button></form>', static fn ($form) => $form->getUri(), 'http://example.com/shop/preview'];
        yield 'empty formaction' => ['<base href="/shop/"><form action="save"><button class="submit" formaction=""></button></form>', static fn ($form) => $form->getUri(), 'http://example.com/dir/page'];
        yield 'formaction named 0' => ['<base href="/shop/"><form action="save"><button class="submit" formaction="0"></button></form>', static fn ($form) => $form->getUri(), 'http://example.com/shop/0'];

        yield 'button after a field that has the same name' => ['<form><input name="a" value="save"><button class="submit" name="a" value="publish"></button></form>', $phpValues, ['a' => 'publish']];
        yield 'button before a field that has the same name' => ['<form><button class="submit" name="a" value="publish"></button><input name="a" value="save"></form>', $phpValues, ['a' => 'save']];
        yield 'button with a list name' => ['<form><button class="submit" name="a[]" value="publish"></button></form>', $phpValues, ['a' => ['publish']]];
        yield 'other buttons' => ['<form><input type="submit" name="a" value="a"><input type="reset" name="b" value="b"><button name="c" value="c"></button><button class="submit" name="d" value="d"></button></form>', $values, ['d' => 'd']];
        yield 'image button' => ['<form><input class="submit" type="IMAGE" name="map" value="original"></form>', static fn ($form) => [$form->getValues(), $form->getFormNode()->firstChild->getAttribute('name'), $form->getFormNode()->firstChild->getAttribute('value')], [['map.x' => '0', 'map.y' => '0'], 'map', 'original']];
        yield 'image button without a name' => ['<form><input class="submit" type="image"></form>', static fn ($form) => [$form->getValues(), $form->getFormNode()->firstChild->hasAttribute('name')], [['x' => '0', 'y' => '0'], false]];

        yield 'form attributes' => ['<form id="f"><input name="a"><input name="b" form="g"></form><input name="c" form="f"><input name="d">', $names, ['a', 'c']];
        yield 'form attribute of the button' => ['<form></form><form id="f"><input name="a"></form><button class="submit" name="b" form="f"></button>', $names, ['b', 'a']];
        yield 'nested forms' => ['<form id="a"><div></form><form id="b"><input name="a"><button class="submit"></button></form></div>', $names, ['a']];
        yield 'fields in a datalist' => ['<form><input name="a"><datalist><select name="b"><option>foo</option></select></datalist></form>', $names, ['a']];
        yield 'fields in a template' => ['<form><input name="a"><template><input name="b"></template></form>', $names, ['a']];
        yield 'fields without a name' => ['<form><input value="a"><input name="" value="b"><input type="radio" value="c" checked><input name="0" value="d"></form>', $values, ['d']];

        yield 'values of disabled fields' => ['<form><input name="a" value="a" disabled><input name="b" value="b"></form>', $values, ['b' => 'b']];
        yield 'values of a disabled fieldset' => ['<form><fieldset disabled><legend><input name="a" value="a"></legend><legend><input name="b" value="b"></legend><div><input name="c" value="c"></div></fieldset></form>', $values, ['a' => 'a']];
        yield 'unchecked checkbox after a hidden field' => ['<form><input type="hidden" name="a[b]" value="0"><input type="checkbox" name="a[b]" value="1"></form>', static function ($form) {
            $unchecked = $form->getPhpValues();
            $form['a[b]']->tick();

            return [$unchecked, $form->getPhpValues()];
        }, [['a' => ['b' => '0']], ['a' => ['b' => '1']]]];
        yield 'disabled fields after a hidden field' => ['<form><input type="hidden" name="a" value="fr"><select name="a" disabled><option>be</option></select><input name="a" value="ch" disabled></form>', $values, ['a' => 'fr']];
        yield 'empty multiple select after a hidden field' => ['<form><input type="hidden" name="a" value=""><select name="a[]" multiple><option>foo</option></select></form>', $values, ['a' => '']];
        yield 'empty multiple select' => ['<form><select name="a[]" multiple><option>foo</option></select></form>', $values, ['a' => []]];
        yield 'multiple selects with nested list names' => ['<form><select name="a[][b][]" multiple><option selected>foo</option></select><select name="a[][b][]" multiple><option selected>bar</option></select></form>', $phpValues, ['a' => [['b' => ['foo']], ['b' => ['bar']]]]];
        yield 'multiple select with disabled options' => ['<form><select name="a[]" multiple><option selected disabled>foo</option><optgroup disabled><option selected>bar</option></optgroup><option selected>baz</option></select></form>', static fn ($form) => [$form['a']->getValue(), $form->getValues(), $form->getUri()], [['foo', 'bar', 'baz'], ['a' => ['baz']], 'http://example.com/dir/page?a%5B0%5D=baz']];
        yield 'select() prefers the exact value' => ['<form><select name="a"><option value="01" disabled>foo</option><option value="1">bar</option></select></form>', static fn ($form) => $form->setValues(['a' => '1'])->getValues(), ['a' => '1']];
        yield 'interleaved radio groups' => ['<form><input type="radio" name="a[0]" value="a"><input type="radio" name="a[1]" value="b" checked><input type="radio" name="a[0]" value="c" checked></form>', $phpValues, ['a' => ['c', 'b']]];
        yield 'radios after a hidden field' => ['<form><input type="hidden" name="a" value="default"><input type="radio" name="a" value="b"></form>', $values, ['a' => 'default']];

        yield 'names that PHP changes' => ['<form><input name=" fo.o" value="a"><input name="b.r[b z][]" value="b"><input name="[baz]" value="c"><input name="0[a]" value="d"></form>', $phpValues, [' fo.o' => 'a', 'b.r' => ['b z' => ['b']], '[baz]' => 'c', 0 => ['a' => 'd']]];
        yield 'files of a GET form' => ['<form><input type="file" name="a"></form>', static fn ($form) => [$form->getFiles(), $form->getPhpFiles()], [[], []]];
        yield 'files of a POST form' => ['<form method="post"><input type="file" name="a.b[c]"><input type="file" name="d" disabled></form>', static fn ($form) => [$form->getFiles(), $form->getPhpFiles()], [['a.b[c]' => self::NO_FILE], ['a.b' => ['c' => self::NO_FILE]]]];

        yield 'setValues()' => ['<form><input type="checkbox" name="a" checked><input name="b[c]"><input name="b[d][]"></form>', static fn ($form) => $form->setValues(['a' => false, 'b' => ['c' => 'c', 'd' => ['d']]])->getValues(), ['b[c]' => 'c', 'b[d][0]' => 'd']];
        yield 'array access' => ['<form><input name="a[]" value="a"><input name="a[]" value="b"></form>', static function ($form) {
            $form['a[1]'] = 'c';
            $isSet = [isset($form['a[0]']), isset($form['a[2]'])];
            unset($form['a[0]']);

            return [$isSet, $form->getValues(), $form['a[1]']->getValue()];
        }, [[true, false], ['a[1]' => 'c'], 'c']];
        yield 'remove()' => ['<form><input name="a[b]" value="a"><input name="a[c][d]" value="b"><input name="e" value="c"></form>', static function ($form) {
            $form->remove('a[c]');
            $form->remove('a[x][y]');
            $form->remove('e[x]');

            return [$form->getValues(), $form->has('a'), $form->has('a[c]'), $form->has('a[x]')];
        }, [['a[b]' => 'a', 'e' => 'c'], true, false, false]];
        yield 'disableValidation()' => ['<form><select name="a"><option>foo</option></select></form>', static function ($form) {
            $form->disableValidation()['a'] = 'bar';

            return $form->getValues();
        }, ['a' => 'bar']];
    }

    #[DataProviderExternal(CrawlerTest::class, 'provideHtmlFormValues')]
    public function testGetValues(string $html, array $expected, array $values = [], ?array $availableOptions = null)
    {
        $crawler = new HtmlCrawler('<form>'.$html.'<button>Send</button></form>', 'http://example.com');

        $this->assertSame($expected, $crawler->filter('form')->form($values)->getValues());
    }

    #[DataProviderExternal(FormTest::class, 'provideInitializeValues')]
    public function testFields(string $message, string $html, array $expected)
    {
        $crawler = new HtmlCrawler('<form>'.$html.'<br></form>', 'http://example.com');
        $fields = array_map(static fn ($field) => [substr(strrchr($field::class, '\\'), 5), $field->getValue()], $crawler->filter('input, button')->last()->form()->all());

        $this->assertEquals($expected, $fields, $message);
    }

    #[DataProviderExternal(FormTest::class, 'provideGetUriValues')]
    public function testGetUri(string $message, string $html, array $values, string $uri, ?string $method = null)
    {
        $crawler = new HtmlCrawler($html, 'http://example.com/');

        $this->assertSame('http://example.com'.$uri, $crawler->filter('input')->last()->form($values, $method)->getUri(), $message);
    }

    public function testFieldsOfADetachedForm()
    {
        $document = \Dom\HTMLDocument::createFromString('<div><input form="foo" name="a"><form id="foo"><input name="b"><input form="foo" name="c"><input form="bar" name="d"><button form="bar"></button></form></div><input form="foo" name="e">', \LIBXML_NOERROR);
        $form = $document->querySelector('form');
        $button = $document->querySelector('button');
        $document->querySelector('div')->remove();

        $this->assertSame(['b', 'c', 'd'], array_keys((new HtmlForm($form, 'http://example.com'))->all()));
        $this->assertSame($form, (new HtmlForm($button, 'http://example.com'))->getFormNode());
    }

    public function testFormOfATurboStream()
    {
        $crawler = new HtmlCrawler('<turbo-stream><template><form><input name="a" value="b"></form></template></turbo-stream>', 'http://example.com/');
        $template = new HtmlCrawler($crawler->filter('template')->html(), 'http://example.com/');

        $this->assertCount(0, $crawler->filter('form'));
        $this->assertSame(['a' => 'b'], $template->filter('form')->form()->getValues());
    }

    public function testSetAndGet()
    {
        $form = $this->createForm('<form><input name="a[b]"><input type="file" name="c"></form>');

        $this->assertInstanceOf(HtmlInputFormField::class, $field = $form->get('a[b]'));
        $this->assertInstanceOf(HtmlFileFormField::class, $form->get('c'));
        $this->assertSame(['b' => $field], $form->get('a'));

        $form->remove('a[b]');
        $form->set($field);
        $this->assertSame($field, $form['a[b]']);
    }

    #[TestWith(['a[0]', '0'])]
    #[TestWith(['a[b][c]', 'c'])]
    #[TestWith(['c', 'c'])]
    public function testGetReportsUnreachablePath(string $name, string $path)
    {
        $form = $this->createForm('<form><input name="a[b]"></form>');

        $this->assertFalse($form->has($name));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Unreachable field "%s".', $path));

        $form->get($name);
    }

    public function testSetValueOnACompoundField()
    {
        $form = $this->createForm('<form><input name="a[b][c]"></form>');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set value on a compound field "a[b]".');

        $form['a[b]'] = 'foo';
    }

    public function testRadioGroupsUseTheOverriddenFieldLookup()
    {
        $document = \Dom\HTMLDocument::createFromString('<form><input type="radio" name="answer" value="a"><input type="radio" name="alias" value="b" checked></form>', \LIBXML_NOERROR);
        $form = new class($document->querySelector('form'), 'http://example.com') extends HtmlForm {
            public function has(string $name): bool
            {
                return 'alias' === $name || parent::has($name);
            }

            public function get(string $name): HtmlFormField|array
            {
                return parent::get('alias' === $name ? 'answer' : $name);
            }
        };

        $this->assertInstanceOf(HtmlChoiceFormField::class, $form->get('answer'));
        $this->assertSame(['answer' => 'b'], $form->getValues());
    }

    #[TestWith(['<input>', 'Unable to submit on a "input" tag.'])]
    #[TestWith(['<div></div>', 'Unable to submit on a "div" tag.'])]
    #[TestWith(['<button></button>', 'The selected node does not have a form ancestor.'])]
    #[TestWith(['<form></form><button form="foo"></button>', 'The selected node has an invalid form attribute (foo).'])]
    public function testInvalidNodes(string $html, string $message)
    {
        $crawler = new HtmlCrawler($html, 'http://example.com');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $crawler->filter('body > :last-child')->form();
    }

    private function createForm(string $html): HtmlForm
    {
        return (new HtmlCrawler($html, 'http://example.com/'))->filter('form')->form();
    }
}
