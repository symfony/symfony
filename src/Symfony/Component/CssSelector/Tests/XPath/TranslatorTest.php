<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests\XPath;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\Exception\ExpressionErrorException;
use Symfony\Component\CssSelector\Exception\SyntaxErrorException;
use Symfony\Component\CssSelector\Node\ClassNode;
use Symfony\Component\CssSelector\Node\CombinedSelectorNode;
use Symfony\Component\CssSelector\Node\ElementNode;
use Symfony\Component\CssSelector\Node\FunctionNode;
use Symfony\Component\CssSelector\Node\MatchingNode;
use Symfony\Component\CssSelector\Node\NegationNode;
use Symfony\Component\CssSelector\Node\PseudoNode;
use Symfony\Component\CssSelector\Node\SelectorNode;
use Symfony\Component\CssSelector\Parser\Parser;
use Symfony\Component\CssSelector\XPath\Extension\HtmlExtension;
use Symfony\Component\CssSelector\XPath\Translator;
use Symfony\Component\CssSelector\XPath\XPathExpr;

class TranslatorTest extends TestCase
{
    #[DataProvider('getXpathLiteralTestData')]
    public function testXpathLiteral($value, $literal)
    {
        $this->assertEquals($literal, Translator::getXpathLiteral($value));
    }

    #[DataProvider('getCssToXPathTestData')]
    public function testCssToXPath($css, $xpath)
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $this->assertEquals($xpath, $translator->cssToXPath($css, ''));
    }

    #[DataProvider('getUnsupportedHasSelectorTestData')]
    public function testHasUnsupportedSelector(string $css)
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));

        $this->expectException(SyntaxErrorException::class);

        $translator->cssToXPath($css, '');
    }

    public static function getUnsupportedHasSelectorTestData(): iterable
    {
        yield 'pseudo-element inside :has()' => ['div:has(::before)'];
    }

    #[DataProvider('provideLongChains')]
    public function testTranslateLongChain(\Closure $buildTree, int $classes)
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $selector = new SelectorNode($buildTree($classes));

        $start = microtime(true);
        $xpath = $translator->selectorToXPath($selector);

        $this->assertLessThan(4, microtime(true) - $start);
        $this->assertSame($classes, substr_count($xpath, "' b '"));
    }

    public function testCssToXPathPseudoElement()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));

        $this->expectException(ExpressionErrorException::class);

        $translator->cssToXPath('e::first-line');
    }

    #[DataProvider('getOfTypeWithoutTypeTestData')]
    public function testOfTypeWithoutType(string $css, string $message)
    {
        $translator = new Translator();

        $this->expectException(ExpressionErrorException::class);
        $this->expectExceptionMessage($message);

        $translator->cssToXPath($css);
    }

    public function testGetExtensionNotExistsExtension()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));

        $this->expectException(ExpressionErrorException::class);

        $translator->getExtension('fake');
    }

    public function testAddCombinationNotExistsExtension()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $parser = new Parser();
        $xpath = $parser->parse('*')[0];
        $combinedXpath = $parser->parse('*')[0];

        $this->expectException(ExpressionErrorException::class);

        $translator->addCombination('fake', $xpath, $combinedXpath);
    }

    public function testAddFunctionNotExistsFunction()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $xpath = new XPathExpr();
        $function = new FunctionNode(new ElementNode(), 'fake');

        $this->expectException(ExpressionErrorException::class);

        $translator->addFunction($xpath, $function);
    }

    public function testAddPseudoClassNotExistsClass()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $xpath = new XPathExpr();

        $this->expectException(ExpressionErrorException::class);

        $translator->addPseudoClass($xpath, 'fake');
    }

    public function testAddAttributeMatchingClassNotExistsClass()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $xpath = new XPathExpr();

        $this->expectException(ExpressionErrorException::class);

        $translator->addAttributeMatching($xpath, '', '', '');
    }

    #[DataProvider('getXmlLangTestData')]
    public function testXmlLang($css, array $elementsId)
    {
        $translator = new Translator();
        $document = new \SimpleXMLElement(file_get_contents(__DIR__.'/Fixtures/lang.xml'));
        $elements = $document->xpath($translator->cssToXPath($css));
        $this->assertCount(\count($elementsId), $elements);
        foreach ($elements as $element) {
            $this->assertContains((string) $element->attributes()->id, $elementsId);
        }
    }

    #[DataProvider('getHtmlIdsTestData')]
    public function testHtmlIds($css, array $elementsId)
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->strictErrorChecking = false;
        $internalErrors = libxml_use_internal_errors(true);
        $document->loadHTMLFile(__DIR__.'/Fixtures/ids.html');
        $document = simplexml_import_dom($document);
        $elements = $document->xpath($translator->cssToXPath($css));
        $this->assertCount(\count($elementsId), $elements);
        foreach ($elements as $element) {
            if (null !== $element->attributes()->id) {
                $this->assertContains((string) $element->attributes()->id, $elementsId);
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);
    }

    #[DataProvider('getHtmlShakespearTestData')]
    public function testHtmlShakespear($css, $count)
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->strictErrorChecking = false;
        $document->loadHTMLFile(__DIR__.'/Fixtures/shakespear.html');
        $document = simplexml_import_dom($document);
        $bodies = $document->xpath('//body');
        $elements = $bodies[0]->xpath($translator->cssToXPath($css));
        $this->assertCount($count, $elements);
    }

    public function testOnlyOfTypeFindsSingleChildrenOfGivenType()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML(<<<'HTML'
            <html>
              <body>
                <p>
                  <span>A</span>
                </p>
                <p>
                  <span>B</span>
                  <span>C</span>
                </p>
              </body>
            </html>
            HTML
        );

        $xpath = new \DOMXPath($document);
        $nodeList = $xpath->query($translator->cssToXPath('span:only-of-type'));

        $this->assertSame(1, $nodeList->length);
        $this->assertSame('A', $nodeList->item(0)->textContent);
    }

    public function testDisabledAndEnabledInsideFieldsets()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML(<<<'HTML'
            <html>
              <body>
                <fieldset id="outer" disabled="disabled">
                  <legend><input type="text" id="first-legend-input"></legend>
                  <legend><input type="text" id="second-legend-input"></legend>
                  <input type="text" id="direct-input">
                  <fieldset id="nested"><input type="text" id="nested-input"></fieldset>
                </fieldset>
                <fieldset id="standalone"><input type="text" id="standalone-input"></fieldset>
              </body>
            </html>
            HTML
        );

        $xpath = new \DOMXPath($document);

        $disabled = [];
        foreach ($xpath->query($translator->cssToXPath(':disabled')) as $node) {
            $disabled[] = $node->getAttribute('id');
        }

        $enabled = [];
        foreach ($xpath->query($translator->cssToXPath(':enabled')) as $node) {
            $enabled[] = $node->getAttribute('id');
        }

        $this->assertSame(['outer', 'second-legend-input', 'direct-input', 'nested', 'nested-input'], $disabled);
        $this->assertSame(['first-legend-input', 'standalone', 'standalone-input'], $enabled);
    }

    public function testDescendantPositionsAreRelativeToEachParent()
    {
        $document = new \DOMDocument();
        $document->loadXML('<main><ul><li/><li/></ul><ul><li/><li/></ul></main>');
        $xpath = new \DOMXPath($document);
        $translator = new Translator();

        foreach (['main li:first-child', 'main li:nth-of-type(2)', 'main li:last-of-type', 'main li:scope'] as $selector) {
            $this->assertSame(2, $xpath->query($translator->cssToXPath($selector))->length, $selector);
        }
    }

    public function testOptionsInDisabledOptgroups()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML('<select><optgroup disabled><option id="a">A</option></optgroup><optgroup><option id="b">B</option></optgroup></select>');
        $xpath = new \DOMXPath($document);

        $this->assertSame('a', $xpath->evaluate('string('.$translator->cssToXPath('option:disabled').'/@id)'));
        $this->assertSame('b', $xpath->evaluate('string('.$translator->cssToXPath('option:enabled').'/@id)'));
    }

    public function testDisabledAndEnabledMatchInputsWithoutType()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML(<<<'HTML'
            <html>
              <body>
                <input id="enabled">
                <input id="disabled" disabled>
                <input type="hidden" id="hidden">
                <input type="Hidden" id="mixed-case-hidden">
                <input type="HIDDEN" id="uppercase-hidden" disabled>
                <input type="hidden" id="disabled-hidden" disabled>
                <fieldset id="fieldset" disabled><input id="fieldset-input"></fieldset>
              </body>
            </html>
            HTML
        );

        $xpath = new \DOMXPath($document);

        $disabled = [];
        foreach ($xpath->query($translator->cssToXPath(':disabled')) as $node) {
            $disabled[] = $node->getAttribute('id');
        }

        $enabled = [];
        foreach ($xpath->query($translator->cssToXPath(':enabled')) as $node) {
            $enabled[] = $node->getAttribute('id');
        }

        $this->assertSame(['disabled', 'fieldset', 'fieldset-input'], $disabled);
        $this->assertSame(['enabled'], $enabled);
    }

    public function testCheckedMatchesInputTypesCaseInsensitively()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML('<input id="a" type="CHECKBOX" checked><input id="b" type="Radio" checked><input id="c" type="TEXT" checked><input id="d" type="RADIO">');
        $xpath = new \DOMXPath($document);

        $checked = [];
        foreach ($xpath->query($translator->cssToXPath('input:checked')) as $node) {
            $checked[] = $node->getAttribute('id');
        }

        $this->assertSame(['a', 'b'], $checked);
    }

    #[DataProvider('getCaseInsensitiveAttributeTestData')]
    public function testCaseInsensitiveAttribute(string $css, array $expected)
    {
        $document = new \DOMDocument();
        $document->loadXML('<r><a id="a" foo="Bar"/><a id="b" foo="bar"/><a id="c" foo="Baz BAR-x"/><a id="d" foo="BAR-É"/><a id="e" foo=""/><a id="f"/></r>');

        $ids = [];
        foreach ((new \DOMXPath($document))->query((new Translator())->cssToXPath($css)) as $node) {
            $ids[] = $node->getAttribute('id');
        }

        $this->assertSame($expected, $ids);
    }

    public static function getCaseInsensitiveAttributeTestData(): iterable
    {
        yield ['a[foo="bAR" i]', ['a', 'b']];
        yield ['a[foo="bAR" s]', []];
        yield ['a[foo~="bar-X" i]', ['c']];
        yield ['a[foo|="bar" i]', ['a', 'b', 'd']];
        yield ['a[foo^="BA" i]', ['a', 'b', 'c', 'd']];
        yield ['a[foo$="aR" i]', ['a', 'b']];
        yield ['a[foo*="ar-" i]', ['c', 'd']];
        yield ['a[foo="bar-é" i]', []];
        yield ['a[foo="" i]', ['e']];
        yield ['a[foo|="" i]', ['e']];
        yield ['a[foo!="BAR" i]', ['c', 'd', 'e', 'f']];
        yield ['a:not([foo="BAR" i])', ['c', 'd', 'e', 'f']];
        yield ['a:is([foo="BAR" i]:first-of-type)', ['a']];
        yield ['a:where(:nth-of-type(-n+3)[foo^="ba" i])', ['a', 'b', 'c']];
        yield ['a:not([foo="BAR" i]:first-of-type)', ['b', 'c', 'd', 'e', 'f']];
    }

    public function testRequiredAndOptional()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML(<<<'HTML'
            <form>
                <input id="input" required>
                <input id="empty-type" type="" required>
                <input id="email" type="EMAIL" required>
                <input id="hidden" type="hidden" required>
                <input id="submit" type="SUBMIT" required>
                <select id="select" required></select>
                <textarea id="textarea" required></textarea>
                <button id="button" required></button>
                <input id="optional-input">
                <input id="optional-checkbox" type="checkbox">
                <input id="optional-hidden" type="hidden">
                <input id="optional-image" type="Image">
                <select id="optional-select"></select>
                <textarea id="optional-textarea"></textarea>
                <button id="optional-button"></button>
            </form>
            HTML);
        $xpath = new \DOMXPath($document);
        $find = static fn (string $css) => array_map(static fn ($node) => $node->getAttribute('id'), iterator_to_array($xpath->query($translator->cssToXPath($css))));

        $this->assertSame(['input', 'empty-type', 'email', 'select', 'textarea'], $find(':required'));
        $this->assertSame(['optional-input', 'optional-checkbox', 'optional-select', 'optional-textarea'], $find(':optional'));
        $this->assertSame(['hidden', 'submit', 'optional-hidden', 'optional-image'], $find('input:not(:required, :optional)'));
    }

    public function testCheckedMatchesSelectedOptions()
    {
        $translator = new Translator();
        $translator->registerExtension(new HtmlExtension($translator));
        $document = new \DOMDocument();
        $document->loadHTML('<select><option id="a">A</option><option id="b" selected>B</option></select><input type="radio" id="c" checked>');
        $xpath = new \DOMXPath($document);

        $checked = [];
        foreach ($xpath->query($translator->cssToXPath(':checked')) as $node) {
            $checked[] = $node->getAttribute('id');
        }

        $this->assertSame(['b', 'c'], $checked);
    }

    public function testNamespacedElementWithStructuralPseudoClass()
    {
        $document = new \DOMDocument();
        $document->loadXML('<feed xmlns="http://www.w3.org/2005/Atom"><title/><entry id="first"/><entry id="last"/></feed>');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');
        $translator = new Translator();

        $this->assertSame('first', $xpath->query($translator->cssToXPath('atom|entry:nth-child(2)'))->item(0)?->getAttribute('id'));
        $this->assertSame('first', $xpath->query($translator->cssToXPath('atom|title + atom|entry'))->item(0)?->getAttribute('id'));
        $this->assertSame('last', $xpath->query($translator->cssToXPath('atom|feed > :not(atom|title):last-child'))->item(0)?->getAttribute('id'));
    }

    public static function getXpathLiteralTestData()
    {
        return [
            ['foo', "'foo'"],
            ["foo's bar", '"foo\'s bar"'],
            ["foo's \"middle\" bar", 'concat(\'foo\', "\'", \'s "middle" bar\')'],
            ["foo's 'middle' \"bar\"", 'concat(\'foo\', "\'", \'s \', "\'", \'middle\', "\'", \' "bar"\')'],
        ];
    }

    public static function getCssToXPathTestData()
    {
        return [
            ['*', '*'],
            ['e', 'e'],
            ['*|e', 'e'],
            ['e|f', 'e:f'],
            ['e|f:first-child', '*/*[(self::e:f) and (position() = 1)]'],
            ['e|*:nth-child(2)', '*/*[(self::e:*) and (position() = 2)]'],
            ['e + f|g', 'e/following-sibling::*[1]/self::f:g'],
            ['e[foo]', 'e[@foo]'],
            ['e[foo|bar]', 'e[@foo:bar]'],
            ['e[foo="bar"]', "e[@foo = 'bar']"],
            ['e[foo="Bar" i]', "e[translate(@foo, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz') = 'bar']"],
            ['e[foo="Bar" s]', "e[@foo = 'Bar']"],
            ['e[foo="" i]', "e[@foo = '']"],
            ['e[foo~="bar"]', "e[@foo and contains(concat(' ', normalize-space(@foo), ' '), ' bar ')]"],
            ['e[foo^="bar"]', "e[@foo and starts-with(@foo, 'bar')]"],
            ['e[foo$="bar"]', "e[@foo and substring(@foo, string-length(@foo) - string-length('bar') + 1) = 'bar']"],
            ['e[foo*="bar"]', "e[@foo and contains(@foo, 'bar')]"],
            ['e[foo!="bar"]', "e[not(@foo) or @foo != 'bar']"],
            ['e[foo!="bar"][foo!="baz"]', "e[(not(@foo) or @foo != 'bar') and (not(@foo) or @foo != 'baz')]"],
            ['e[foo~="0"]', "e[@foo and contains(concat(' ', normalize-space(@foo), ' '), ' 0 ')]"],
            ['e[foo~="bar baz"]', 'e[0]'],
            ['e[foo~="bar\9 baz"]', 'e[0]'],
            ['e[foo^="0"]', "e[@foo and starts-with(@foo, '0')]"],
            ['e[foo$="0"]', "e[@foo and substring(@foo, string-length(@foo) - string-length('0') + 1) = '0']"],
            ['e[foo*="0"]', "e[@foo and contains(@foo, '0')]"],
            ['e[foo!="0"]', "e[not(@foo) or @foo != '0']"],
            ['e[a][b][c][d]', 'e[(((@a) and (@b)) and (@c)) and (@d)]'],
            ['e[a]:not([b]):not([c])', 'e[((@a) and (not(@b))) and (not(@c))]'],
            ['e[a][b] > f[c][d] ~ g[e]', 'e[(@a) and (@b)]/f[(@c) and (@d)]/following-sibling::g[@e]'],
            ['e[hreflang|="en"]', "e[@hreflang and (@hreflang = 'en' or starts-with(@hreflang, 'en-'))]"],
            ['e:nth-child(1)', "*/*[(name() = 'e') and (position() = 1)]"],
            ['e:nth-last-child(1)', "*/*[(name() = 'e') and (position() = last() - 0)]"],
            ['e:nth-last-child(2n+2)', "*/*[(name() = 'e') and (last() - position() - 1 >= 0 and (last() - position() - 1) mod 2 = 0)]"],
            ['e:nth-of-type(1)', '*/e[position() = 1]'],
            ['e:nth-last-of-type(1)', '*/e[position() = last() - 0]'],
            ['div e:nth-last-of-type(1) .aclass', "div/descendant-or-self::*/e[position() = last() - 0]/descendant::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' aclass ')]"],
            ['e:first-child', "*/*[(name() = 'e') and (position() = 1)]"],
            ['e:last-child', "*/*[(name() = 'e') and (position() = last())]"],
            ['e:first-child:last-child', "*/*[((name() = 'e') and (position() = 1)) and (position() = last())]"],
            ['f > e:first-of-type:nth-last-of-type(1)', 'f/e[(position() = 1) and (position() = last() - 0)]'],
            ['e:first-of-type:nth-child(2)', "*/*[((not(preceding-sibling::e[1])) and (name() = 'e')) and (position() = 2)]"],
            ['e[a]:first-of-type:first-child', "*/*[(((@a) and (not(preceding-sibling::e[1]))) and (name() = 'e')) and (position() = 1)]"],
            ['e:first-child:first-of-type', "*/*[((name() = 'e') and (position() = 1)) and (not(preceding-sibling::e[1]))]"],
            ['e:last-child:only-of-type', "*/*[((name() = 'e') and (position() = last())) and (count(preceding-sibling::e)=0 and count(following-sibling::e)=0)]"],
            ['e:nth-child(2):nth-last-of-type(1)', "*/*[((name() = 'e') and (position() = 2)) and (not(following-sibling::e[1]))]"],
            ['e:first-of-type', '*/e[position() = 1]'],
            ['e:last-of-type', '*/e[position() = last()]'],
            ['e:only-child', "*/*[(name() = 'e') and (last() = 1)]"],
            ['e:only-of-type', 'e[count(preceding-sibling::e)=0 and count(following-sibling::e)=0]'],
            ['e:empty', 'e[not(*) and not(string-length())]'],
            ['e:EmPTY', 'e[not(*) and not(string-length())]'],
            ['e:root', 'e[not(parent::*)]'],
            ['e:hover', 'e[0]'],
            ['e:hover.foo', "e[(0) and (@class and contains(concat(' ', normalize-space(@class), ' '), ' foo '))]"],
            ['e:not(:hover)', 'e[not(0)]'],
            ['e:contains("foo")', "e[contains(string(.), 'foo')]"],
            ['e:ConTains(foo)', "e[contains(string(.), 'foo')]"],
            ['e.warning', "e[@class and contains(concat(' ', normalize-space(@class), ' '), ' warning ')]"],
            ['e#myid', "e[@id = 'myid']"],
            ['e:not(:nth-child(odd))', 'e[not((count(preceding-sibling::*) + 1) - 1 >= 0 and ((count(preceding-sibling::*) + 1) - 1) mod 2 = 0)]'],
            ['e:not(e:last-of-type)', "e[not((not(following-sibling::e[1])) and (name() = 'e'))]"],
            ['e:not(:only-child)', 'e[not(not(preceding-sibling::*[1]) and not(following-sibling::*[1]))]'],
            ['e:not(:nth-last-child(2n+1))', 'e[not(count(following-sibling::*) >= 0 and (count(following-sibling::*)) mod 2 = 0)]'],
            ['e:not([foo="position()"]:first-child)', "e[not((@foo = 'position()') and (not(preceding-sibling::*[1])))]"],
            ['e:not(:nth-of-type(2))', 'e[not((count(preceding-sibling::e) + 1) = 2)]'],
            ['e:first-child:not(:nth-of-type(2))', "*/*[((name() = 'e') and (position() = 1)) and (not((count(preceding-sibling::e) + 1) = 2))]"],
            ['e:not(:first-of-type)', 'e[not(not(preceding-sibling::e[1]))]'],
            ['e:not(:only-of-type)', 'e[not(count(preceding-sibling::e)=0 and count(following-sibling::e)=0)]'],
            ['e:not(f, [foo])', "e[not((name() = 'f') or (@foo))]"],
            ['e:not(f > e)', "e[not((name() = 'e') and (parent::*[name() = 'f']))]"],
            ['e:not(:not([foo]))', 'e[not(not(@foo))]'],
            ['e:not(:first-of-type, [foo])', 'e[not((not(preceding-sibling::e[1])) or (@foo))]'],
            ['e:nOT(*)', 'e[0]'],
            ['e f', 'e/descendant::f'],
            ['e > f', 'e/f'],
            ['e + f', 'e/following-sibling::*[1]/self::f'],
            ['e + f.c', "e/following-sibling::*[1]/self::f[@class and contains(concat(' ', normalize-space(@class), ' '), ' c ')]"],
            ['e + *', 'e/following-sibling::*[1]/self::*'],
            ['e + f + g', 'e/following-sibling::*[1]/self::f/following-sibling::*[1]/self::g'],
            ['e|f + e|g', 'e:f/following-sibling::*[1]/self::e:g'],
            ['e + f:last-child', "e/following-sibling::*[1]/self::*[(name() = 'f') and (not(following-sibling::*[1]))]"],
            ['e + f:nth-child(3)', "e/following-sibling::*[1]/self::*[(name() = 'f') and ((count(preceding-sibling::*) + 1) = 3)]"],
            ['e ~ f', 'e/following-sibling::f'],
            ['e ~ f:first-child', "e/following-sibling::*[(name() = 'f') and (not(preceding-sibling::*[1]))]"],
            ['e ~ f:first-of-type', 'e/following-sibling::f[not(preceding-sibling::f[1])]'],
            ['div#container p', "div[@id = 'container']/descendant::p"],
            [':scope > div[dataimg="<testmessage>"]', "*[1]/div[@dataimg = '<testmessage>']"],
            [':scope', '*[1]'],
            ['e:is(f > e)', "e[(name() = 'e') and (parent::*[name() = 'f'])]"],
            ['e:where(f e, f + e, f ~ *, * + e)', "e[((name() = 'e') and (ancestor::*[name() = 'f'])) or ((name() = 'e') and (preceding-sibling::*[1]/self::*[name() = 'f'])) or (preceding-sibling::*[name() = 'f'][1]) or ((name() = 'e') and (preceding-sibling::*[1]))]"],
            ['e:is(:first-child)', 'e[not(preceding-sibling::*[1])]'],
            ['e:is(f:last-child > :nth-child(2n))', "e[((count(preceding-sibling::*) + 1) >= 0 and ((count(preceding-sibling::*) + 1)) mod 2 = 0) and (parent::*[(name() = 'f') and (not(following-sibling::*[1]))])]"],
            ['e:is(*, .foo)', 'e'],
            ['e:is(section, article) h1', "e[(name() = 'section') or (name() = 'article')]/descendant::h1"],
            ['e:where(section, article) h1', "e[(name() = 'section') or (name() = 'article')]/descendant::h1"],
            ['[hidden]:where(:is(span))', "*[(@hidden) and (name() = 'span')]"],
            ['[hidden]:where(:not(span))', "*[(@hidden) and (not(name() = 'span'))]"],
            ['[hidden]:is(span, div)', "*[(@hidden) and ((name() = 'span') or (name() = 'div'))]"],
            ['[hidden]:where(:not([hidden=until-found]))', "*[(@hidden) and (not(@hidden = 'until-found'))]"],
            ['div:has(> .foo)', "div[./*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]]"],
            ['div:has(~ .foo)', "div[following-sibling::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]]"],
            ['div:has(+ .foo)', "div[following-sibling::*[1]/self::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]]"],
            ['div:has(+ p)', 'div[following-sibling::*[1]/self::p[1]]'],
            ['div:has(+ p ~ .foo)', "div[following-sibling::*[1]/self::p/following-sibling::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]]"],
            ['div:has(+ p:last-child)', "div[following-sibling::*[1]/self::*[(name() = 'p') and (not(following-sibling::*[1]))][1]]"],
            ['div:has(~ p:nth-child(2))', "div[following-sibling::*[(name() = 'p') and ((count(preceding-sibling::*) + 1) = 2)][1]]"],
            ['div:has(.foo)', "div[descendant-or-self::*/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]]"],
            ['div:has(#bar)', "div[descendant-or-self::*/*[@id = 'bar'][1]]"],
            ['div:has([data-x])', 'div[descendant-or-self::*/*[@data-x][1]]'],
            ['div:has(.foo .bar)', "div[descendant-or-self::*/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]/descendant::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' bar ')][1]]"],
            ['div:has(:not(.foo))', "div[descendant-or-self::*/*[not(@class and contains(concat(' ', normalize-space(@class), ' '), ' foo '))][1]]"],
            ['div:has(> .foo > .bar)', "div[./*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' bar ')][1]]"],
            ['div:has(.foo, .bar)', "div[(descendant-or-self::*/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]) or (descendant-or-self::*/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' bar ')][1])]"],
            ['div:has(> .foo, + .bar)', "div[(./*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')][1]) or (following-sibling::*[1]/self::*[@class and contains(concat(' ', normalize-space(@class), ' '), ' bar ')][1])]"],
            ['div:has(:scope > a)', 'div[self::*/a[1]]'],
            ['div:has(p:first-child)', "div[descendant-or-self::*/*[(name() = 'p') and (position() = 1)][1]]"],
            ['div:has(b):first-child', "*/*[((descendant-or-self::*/b[1]) and (name() = 'div')) and (position() = 1)]"],
            ['div:has(span:has(b):first-child)', "div[descendant-or-self::*/*[((descendant-or-self::*/b[1]) and (name() = 'span')) and (position() = 1)][1]]"],
        ];
    }

    public static function getOfTypeWithoutTypeTestData(): iterable
    {
        yield ['*:first-of-type', '"*:first-of-type" is not implemented.'];
        yield ['*:last-of-type', '"*:last-of-type" is not implemented.'];
        yield ['*:nth-of-type(2)', '"*:nth-of-type()" is not implemented.'];
        yield ['p > :nth-of-type(2)', '"*:nth-of-type()" is not implemented.'];
        yield ['*:nth-last-of-type(2)', '"*:nth-last-of-type()" is not implemented.'];
        yield [':is(:nth-of-type(2))', '"*:nth-of-type()" is not implemented.'];
        yield ['e:is(:nth-of-type(2) + e)', '"*:nth-of-type()" is not implemented.'];
    }

    public static function provideLongChains(): iterable
    {
        // the parser rejects selectors that are that long, so the trees are built by hand
        yield 'a:is(.b .b ... c)' => [static function (int $classes) {
            $tree = new ClassNode(new ElementNode(), 'b');
            for ($i = 1; $i < $classes; ++$i) {
                $tree = new CombinedSelectorNode($tree, ' ', new ClassNode(new ElementNode(), 'b'));
            }

            return new MatchingNode(new ElementNode(null, 'a'), [new SelectorNode(new CombinedSelectorNode($tree, ' ', new ElementNode(null, 'c')))]);
        }, 20000];

        yield 'a.b.b...' => [static function (int $classes) {
            $tree = new ElementNode(null, 'a');
            for ($i = 0; $i < $classes; ++$i) {
                $tree = new ClassNode($tree, 'b');
            }

            return $tree;
        }, 30000];

        yield 'a a.b a.b...' => [static function (int $classes) {
            $tree = new ElementNode(null, 'a');
            for ($i = 0; $i < $classes; ++$i) {
                $tree = new CombinedSelectorNode($tree, ' ', new ClassNode(new ElementNode(null, 'a'), 'b'));
            }

            return $tree;
        }, 22000];

        yield 'a:not(.b):not(.b)...' => [static function (int $classes) {
            $tree = new ElementNode(null, 'a');
            for ($i = 0; $i < $classes; ++$i) {
                $tree = new NegationNode($tree, new ClassNode(new ElementNode(), 'b'));
            }

            return $tree;
        }, 20000];

        yield 'a.b:not(:first-of-type)...' => [static function (int $classes) {
            $tree = new ElementNode(null, 'a');
            for ($i = 0; $i < $classes; ++$i) {
                $tree = new NegationNode(new ClassNode($tree, 'b'), new PseudoNode(new ElementNode(), 'first-of-type'));
            }

            return $tree;
        }, 20000];
    }

    public static function getXmlLangTestData()
    {
        return [
            [':lang("EN")', ['first', 'second', 'third', 'fourth']],
            [':lang("en-us")', ['second', 'fourth']],
            [':lang(en-nz)', ['third']],
            [':lang(fr)', ['fifth']],
            [':lang(ru)', ['sixth']],
            [":lang('ZH')", ['eighth']],
            [':lang(de) :lang(zh)', ['eighth']],
            [':lang(en), :lang(zh)', ['first', 'second', 'third', 'fourth', 'eighth']],
            [':lang(es)', []],
        ];
    }

    public static function getHtmlIdsTestData()
    {
        return [
            ['div', ['outer-div', 'li-div', 'foobar-div']],
            ['DIV', ['outer-div', 'li-div', 'foobar-div']],  // case-insensitive in HTML
            ['div, div div', ['outer-div', 'li-div', 'foobar-div']],
            ['a[name]', ['name-anchor']],
            ['a[NAme]', ['name-anchor']], // case-insensitive in HTML:
            ['a[rel]', ['tag-anchor', 'nofollow-anchor']],
            ['a[rel="tag"]', ['tag-anchor']],
            ['a[href*="localhost"]', ['tag-anchor']],
            ['a[href*=""]', []],
            ['a[href^="http"]', ['tag-anchor', 'nofollow-anchor']],
            ['a[href^="http:"]', ['tag-anchor']],
            ['a[href^=""]', []],
            ['area[coords*="0"]', ['area-href']],
            ['a[href$="org"]', ['nofollow-anchor']],
            ['a[title$="é"]', ['tag-anchor']],
            ['a[href$=""]', []],
            ['div[foobar~="bc"]', ['foobar-div']],
            ['div[foobar~="cde"]', ['foobar-div']],
            ['[foobar~="ab bc"]', []],
            ['[foobar~=""]', []],
            ['[foobar~=" \t"]', []],
            ['div[foobar~="cd"]', []],
            ['*[lang|="En"]', ['second-li']],
            ['[lang|="En-us"]', ['second-li']],
            // Attribute values are case-sensitive
            ['*[lang|="en"]', []],
            ['[lang|="en-US"]', []],
            ['*[lang|="e"]', []],
            // ... :lang() is not.
            [':lang("EN")', ['second-li', 'li-div']],
            ['*:lang(en-US)', ['second-li', 'li-div']],
            [':lang("e")', []],
            ['li:nth-child(3)', ['third-li']],
            ['li:nth-child(10)', []],
            ['li:nth-child(2n)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-child(even)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-child(2n+0)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-child(+2n+1)', ['first-li', 'third-li', 'fifth-li', 'seventh-li']],
            ['li:nth-child(odd)', ['first-li', 'third-li', 'fifth-li', 'seventh-li']],
            ['li:nth-child(ODD)', ['first-li', 'third-li', 'fifth-li', 'seventh-li']],
            ['li:nth-last-child(2N+1)', ['first-li', 'third-li', 'fifth-li', 'seventh-li']],
            ['li:nth-child(2n+4)', ['fourth-li', 'sixth-li']],
            ['li:nth-child(3n+1)', ['first-li', 'fourth-li', 'seventh-li']],
            ['li:nth-child(n)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-child(n-1)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-child(n+1)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-child(n+3)', ['third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-child(-n)', []],
            ['li:nth-child(-n-1)', []],
            ['li:nth-child(-n+1)', ['first-li']],
            ['li:nth-child(-n+3)', ['first-li', 'second-li', 'third-li']],
            ['li:nth-child(0n+1)', ['first-li']],
            ['li:nth-child(0n)', []],
            ['li:nth-last-child(0)', []],
            ['li:nth-last-child(2n)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-last-child(even)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-last-child(2n+2)', ['second-li', 'fourth-li', 'sixth-li']],
            ['li:nth-last-child(n)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-last-child(n-1)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-last-child(n-3)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-last-child(n+1)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:nth-last-child(n+3)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li']],
            ['li:nth-last-child(-n)', []],
            ['li:nth-last-child(-n-1)', []],
            ['li:nth-last-child(-n+1)', ['seventh-li']],
            ['li:nth-last-child(-n+3)', ['fifth-li', 'sixth-li', 'seventh-li']],
            ['ol:first-of-type', ['first-ol']],
            ['ol:nth-child(4)', ['first-ol']],
            ['ol:nth-of-type(2)', ['second-ol']],
            ['ol:nth-last-of-type(1)', ['second-ol']],
            ['span:only-child', ['foobar-span', 'no-siblings-of-any-type']],
            ['div > span:first-child:last-child', ['foobar-span']],
            ['ol > li:first-child:nth-child(1)', ['first-li']],
            ['em:first-of-type:nth-child(2)', ['p-em']],
            ['b:last-of-type:nth-child(3)', ['p-b2']],
            ['em:nth-child(2):first-of-type', ['p-em']],
            ['b:nth-child(3):last-of-type', ['p-b2']],
            ['em:nth-child(2):only-of-type', ['p-em']],
            ['b:nth-child(3):only-of-type', []],
            ['em:nth-child(2):nth-of-type(1)', ['p-em']],
            ['b:first-child:nth-last-of-type(2)', ['p-b']],
            ['li div:only-child', ['li-div']],
            ['div *:only-child', ['li-div', 'foobar-span']],
            ['p:only-of-type', ['paragraph']],
            [':only-of-type', ['html', 'li-div', 'foobar-span', 'no-siblings-of-any-type']],
            ['div#foobar-div :only-of-type', ['foobar-span']],
            ['a:empty', ['name-anchor']],
            ['a:EMpty', ['name-anchor']],
            ['li:empty', ['third-li', 'fourth-li', 'fifth-li', 'sixth-li']],
            [':root', ['html']],
            ['html:root', ['html']],
            ['li:root', []],
            ['* :root', []],
            ['*:contains("link")', ['html', 'nil', 'outer-div', 'tag-anchor', 'nofollow-anchor']],
            [':CONtains("link")', ['html', 'nil', 'outer-div', 'tag-anchor', 'nofollow-anchor']],
            ['*:contains("LInk")', []],  // case-sensitive
            ['*:contains("e")', ['html', 'nil', 'outer-div', 'first-ol', 'first-li', 'paragraph', 'p-em']],
            ['*:contains("E")', []],  // case-sensitive
            ['.a', ['first-ol']],
            ['.b', ['first-ol']],
            ['*.a', ['first-ol']],
            ['ol.a', ['first-ol']],
            ['.c', ['first-ol', 'third-li', 'fourth-li']],
            ['*.c', ['first-ol', 'third-li', 'fourth-li']],
            ['ol *.c', ['third-li', 'fourth-li']],
            ['ol li.c', ['third-li', 'fourth-li']],
            ['li ~ li.c', ['third-li', 'fourth-li']],
            ['ol > li.c', ['third-li', 'fourth-li']],
            ['#first-li', ['first-li']],
            ['li#first-li', ['first-li']],
            ['*#first-li', ['first-li']],
            ['li div', ['li-div']],
            ['li > div', ['li-div']],
            ['div div', ['li-div']],
            ['div > div', []],
            ['div>.c', ['first-ol']],
            ['div > .c', ['first-ol']],
            ['div + div', ['foobar-div']],
            ['a + a', ['tag-anchor', 'nofollow-anchor']],
            ['a + a + a', ['nofollow-anchor']],
            ['a + .a', ['first-ol']],
            ['li + li.c', ['third-li', 'fourth-li']],
            ['li + :last-child', ['seventh-li']],
            ['li + li:nth-child(3)', ['third-li']],
            ['li ~ li:first-child', []],
            ['li ~ li:nth-last-child(2)', ['sixth-li']],
            ['ol ~ ol:first-of-type', []],
            ['a ~ :nth-child(4)', ['first-ol']],
            ['a ~ a', ['tag-anchor', 'nofollow-anchor']],
            ['a[rel="tag"] ~ a', ['nofollow-anchor']],
            ['ol#first-ol li:last-child', ['seventh-li']],
            ['ol#first-ol *:last-child', ['li-div', 'seventh-li']],
            ['#outer-div:first-child', ['outer-div']],
            ['#outer-div :first-child', ['name-anchor', 'first-li', 'li-div', 'p-b', 'checkbox-fieldset-disabled', 'area-href']],
            ['a[href]', ['tag-anchor', 'nofollow-anchor']],
            [':not(*)', []],
            ['a:not([href])', ['name-anchor']],
            ['a:not(#name-anchor, [rel~="nofollow"])', ['tag-anchor']],
            ['a:not(#name-anchor, *)', []],
            ['a:not(#name-anchor + a)', ['name-anchor', 'nofollow-anchor']],
            ['a:not(:not(#name-anchor))', ['name-anchor']],
            ['li:not(:first-of-type, :nth-of-type(n+4))', ['second-li', 'third-li']],
            ['div:not(:first-child)', ['foobar-div']],
            ['div:not(div:last-of-type)', ['outer-div']],
            ['div:not(:nth-of-type(1))', ['foobar-div']],
            ['ol:nth-child(4):not(:nth-of-type(1))', []],
            ['li:not(:first-of-type)', ['second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['ol:not(:last-of-type)', ['first-ol']],
            ['ol:not(:nth-last-of-type(1))', ['first-ol']],
            ['em:not(:only-of-type)', []],
            ['b:not(:only-of-type)', ['p-b', 'p-b2']],
            ['a:not(*):first-child', []],
            ['a:hover[name]', []],
            ['a:not(:hover)', ['name-anchor', 'tag-anchor', 'nofollow-anchor']],
            ['ol :Not(li[class])', ['first-li', 'second-li', 'li-div', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['li:is(ul > li)', []],
            ['a:is(div > a ~ a)', ['tag-anchor', 'nofollow-anchor']],
            ['div:is(:first-child)', ['outer-div', 'li-div']],
            ['li:is(*, #first-li)', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            ['input:is(:nth-of-type(1))', ['checkbox-unchecked', 'checkbox-fieldset-disabled']],
            ['input:is(:nth-of-type(1):not([disabled]))', ['checkbox-unchecked', 'checkbox-fieldset-disabled']],
            ['input:where(:nth-of-type(1):is([type]))', ['checkbox-unchecked', 'checkbox-fieldset-disabled']],
            ['ol:nth-child(4):is(:nth-of-type(1))', ['first-ol']],
            ['ol:where(:not(.a)):nth-last-child(2):is(:nth-of-type(2))', ['second-ol']],
            ['ol:is(.a):where(:nth-of-type(1))', ['first-ol']],
            ['li:is(:first-of-type)', ['first-li']],
            ['ol:where(:last-of-type)', ['second-ol']],
            ['ol:is(:nth-last-of-type(2))', ['first-ol']],
            ['em:is(:only-of-type)', ['p-em']],
            ['b:where(:only-of-type)', []],
            ['b:is(:not(:nth-of-type(1)))', ['p-b2']],
            ['b:not(:is(:nth-of-type(1)))', ['p-b2']],
            ['li:is(li + :nth-of-type(3))', ['third-li']],
            ['b:is(:is(:last-of-type))', ['p-b2']],
            [':is(#first-li, #second-li)', ['first-li', 'second-li']],
            ['a:is(#name-anchor, #tag-anchor)', ['name-anchor', 'tag-anchor']],
            [':is(.c)', ['first-ol', 'third-li', 'fourth-li']],
            ['a:is(:not(#name-anchor))', ['tag-anchor', 'nofollow-anchor']],
            ['a:not(:is(#name-anchor))', ['tag-anchor', 'nofollow-anchor']],
            [':where(#first-li, #second-li)', ['first-li', 'second-li']],
            ['a:where(#name-anchor, #tag-anchor)', ['name-anchor', 'tag-anchor']],
            [':where(.c)', ['first-ol', 'third-li', 'fourth-li']],
            ['a:where(:not(#name-anchor))', ['tag-anchor', 'nofollow-anchor']],
            ['a:not(:where(#name-anchor))', ['tag-anchor', 'nofollow-anchor']],
            ['a:where(:is(#name-anchor), :where(#tag-anchor))', ['name-anchor', 'tag-anchor']],
            ['li:has(div, [foobar])', ['second-li']],
            ['ol:has(> li[lang], > .nonexistent)', ['first-ol']],
            ['li:has(.c)', []],
            ['ol:has(li:first-child)', ['first-ol']],
            ['li:has(div):nth-child(2)', ['second-li']],
            ['ol:has(li:has(div):nth-child(2))', ['first-ol']],
            ['a:has(+ a)', ['name-anchor', 'tag-anchor']],
            ['li:has(+ li.c)', ['second-li', 'third-li']],
            ['li:has(+ :last-child)', ['sixth-li']],
            ['li:has(+ li:nth-child(3))', ['second-li']],
            ['a:has(+ a:first-child)', []],
            ['a:has(~ a:nth-child(3))', ['name-anchor', 'tag-anchor']],
            ['b:has(~ b:nth-of-type(2))', ['p-b']],
            ['li:has(div):not(:first-of-type)', ['second-li']],
            ['b:has(~ b):not(:last-of-type)', ['p-b']],
            ['li:is(:has(div):nth-of-type(2))', ['second-li']],
            ['ol:where(:has(> li):first-of-type)', ['first-ol']],
            ['li:is()', []],
            ['li:where()', []],
            ['li:is(::before)', []],
            ['li:is(#first-li, ::before)', ['first-li']],
            ['li:where(::after, #second-li)', ['second-li']],
            ['li:not(:is(::before))', ['first-li', 'second-li', 'third-li', 'fourth-li', 'fifth-li', 'sixth-li', 'seventh-li']],
            // HTML-specific
            [':link', ['link-href', 'tag-anchor', 'nofollow-anchor', 'area-href']],
            [':any-link', ['tag-anchor', 'nofollow-anchor', 'area-href']],
            [':visited', []],
            [':enabled', ['link-href', 'tag-anchor', 'nofollow-anchor', 'checkbox-unchecked', 'text-checked', 'checkbox-checked', 'area-href']],
            [':disabled', ['checkbox-disabled', 'checkbox-disabled-checked', 'fieldset', 'checkbox-fieldset-disabled']],
            [':checked', ['checkbox-checked', 'checkbox-disabled-checked']],
        ];
    }

    public static function getHtmlShakespearTestData()
    {
        return [
            ['*', 246],
            ['div:contains(CELIA)', 26],
            ['div:only-child', 22], // ?
            ['div:nth-child(even)', 106],
            ['div:nth-child(2n)', 106],
            ['div:nth-child(odd)', 137],
            ['div:nth-child(2n+1)', 137],
            ['div:nth-child(n)', 243],
            ['div:last-child', 53],
            ['div:first-child', 51],
            ['div > div', 242],
            ['div + div', 190],
            ['div ~ div', 190],
            ['body', 1],
            ['body div', 243],
            ['div', 243],
            ['div div', 242],
            ['div div div', 241],
            ['div, div, div', 243],
            ['div, a, span', 243],
            ['.dialog', 51],
            ['div.dialog', 51],
            ['div .dialog', 51],
            ['div.character, div.dialog', 99],
            ['div.direction.dialog', 0],
            ['div.dialog.direction', 0],
            ['div.dialog.scene', 1],
            ['div.scene.scene', 1],
            ['div.scene .scene', 0],
            ['div.direction .dialog ', 0],
            ['div .dialog .direction', 4],
            ['div.dialog .dialog .direction', 4],
            ['#speech5', 1],
            ['div#speech5', 1],
            ['div #speech5', 1],
            ['div.scene div.dialog', 49],
            ['div#scene1 div.dialog div', 142],
            ['#scene1 #speech1', 1],
            ['div[class]', 103],
            ['div[class=dialog]', 50],
            ['div[class^=dia]', 51],
            ['div[class$=log]', 50],
            ['div[class*=sce]', 1],
            ['div[class|=dialog]', 50], // ? Seems right
            ['div[class!=madeup]', 243], // ? Seems right
            ['div[class~=dialog]', 51], // ? Seems right
            [':scope > div', 1],
            [':scope > div > div[class=dialog]', 1],
            [':scope > div div', 242],
            ['div:is(div#test .dialog) .direction', 4],
        ];
    }
}
