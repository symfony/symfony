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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Error\Notice;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\DomCrawler\Image;
use Symfony\Component\DomCrawler\Link;

class CrawlerTest extends TestCase
{
    public static function getDoctype(): string
    {
        return '<!DOCTYPE html>';
    }

    protected function createCrawler($node = null, ?string $uri = null, ?string $baseHref = null)
    {
        return new Crawler($node, $uri, $baseHref);
    }

    public function testConstructor()
    {
        $crawler = $this->createCrawler();
        $this->assertCount(0, $crawler, '__construct() returns an empty crawler');

        $doc = $this->createDomDocument();
        $node = $doc->createElement('test');

        $crawler = $this->createCrawler($node);
        $this->assertCount(1, $crawler, '__construct() takes a node as a first argument');
    }

    public function testGetUri()
    {
        $uri = 'http://symfony.com';
        $crawler = $this->createCrawler(null, $uri);
        $this->assertEquals($uri, $crawler->getUri());
    }

    public function testGetBaseHref()
    {
        $baseHref = 'http://symfony.com';
        $crawler = $this->createCrawler(null, null, $baseHref);
        $this->assertEquals($baseHref, $crawler->getBaseHref());
    }

    public function testAdd()
    {
        $crawler = $this->createCrawler();
        $crawler->add($this->createDomDocument());
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->add() adds nodes from a \DOMDocument');

        $crawler = $this->createCrawler();
        $crawler->add($this->createNodeList());
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->add() adds nodes from a \DOMNodeList');

        $list = [];
        foreach ($this->createNodeList() as $node) {
            $list[] = $node;
        }
        $crawler = $this->createCrawler();
        $crawler->add($list);
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->add() adds nodes from an array of nodes');

        $crawler = $this->createCrawler();
        $crawler->add($this->createNodeList()->item(0));
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->add() adds nodes from a \DOMNode');

        $crawler = $this->createCrawler();
        $crawler->add($this->getDoctype().'<html><body>Foo</body></html>');
        $this->assertEquals('Foo', $crawler->filterXPath('//body')->text(), '->add() adds nodes from a string');
    }

    public function testAddMultipleDocumentNode()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Attaching DOM nodes from multiple documents in the same crawler is forbidden.');
        $crawler = $this->createTestCrawler();
        $crawler->addHtmlContent($this->getDoctype().'<html><div class="foo"></html>', 'UTF-8');
    }

    public function testAddHtmlContent()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($this->getDoctype().'<html><div class="foo"></html>', 'UTF-8');

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addHtmlContent() adds nodes from an HTML string');
    }

    public function testHtmlCopyPreservesTextAndSiblingOrder()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent('<html><body><p id="a">A &amp; B &lt;x&gt;</p><p></p><p>one<!--two--><b>three</b>four</p></body></html><!--outside-->');

        $this->assertSame(['A & B <x>', '', 'onethreefour'], $crawler->filterXPath('//p')->extract(['_text']));
        $this->assertSame('one<!--two--><b>three</b>four', $crawler->filterXPath('//p')->last()->html());
        $document = $crawler->getNode(0)->ownerDocument;
        $this->assertSame('A & B <x>', $document->getElementById('a')->textContent);
        $this->assertNull($document->documentElement->nextSibling);
    }

    public function testAddHtmlContentWithBaseTag()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($this->getDoctype().'<html><head><base href="http://symfony.com"></head><a href="/contact"></a></html>', 'UTF-8');

        $this->assertEquals('http://symfony.com', $crawler->filterXPath('//base')->attr('href'), '->addHtmlContent() adds nodes from an HTML string');
        $this->assertEquals('http://symfony.com/contact', $crawler->filterXPath('//a')->link()->getUri(), '->addHtmlContent() adds nodes from an HTML string');
    }

    #[RequiresPhpExtension('mbstring')]
    public function testAddHtmlContentCharset()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($this->getDoctype().'<html><div class="foo">Tiếng Việt</html>', 'UTF-8');

        $this->assertEquals('Tiếng Việt', $crawler->filterXPath('//div')->text());
    }

    public function testAddHtmlContentInvalidBaseTag()
    {
        $crawler = $this->createCrawler(null, 'http://symfony.com');
        $crawler->addHtmlContent($this->getDoctype().'<html><head><base target="_top"></head><a href="/contact"></a></html>', 'UTF-8');

        $this->assertEquals('http://symfony.com/contact', current($crawler->filterXPath('//a')->links())->getUri(), '->addHtmlContent() correctly handles a non-existent base tag href attribute');
    }

    #[RequiresPhpExtension('mbstring')]
    public function testAddHtmlContentCharsetGbk()
    {
        $crawler = $this->createCrawler();
        // gbk encode of <html><p>中文</p></html>
        $crawler->addHtmlContent($this->getDoctype().base64_decode('PGh0bWw+PHA+1tDOxDwvcD48L2h0bWw+'), 'gbk');

        $this->assertEquals('中文', $crawler->filterXPath('//p')->text());
    }

    #[RequiresPhpExtension('mbstring')]
    public function testAddHtmlContentWithUnclosedFormattingElements()
    {
        $html = '<p>';
        for ($i = 0; $i < 400; ++$i) {
            $html .= '<b id='.$i.'>';
        }
        $html .= str_repeat('<p>x', 1000);

        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($html);
        $this->assertCount(400, $crawler->filterXPath('//b'));

        $crawler = $this->createCrawler();
        $crawler->addHtmlContent(mb_convert_encoding($html, 'UTF-16LE', 'UTF-8'), 'UTF-16LE');
        $this->assertCount(400, $crawler->filterXPath('//b'));

        $crawler = $this->createCrawler();
        $crawler->addContent('<meta charset="ISO-2022-JP">'.str_replace('<b', "<\e(Bb", $html));
        $this->assertCount(400, $crawler->filterXPath('//b'));
    }

    public function testAddHtmlContentKeepsFormattingElements()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent('<p><B class="a"><i title="<b>x</b>">y</i></B> <A href="/"><u>z</u></a><textarea><b></textarea><!-- <b> --><script>"</b>"</script></p>');

        $this->assertSame('<b class="a"><i title="&lt;b&gt;x&lt;/b&gt;">y</i></b> <a href="/"><u>z</u></a><textarea>&lt;b&gt;</textarea><!-- <b> --><script>"</b>"</script>', $crawler->filterXPath('//p')->html());

        $crawler = $this->createCrawler();
        $crawler->addHtmlContent('<p><a href="1">x<a href="2">y</a>');

        $this->assertSame('<a href="1">x</a><a href="2">y</a>', $crawler->filterXPath('//p')->html());

        $crawler = $this->createCrawler();
        $crawler->addHtmlContent('<p><b c</strong></p>');

        $this->assertSame('<b strong=""></b>', $crawler->filterXPath('//p')->html());
    }

    public function testAddXmlContent()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($this->getDoctype().'<html><div class="foo"></div></html>', 'UTF-8');

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addXmlContent() adds nodes from an XML string');
    }

    public function testAddXmlContentDoesNotExpandExternalEntities()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent(
            '<?xml version="1.0"?>'
            .'<!DOCTYPE r [<!ENTITY xxe SYSTEM "file:///etc/hosts">]>'
            .'<r>&xxe;</r>'
        );

        $this->assertSame('', $crawler->text(''));
    }

    #[DataProvider('provideXmlContentWithMarkupDeclarations')]
    public function testAddXmlContentIgnoresDocumentsWithMarkupDeclarationsBeforeLibxml212(string $content)
    {
        if (\LIBXML_VERSION >= 21200) {
            $this->markTestSkipped('libxml 2.12+ limits the cost of entities and attribute defaults.');
        }

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($content);

        $this->assertCount(0, $crawler);
    }

    public static function provideXmlContentWithMarkupDeclarations(): iterable
    {
        yield 'internal entity' => ['<!DOCTYPE a [<!ENTITY x "xx">]><a>&x;</a>'];
        yield 'parameter entity' => ['<!DOCTYPE a [<!ENTITY % x "<!-- c -->"> %x;]><a/>'];
        yield 'attribute defaults' => ['<!DOCTYPE a [<!ATTLIST b c CDATA "d">]><a><b/></a>'];
        yield 'UTF-16' => [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE a [<!ENTITY x "xx">]><a>&x;</a>', 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16 after the encoding declaration' => ['<?xml version="1.0" encoding="UTF-16LE"'.mb_convert_encoding('?><!DOCTYPE a [<!ENTITY x "xx">]><a>&x;</a>', 'UTF-16LE', 'UTF-8')];
        yield 'UTF-32' => [mb_convert_encoding('<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x "xx">]><a>&x;</a>', 'UTF-32BE', 'UTF-8')];
        yield 'ISO-2022-JP' => ['<?xml version="1.0" encoding="ISO-2022-JP"?><!DOCTYPE a [<!ATT'."\e(B".'LIST b c CDATA "d">]><a><b/></a>'];
        yield 'ISO-2022-JP after a byte order mark' => ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="ISO-2022-JP"?><!DOCTYPE a [<!ENT'."\e(B".'ITY x "xx">]><a>&x;</a>'];
        yield 'ISO-2022-KR' => ['<?xml version="1.0" encoding="ISO-2022-KR"?>'."\e$)C".'<!DOCTYPE a [<!ENT'."\x0F".'ITY x "xx">]><a>&x;</a>'];
        yield 'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE a +AFsAPAAh-ENTITY x +ACI-xx+ACIAPgBdAD4APA-a+AD4AJg-x+ADsAPA-/a+AD4-'];
        yield 'EBCDIC after the encoding declaration' => ['<?xml version="1.0" encoding="IBM037"'."\x6F\x6E\x4C\x5A\xC4\xD6\xC3\xE3\xE8\xD7\xC5\x40\x81\x40\xBA\x4C\x5A\xC5\xD5\xE3\xC9\xE3\xE8\x40\xA7\x40\x7F\xA7\x7F\x6E\xBB\x6E\x4C\x81\x6E\x50\xA7\x5E\x4C\x61\x81\x6E"];
        yield 'EBCDIC' => ["\x4C\x6F\xA7\x94\x93\x40\xA5\x85\x99\xA2\x89\x96\x95\x7E\x7F\xF1\x4B\xF0\x7F\x6F\x6E\x4C\x81\x61\x6E"];
        yield 'contradicting encodings' => ["\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16BE"?><a/>', 'UTF-16LE', 'UTF-8')];
    }

    #[DataProvider('provideXmlContentWithByteOrderMarksInKeywords')]
    public function testAddXmlContentDoesNotParseDocumentsWithByteOrderMarksInKeywordsBeforeLibxml212(string $content)
    {
        if (\LIBXML_VERSION >= 21200) {
            $this->markTestSkipped('libxml 2.12+ limits the cost of entities and attribute defaults.');
        }

        $internalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $crawler = $this->createCrawler();
            $crawler->addXmlContent($content);

            $this->assertCount(0, $crawler);
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    public static function provideXmlContentWithByteOrderMarksInKeywords(): iterable
    {
        $utf32 = static fn (string $content): string => mb_convert_encoding($content, 'UTF-32BE', 'UTF-8');

        yield 'document type' => [$utf32('<!')."\0\0\xFE\xFF".$utf32('DOCTYPE a [<!ENTITY x "xx">]><a>&x;</a>')];
        yield 'attribute list' => [$utf32('<!DOCTYPE a [<!')."\0\0\xFE\xFF".$utf32('ATTLIST b c CDATA "d">]><a><b/></a>')];
        yield 'entity' => [$utf32('<?xml version="1.0"?><!DOCTYPE a [<!ENT')."\0\0\xFE\xFF".$utf32('ITY x "xx">]><a>&x;</a>')];
    }

    public function testAddXmlContentLoadsDocumentsWithMarkupDeclarationsSinceLibxml212()
    {
        if (\LIBXML_VERSION < 21200) {
            $this->markTestSkipped('Requires libxml 2.12+.');
        }

        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<!DOCTYPE a [<!ENTITY x "xx"><!ATTLIST b c CDATA "d">]><a>&x;<b/></a>');

        $this->assertSame('xx', $crawler->text());
    }

    #[DataProvider('provideAmplifyingXmlContent')]
    public function testAddXmlContentIgnoresAmplifyingDocuments(string $content)
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($content);

        $this->assertCount(0, $crawler);
    }

    public static function provideAmplifyingXmlContent(): iterable
    {
        yield 'parameter entity' => ['<!DOCTYPE r [<!ENTITY % a "'.str_repeat('<!--c-->', 800).'">'.str_repeat('%a;', 2000).']><r/>'];
        yield 'attribute defaults' => ['<!DOCTYPE r ['.implode('', array_map(static fn ($i) => '<!ATTLIST e a'.$i.' CDATA "v">', range(1, 500))).']><r>'.str_repeat('<e/>', 500).'</r>'];
    }

    #[RequiresPhpExtension('iconv')]
    #[DataProvider('provideXmlContentWithoutMarkupDeclarations')]
    public function testAddXmlContentLoadsDocumentsWithoutMarkupDeclarations(string $content)
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($content);

        $this->assertSame('ok', $crawler->filterXPath('//a')->attr('b'));
    }

    public static function provideXmlContentWithoutMarkupDeclarations(): iterable
    {
        yield 'document type without internal subset' => ['<!DOCTYPE a SYSTEM "a.dtd"><a b="ok"/>'];
        yield 'declarations without document type' => ['<a b="ok"><![CDATA[<!ENTITY x "xx">]]></a>'];
        yield 'ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?><!DOCTYPE a SYSTEM "a.dtd"><a b="ok"/>'];
        yield 'Shift_JIS' => ['<?xml version="1.0" encoding="Shift_JIS"?><a b="ok"/>'];
        yield 'UTF-16' => [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE a SYSTEM "a.dtd"><a b="ok"/>', 'UTF-16LE', 'UTF-8')];
        yield 'UTF-8 with a byte order mark' => ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-8"?><a b="ok"/>'];
        yield 'ISO-2022-JP' => ['<?xml version="1.0" encoding="ISO-2022-JP"?><a b="ok">'."\e\$B\x46\x7C\x4B\x5C\e(B".'</a>'];
    }

    public function testAddXmlContentCharset()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($this->getDoctype().'<html><div class="foo">Tiếng Việt</div></html>', 'UTF-8');

        $this->assertEquals('Tiếng Việt', $crawler->filterXPath('//div')->text());
    }

    public function testAddContent()
    {
        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div class="foo"></html>', 'text/html; charset=UTF-8');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() adds nodes from an HTML string');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div class="foo"></html>', 'text/html; charset=UTF-8; dir=RTL');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() adds nodes from an HTML string with extended content type');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div class="foo"></html>');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() uses text/html as the default type');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div class="foo"></div></html>', 'text/xml; charset=UTF-8');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() adds nodes from an XML string');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div class="foo"></div></html>', 'text/xml');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() adds nodes from an XML string');

        $crawler = $this->createCrawler();
        $crawler->addContent('foo bar', 'text/plain');
        $this->assertCount(0, $crawler, '->addContent() does nothing if the type is not (x|ht)ml');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><meta http-equiv="Content-Type" content="text/html; charset=utf-8" /><span>中文</span></html>');
        $this->assertEquals('中文', $crawler->filterXPath('//span')->text(), '->addContent() guess wrong charset');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><meta http-equiv="Content-Type" content="text/html; charset=unicode" /><div class="foo"></html></html>');
        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addContent() ignores bad charset');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><script>var foo = "bär";</script></html>', 'text/html; charset=UTF-8');
        $this->assertEquals('var foo = "bär";', $crawler->filterXPath('//script')->text(), '->addContent() does not interfere with script content');

        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><script>var foo = "charset=utf-16";</script></html>', 'text/html; charset=UTF-8');
        $this->assertEquals('var foo = "charset=utf-16";', $crawler->filterXPath('//script')->text(), '->addContent() does not rewrite charsets found outside meta tags');
    }

    #[RequiresPhpExtension('iconv')]
    public function testAddContentNonUtf8()
    {
        $crawler = $this->createCrawler();
        $crawler->addContent(iconv('UTF-8', 'SJIS', $this->getDoctype().'<html><head><meta charset="Shift_JIS"></head><body>日本語</body></html>'));
        $this->assertEquals('日本語', $crawler->filterXPath('//body')->text(), '->addContent() can recognize "Shift_JIS" in html5 meta charset tag');
    }

    #[RequiresPhpExtension('mbstring')]
    public function testAddContentIgnoresCharsetOutsideMetaTags()
    {
        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><head><script charset="utf-8" src="foo.js"></script><meta http-equiv="Content-Type" content="text/html; charset=ISO-8859-15"></head><body><p>10'."\xA4".'</p></body></html>');
        $this->assertSame('10€', $crawler->filterXPath('//p')->text(), '->addContent() reads the charset from the meta tag, not from a preceding script tag');
    }

    public function testAddDocument()
    {
        $crawler = $this->createCrawler();
        $crawler->addDocument($this->createDomDocument());

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addDocument() adds nodes from a \DOMDocument');
    }

    public function testAddNodeList()
    {
        $crawler = $this->createCrawler();
        $crawler->addNodeList($this->createNodeList());

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addNodeList() adds nodes from a \DOMNodeList');
    }

    public function testAddNodes()
    {
        $list = [];
        foreach ($this->createNodeList() as $node) {
            $list[] = $node;
        }

        $crawler = $this->createCrawler();
        $crawler->addNodes($list);

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addNodes() adds nodes from an array of nodes');
    }

    public function testAddNode()
    {
        $crawler = $this->createCrawler();
        $crawler->addNode($this->createNodeList()->item(0));

        $this->assertEquals('foo', $crawler->filterXPath('//div')->attr('class'), '->addNode() adds nodes from a \DOMNode');
    }

    public function testAddingNodesPreservesIdentityAndOrder()
    {
        $doc = $this->createDomDocument();
        $nodes = [$doc->createElement('test'), $doc->createElement('test'), $doc->createElement('test')];
        $crawler = $this->createCrawler($nodes);
        $crawler->addNodes(array_reverse($nodes));
        $this->assertSame($nodes, iterator_to_array($crawler));

        $clone = clone $crawler;
        $node = $doc->createElement('test');
        $clone->addNode($node);
        $crawler->addNode($node);
        $this->assertSame([...$nodes, $node], iterator_to_array($crawler));
        $this->assertSame([...$nodes, $node], iterator_to_array($clone));

        $clone->clear();
        $clone->addNode($nodes[0]);
        $this->assertSame([$nodes[0]], iterator_to_array($clone));
        $this->assertCount(4, $crawler);

        $crawler->clear();
        $otherDoc = $this->createDomDocument();
        $other = $otherDoc->createElement('test');
        $crawler->addNode($other);
        $this->assertSame([$other], iterator_to_array($crawler));
    }

    public function testAddNodeWithADocumentWithoutRootElement()
    {
        $crawler = $this->createCrawler();
        $crawler->addNode(new \DOMDocument());

        $this->assertCount(0, $crawler);
    }

    public function testClear()
    {
        $doc = $this->createDomDocument();
        $node = $doc->createElement('test');

        $crawler = $this->createCrawler($node);
        $crawler->clear();
        $this->assertCount(0, $crawler, '->clear() removes all the nodes from the crawler');
    }

    public function testEq()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li');
        $this->assertNotSame($crawler, $crawler->eq(0), '->eq() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->eq(0), '->eq() returns a new instance of a crawler');

        $this->assertEquals('Two', $crawler->eq(1)->text(), '->eq() returns the nth node of the list');
        $this->assertCount(0, $crawler->eq(100), '->eq() returns an empty crawler if the nth node does not exist');
    }

    public function testNormalizeWhiteSpace()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//p');
        $this->assertSame('Elsa <3', $crawler->text(null, true), '->text(null, true) returns the text with normalized whitespace');
        $this->assertNotSame('Elsa <3', $crawler->text(null, false));
    }

    public function testEach()
    {
        $data = $this->createTestCrawler()->filterXPath('//ul[1]/li')->each(static fn ($node, $i) => $i.'-'.$node->text());

        $this->assertEquals(['0-One', '1-Two', '2-Three'], $data, '->each() executes an anonymous function on each node of the list');
    }

    public function testIteration()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li');

        $this->assertInstanceOf(\Traversable::class, $crawler);
        $this->assertContainsOnlyInstancesOf('DOMElement', iterator_to_array($crawler), 'Iterating a Crawler gives DOMElement instances');
    }

    public function testSlice()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul[1]/li');
        $this->assertNotSame($crawler->slice(), $crawler, '->slice() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->slice(), '->slice() returns a new instance of a crawler');

        $this->assertCount(3, $crawler->slice(), '->slice() does not slice the nodes in the list if any param is entered');
        $this->assertCount(1, $crawler->slice(1, 1), '->slice() slices the nodes in the list');
    }

    public function testReduce()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul[1]/li');
        $nodes = $crawler->reduce(static fn ($node, $i) => 1 !== $i);
        $this->assertNotSame($nodes, $crawler, '->reduce() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $nodes, '->reduce() returns a new instance of a crawler');

        $this->assertCount(2, $nodes, '->reduce() filters the nodes in the list');
    }

    public function testAttr()
    {
        $this->assertEquals('first', $this->createTestCrawler()->filterXPath('//li')->attr('class'), '->attr() returns the attribute of the first element of the node list');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->attr('class');
            $this->fail('->attr() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->attr() throws an \InvalidArgumentException if the node list is empty');
        }

        $this->assertSame('my value', $this->createTestCrawler()->filterXPath('//notexists')->attr('class', 'my value'));
        $this->assertSame('my value', $this->createTestCrawler()->filterXPath('//li')->attr('attr-not-exists', 'my value'));
    }

    public function testMissingAttrValueIsNull()
    {
        $crawler = $this->createCrawler();
        $crawler->addContent($this->getDoctype().'<html><div non-empty-attr="sample value" empty-attr=""></div></html>', 'text/html; charset=UTF-8');
        $div = $crawler->filterXPath('//div');

        $this->assertEquals('sample value', $div->attr('non-empty-attr'), '->attr() reads non-empty attributes correctly');
        $this->assertEquals('', $div->attr('empty-attr'), '->attr() reads empty attributes correctly');
        $this->assertNull($div->attr('missing-attr'), '->attr() reads missing attributes correctly');
    }

    public function testNodeName()
    {
        $this->assertEquals('li', $this->createTestCrawler()->filterXPath('//li')->nodeName(), '->nodeName() returns the node name of the first element of the node list');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->nodeName();
            $this->fail('->nodeName() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->nodeName() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public function testText()
    {
        $this->assertEquals('One', $this->createTestCrawler()->filterXPath('//li')->text(), '->text() returns the node value of the first element of the node list');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->text();
            $this->fail('->text() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->text() throws an \InvalidArgumentException if the node list is empty');
        }

        $this->assertSame('my value', $this->createTestCrawler(null)->filterXPath('//ol')->text('my value'));
    }

    public static function provideInnerTextExamples()
    {
        return [
            [
                '//*[@id="complex-elements"]/*[@class="one"]',     // XPath query
                'Parent text Child text',                       // Result of Crawler::text()
                'Parent text',                                  // Result of Crawler::innerText()
                ' Parent text ',                                // Result of Crawler::innerText(false)
            ],
            [
                '//*[@id="complex-elements"]/*[@class="two"]',
                'Child text Parent text',
                'Parent text',
                ' ',
            ],
            [
                '//*[@id="complex-elements"]/*[@class="three"]',
                'Parent text Child text Parent text',
                'Parent text',
                ' Parent text ',
            ],
            [
                '//*[@id="complex-elements"]/*[@class="four"]',
                'Child text',
                '',
                '  ',
            ],
            [
                '//*[@id="complex-elements"]/*[@class="five"]',
                'Child text Another child',
                '',
                '  ',
            ],
            [
                '//*[@id="complex-elements"]/*[@class="six"]',
                'console.log("Test JavaScript content");',
                'console.log("Test JavaScript content");',
                ' console.log("Test JavaScript content"); ',
            ],
        ];
    }

    #[DataProvider('provideInnerTextExamples')]
    public function testInnerText(
        string $xPathQuery,
        string $expectedText,
        string $expectedInnerText,
        string $expectedInnerTextNormalizeWhitespaceFalse,
    ) {
        self::assertCount(1, $crawler = $this->createTestCrawler()->filterXPath($xPathQuery));

        self::assertSame($expectedText, $crawler->text());
        self::assertSame($expectedInnerText, $crawler->innerText());
        self::assertSame($expectedInnerTextNormalizeWhitespaceFalse, $crawler->innerText(false));
    }

    public function testHtml()
    {
        $this->assertEquals('<img alt="Bar">', $this->createTestCrawler()->filterXPath('//a[5]')->html());
        $this->assertEquals('<input type="text" value="TextValue" name="TextName"><input type="submit" value="FooValue" name="FooName" id="FooId"><input type="button" value="BarValue" name="BarName" id="BarId"><button value="ButtonValue" name="ButtonName" id="ButtonId"><input type="submit" value="FooBarValue" name="FooBarName" form="FooFormId"><input type="text" value="FooTextValue" name="FooTextName" form="FooFormId"><input type="image" alt="ImageAlt" form="FooFormId"></button>', trim(preg_replace('~>\s+<~', '><', $this->createTestCrawler()->filterXPath('//form[@id="FooFormId"]')->html())));

        try {
            $this->createTestCrawler()->filterXPath('//ol')->html();
            $this->fail('->html() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->html() throws an \InvalidArgumentException if the node list is empty');
        }

        $this->assertSame('my value', $this->createTestCrawler(null)->filterXPath('//ol')->html('my value'));
    }

    public function testEmojis()
    {
        $crawler = $this->createCrawler('<head></head><body><p>Hey 👋</p></body>');

        $this->assertSame('<head></head><body><p>Hey 👋</p></body>', $crawler->html());
    }

    public function testExtract()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul[1]/li');

        $this->assertEquals(['One', 'Two', 'Three'], $crawler->extract(['_text']), '->extract() returns an array of extracted data from the node list');
        $this->assertEquals([['One', 'first'], ['Two', ''], ['Three', '']], $crawler->extract(['_text', 'class']), '->extract() returns an array of extracted data from the node list');
        $this->assertEquals([[], [], []], $crawler->extract([]), '->extract() returns empty arrays if the attribute list is empty');

        $this->assertEquals([], $this->createTestCrawler()->filterXPath('//ol')->extract(['_text']), '->extract() returns an empty array if the node list is empty');

        $this->assertEquals([['One', 'li'], ['Two', 'li'], ['Three', 'li']], $crawler->extract(['_text', '_name']), '->extract() returns an array of extracted data from the node list');
    }

    public function testFilterXpathComplexQueries()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//body');

        $this->assertCount(0, $crawler->filterXPath('/input'));
        $this->assertCount(0, $crawler->filterXPath('/body'));
        $this->assertCount(1, $crawler->filterXPath('./body'));
        $this->assertCount(1, $crawler->filterXPath('.//body'));
        $this->assertCount(6, $crawler->filterXPath('.//input'));
        $this->assertCount(7, $crawler->filterXPath('//form')->filterXPath('//button | //input'));
        $this->assertCount(1, $crawler->filterXPath('body'));
        $this->assertCount(8, $crawler->filterXPath('//button | //input'));
        $this->assertCount(1, $crawler->filterXPath('//body'));
        $this->assertCount(1, $crawler->filterXPath('descendant-or-self::body'));
        $this->assertCount(1, $crawler->filterXPath('//div[@id="parent"]')->filterXPath('./div'), 'A child selection finds only the current div');
        $this->assertCount(3, $crawler->filterXPath('//div[@id="parent"]')->filterXPath('descendant::div'), 'A descendant selector matches the current div and its child');
        $this->assertCount(3, $crawler->filterXPath('//div[@id="parent"]')->filterXPath('//div'), 'A descendant selector matches the current div and its child');
        $this->assertCount(5, $crawler->filterXPath('(//a | //div)//img'));
        $this->assertCount(7, $crawler->filterXPath('((//a | //div)//img | //ul)'));
        $this->assertCount(7, $crawler->filterXPath('( ( //a | //div )//img | //ul )'));
        $this->assertCount(1, $crawler->filterXPath("//a[./@href][((./@id = 'Klausi|Claudiu' or normalize-space(string(.)) = 'Klausi|Claudiu' or ./@title = 'Klausi|Claudiu' or ./@rel = 'Klausi|Claudiu') or .//img[./@alt = 'Klausi|Claudiu'])]"));
    }

    public function testFilterXPath()
    {
        $crawler = $this->createTestCrawler();
        $this->assertNotSame($crawler, $crawler->filterXPath('//li'), '->filterXPath() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->filterXPath('//li'), '->filterXPath() returns a new instance of a crawler');

        $crawler = $this->createTestCrawler()->filterXPath('//ul');
        $this->assertCount(6, $crawler->filterXPath('//li'), '->filterXPath() filters the node list with the XPath expression');

        $crawler = $this->createTestCrawler();
        $this->assertCount(3, $crawler->filterXPath('//body')->filterXPath('//button')->ancestors(), '->filterXpath() preserves ancestors when chained');
    }

    public function testFilterRemovesDuplicates()
    {
        $crawler = $this->createTestCrawler()->filter('html, body')->filter('li');
        $this->assertCount(6, $crawler, 'The crawler removes duplicates when filtering.');
    }

    public function testFilterXPathWithDefaultNamespace()
    {
        $crawler = $this->createTestXmlCrawler()->filterXPath('//default:entry/default:id');
        $this->assertCount(1, $crawler, '->filterXPath() automatically registers a namespace');
        $this->assertSame('tag:youtube.com,2008:video:kgZRZmEc9j4', $crawler->text());
    }

    public function testFilterXPathWithCustomDefaultNamespace()
    {
        $crawler = $this->createTestXmlCrawler();
        $crawler->setDefaultNamespacePrefix('x');
        $crawler = $crawler->filterXPath('//x:entry/x:id');

        $this->assertCount(1, $crawler, '->filterXPath() lets to override the default namespace prefix');
        $this->assertSame('tag:youtube.com,2008:video:kgZRZmEc9j4', $crawler->text());
    }

    public function testFilterXPathWithCustomDefaultNamespaceInSubCrawler()
    {
        $crawler = $this->createTestXmlCrawler();
        $crawler->setDefaultNamespacePrefix('x');

        $this->assertSame('tag:youtube.com,2008:video:kgZRZmEc9j4', $crawler->children()->filterXPath('//x:id')->text());
        $this->assertCount(1, $crawler->filterXPath('//x:entry'));
    }

    public function testFilterXPathWithCustomDefaultNamespaceSetAfterAQuery()
    {
        $crawler = $this->createTestXmlCrawler();

        try {
            $crawler->filterXPath('//x:entry');
            $this->fail('->filterXPath() throws an \InvalidArgumentException when the prefix has no namespace');
        } catch (\InvalidArgumentException) {
        }

        $crawler->setDefaultNamespacePrefix('x');

        $this->assertCount(1, $crawler->filterXPath('//x:entry'));
    }

    public function testFilterXPathWithNamespace()
    {
        $crawler = $this->createTestXmlCrawler()->filterXPath('//yt:accessControl');
        $this->assertCount(2, $crawler, '->filterXPath() automatically registers a namespace');
    }

    public function testFilterXPathWithMultipleNamespaces()
    {
        $crawler = $this->createTestXmlCrawler()->filterXPath('//media:group/yt:aspectRatio');
        $this->assertCount(1, $crawler, '->filterXPath() automatically registers multiple namespaces');
        $this->assertSame('widescreen', $crawler->text());
    }

    public function testFilterXPathWithManuallyRegisteredNamespace()
    {
        $crawler = $this->createTestXmlCrawler();
        $crawler->registerNamespace('m', 'http://search.yahoo.com/mrss/');

        $crawler = $crawler->filterXPath('//m:group/yt:aspectRatio');
        $this->assertCount(1, $crawler, '->filterXPath() uses manually registered namespace');
        $this->assertSame('widescreen', $crawler->text());
    }

    public function testFilterXPathWithManuallyRegisteredNamespaceOverridingADiscoveredOne()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r><a:b xmlns:a="urn:1"/></r>');
        $this->assertCount(1, $crawler->filterXPath('//a:b'));

        $crawler->registerNamespace('a', 'urn:2');
        $this->assertCount(0, $crawler->filterXPath('//a:b'));
    }

    #[DataProvider('provideNamespacesDeclaredMoreThanOnce')]
    public function testFilterXPathWithNamespaceDeclaredMoreThanOnce(string $xml, string $xpath, array $expected)
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);

        $this->assertSame($expected, $crawler->filterXPath($xpath)->extract(['_name']));
    }

    public static function provideNamespacesDeclaredMoreThanOnce(): iterable
    {
        yield 'last declaration' => ['<r><c xmlns:a="urn:1"><a:b/></c><c xmlns:a="urn:2"><a:d/></c></r>', '//a:*', ['a:d']];
        yield 'declaration in scope of the last element' => ['<r><c xmlns:a="urn:1"><e xmlns:a="urn:2"><a:d/></e><a:b/></c><f/></r>', '//a:*', ['a:b']];
        yield 'default namespace' => ['<r xmlns:x="urn:x"><b xmlns="urn:1"/><c xmlns="urn:2"><d/></c></r>', '//default:*', ['c', 'd']];
        yield 'default namespace in scope of the last element' => ['<r xmlns="urn:1" xmlns:x="urn:x"><c xmlns="urn:2"><d/></c><b/></r>', '//default:*', ['r', 'b']];
        yield 'xml prefix' => ['<r xmlns:a="urn:1"><a:b xml:lang="en"/></r>', '//*[@xml:lang]', ['a:b']];
    }

    #[DataProvider('provideNamespacesInScopeOfTheContextNodes')]
    public function testFilterXPathWithNamespacesInScopeOfTheContextNodes(string $xml, string $xpath, array $expected)
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);

        $this->assertSame($expected, $crawler->children()->filterXPath($xpath)->extract(['_name']));
    }

    public static function provideNamespacesInScopeOfTheContextNodes(): iterable
    {
        yield 'declaration in scope of each context node' => ['<r><c xmlns:a="urn:1"><a:b/></c><c xmlns:a="urn:2"><a:d/></c></r>', '//a:*', ['a:b', 'a:d']];
        yield 'discovered declaration for the next context node' => ['<r><c xmlns:a="urn:1"><a:b/></c><c><a:d xmlns:a="urn:2"/></c></r>', '//a:*', ['a:b', 'a:d']];
        yield 'default namespace' => ['<r xmlns:x="urn:x"><c xmlns="urn:1"><d/></c><c xmlns="urn:2"><e/></c></r>', '//default:*', ['c', 'e']];
        yield 'prefix of the default namespace' => ['<r xmlns="urn:1" xmlns:default="urn:2"><default:b/><c/></r>', '//default:*', ['default:b']];
        yield 'non-ASCII prefix' => ['<r><c xmlns:é="urn:1"><é:b/></c><c xmlns:é="urn:2"><é:d/></c></r>', '//é:*', ['é:b', 'é:d']];
        yield 'declaration on the previous context node only' => ['<r xmlns:a="urn:1"><c xmlns:a="urn:2"><a:b/></c><c><a:d/></c></r>', '//a:*', ['a:b', 'a:d']];
    }

    public function testFilterXPathWithNamespacesInScopeOfContextNodesAtSeveralDepths()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r xmlns:a="urn:1"><x xmlns:a="urn:2"><c><a:b/></c><y><c><a:d/></c></y></x><c><a:e/></c><y><c><a:f/></c></y></r>');

        $this->assertSame(['a:b', 'a:d', 'a:e', 'a:f'], $crawler->filterXPath('//c')->filterXPath('//a:*')->extract(['_name']));
    }

    public function testFilterXPathWithNamespaceOfAnAncestorDetachedFromItsDeclaration()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r xmlns:a="urn:1"><a:x><c><a:b/></c></a:x><a:d xmlns:a="urn:2"/></r>');

        $c = $crawler->filterXPath('//c');
        $x = $c->getNode(0)->parentNode;
        $x->parentNode->removeChild($x);

        $this->assertSame(['a:b'], $c->filterXPath('//a:*')->extract(['_name']));
        $this->assertSame(['a:b'], $this->createCrawler([$x, $c->getNode(0)])->filterXPath('//a:*')->extract(['_name']));
        $this->assertSame(['a:b'], $this->createCrawler([$c->getNode(0), $x])->filterXPath('//a:*')->extract(['_name']));
    }

    public function testFilterXPathWithPrefixOfAnEntityDeclaredWhereItIsReferenced()
    {
        if (\LIBXML_VERSION < 21200) {
            $this->markTestSkipped('libxml < 2.12 doesn\'t load documents that declare entities.');
        }

        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<!DOCTYPE r [<!ENTITY e "<a:x><c><a:b xmlns:a=\'urn:1\'/></c></a:x>">]><r xmlns:a="urn:1">&e;&e;</r>', 'UTF-8', \LIBXML_NOENT);

        $this->assertSame(['a:b', 'a:b'], $crawler->children()->filterXPath('//a:b')->extract(['_name']));
        $this->assertSame(['a:b', 'a:b'], $crawler->filterXPath('//c')->filterXPath('//a:b')->extract(['_name']));
        $this->assertSame(['a:b'], $crawler->filterXPath('//c')->first()->filterXPath('//a:b')->extract(['_name']));
    }

    public function testFilterXPathWithManuallyRegisteredNamespaceOverriddenByTheContextNode()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r><c xmlns:a="urn:1"><a:b/></c><c><a:d xmlns:a="urn:2"/><a:e xmlns:a="urn:3"/></c></r>');
        $crawler->registerNamespace('a', 'urn:2');

        $this->assertSame(['a:d'], $crawler->filterXPath('//a:*')->extract(['_name']));
        $this->assertSame(['a:b', 'a:d'], $crawler->children()->filterXPath('//a:*')->extract(['_name']));
    }

    public function testEvaluateWithNamespacesInScopeOfTheContextNodes()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r><c xmlns:a="urn:1"><a:b/></c><c><a:d xmlns:a="urn:2"/></c><c/></r>');

        $this->assertSame(['a:b', 'a:d', ''], $crawler->children()->evaluate('name(.//a:*)'));
    }

    public function testFilterXPathWithNamespaceInLinearTime()
    {
        $xml = '<feed xmlns="urn:feed"';
        for ($i = 0; $i < 1000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '><a:entry xmlns:a="urn:a"/>'.str_repeat('<entry/>', 1000).'</feed>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);

        $start = microtime(true);
        $this->assertCount(1, $crawler->filterXPath('//a:entry'));
        $this->assertCount(1, $crawler->filterXPath('//default:feed'));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testFilterXPathWithManyNamespacesInScopeInLinearTime()
    {
        $xml = '<feed xmlns="urn:feed"';
        for ($i = 0; $i < 2000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '><a:entry xmlns:a="urn:a"/>'.str_repeat('<entry/>', 1000).'</feed>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);
        $entries = $crawler->children();

        $start = microtime(true);
        $this->assertCount(1, $entries->filterXPath('a:entry'));
        $this->assertCount(1001, $entries->evaluate('self::*'));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testFilterXPathWithManyContextNodesUnderManyNamespacesInLinearTime()
    {
        $xml = '<feed';
        for ($i = 0; $i < 10000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        // the default namespace of the entries keeps parsing them in linear time with older versions of libxml
        $xml .= ' xmlns:a="urn:a"><entries xmlns="urn:entries"><a:entry/><b:entry xmlns:b="urn:b"/>'.str_repeat('<entry/>', 30000).'</entries></feed>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);
        $entries = $crawler->children()->children();

        $start = microtime(true);
        $this->assertCount(1, $entries->filterXPath('a:entry'));
        $this->assertCount(1, $entries->filterXPath('b:entry'));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testFilterXPathWithAnUrl()
    {
        $crawler = $this->createTestXmlCrawler();

        $crawler = $crawler->filterXPath('//media:category[@scheme="http://gdata.youtube.com/schemas/2007/categories.cat"]');
        $this->assertCount(1, $crawler);
        $this->assertSame('Music', $crawler->text());
    }

    public function testCaseSentivity()
    {
        $crawler = $this->createTestXmlCrawler();

        $crawler = $crawler->filterXPath('//*[local-name() = "CaseSensitiveTag"]');
        $this->assertCount(1, $crawler);
        $this->assertSame('Some Content', $crawler->text());
        $this->assertSame('CaseSensitiveTag', $crawler->nodeName());
    }

    public function testFilterXPathWithFakeRoot()
    {
        $crawler = $this->createTestCrawler();
        $this->assertCount(0, $crawler->filterXPath('.'), '->filterXPath() returns an empty result if the XPath references the fake root node');
        $this->assertCount(0, $crawler->filterXPath('self::*'), '->filterXPath() returns an empty result if the XPath references the fake root node');
        $this->assertCount(0, $crawler->filterXPath('self::_root'), '->filterXPath() returns an empty result if the XPath references the fake root node');
    }

    public function testFilterXPathWithAncestorAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//form');

        $this->assertCount(0, $crawler->filterXPath('ancestor::*'), 'The fake root node has no ancestor nodes');
    }

    public function testFilterXPathWithAncestorOrSelfAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//form');

        $this->assertCount(0, $crawler->filterXPath('ancestor-or-self::*'), 'The fake root node has no ancestor nodes');
    }

    public function testFilterXPathWithAttributeAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//form');

        $this->assertCount(0, $crawler->filterXPath('attribute::*'), 'The fake root node has no attribute nodes');
    }

    public function testFilterXPathWithAttributeAxisAfterElementAxis()
    {
        $this->assertCount(3, $this->createTestCrawler()->filterXPath('//form/button/attribute::*'), '->filterXPath() handles attribute axes properly when they are preceded by an element filtering axis');
    }

    public function testFilterXPathWithChildAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//div[@id="parent"]');

        $this->assertCount(1, $crawler->filterXPath('child::div'), 'A child selection finds only the current div');
    }

    public function testFilterXPathWithFollowingAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//a');

        $this->assertCount(0, $crawler->filterXPath('following::div'), 'The fake root node has no following nodes');
    }

    public function testFilterXPathWithFollowingSiblingAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//a');

        $this->assertCount(0, $crawler->filterXPath('following-sibling::div'), 'The fake root node has no following nodes');
    }

    public function testFilterXPathWithNamespaceAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//button');

        $this->assertCount(0, $crawler->filterXPath('namespace::*'), 'The fake root node has no namespace nodes');
    }

    public function testFilterXPathWithNamespaceAxisAfterElementAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//div[@id="parent"]/namespace::*');

        $this->assertCount(0, $crawler->filterXPath('namespace::*'), 'Namespace axes cannot be requested');
    }

    public function testFilterXPathWithParentAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//button');

        $this->assertCount(0, $crawler->filterXPath('parent::*'), 'The fake root node has no parent nodes');
    }

    public function testFilterXPathWithPrecedingAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//form');

        $this->assertCount(0, $crawler->filterXPath('preceding::*'), 'The fake root node has no preceding nodes');
    }

    public function testFilterXPathWithPrecedingSiblingAxis()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//form');

        $this->assertCount(0, $crawler->filterXPath('preceding-sibling::*'), 'The fake root node has no preceding nodes');
    }

    public function testFilterXPathWithSelfAxes()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//a');

        $this->assertCount(0, $crawler->filterXPath('self::a'), 'The fake root node has no "real" element name');
        $this->assertCount(0, $crawler->filterXPath('self::a/img'), 'The fake root node has no "real" element name');
        $this->assertCount(10, $crawler->filterXPath('self::*/a'));
    }

    public function testFilter()
    {
        $crawler = $this->createTestCrawler();
        $this->assertNotSame($crawler, $crawler->filter('li'), '->filter() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->filter('li'), '->filter() returns a new instance of a crawler');

        $crawler = $this->createTestCrawler()->filter('ul');

        $this->assertCount(6, $crawler->filter('li'), '->filter() filters the node list with the CSS selector');
    }

    public function testFilterWithDefaultNamespace()
    {
        $crawler = $this->createTestXmlCrawler()->filter('default|entry default|id');
        $this->assertCount(1, $crawler, '->filter() automatically registers namespaces');
        $this->assertSame('tag:youtube.com,2008:video:kgZRZmEc9j4', $crawler->text());
    }

    public function testFilterWithNamespace()
    {
        $crawler = $this->createTestXmlCrawler()->filter('yt|accessControl');
        $this->assertCount(2, $crawler, '->filter() automatically registers namespaces');
    }

    public function testFilterWithMultipleNamespaces()
    {
        $crawler = $this->createTestXmlCrawler()->filter('media|group yt|aspectRatio');
        $this->assertCount(1, $crawler, '->filter() automatically registers namespaces');
        $this->assertSame('widescreen', $crawler->text());
    }

    public function testFilterWithDefaultNamespaceOnly()
    {
        $crawler = $this->createCrawler('<?xml version="1.0" encoding="UTF-8"?>
            <urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
                <url>
                    <loc>http://localhost/foo</loc>
                    <changefreq>weekly</changefreq>
                    <priority>0.5</priority>
                    <lastmod>2012-11-16</lastmod>
               </url>
               <url>
                    <loc>http://localhost/bar</loc>
                    <changefreq>weekly</changefreq>
                    <priority>0.5</priority>
                    <lastmod>2012-11-16</lastmod>
                </url>
            </urlset>
        ');

        $this->assertEquals(2, $crawler->filter('url')->count());
    }

    #[DataProvider('provideQueriesWithAnUndefinedPrefix')]
    public function testQueryWithAnUndefinedPrefix(string $method, string $expression)
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not find a namespace for the prefix: "z".');

        $crawler->$method($expression);
    }

    public static function provideQueriesWithAnUndefinedPrefix(): iterable
    {
        yield ['filter', 'z|li'];
        yield ['filterXPath', '//z:li'];
        yield ['evaluate', 'count(//z:li)'];
        yield ['matches', 'z|ul'];
        yield ['closest', 'z|body'];
        yield ['children', 'z|li'];
    }

    public function testQueryWithAnUndefinedPrefixAfterDeclaredOnes()
    {
        $crawler = $this->createTestXmlCrawler();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not find a namespace for the prefix: "z".');

        $crawler->filterXPath('//media:group[@title="a:b"]/z:aspectRatio');
    }

    public function testSelectLink()
    {
        $crawler = $this->createTestCrawler();
        $this->assertNotSame($crawler, $crawler->selectLink('Foo'), '->selectLink() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->selectLink('Foo'), '->selectLink() returns a new instance of a crawler');

        $this->assertCount(1, $crawler->selectLink('Fabien\'s Foo'), '->selectLink() selects links by the node values');
        $this->assertCount(1, $crawler->selectLink('Fabien\'s Bar'), '->selectLink() selects links by the alt attribute of a clickable image');

        $this->assertCount(2, $crawler->selectLink('Fabien"s Foo'), '->selectLink() selects links by the node values');
        $this->assertCount(2, $crawler->selectLink('Fabien"s Bar'), '->selectLink() selects links by the alt attribute of a clickable image');

        $this->assertCount(1, $crawler->selectLink('\' Fabien"s Foo'), '->selectLink() selects links by the node values');
        $this->assertCount(1, $crawler->selectLink('\' Fabien"s Bar'), '->selectLink() selects links by the alt attribute of a clickable image');

        $this->assertCount(4, $crawler->selectLink('Foo'), '->selectLink() selects links by the node values');
        $this->assertCount(4, $crawler->selectLink('Bar'), '->selectLink() selects links by the node values');
    }

    public function testSelectImage()
    {
        $crawler = $this->createTestCrawler();
        $this->assertNotSame($crawler, $crawler->selectImage('Bar'), '->selectImage() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->selectImage('Bar'), '->selectImage() returns a new instance of a crawler');

        $this->assertCount(1, $crawler->selectImage('Fabien\'s Bar'), '->selectImage() selects images by alt attribute');
        $this->assertCount(2, $crawler->selectImage('Fabien"s Bar'), '->selectImage() selects images by alt attribute');
        $this->assertCount(1, $crawler->selectImage('\' Fabien"s Bar'), '->selectImage() selects images by alt attribute');
    }

    public function testSelectButton()
    {
        $crawler = $this->createTestCrawler();
        $this->assertNotSame($crawler, $crawler->selectButton('FooValue'), '->selectButton() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->selectButton('FooValue'), '->selectButton() returns a new instance of a crawler');

        $this->assertCount(1, $crawler->selectButton('FooValue'), '->selectButton() selects type-submit inputs by value');
        $this->assertCount(1, $crawler->selectButton('FooName'), '->selectButton() selects type-submit inputs by name');
        $this->assertCount(1, $crawler->selectButton('FooId'), '->selectButton() selects type-submit inputs by id');

        $this->assertCount(1, $crawler->selectButton('BarValue'), '->selectButton() selects type-button inputs by value');
        $this->assertCount(1, $crawler->selectButton('BarName'), '->selectButton() selects type-button inputs by name');
        $this->assertCount(1, $crawler->selectButton('BarId'), '->selectButton() selects type-button inputs by id');

        $this->assertCount(1, $crawler->selectButton('ImageAlt'), '->selectButton() selects type-image inputs by alt');

        $this->assertCount(1, $crawler->selectButton('ButtonValue'), '->selectButton() selects buttons by value');
        $this->assertCount(1, $crawler->selectButton('ButtonName'), '->selectButton() selects buttons by name');
        $this->assertCount(1, $crawler->selectButton('ButtonId'), '->selectButton() selects buttons by id');
        $this->assertCount(1, $crawler->selectButton('ButtonText'), '->selectButton() selects buttons by text content');

        $this->assertCount(1, $crawler->selectButton('FooBarValue'), '->selectButton() selects buttons with form attribute too');
        $this->assertCount(1, $crawler->selectButton('FooBarName'), '->selectButton() selects buttons with form attribute too');
    }

    public function testSelectButtonMatchesInputIdsAndNamesRegardlessOfType()
    {
        $crawler = $this->createCrawler('<form>
            <input id="Save" value="Other">
            <input id="choice" type="radio" name="Save">
            <input id="text" type="text" value="Save">
            <input id="hidden" type="hidden" value="Save">
            <input id="submit" type="SuBmIt" value="Save changes">
            <input id="button" type="BUTTON" value="Save">
            <input id="image" type="Image" alt="Save">
        </form>');

        $this->assertSame(['Save', 'choice', 'submit', 'button', 'image'], $crawler->selectButton('Save')->extract(['id']));
    }

    public function testSelectButtonWithEmptyLabelMatchesImageWithoutAlt()
    {
        $crawler = $this->createCrawler('<form>
            <input id="missing" type="image">
            <input id="empty" type="image" alt="">
            <input id="labelled" type="image" alt="Save">
        </form>');

        $this->assertSame(['missing', 'empty'], $crawler->selectButton('')->extract(['id']));
    }

    public function testSelectButtonWithSingleQuotesInNameAttribute()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="action">
                    <a href="/index.php?r=site/login">Login</a>
                </div>
                <form id="login-form" action="/index.php?r=site/login" method="post">
                    <button type="submit" name="Click 'Here'">Submit</button>
                </form>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);

        $this->assertCount(1, $crawler->selectButton('Click \'Here\''));
    }

    public function testSelectButtonWithDoubleQuotesInNameAttribute()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="action">
                    <a href="/index.php?r=site/login">Login</a>
                </div>
                <form id="login-form" action="/index.php?r=site/login" method="post">
                    <button type="submit" name='Click "Here"'>Submit</button>
                </form>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);

        $this->assertCount(1, $crawler->selectButton('Click "Here"'));
    }

    public function testLink()
    {
        $crawler = $this->createTestCrawler('http://example.com/bar/')->selectLink('Foo');
        $this->assertInstanceOf(Link::class, $crawler->link(), '->link() returns a Link instance');

        $this->assertEquals('POST', $crawler->link('post')->getMethod(), '->link() takes a method as its argument');

        $crawler = $this->createTestCrawler('http://example.com/bar')->selectLink('GetLink');
        $this->assertEquals('http://example.com/bar?get=param', $crawler->link()->getUri(), '->link() returns a Link instance');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->link();
            $this->fail('->link() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->link() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public function testInvalidLink()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The selected node should be instance of DOMElement');
        $crawler = $this->createTestCrawler('http://example.com/bar/');
        $crawler->filterXPath('//li/text()')->link();
    }

    public function testInvalidLinks()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The current node list should contain only DOMElement instances');
        $crawler = $this->createTestCrawler('http://example.com/bar/');
        $crawler->filterXPath('//li/text()')->links();
    }

    public function testImage()
    {
        $crawler = $this->createTestCrawler('http://example.com/bar/')->selectImage('Bar');
        $this->assertInstanceOf(Image::class, $crawler->image(), '->image() returns an Image instance');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->image();
            $this->fail('->image() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->image() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public function testSelectLinkAndLinkFiltered()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="action">
                    <a href="/index.php?r=site/login">Login</a>
                </div>
                <form id="login-form" action="/index.php?r=site/login" method="post">
                    <button type="submit">Submit</button>
                </form>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $filtered = $crawler->filterXPath("descendant-or-self::*[@id = 'login-form']");

        $this->assertCount(0, $filtered->selectLink('Login'));
        $this->assertCount(1, $filtered->selectButton('Submit'));

        $filtered = $crawler->filterXPath("descendant-or-self::*[@id = 'action']");

        $this->assertCount(1, $filtered->selectLink('Login'));
        $this->assertCount(0, $filtered->selectButton('Submit'));

        $this->assertCount(1, $crawler->selectLink('Login')->selectLink('Login'));
        $this->assertCount(1, $crawler->selectButton('Submit')->selectButton('Submit'));
    }

    public function testChaining()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<div name="a"><div name="b"><div name="c"></div></div></div>');

        $this->assertEquals('a', $crawler->filterXPath('//div')->filterXPath('div')->filterXPath('div')->attr('name'));
    }

    public function testLinks()
    {
        $crawler = $this->createTestCrawler('http://example.com/bar/')->selectLink('Foo');
        $this->assertIsArray($crawler->links(), '->links() returns an array');

        $this->assertCount(4, $crawler->links(), '->links() returns an array');
        $links = $crawler->links();
        $this->assertContainsOnlyInstancesOf('Symfony\\Component\\DomCrawler\\Link', $links, '->links() returns an array of Link instances');

        $this->assertEquals([], $this->createTestCrawler()->filterXPath('//ol')->links(), '->links() returns an empty array if the node selection is empty');
    }

    public function testImages()
    {
        $crawler = $this->createTestCrawler('http://example.com/bar/')->selectImage('Bar');
        $this->assertIsArray($crawler->images(), '->images() returns an array');

        $this->assertCount(4, $crawler->images(), '->images() returns an array');
        $images = $crawler->images();
        $this->assertContainsOnlyInstancesOf('Symfony\\Component\\DomCrawler\\Image', $images, '->images() returns an array of Image instances');

        $this->assertEquals([], $this->createTestCrawler()->filterXPath('//ol')->images(), '->images() returns an empty array if the node selection is empty');
    }

    public function testForm()
    {
        $testCrawler = $this->createTestCrawler('http://example.com/bar/');
        $crawler = $testCrawler->selectButton('FooValue');
        $crawler2 = $testCrawler->selectButton('FooBarValue');
        $this->assertInstanceOf(Form::class, $crawler->form(), '->form() returns a Form instance');
        $this->assertInstanceOf(Form::class, $crawler2->form(), '->form() returns a Form instance');

        $this->assertEquals($crawler->form()->getFormNode()->getAttribute('id'), $crawler2->form()->getFormNode()->getAttribute('id'), '->form() works on elements with form attribute');

        $this->assertEquals(['FooName' => 'FooBar', 'TextName' => 'TextValue', 'FooTextName' => 'FooTextValue'], $crawler->form(['FooName' => 'FooBar'])->getValues(), '->form() takes an array of values to submit as its first argument');
        $this->assertEquals(['FooName' => 'FooValue', 'TextName' => 'TextValue', 'FooTextName' => 'FooTextValue'], $crawler->form()->getValues(), '->getValues() returns correct form values');
        $this->assertEquals(['FooBarName' => 'FooBarValue', 'TextName' => 'TextValue', 'FooTextName' => 'FooTextValue'], $crawler2->form()->getValues(), '->getValues() returns correct form values');

        try {
            $this->createTestCrawler()->filterXPath('//ol')->form();
            $this->fail('->form() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->form() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    #[DataProvider('provideHtmlFormValues')]
    public function testHtmlFormValues(string $html, array $expected, array $values = [], ?array $availableOptions = null)
    {
        $crawler = $this->createCrawler(null, 'http://example.com');
        $crawler->addHtmlContent(static::getDoctype().'<html><body><form>'.$html.'<button type="submit">Send</button></form></body></html>');
        $form = $crawler->filter('form')->form($values);

        $this->assertSame($expected, $form->getValues());

        if (null !== $availableOptions) {
            $this->assertSame($availableOptions, $form['choice']->availableOptionValues());
        }
    }

    public static function provideHtmlFormValues(): iterable
    {
        yield 'reset and button inputs' => ['<input type="reset" name="reset" value="reset"><input type="button" name="button" value="button"><input name="kept" value="yes">', ['kept' => 'yes']];
        yield 'zero option text' => ['<select name="choice"><option>0</option></select>', ['choice' => '0'], [], ['0']];
        yield 'ASCII option whitespace' => ["<select name=\"choice\"><option selected>\n  Two \t\n\f\r words  </option></select>", ['choice' => 'Two words'], [], ['Two words']];
        yield 'nonbreaking option whitespace' => ['<select name="choice"><option>&nbsp;One&nbsp;&nbsp;Two&nbsp;</option></select>', ['choice' => "\u{00A0}One\u{00A0}\u{00A0}Two\u{00A0}"], [], ["\u{00A0}One\u{00A0}\u{00A0}Two\u{00A0}"]];
        yield 'explicit option value' => ['<select name="choice"><option value="  raw  ">ignored</option></select>', ['choice' => '  raw  '], [], ['  raw  ']];
        yield 'script option text' => ['<select name="choice"><option>A<script type="application/json">ignored</script>B</option></select>', ['choice' => 'AB'], [], ['AB']];
        yield 'nested script option text' => ['<select name="choice"><option>A<span><script>ignored</script>B</span>C</option></select>', ['choice' => 'ABC'], [], ['ABC']];
        yield 'script-only option' => ['<select name="choice"><option><script>ignored</script></option></select>', ['choice' => ''], [], ['']];
        yield 'explicit empty option value' => ['<select name="choice"><option value="">A<script>ignored</script>B</option></select>', ['choice' => ''], [], ['']];
        yield 'disabled first option' => ['<select name="choice"><option disabled>foo</option><option>bar</option></select>', ['choice' => 'bar']];
        yield 'disabled first optgroup' => ['<select name="choice"><optgroup disabled><option>foo</option></optgroup><optgroup><option>bar</option></optgroup></select>', ['choice' => 'bar']];
        yield 'selected disabled option' => ['<select name="choice"><option selected disabled>foo</option><option>bar</option></select>', []];
        yield 'selected disabled optgroup' => ['<select name="choice"><optgroup disabled><option selected>foo</option></optgroup><option>bar</option></select>', []];
        yield 'manual selection outside disabled optgroup' => ['<select name="choice"><optgroup disabled><option selected>foo</option></optgroup><option>bar</option></select>', ['choice' => 'bar'], ['choice' => 'bar']];
        yield 'all options disabled' => ['<select name="choice"><option disabled>foo</option><optgroup disabled><option>bar</option></optgroup></select>', []];
        yield 'unselected listbox' => ['<select name="choice" size="2"><option>foo</option><option>bar</option></select>', []];
        yield 'manual listbox selection' => ['<select name="choice" size="2"><option>foo</option><option>bar</option></select>', ['choice' => 'foo'], ['choice' => 'foo']];
        yield 'size integer prefix one' => ['<select name="choice" size="1e2"><option>foo</option><option>bar</option></select>', ['choice' => 'foo']];
        yield 'size integer prefix two' => ['<select name="choice" size="2junk"><option>foo</option><option>bar</option></select>', []];
        yield 'size leading ASCII whitespace' => ["<select name=\"choice\" size=\" \t\n\r+2\"><option>foo</option><option>bar</option></select>", []];
        yield 'size leading nonbreaking space' => ['<select name="choice" size="&nbsp;2"><option>foo</option><option>bar</option></select>', ['choice' => 'foo']];
        yield 'disabled fieldset controls' => ['<fieldset disabled><input name="text" value="text"><input type="checkbox" name="checkbox" checked><input type="radio" name="radio" checked><select name="choice"><option>foo</option></select><textarea name="textarea">text</textarea></fieldset><input name="kept" value="yes">', ['kept' => 'yes']];
        yield 'first and later legends' => ['<fieldset disabled><legend><input name="first" value="one"></legend><legend><input name="later" value="two"></legend></fieldset>', ['first' => 'one']];
        yield 'nested fieldset legend' => ['<fieldset disabled><legend><input name="first" value="one"></legend><fieldset><legend><input name="nested" value="two"></legend></fieldset></fieldset>', ['first' => 'one']];
        yield 'same-valued checked radio' => ['<fieldset disabled><input type="radio" name="radio" value="foo"></fieldset><input type="radio" name="radio" value="foo" checked>', ['radio' => 'foo']];
        yield 'same-valued manual radio' => ['<fieldset disabled><input type="radio" name="radio" value="foo"></fieldset><input type="radio" name="radio" value="foo">', ['radio' => 'foo'], ['radio' => 'foo']];
        yield 'duplicate selected enabled option' => ['<select name="choice"><option disabled>foo</option><option selected>foo</option></select>', ['choice' => 'foo']];
        yield 'duplicate manual first disabled option' => ['<select name="choice"><option disabled>foo</option><option selected>foo</option></select>', [], ['choice' => 'foo']];
        yield 'duplicate selected disabled option' => ['<select name="choice"><option>foo</option><option selected disabled>foo</option></select>', []];
        yield 'duplicate manual first enabled option' => ['<select name="choice"><option>foo</option><option selected disabled>foo</option></select>', ['choice' => 'foo'], ['choice' => 'foo']];
    }

    public function testSelectByTextKeepsDuplicateOptionIdentity()
    {
        foreach ([
            '<option value="same" disabled>Disabled</option><option value="same">Enabled</option>',
            '<option value="same">Enabled</option><option value="same" disabled>Disabled</option>',
        ] as $options) {
            $crawler = $this->createCrawler('<form><select name="choice">'.$options.'</select></form>', 'http://example.com/');
            $form = $crawler->filter('form')->form();

            $form['choice']->selectByText('Disabled');
            $this->assertTrue($form['choice']->isDisabled());
            $this->assertSame([], $form->getPhpValues());

            $form['choice']->selectByText('Enabled');
            $this->assertFalse($form['choice']->isDisabled());
            $this->assertSame(['choice' => 'same'], $form->getPhpValues());
        }
    }

    public function testSelectByTextKeepsDuplicateOptionIdentityOfMultipleSelects()
    {
        foreach ([
            '<option value="same" disabled>Disabled</option><option value="same">Enabled</option>',
            '<option value="same">Enabled</option><option value="same" disabled>Disabled</option>',
        ] as $options) {
            $crawler = $this->createCrawler('<form><select name="choice[]" multiple>'.$options.'</select></form>', 'http://example.com/');
            $form = $crawler->filter('form')->form();

            $form['choice']->selectByText(['Disabled']);
            $this->assertSame([], $form->getPhpValues());

            $form['choice']->selectByText(['Enabled']);
            $this->assertSame(['choice' => ['same']], $form->getPhpValues());
        }
    }

    public function testSelectByTextKeepsFirstMatchingDisabledOption()
    {
        $crawler = $this->createCrawler('<form><select name="choice"><option value="same" disabled>Same text</option><option value="same" selected>Same text</option></select></form>', 'http://example.com/');
        $form = $crawler->filter('form')->form();

        $this->assertSame(['choice' => 'same'], $form->getPhpValues());

        $form['choice']->selectByText('Same text');

        $this->assertTrue($form['choice']->isDisabled());
        $this->assertSame([], $form->getPhpValues());
    }

    public function testSelectByTextExcludesScriptText()
    {
        foreach (['' => 'Foo Bar', ' value=" raw 0 "' => ' raw 0 '] as $attributes => $expected) {
            $crawler = $this->createCrawler('<form><select name="choice"><option value="initial" selected>Initial</option><option'.$attributes."> \tFoo<script>hidden</script>\n Bar \r</option></select></form>", 'http://example.com/');
            $form = $crawler->filter('form')->form();

            $form['choice']->selectByText(" \tFoo\nBar ");

            $this->assertSame($expected, $form['choice']->getValue());
            $this->assertSame(['choice' => $expected], $form->getPhpValues());
        }
    }

    public function testInvalidForm()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The selected node should be instance of DOMElement');
        $crawler = $this->createTestCrawler('http://example.com/bar/');
        $crawler->filterXPath('//li/text()')->form();
    }

    public function testFormSkipsSelectedDisabledOptionsOfMultipleSelect()
    {
        $crawler = $this->createCrawler(null, 'http://example.com');
        $crawler->addHtmlContent(static::getDoctype().'<html><body><form><select name="choice[]" multiple><option selected disabled>foo</option><optgroup disabled><option selected>bar</option></optgroup><option selected>baz</option><option>qux</option></select><button type="submit">Send</button></form></body></html>');
        $form = $crawler->filter('form')->form();

        $this->assertSame(['foo', 'bar', 'baz'], $form['choice']->getValue());
        $this->assertSame(['choice' => ['baz']], $form->getPhpValues());

        $form['choice']->select(['bar', 'qux']);
        $this->assertSame(['choice' => ['qux']], $form->getPhpValues());
    }

    public function testLast()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul[1]/li');
        $this->assertNotSame($crawler, $crawler->last(), '->last() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->last(), '->last() returns a new instance of a crawler');

        $this->assertEquals('Three', $crawler->last()->text());
    }

    public function testFirst()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li');
        $this->assertNotSame($crawler, $crawler->first(), '->first() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->first(), '->first() returns a new instance of a crawler');

        $this->assertEquals('One', $crawler->first()->text());
    }

    public function testSiblings()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li')->eq(1);
        $this->assertNotSame($crawler, $crawler->siblings(), '->siblings() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->siblings(), '->siblings() returns a new instance of a crawler');

        $nodes = $crawler->siblings();
        $this->assertEquals(2, $nodes->count());
        $this->assertEquals('One', $nodes->eq(0)->text());
        $this->assertEquals('Three', $nodes->eq(1)->text());

        $nodes = $this->createTestCrawler()->filterXPath('//li')->eq(0)->siblings();
        $this->assertEquals(2, $nodes->count());
        $this->assertEquals('Two', $nodes->eq(0)->text());
        $this->assertEquals('Three', $nodes->eq(1)->text());

        try {
            $this->createTestCrawler()->filterXPath('//ol')->siblings();
            $this->fail('->siblings() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->siblings() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public static function provideMatchTests()
    {
        yield ['#foo', true, '#foo'];
        yield ['#foo', true, '.foo'];
        yield ['#foo', true, '.other'];
        yield ['#foo', false, '.bar'];

        yield ['#bar', true, '#bar'];
        yield ['#bar', true, '.bar'];
        yield ['#bar', true, '.other'];
        yield ['#bar', false, '.foo'];

        yield ['#foo', true, 'body > div'];
        yield ['#foo', false, 'div div'];

        yield ['#bar', true, 'div div'];
        yield ['#bar', true, '#foo div'];
        yield ['#bar', false, '#bar div'];
    }

    #[DataProvider('provideMatchTests')]
    public function testMatch(string $mainNodeSelector, bool $expected, string $selector)
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="foo" class="foo other">
                    <div>
                        <div id="bar" class="bar other"></div>
                    </div>
                </div>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $node = $crawler->filter($mainNodeSelector);
        $this->assertSame($expected, $node->matches($selector));
    }

    public function testMatchWithPositionalSelector()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<ul><li class="a">One</li><li class="b">Two</li><li class="c">Three</li></ul>');
        $items = $crawler->filter('li');

        $this->assertTrue($items->eq(0)->matches('li:first-child'));
        $this->assertTrue($items->eq(1)->matches('li:nth-child(2)'));
        $this->assertTrue($items->eq(1)->matches('li:nth-of-type(2)'));
        $this->assertTrue($items->eq(2)->matches('li:last-child'));

        $this->assertFalse($items->eq(0)->matches('li:nth-child(2)'));
        $this->assertFalse($items->eq(2)->matches('li:first-child'));
    }

    public function testMatchWithManyNamespacesInScopeInLinearTime()
    {
        $xml = '<feed';
        for ($i = 0; $i < 3000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '>'.str_repeat('<entry class="a"/>', 200).'</feed>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);
        $entries = $crawler->children();

        $start = microtime(true);
        $this->assertSame(array_fill(0, 200, true), $entries->each(static fn ($entry) => $entry->matches('entry')));
        $this->assertSame(array_fill(0, 200, true), $entries->each(static fn ($entry) => $entry->matches('.a')));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testMatchAndChildrenWithNodeDetachedFromTheDocument()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<html lang="en"><body><div id="foo"><span class="a"></span></div></body></html>');
        $foo = $crawler->filter('#foo');

        $fooNode = $foo->getNode(0);
        $fooNode->parentNode->replaceChild($fooNode->ownerDocument->createElement('ol'), $fooNode);

        $this->assertTrue($foo->matches('#foo'));
        $this->assertSame('a', $foo->children('span')->attr('class'));
    }

    public function testChildrenWithNodesFromSeveralTrees()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<html lang="en"><body><ul id="kept"><li class="a"></li></ul><ul id="cut"><li class="b"></li></ul></body></html>');

        $kept = $crawler->filter('#kept')->getNode(0);
        $cut = $crawler->filter('#cut')->getNode(0);
        $cut->parentNode->removeChild($cut);

        $both = $this->createCrawler();
        $both->add($kept);
        $both->add($cut);

        $this->assertSame(['a', 'b'], $both->children('li')->each(static fn ($node) => $node->attr('class')));
    }

    public function testMatchClosestAndChildrenInsideAnEntityDeclaration()
    {
        $dom = new \DOMDocument();
        $dom->loadXML('<!DOCTYPE r [<!ENTITY e \'<ul class="x"><li class="a"/><li class="b"/></ul><ul class="y"/>\'>]><r>&e;</r>');

        $entity = $dom->documentElement->firstChild->firstChild;
        $list = $this->createCrawler($entity->firstChild);
        $items = $list->children();

        $this->assertTrue($list->matches('ul'));
        $this->assertTrue($this->createCrawler($entity->lastChild)->matches('ul + ul'));
        $this->assertTrue($items->eq(1)->matches('ul > li:last-child'));
        $this->assertSame('x', $items->eq(0)->closest('ul')->attr('class'));
        $this->assertSame('a', $list->children('li:first-child')->attr('class'));
        $this->assertSame('b', $list->children('li + li')->attr('class'));
    }

    public function testChildrenOfParentsAddedOutOfDocumentOrder()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<html lang="en"><body><ul id="first"><li class="a"></li></ul><ul id="second"><li class="b"></li></ul></body></html>');

        $parents = $this->createCrawler();
        $parents->add($crawler->filter('#second')->getNode(0));
        $parents->add($crawler->filter('#first')->getNode(0));

        $this->assertSame(['a', 'b'], $parents->children('li')->each(static fn ($node) => $node->attr('class')));
    }

    public function testClosestWithPositionalSelector()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<ul><li class="a">One</li><li class="b">Two</li><li class="c">Three</li></ul>');
        $second = $crawler->filter('li')->eq(1);

        $closest = $second->closest('li:nth-child(2)');
        $this->assertInstanceOf(Crawler::class, $closest);
        $this->assertSame('b', $closest->attr('class'));

        $this->assertNull($second->closest('li:nth-child(3)'));
    }

    public function testChildrenWithPositionalSelector()
    {
        $crawler = $this->createCrawler($this->getDoctype().'<ul><li class="a">One</li><li class="b">Two</li><li class="c">Three</li></ul>');
        $list = $crawler->filter('ul');

        $this->assertSame('b', $list->children('li:nth-child(2)')->attr('class'));
        $this->assertSame('a', $list->children('li:first-child')->attr('class'));
        $this->assertSame(0, $list->children('li:nth-child(4)')->count());
    }

    public function testClosest()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div class="lorem2 ok">
                    <div>
                        <div class="lorem3 ko"></div>
                    </div>
                    <div class="lorem1 ok">
                        <div id="foo" class="newFoo ok">
                            <div class="lorem1 ko"></div>
                        </div>
                    </div>
                </div>
                <div class="lorem2 ko">
                </div>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $foo = $crawler->filter('#foo');

        $newFoo = $foo->closest('#foo');
        $this->assertInstanceOf(Crawler::class, $newFoo);
        $this->assertSame('newFoo ok', $newFoo->attr('class'));

        $lorem1 = $foo->closest('.lorem1');
        $this->assertInstanceOf(Crawler::class, $lorem1);
        $this->assertSame('lorem1 ok', $lorem1->attr('class'));

        $lorem2 = $foo->closest('.lorem2');
        $this->assertInstanceOf(Crawler::class, $lorem2);
        $this->assertSame('lorem2 ok', $lorem2->attr('class'));

        $this->assertSame('newFoo ok', $foo->closest('.ok')->attr('class'));
        $this->assertSame('newFoo ok', $foo->children()->closest('.ok')->attr('class'));
        $this->assertSame('lorem1 ko', $foo->children()->closest('div')->attr('class'));

        $lorem3 = $foo->closest('.lorem3');
        $this->assertNull($lorem3);

        $notFound = $foo->closest('.not-found');
        $this->assertNull($notFound);
    }

    public function testClosestWithOrphanedNode()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="foo" class="newFoo ok">
                    <div class="lorem1 ko"></div>
                </div>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $foo = $crawler->filter('#foo');

        $fooNode = $foo->getNode(0);

        $fooNode->parentNode->replaceChild($fooNode->ownerDocument->createElement('ol'), $fooNode);

        $body = $foo->closest('body');
        $this->assertNull($body);
    }

    public function testClosestWithManyNamespacesInScopeInLinearTime()
    {
        $xml = '<feed';
        for ($i = 0; $i < 3000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '>'.str_repeat('<entry class="a"/>', 200).'</feed>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);
        $entries = $crawler->children();

        $start = microtime(true);
        $this->assertSame(array_fill(0, 200, 'feed'), $entries->each(static fn ($entry) => $entry->closest('feed')->nodeName()));
        $this->assertSame(array_fill(0, 200, 'entry'), $entries->each(static fn ($entry) => $entry->closest('.a')->nodeName()));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testMatchesClosestAndChildrenWithNamespacesInScopeOfADetachedRoot()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r><c xmlns:a="urn:1"><a:b><a:d/></a:b></c></r>');
        $crawler->registerNamespace('a', 'urn:2');

        $c = $crawler->filterXPath('//c');
        $b = $crawler->filterXPath('//*[local-name()="b"]');
        $d = $crawler->filterXPath('//*[local-name()="d"]');
        $c->getNode(0)->parentNode->removeChild($c->getNode(0));

        $this->assertTrue($b->matches('a|b'));
        $this->assertSame('a:b', $d->closest('a|b')->nodeName());
        $this->assertSame(['a:b'], $c->children('a|b')->extract(['_name']));
    }

    public function testMatchesWithManuallyRegisteredNamespaceAndNamespacesDeclaredOnTheRootElement()
    {
        $crawler = $this->createCrawler();
        $crawler->addXmlContent('<r xmlns:a="urn:1"><a:b/><c xmlns:a="urn:2"><a:b/></c></r>');
        $crawler->registerNamespace('a', 'urn:2');

        $b = $crawler->filterXPath('//*[local-name()="b"]');

        $this->assertFalse($b->eq(0)->matches('a|b'));
        $this->assertTrue($b->eq(1)->matches('a|b'));
    }

    public function testClosestWithManyNamespacesInScopeOfADetachedRootInLinearTime()
    {
        $xml = '<r><c';
        for ($i = 0; $i < 4000; ++$i) {
            $xml .= ' xmlns:n'.$i.'="urn:n'.$i.'"';
        }
        $xml .= '>'.str_repeat('<p/>', 100).'</c></r>';

        $start = microtime(true);
        (new \DOMDocument())->loadXML($xml);
        $parsingTime = microtime(true) - $start;

        $crawler = $this->createCrawler();
        $crawler->addXmlContent($xml);
        $paragraphs = $crawler->filterXPath('//p');
        $c = $crawler->filterXPath('//c')->getNode(0);
        $c->parentNode->removeChild($c);

        $start = microtime(true);
        $this->assertCount(100, array_filter($paragraphs->each(static fn ($p) => $p->closest('c'))));
        $filteringTime = microtime(true) - $start;

        $this->assertLessThan(10 * $parsingTime + 1, $filteringTime);
    }

    public function testOuterHtml()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div class="foo">
                <ul>
                    <li>1</li>
                    <li>2</li>
                    <li>3</li>
                </ul>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $bar = $crawler->filter('ul');
        $output = $bar->outerHtml();
        $output = str_replace([' ', "\n"], '', $output);
        $expected = '<ul><li>1</li><li>2</li><li>3</li></ul>';
        $this->assertSame($expected, $output);
    }

    public function testNextAll()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li')->eq(1);
        $this->assertNotSame($crawler, $crawler->nextAll(), '->nextAll() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->nextAll(), '->nextAll() returns a new instance of a crawler');

        $nodes = $crawler->nextAll();
        $this->assertEquals(1, $nodes->count());
        $this->assertEquals('Three', $nodes->eq(0)->text());

        try {
            $this->createTestCrawler()->filterXPath('//ol')->nextAll();
            $this->fail('->nextAll() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->nextAll() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public function testPreviousAll()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li')->eq(2);
        $this->assertNotSame($crawler, $crawler->previousAll(), '->previousAll() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->previousAll(), '->previousAll() returns a new instance of a crawler');

        $nodes = $crawler->previousAll();
        $this->assertEquals(2, $nodes->count());
        $this->assertEquals('Two', $nodes->eq(0)->text());

        try {
            $this->createTestCrawler()->filterXPath('//ol')->previousAll();
            $this->fail('->previousAll() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->previousAll() throws an \InvalidArgumentException if the node list is empty');
        }
    }

    public function testChildren()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//ul');
        $this->assertNotSame($crawler, $crawler->children(), '->children() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $crawler->children(), '->children() returns a new instance of a crawler');

        $nodes = $crawler->children();
        $this->assertEquals(3, $nodes->count());
        $this->assertEquals('One', $nodes->eq(0)->text());
        $this->assertEquals('Two', $nodes->eq(1)->text());
        $this->assertEquals('Three', $nodes->eq(2)->text());

        try {
            $this->createTestCrawler()->filterXPath('//ol')->children();
            $this->fail('->children() throws an \InvalidArgumentException if the node list is empty');
        } catch (\InvalidArgumentException $e) {
            $this->assertTrue(true, '->children() throws an \InvalidArgumentException if the node list is empty');
        }

        try {
            $crawler = $this->createCrawler('<p></p>');
            $crawler->filter('p')->children();
            $this->assertTrue(true, '->children() does not trigger a notice if the node has no children');
        } catch (Notice $e) {
            $this->fail('->children() does not trigger a notice if the node has no children');
        }
    }

    public function testFilteredChildren()
    {
        $html = <<<'HTML'
            <html lang="en">
            <body>
                <div id="foo">
                    <div class="lorem">
                        <p class="lorem"></p>
                    </div>
                    <div class="lorem">
                        <span class="lorem"></span>
                    </div>
                    <span class="ipsum"></span>
                </div>
            </body>
            </html>
            HTML;

        $crawler = $this->createCrawler($this->getDoctype().$html);
        $foo = $crawler->filter('#foo');

        $this->assertEquals(3, $foo->children()->count());
        $this->assertEquals(2, $foo->children('.lorem')->count());
        $this->assertEquals(2, $foo->children('div')->count());
        $this->assertEquals(2, $foo->children('div.lorem')->count());
        $this->assertEquals(1, $foo->children('span')->count());
        $this->assertEquals(1, $foo->children('span.ipsum')->count());
        $this->assertEquals(1, $foo->children('.ipsum')->count());
    }

    public function testAncestors()
    {
        $crawler = $this->createTestCrawler()->filterXPath('//li[1]');

        $nodes = $crawler->ancestors();

        $this->assertNotSame($crawler, $nodes, '->ancestors() returns a new instance of a crawler');
        $this->assertInstanceOf(Crawler::class, $nodes, '->ancestors() returns a new instance of a crawler');

        $this->assertEquals(3, $crawler->ancestors()->count());

        $this->assertEquals(0, $this->createTestCrawler()->filterXPath('//html')->ancestors()->count());
    }

    public function testAncestorsThrowsIfNodeListIsEmpty()
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createTestCrawler()->filterXPath('//ol')->ancestors();
    }

    #[DataProvider('getBaseTagData')]
    public function testBaseTag($baseValue, $linkValue, $expectedUri, $currentUri = null, $description = '')
    {
        $crawler = $this->createCrawler($this->getDoctype().'<html><base href="'.$baseValue.'"><a href="'.$linkValue.'"></a></html>', $currentUri);
        $this->assertEquals($expectedUri, $crawler->filterXPath('//a')->link()->getUri(), $description);
    }

    public static function getBaseTagData()
    {
        return [
            ['http://base.com', 'link', 'http://base.com/link'],
            ['//base.com', 'link', 'https://base.com/link', 'https://domain.com', '<base> tag can use a schema-less URL'],
            ['path/', 'link', 'https://domain.com/path/link', 'https://domain.com', '<base> tag can set a path'],
            ['http://base.com', '#', 'http://base.com#', 'http://domain.com/path/link', '<base> tag does work with links to an anchor'],
            ['http://base.com', '', 'http://base.com', 'http://domain.com/path/link', '<base> tag does work with empty links'],
        ];
    }

    #[DataProvider('getBaseTagWithFormData')]
    public function testBaseTagWithForm($baseValue, $actionValue, $expectedUri, $currentUri = null, $description = null)
    {
        $crawler = $this->createCrawler($this->getDoctype().'<html><base href="'.$baseValue.'"><form method="post" action="'.$actionValue.'"><button type="submit" name="submit"/></form></html>', $currentUri);
        $this->assertEquals($expectedUri, $crawler->filterXPath('//button')->form()->getUri(), $description);
    }

    public static function getBaseTagWithFormData()
    {
        return [
            ['https://base.com/', 'link/', 'https://base.com/link/', 'https://base.com/link/', '<base> tag does work with a path and relative form action'],
            ['/basepath', '/registration', 'http://domain.com/registration', 'http://domain.com/registration', '<base> tag does work with a path and form action'],
            ['/basepath', '', 'http://domain.com/registration', 'http://domain.com/registration', '<base> tag does work with a path and empty form action'],
            ['http://base.com/', '/registration', 'http://base.com/registration', 'http://domain.com/registration', '<base> tag does work with a URL and form action'],
            ['http://base.com/', 'http://base.com/registration', 'http://base.com/registration', null, '<base> tag does work with a URL and form action'],
            ['http://base.com', '', 'http://domain.com/path/form', 'http://domain.com/path/form', '<base> tag does work with a URL and an empty form action'],
            ['http://base.com/path', '/registration', 'http://base.com/registration', 'http://domain.com/path/form', '<base> tag does work with a URL and form action'],
        ];
    }

    public function testCountOfNestedElements()
    {
        $crawler = $this->createCrawler('<html><body><ul><li>List item 1<ul><li>Sublist item 1</li><li>Sublist item 2</ul></li></ul></body></html>');

        $this->assertCount(1, $crawler->filter('li:contains("List item 1")'));
    }

    public function testEvaluateReturnsTypedResultOfXPathExpressionOnADocumentSubset()
    {
        $crawler = $this->createTestCrawler();

        $result = $crawler->filterXPath('//form/input')->evaluate('substring-before(@name, "Name")');

        $this->assertSame(['Text', 'Foo', 'Bar'], $result);
    }

    public function testEvaluateReturnsTypedResultOfNamespacedXPathExpressionOnADocumentSubset()
    {
        $crawler = $this->createTestXmlCrawler();

        $result = $crawler->filterXPath('//yt:accessControl/@action')->evaluate('string(.)');

        $this->assertSame(['comment', 'videoRespond'], $result);
    }

    public function testEvaluateReturnsTypedResultOfNamespacedXPathExpression()
    {
        $crawler = $this->createTestXmlCrawler();
        $crawler->registerNamespace('youtube', 'http://gdata.youtube.com/schemas/2007');

        $result = $crawler->evaluate('string(//youtube:accessControl/@action)');

        $this->assertSame(['comment'], $result);
    }

    public function testEvaluateReturnsACrawlerIfXPathExpressionEvaluatesToANode()
    {
        $crawler = $this->createTestCrawler()->evaluate('//form/input[1]');

        $this->assertInstanceOf(Crawler::class, $crawler);
        $this->assertCount(1, $crawler);
        $this->assertSame('input', $crawler->first()->nodeName());
    }

    public function testEvaluateThrowsAnExceptionIfDocumentIsEmpty()
    {
        $this->expectException(\LogicException::class);
        $this->createCrawler()->evaluate('//form/input[1]');
    }

    public function testAddHtmlContentUnsupportedCharset()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($this->getDoctype().file_get_contents(__DIR__.'/Fixtures/windows-1250.html'), 'Windows-1250');

        $this->assertEquals('Žťčýů', $crawler->filterXPath('//p')->text());
    }

    public function testAddXmlContentWithErrors()
    {
        $internalErrors = libxml_use_internal_errors(true);

        $crawler = $this->createCrawler();
        $crawler->addXmlContent(<<<'EOF'
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">
            <html>
                <head>
                </head>
                <body>
                    <nav><a href="#"><a href="#"></nav>
                </body>
            </html>
            EOF,
            'UTF-8'
        );

        $this->assertGreaterThan(1, libxml_get_errors());

        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);
    }

    public function testAddHtml5()
    {
        // Ensure a bug specific to the DOM extension is fixed (see https://github.com/symfony/symfony/issues/28596)
        $crawler = $this->createCrawler();
        $crawler->add($this->getDoctype().'<html><body><h1><p>Foo</p></h1></body></html>');
        $this->assertEquals('Foo', $crawler->filterXPath('//h1')->text(), '->add() adds nodes from a string');
    }

    #[DataProvider('html5Provider')]
    public function testHtml5ParserParseContentStartingWithValidHeading(string $content)
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent($content);
        self::assertEquals(
            'Foo',
            $crawler->filterXPath('//h1')->text(),
            '->addHtmlContent() parses valid HTML with comment before doctype'
        );
    }

    public static function html5Provider(): iterable
    {
        $html = self::getDoctype().'<html><body><h1><p>Foo</p></h1></body></html>';
        $BOM = \chr(0xEF).\chr(0xBB).\chr(0xBF);

        yield 'BOM first' => [$BOM.$html];
        yield 'Single comment' => ['<!-- comment -->'.$html];
        yield 'Multiline comment' => ["<!-- \n multiline comment \n -->".$html];
        yield 'Several comments' => ['<!--c--> <!--cc-->'.$html];
        yield 'Whitespaces' => ['    '.$html];
        yield 'All together' => [$BOM.'  <!--c-->'.$html];
    }

    public function testHtml5MalformedContent()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent('<script&>');
        self::assertEquals('<head></head><body></body>', $crawler->html());
    }

    public function testAlpineJs()
    {
        $crawler = $this->createCrawler();
        $crawler->addHtmlContent(file_get_contents(__DIR__.'/Fixtures/alpine-js.html'));

        $this->assertCount(1, $crawler->filterXPath('//button'));
        $this->assertCount(3, $crawler->filterXPath('//div'));
    }

    public function testInvalidCharset()
    {
        $email = "Content-Type: text/html; charset=foobar\n\n<!DOCTYPE html><html><body>One Two Three</body></html>";
        $crawler = $this->createCrawler($email);
        // Not really needed anymore, since the test would already have crashed with: ValueError: Dom\HTMLDocument::createFromString(): Argument #3 ($overrideEncoding) must be a valid document encoding
        $this->assertSame('Content-Type: text/html; charset=foobar One Two Three', $crawler->text());
    }

    protected function createTestCrawler($uri = null)
    {
        $html = $this->getDoctype().'
            <html>
                <body>
                    <a href="foo">Foo</a>
                    <a href="/foo">   Fabien\'s Foo   </a>
                    <a href="/foo">Fabien"s Foo</a>
                    <a href="/foo">\' Fabien"s Foo</a>

                    <a href="/bar"><img alt="Bar"/></a>
                    <a href="/bar"><img alt="   Fabien\'s Bar   "/></a>
                    <a href="/bar"><img alt="Fabien&quot;s Bar"/></a>
                    <a href="/bar"><img alt="\' Fabien&quot;s Bar"/></a>

                    <a href="?get=param">GetLink</a>

                    <a href="/example">Klausi|Claudiu</a>

                    <form action="foo" id="FooFormId">
                        <input type="text" value="TextValue" name="TextName" />
                        <input type="submit" value="FooValue" name="FooName" id="FooId" />
                        <input type="button" value="BarValue" name="BarName" id="BarId" />
                        <button value="ButtonValue" name="ButtonName" id="ButtonId" />
                    </form>

                    <input type="submit" value="FooBarValue" name="FooBarName" form="FooFormId" />
                    <input type="text" value="FooTextValue" name="FooTextName" form="FooFormId" />

                    <input type="image" alt="ImageAlt" form="FooFormId">
                    <button form="FooFormId">ButtonText</button>

                    <ul class="first">
                        <li class="first">One</li>
                        <li>Two</li>
                        <li>Three</li>
                    </ul>
                    <ul>
                        <li>One Bis</li>
                        <li>Two Bis</li>
                        <li>Three Bis</li>
                    </ul>
                    <p class="whitespace">
                        Elsa
                        &lt;3
                    </p>
                    <div id="parent">
                        <div id="child"></div>
                        <div id="child2" xmlns:foo="http://example.com"></div>
                    </div>
                    <div id="sibling"><img /></div>
                    <div id="complex-elements">
                        <div class="one"> Parent text <span>Child text</span> </div>
                        <div class="two"> <span>Child text</span> Parent text </div>
                        <div class="three"> Parent text <span>Child text</span> Parent text </div>
                        <div class="four">  <span>Child text</span>  </div>
                        <div class="five"><span>Child text</span>  <span>Another child</span></div>
                        <script class="six" type="text/javascript"> console.log("Test JavaScript content"); </script>
                    </div>
                </body>
            </html>
        ';

        return $this->createCrawler($html, $uri);
    }

    protected function createTestXmlCrawler($uri = null)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
            <entry xmlns="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/" xmlns:yt="http://gdata.youtube.com/schemas/2007">
                <id>tag:youtube.com,2008:video:kgZRZmEc9j4</id>
                <yt:accessControl action="comment" permission="allowed"/>
                <yt:accessControl action="videoRespond" permission="moderated"/>
                <media:group>
                    <media:title type="plain">Chordates - CrashCourse Biology #24</media:title>
                    <yt:aspectRatio>widescreen</yt:aspectRatio>
                </media:group>
                <media:category label="Music" scheme="http://gdata.youtube.com/schemas/2007/categories.cat">Music</media:category>
                <CaseSensitiveTag>Some Content</CaseSensitiveTag>
            </entry>';

        return $this->createCrawler($xml, $uri);
    }

    protected function createDomDocument()
    {
        $dom = new \DOMDocument();
        $dom->loadXML('<html><div class="foo"></div></html>');

        return $dom;
    }

    protected function createNodeList()
    {
        $dom = new \DOMDocument();
        $dom->loadXML('<html><div class="foo"></div></html>');
        $domxpath = new \DOMXPath($dom);

        return $domxpath->query('//div');
    }
}
