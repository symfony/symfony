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
use Symfony\Component\DomCrawler\HtmlCrawler;
use Symfony\Component\DomCrawler\HtmlForm;
use Symfony\Component\DomCrawler\HtmlImage;
use Symfony\Component\DomCrawler\HtmlLink;

class HtmlCrawlerTest extends TestCase
{
    private const HTML = <<<'HTML'
        <!doctype html>
        <html>
            <body>
                <div id="wrap" class="box">
                    <p class="intro" data-tag="FOO">  hello   <b>world</b> <!-- c --> </p>
                    <div class="box"><p>nested</p></div>
                    <p>second</p>
                </div>
                <form><input name="a" required><input name="b" readonly value="x"><input name="c" value="a &amp; b"></form>
                <ul><li>one</li><li>two</li><li>three</li></ul>
                <a href="/x">link</a><a>no href</a>
            </body>
        </html>
        HTML;

    private const SELECTION_HTML = <<<'HTML'
        <!doctype html>
        <html>
            <body>
                <a href="1">Foo</a>
                <a href="2">   Fabien's   Foo   </a>
                <a href="3">Fabien"s Foo</a>
                <a href="4">' Fabien"s Foo</a>
                <a href="5"><img alt="Bar"></a>
                <a href="6"><b>1</b><img alt="   Fabien's Bar   "></a>
                <a href="7"><span><img alt="Deep"></span></a>

                <form id="f">
                    <input type="text" value="TextValue" name="TextName">
                    <input type="SUBMIT" value="FooValue" name="FooName" id="FooId">
                    <input type="button" value="BarValue" name="BarName" id="BarId">
                    <button value="ButtonValue" name="Click 'Here'" id="ButtonId">Button <b>Text</b></button>
                    <input type="submit" name="NoValue">
                </form>
                <input type="image" alt="ImageAlt" name="ImageName">
                <input type="image" name="NoAlt">
                <img src="/pic.png" alt="  A   picture  ">
            </body>
        </html>
        HTML;

    /**
     * @param \Closure(Crawler|HtmlCrawler): mixed $read
     */
    #[DataProvider('provideCommonBehaviors')]
    public function testBehavesLikeCrawler(string $html, \Closure $read, mixed $expected)
    {
        $this->assertSame($expected, $read(new Crawler($html, 'http://example.com/dir/page')));
        $this->assertSame($expected, $read(new HtmlCrawler($html, 'http://example.com/dir/page')));
    }

    public static function provideCommonBehaviors(): iterable
    {
        $texts = static fn (Crawler|HtmlCrawler $crawler) => $crawler->each(static fn ($node) => $node->text());
        $names = static fn (Crawler|HtmlCrawler $crawler) => $crawler->extract(['name']);
        $hrefs = static fn (Crawler|HtmlCrawler $crawler) => $crawler->extract(['href']);

        yield 'filter() finds descendants' => [self::HTML, static fn ($c) => $texts($c->filter('#wrap')->filter('p')), ['hello world', 'nested', 'second']];
        yield 'filter() includes the current nodes' => [self::HTML, static fn ($c) => $c->filter('.box')->filter('.box')->count(), 2];
        yield 'filter() refines a selection' => [self::HTML, static fn ($c) => $texts($c->filter('a')->filter('[href]')), ['link']];
        yield 'filter() includes the root element' => [self::HTML, static fn ($c) => $c->filter('html')->nodeName(), 'html'];
        yield 'filter() on an empty list' => ['', static fn ($c) => $c->filter('p')->filter('b')->count(), 0];

        yield 'filterXPath()' => [self::HTML, static fn ($c) => $texts($c->filterXPath('//p')), ['hello world', 'nested', 'second']];
        yield 'filterXPath() is relative to the current nodes' => [self::HTML, static fn ($c) => $texts($c->filter('.box .box')->filterXPath('.//p')), ['nested']];
        yield 'filterXPath() sees the crawler as a fake parent' => [self::HTML, static fn ($c) => $c->filter('.box')->filterXPath('div')->count(), 2];
        yield 'XPath: union in parentheses' => [self::HTML, static fn ($c) => $c->filterXPath('( //a | //li )[1] | //ul')->count(), 2];
        yield 'XPath: attributes' => [self::HTML, static fn ($c) => $c->filterXPath('//a[@href]/@href')->text(), '/x'];
        yield 'XPath: attribute axis' => [self::HTML, static fn ($c) => $texts($c->filterXPath('//a[attribute::href]')), ['link']];
        yield 'XPath: element axes' => [self::HTML, static fn ($c) => $texts($c->filterXPath('//b/ancestor::div/child :: ul | //ul/li[following-sibling::li][last()]')), ['two']];
        yield 'XPath: node tests and functions' => [self::HTML, static fn ($c) => $texts($c->filterXPath('//p[b/text() = "world" and count (node()) > 2]')), ['hello world']];
        yield 'XPath: names in literals' => [self::HTML, static fn ($c) => $names($c->filterXPath('//input[@name="a"or @value=\'a & b\']')), ['a', 'c']];
        yield 'XPath: "mod" and "div" operators' => [self::HTML, static fn ($c) => $texts($c->filterXPath('//li[position() mod 2 = 4 div 4]')), ['one', 'three']];
        yield 'XPath: elements named like operators' => [self::HTML, static fn ($c) => $c->filterXPath('//body[div and div]/div[p or div]')->count(), 1];
        yield 'XPath: wildcard and multiplication' => ['<ol><li>2</li></ol>', static fn ($c) => $c->filterXPath('//ol[* and 2 * li = 4]')->count(), 1];
        yield 'XPath: names with non-ASCII characters' => ['<my-élan>x</my-élan>', static fn ($c) => $c->filterXPath('//my-élan')->text(), 'x'];

        yield 'evaluate() returns scalars' => [self::HTML, static fn ($c) => $c->filter('ul, #wrap')->evaluate('count(./*[self::li or self::p])'), [2.0, 3.0]];
        yield 'evaluate() on an empty list' => [self::HTML, static fn ($c) => $c->filter('i')->evaluate('1'), []];
        yield 'evaluate() returns nodes' => [self::HTML, static fn ($c) => $texts($c->filter('ul, #wrap')->evaluate('./li | ./p')), ['hello world', 'second', 'one', 'two', 'three']];

        yield 'closest()' => [self::HTML, static fn ($c) => [$c->filter('b')->closest('div.box')->attr('id'), $c->filter('b')->closest('table')], ['wrap', null]];
        yield 'children()' => [self::HTML, static fn ($c) => $c->filter('#wrap')->children()->extract(['_name']), ['p', 'div', 'p']];
        yield 'children() with a selector' => [self::HTML, static fn ($c) => $texts($c->filter('#wrap')->children('p:last-child')), ['second']];
        yield 'children() of several nodes in document order' => [self::HTML, static fn ($c) => $texts($c->filter('.box')->children('p')), ['hello world', 'nested', 'second']];
        yield 'siblings' => [self::HTML, static fn ($c) => [$texts($c->filter('li')->eq(1)->siblings()), $texts($c->filter('li')->nextAll()), $texts($c->filter('li')->last()->previousAll())], [['one', 'three'], ['two', 'three'], ['two', 'one']]];
        yield 'ancestors()' => [self::HTML, static fn ($c) => $c->filter('b')->ancestors()->extract(['_name']), ['p', 'div', 'body', 'html']];
        yield 'list operations' => [self::HTML, static fn ($c) => [$c->filter('li')->first()->text(), $texts($c->filter('li')->slice(1, 1)), $texts($c->filter('li')->reduce(static fn ($node, $i) => 1 !== $i)), $c->filter('li')->eq(3)->count()], ['one', ['two'], ['one', 'three'], 0]];

        yield 'html()' => [self::HTML, static fn ($c) => [$c->filter('ul')->html(), $c->filter('ul')->outerHtml()], ['<li>one</li><li>two</li><li>three</li>', '<ul><li>one</li><li>two</li><li>three</li></ul>']];
        yield 'text of a comment and of an attribute' => [self::HTML, static fn ($c) => [$c->filterXPath('//comment()')->text(), $c->filterXPath('//li/text()')->nodeName()], ['c', '#text']];
        yield 'missing attributes' => [self::HTML, static fn ($c) => [$c->filter('a')->extract(['href', '_text']), $c->filter('ul')->attr('id'), $c->filter('ul')->attr('id', 'x')], [[['/x', 'link'], ['', 'no href']], null, 'x']];
        yield 'defaults on an empty list' => [self::HTML, static fn ($c) => [$c->filter('i')->attr('id', 'x'), $c->filter('i')->text('y'), $c->filter('i')->html('z')], ['x', 'y', 'z']];

        yield 'selectLink() by text' => [self::SELECTION_HTML, static fn ($c) => $hrefs($c->selectLink('Foo')), ['1', '2', '3', '4']];
        yield 'selectLink() with a single quote' => [self::SELECTION_HTML, static fn ($c) => $hrefs($c->selectLink("Fabien's Foo")), ['2']];
        yield 'selectLink() with both quotes' => [self::SELECTION_HTML, static fn ($c) => $hrefs($c->selectLink('\' Fabien"s')), ['4']];
        yield 'selectLink() by the alt of a child image' => [self::SELECTION_HTML, static fn ($c) => $hrefs($c->selectLink('Bar')), ['5', '6']];
        yield 'selectLink() ignores deeper images' => [self::SELECTION_HTML, static fn ($c) => $c->selectLink('Deep')->count(), 0];
        yield 'selectLink() ignores partial words' => [self::SELECTION_HTML, static fn ($c) => $c->selectLink('Fabie')->count(), 0];
        yield 'selectLink() on the current nodes' => [self::SELECTION_HTML, static fn ($c) => $hrefs($c->filter('a')->eq(1)->selectLink('Foo')), ['2']];
        yield 'selectLink() is scoped to the current nodes' => [self::SELECTION_HTML, static fn ($c) => $c->filter('form')->selectLink('Foo')->count(), 0];
        yield 'selectImage()' => [self::SELECTION_HTML, static fn ($c) => $c->selectImage('A pict')->extract(['src']), ['/pic.png']];
        yield 'selectButton() by value' => [self::SELECTION_HTML, static fn ($c) => [$names($c->selectButton('FooValue')), $names($c->selectButton('BarValue')), $names($c->selectButton('ButtonValue')), $names($c->selectButton('TextValue'))], [['FooName'], ['BarName'], ["Click 'Here'"], []]];
        yield 'selectButton() by name' => [self::SELECTION_HTML, static fn ($c) => [$names($c->selectButton('FooName')), $names($c->selectButton("Click 'Here'")), $names($c->selectButton('TextName'))], [['FooName'], ["Click 'Here'"], ['TextName']]];
        yield 'selectButton() by id' => [self::SELECTION_HTML, static fn ($c) => [$names($c->selectButton('BarId')), $names($c->selectButton('ButtonId'))], [['BarName'], ["Click 'Here'"]]];
        yield 'selectButton() by text or alt' => [self::SELECTION_HTML, static fn ($c) => [$names($c->selectButton('Button Text')), $names($c->selectButton('ImageAlt'))], [["Click 'Here'"], ['ImageName']]];
        yield 'selectButton() with an empty value' => [self::SELECTION_HTML, static fn ($c) => $names($c->selectButton('')), ['NoValue', 'NoAlt']];

        yield 'charset of a meta tag' => ["<meta charset=\"windows-1250\"><p>\xE8</p>", static fn ($c) => $c->filter('p')->text(), 'č'];
        yield 'unknown charset in a meta tag' => ['<meta charset="unicode"><p>č</p>', static fn ($c) => $c->filter('p')->text(), 'č'];

        yield 'relative <base>' => ['<base href="/sub/"><a href="foo">', static fn ($c) => [$c->getBaseHref(), $c->filter('a')->link()->getUri()], ['http://example.com/sub/', 'http://example.com/sub/foo']];
        yield '<base> without href' => ['<base target="_blank"><a href="foo">', static fn ($c) => [$c->getBaseHref(), $c->filter('a')->link()->getUri()], ['http://example.com/dir/page', 'http://example.com/dir/foo']];
    }

    /**
     * @param \Closure(Crawler|HtmlCrawler): mixed $read
     */
    #[DataProvider('provideDifferences')]
    public function testDiffersFromCrawler(string $html, \Closure $read, mixed $expected, mixed $expectedFromCrawler)
    {
        $run = static function (Crawler|HtmlCrawler $crawler) use ($read): mixed {
            try {
                return $read($crawler);
            } catch (\Exception $e) {
                return $e::class;
            }
        };

        $this->assertSame($expectedFromCrawler, $run(new Crawler($html, 'http://example.com/')));
        $this->assertSame($expected, $run(new HtmlCrawler($html, 'http://example.com/')));
    }

    public static function provideDifferences(): iterable
    {
        yield 'attribute values are case-insensitive when the HTML standard says so' => ['<input type="TEXT">', static fn ($c) => $c->filter('input[type=text]')->count(), \PHP_VERSION_ID >= 80405 ? 1 : 0, 0];
        yield 'selectors that CssSelector adds to CSS are not supported' => ['<p>foo</p>', static fn ($c) => $c->filter('p:contains("foo")')->count(), \DOMException::class, 1];
        yield 'XPath names without a prefix are HTML elements' => ['<svg></svg>', static fn ($c) => [$c->filterXPath('//svg')->count(), $c->filterXPath('//*[local-name() = "svg"]')->count()], [0, 1], [1, 1]];
        yield 'unclosed formatting elements continue in the next blocks' => ['<p><b>one<p>two', static fn ($c) => $c->filter('b')->count(), 2, 1];
        yield 'invalid UTF-8 is not read as ISO-8859-1' => ["<p>\xE9</p>", static fn ($c) => $c->filter('p')->text(), "\u{FFFD}", 'é'];
        yield 'invalid names are kept' => ['<p <="1">a</p><a:<b>', static fn ($c) => $c->filter('body')->html(), '<p <="1">a</p><a:<b></a:<b>', '<p>a</p>'];
        yield 'the content of a template is not in the tree' => ['<template><p>foo</p></template>', static fn ($c) => [$c->filter('p')->count(), $c->filter('template')->html()], [0, '<p>foo</p>'], [1, '<p>foo</p>']];
        yield 'an input has a single type' => ['<input type="submit image" value="foo">', static fn ($c) => $c->selectButton('foo')->count(), 0, 1];
        yield 'the first <base> that has a href wins' => ['<base target="_blank"><base href="/sub/">', static fn ($c) => $c->getBaseHref(), 'http://example.com/sub/', 'http://example.com/'];
        yield 'fields belong to one form only' => ['<form id="a"><input name="x"></form><form id="a"><input name="y"><input name="z" form="a"></form>', static fn ($c) => $c->filter('form')->each(static fn ($form) => array_keys($form->form()->all())), [['x', 'z'], ['y']], [['x', 'y', 'z'], ['x', 'y', 'z']]];
        yield 'an empty id is not an id' => ['<form id=""><input name="x"></form><form id=""><input name="y"></form><input name="z" form="">', static fn ($c) => array_keys($c->filter('form')->form()->all()), ['x'], ['x', 'y', 'z']];
        yield 'buttons can only refer to a form' => ['<div id="a"></div><button form="a">', static fn ($c) => $c->filter('button')->form()->getFormNode()->getAttribute('id'), \LogicException::class, 'a'];
    }

    #[DataProviderExternal(CrawlerTest::class, 'provideMatchTests')]
    public function testMatches(string $mainNodeSelector, bool $expected, string $selector)
    {
        $crawler = new HtmlCrawler('<div id="foo" class="foo other"><div><div id="bar" class="bar other"></div></div></div>');

        $this->assertSame($expected, $crawler->filter($mainNodeSelector)->matches($selector));
    }

    #[DataProviderExternal(CrawlerTest::class, 'getBaseTagData')]
    public function testBaseTag(string $base, string $href, string $expectedUri, ?string $currentUri = null, string $description = '')
    {
        $crawler = new HtmlCrawler('<base href="'.$base.'"><a href="'.$href.'"></a>', $currentUri);

        $this->assertSame($expectedUri, $crawler->filter('a')->link()->getUri(), $description);
    }

    #[DataProviderExternal(CrawlerTest::class, 'getBaseTagWithFormData')]
    public function testBaseTagWithForm(string $base, string $action, string $expectedUri, ?string $currentUri = null, string $description = '')
    {
        $crawler = new HtmlCrawler('<base href="'.$base.'"><form method="post" action="'.$action.'"><button name="submit"></button></form>', $currentUri);

        $this->assertSame($expectedUri, $crawler->filter('button')->form()->getUri(), $description);
    }

    #[DataProviderExternal(CrawlerTest::class, 'provideMethodsRequiringANode')]
    public function testMethodsRequireANode(string $method, string ...$arguments)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The current node list is empty.');

        (new HtmlCrawler())->$method(...$arguments);
    }

    #[DataProvider('provideNativeSelectors')]
    public function testFilterWithSelectorsThatCssSelectorDoesNotSupport(string $selector, array $expected)
    {
        $crawler = new HtmlCrawler(self::HTML);

        $this->assertSame($expected, $crawler->filter($selector)->extract(['name']));
    }

    public static function provideNativeSelectors(): iterable
    {
        yield ['input:required', ['a']];
        yield ['input:read-only', ['b']];
        yield ['input:not([required], [readonly])', ['c']];
        yield ['input[name="A" i]', ['a']];
        yield [':nth-child(2 of input:not([required]))', ['c']];
    }

    public function testInnerText()
    {
        $crawler = new HtmlCrawler('<div> <b>a</b> c<!-- d --> d </div>');

        $this->assertSame('c', $crawler->filter('div')->innerText());
        $this->assertSame(' ', $crawler->filter('div')->innerText(false));

        $this->expectException(\InvalidArgumentException::class);
        $crawler->filter('i')->innerText();
    }

    public function testTextWithoutNormalization()
    {
        $this->assertSame(" a\n b ", (new HtmlCrawler("<p> a\n b </p>"))->filter('p')->text(null, false));
    }

    public function testAddHtmlContentWithACharset()
    {
        $crawler = new HtmlCrawler();
        $crawler->addHtmlContent("<meta charset=\"utf-8\"><p>\xE8</p>", 'windows-1250');
        $this->assertSame('č', $crawler->filter('p')->text());

        $crawler = new HtmlCrawler();
        $crawler->addHtmlContent("<meta charset=\"windows-1250\"><p>\xE8</p>", 'unknown');
        $this->assertSame('č', $crawler->filter('p')->text());
    }

    #[TestWith(["\xEF\xBB\xBF", 'UTF-8'])]
    #[TestWith(["\xFE\xFF", 'UTF-16BE'])]
    #[TestWith(["\xFF\xFE", 'UTF-16LE'])]
    public function testByteOrderMarkWinsOverTheCharset(string $byteOrderMark, string $charset)
    {
        $html = $byteOrderMark.iconv('UTF-8', $charset, '<!doctype html><title>é</title>');

        foreach ([null, $charset, 'windows-1252'] as $givenCharset) {
            $crawler = new HtmlCrawler();
            $crawler->addHtmlContent($html, $givenCharset);

            $this->assertSame('é', $crawler->filter('head > title')->text());
        }
    }

    public function testParsingErrorsAreOnlyReportedOnDemand()
    {
        set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message));
        $internalErrors = libxml_use_internal_errors(false);

        try {
            new HtmlCrawler('<div>no doctype');
            $this->assertSame([], libxml_get_errors());

            libxml_use_internal_errors(true);
            new HtmlCrawler('<div>no doctype');
            $this->assertNotSame([], libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
            restore_error_handler();
        }
    }

    public function testAddNodes()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML);
        $crawler = new HtmlCrawler($document->querySelectorAll('li'));
        $this->assertCount(3, $crawler);

        $crawler->add([$document, $document->querySelector('a')]);
        $crawler->addNodes([$document->querySelector('li')]);
        $this->assertSame(['li', 'li', 'li', 'html', 'a'], $crawler->extract(['_name']));
        $this->assertSame($document->querySelector('li'), $crawler->getNode(0));
        $this->assertSame([0, 1, 2, 3, 4], array_keys(iterator_to_array($crawler)));

        $clone = clone $crawler;
        $clone->clear();
        $clone->addDocument($document);
        $clone->addNode(\Dom\HTMLDocument::createEmpty());
        $this->assertCount(1, $clone);
        $this->assertCount(5, $crawler);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Attaching DOM nodes from multiple documents in the same crawler is forbidden.');
        $crawler->add('<p>');
    }

    public function testNodesOutsideOfTheDocument()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML);
        $list = $document->querySelector('ul');
        $list->remove();
        $crawler = new HtmlCrawler([$list, $document->querySelector('.box')]);

        $this->assertTrue($crawler->matches('ul'));
        $this->assertCount(0, $crawler->siblings());
        $this->assertSame('ul', $crawler->filter('li')->closest('ul')->nodeName());
        $this->assertSame(['li', 'li', 'li', 'p', 'p'], $crawler->children('li, p')->extract(['_name']));
    }

    public function testOuterHtmlOfAnXmlDocument()
    {
        $crawler = new HtmlCrawler(\Dom\XMLDocument::createFromString('<r><p/></r>'));

        $this->assertSame('<p/>', $crawler->filter('p')->outerHtml());
    }

    public function testFilterXPathWithAnUnknownPrefix()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not find a namespace for the prefix: "svg".');

        (new HtmlCrawler(self::HTML))->filterXPath('//svg:path');
    }

    public function testEvaluateWithoutADocument()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot evaluate the expression on an uninitialized crawler.');

        (new HtmlCrawler())->evaluate('//form');
    }

    public function testLinksImagesAndForms()
    {
        $crawler = new HtmlCrawler(self::SELECTION_HTML, 'http://localhost/bar/');

        $this->assertInstanceOf(HtmlLink::class, $crawler->filter('a')->link());
        $this->assertSame('POST', $crawler->filter('a')->link('post')->getMethod());
        $this->assertSame(['http://localhost/bar/1', 'http://localhost/bar/2'], array_map(static fn (HtmlLink $link) => $link->getUri(), $crawler->filter('a')->slice(0, 2)->links()));

        $this->assertInstanceOf(HtmlImage::class, $crawler->selectImage('A picture')->image());
        $this->assertSame(['http://localhost/pic.png'], array_map(static fn (HtmlImage $image) => $image->getUri(), $crawler->selectImage('A picture')->images()));

        $form = $crawler->selectButton('FooValue')->form(['TextName' => 'x'], 'PUT');
        $this->assertInstanceOf(HtmlForm::class, $form);
        $this->assertSame('PUT', $form->getMethod());
        $this->assertSame(['FooName' => 'FooValue', 'TextName' => 'x'], $form->getValues());
    }

    #[DataProvider('provideMethodsRequiringElements')]
    public function testMethodsRequireElements(string $method)
    {
        $crawler = (new HtmlCrawler('<p>text</p>', 'http://localhost/'))->filterXPath('//p/text()');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The selected node should be instance of Dom\Element, got "Dom\Text".');

        $crawler->$method();
    }

    public static function provideMethodsRequiringElements(): iterable
    {
        yield ['link'];
        yield ['links'];
        yield ['image'];
        yield ['images'];
        yield ['form'];
    }
}
