<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Parser\NativeParser;
use Symfony\Component\HtmlSanitizer\Parser\ParserInterface;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

class HtmlSanitizerCustomTest extends TestCase
{
    public function testSanitizeForHead()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertSame(
            '',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<div style="width: 100px">Hello world</div>')
        );
    }

    #[DataProvider('provideSanitizeForHeadWithSafeElements')]
    public function testSanitizeForHeadWithSafeElements(string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame($expected, (new HtmlSanitizer($config))->sanitizeFor('head', $input));
    }

    public static function provideSanitizeForHeadWithSafeElements(): iterable
    {
        yield 'stylesheet' => ['<link rel="stylesheet" href="https://evil.example/x.css">', ''];
        yield 'data stylesheet' => ['<link rel="stylesheet" href="data:text/css,body{background:url(https://evil.example/leak)}">', ''];
        yield 'import' => ['<link rel="import" href="https://evil.example/x.html">', ''];
        yield 'referrer policy' => ['<meta name="referrer" content="unsafe-url">', ''];
        yield 'title' => ['<title>Hello</title>', '<title>Hello</title>'];
    }

    public function testSanitizeWithSafeElementsDropsReferrerPolicy()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame(
            '<a href="https://evil.example/">Hello</a><img src="https://evil.example/pixel" />',
            $this->sanitize($config, '<a href="https://evil.example/" referrerpolicy="unsafe-url">Hello</a><img src="https://evil.example/pixel" referrerpolicy="unsafe-url">')
        );
    }

    public function testSanitizeWithSafeElementsDropsPlaintext()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame('Hello', $this->sanitize($config, 'Hello<plaintext>the rest of the page'));
    }

    public function testSanitizeWithSafeElementsBlocksHtmlAndBody()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame('<p>Hello</p>', $this->sanitize($config, '<body inert><p>Hello</p></body>'));
        $this->assertSame('<p>Hello</p>', $this->sanitize($config, '<html dir="rtl"><p>Hello</p></html>'));
        $this->assertSame('<div>Hello</div>', $this->sanitize($config, '<div><body inert>Hello</body></div>'));

        $document = '<html dir="rtl"><head><title>Hello</title></head><body inert><p>world</p></body></html>';
        $this->assertSame('<p>world</p>', $this->sanitize($config, $document));
        $this->assertSame('<p>world</p>', (new HtmlSanitizer($config))->sanitizeFor('html', $document));
    }

    public function testSanitizeWithSafeElementsDropsTheOpenerLinkType()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame(
            '<a href="https://example.com/" target="_blank">Hello</a>',
            $this->sanitize($config, '<a href="https://example.com/" target="_blank" rel="opener">Hello</a>')
        );

        $this->assertSame(
            '<a href="https://example.com/" target="_blank" rel="nofollow noreferrer">Hello</a>',
            $this->sanitize($config, '<a href="https://example.com/" target="_blank" rel="nofollow OPENER noreferrer">Hello</a>')
        );

        $this->assertSame(
            '<area href="https://example.com/" target="_blank" />',
            $this->sanitize($config, '<area href="https://example.com/" target="_blank" rel="opener">')
        );
    }

    public function testSanitizeWithSafeElementsTurnsNamedTargetsIntoBlank()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        foreach (['foo', '_new', ' _blank'] as $target) {
            $this->assertSame(
                '<a href="https://example.com/" target="_blank">Hello</a>',
                $this->sanitize($config, \sprintf('<a href="https://example.com/" target="%s">Hello</a>', $target))
            );
        }

        foreach (['_blank', '_BLANK', '_self', '_parent', '_top'] as $target) {
            $this->assertSame(
                \sprintf('<a href="https://example.com/" target="%s" rel="noopener">Hello</a>', $target),
                $this->sanitize($config, \sprintf('<a href="https://example.com/" target="%s" rel="noopener">Hello</a>', $target))
            );
        }
    }

    #[DataProvider('provideFormTargets')]
    public function testSanitizeWithStaticElementsTurnsNamedFormTargetsIntoBlankAndDropsTheOpenerLinkType(string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowStaticElements()
        ;

        $output = $this->sanitize($config, $input);

        $this->assertSame($expected, $output);
    }

    public static function provideFormTargets(): iterable
    {
        yield 'named target of a form' => [
            '<form action="https://example.com/" target="checkout"><button>Pay</button></form>',
            '<form action="https://example.com/" target="_blank"><button>Pay</button></form>',
        ];

        yield 'opener link type of a form' => [
            '<form action="https://example.com/" target="_blank" rel="nofollow OPENER noreferrer"><button>Pay</button></form>',
            '<form action="https://example.com/" target="_blank" rel="nofollow noreferrer"><button>Pay</button></form>',
        ];

        yield 'only the opener link type of a form' => [
            '<form action="https://example.com/" target="_blank" rel="opener"><button>Pay</button></form>',
            '<form action="https://example.com/" target="_blank"><button>Pay</button></form>',
        ];

        yield 'named formtarget of a button' => [
            '<form action="https://example.com/"><button formtarget="_new">Pay</button></form>',
            '<form action="https://example.com/"><button formtarget="_blank">Pay</button></form>',
        ];

        yield 'named formtarget of an input' => [
            '<form action="https://example.com/"><input type="submit" formtarget=" _blank" /></form>',
            '<form action="https://example.com/"><input type="submit" formtarget="_blank" /></form>',
        ];

        yield 'keywords' => [
            '<form action="https://example.com/" target="_top" rel="noopener"><button formtarget="_SELF">Pay</button><input type="image" formtarget="_parent" /></form>',
            '<form action="https://example.com/" target="_top" rel="noopener"><button formtarget="_SELF">Pay</button><input type="image" formtarget="_parent" /></form>',
        ];
    }

    public function testSanitizeTurnsTheNamedTargetOfBaseIntoBlank()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowElement('base', ['target'])
        ;

        $output = $this->sanitize($config, '<base target="checkout" /><a href="https://example.com/">Pay</a>');

        $this->assertSame('<base target="_blank" /><a href="https://example.com/">Pay</a>', $output);
    }

    public function testSanitizeWithSafeElementsDropsAttributesThatActOnThePage()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame(
            '<img src="https://example.com/x.png" />',
            $this->sanitize($config, '<img name="cookie" src="https://example.com/x.png">')
        );

        $this->assertSame(
            '<details open><summary>Hello</summary>world</details>',
            $this->sanitize($config, '<details name="faq" open><summary>Hello</summary>world</details>')
        );

        $this->assertSame('<label>Hello</label>', $this->sanitize($config, '<label for="delete-account">Hello</label>'));
        $this->assertSame('<p>Hello</p>', $this->sanitize($config, '<p is="page-widget">Hello</p>'));
        $this->assertSame('<span>Hello</span>', $this->sanitize($config, '<span slot="header">Hello</span>'));

        $this->assertSame(
            '<a href="https://example.com/">Hello</a>',
            $this->sanitize($config, '<a href="https://example.com/" accesskey="s" tabindex="1" download="invoice.pdf">Hello</a>')
        );
    }

    public function testSanitizeWithSafeElementsDropsElementsThatActOnThePage()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame('Hello', $this->sanitize($config, 'Hello<button type="reset">world</button>'));
        $this->assertSame('Hello', $this->sanitize($config, 'Hello<dialog open>world</dialog>'));
        $this->assertSame('Hello', $this->sanitize($config, 'Hello<datalist id="emails"><option>world</option></datalist>'));
    }

    public function testSanitizeWithSafeElementsKeepsIds()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowRelativeLinks()
        ;

        $this->assertSame(
            '<a href="#intro">Hello</a><h2 id="intro">world</h2>',
            $this->sanitize($config, '<a href="#intro">Hello</a><h2 id="intro">world</h2>')
        );
    }

    public function testSanitizeWithSafeElementsKeepsImageMapNames()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
        ;

        $this->assertSame(
            '<img src="https://example.com/x.png" usemap="#m" /><map name="m"><area href="https://example.com/" alt="Example" shape="rect" coords="0,0,10,10" /></map>',
            $this->sanitize($config, '<img src="https://example.com/x.png" usemap="#m"><map name="m"><area href="https://example.com/" alt="Example" shape="rect" coords="0,0,10,10"></map>')
        );

        $this->assertSame(
            '<img src="https://example.com/x.png" /><a href="https://example.com/">Hello</a>',
            $this->sanitize($config, '<img name="m" src="https://example.com/x.png"><a name="m" href="https://example.com/">Hello</a>')
        );
    }

    public function testSanitizeForTextarea()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertSame(
            '&lt;div style&#61;&#34;width: 100px&#34;&gt;Hello&lt;/div&gt; world',
            (new HtmlSanitizer($config))->sanitizeFor('textarea', '<div style="width: 100px">Hello</div> world')
        );
    }

    public function testSanitizeForTitle()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertSame(
            '&lt;div style&#61;&#34;width: 100px&#34;&gt;Hello&lt;/div&gt; world',
            (new HtmlSanitizer($config))->sanitizeFor('title', '<div style="width: 100px">Hello</div> world')
        );
    }

    public function testSanitizeDeepNestedString()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertNotEmpty($this->sanitize($config, str_repeat('<div>T', 10000)));
    }

    #[RunInSeparateProcess]
    public function testSanitizeDeeplyNestedHtml()
    {
        $config = (new HtmlSanitizerConfig())
            ->blockElement('span')
            ->withMaxInputLength(-1)
        ;

        $this->assertSame('Lorem', $this->sanitize($config, str_repeat('<span>', 40000).'Lorem'));
    }

    public function testSanitizeKeepsNestedSvgAndMathMlElements()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p')
            ->allowElement('svg')
            ->allowElement('circle')
            ->allowElement('math')
            ->allowElement('mi')
        ;

        $this->assertSame(
            '<p><svg><circle></circle></svg><math><mi>x</mi></math></p>',
            $this->sanitize($config, '<p><svg><circle></circle></svg><math><mi>x</mi></math></p>')
        );
    }

    public function testSanitizeUnclosedFormattingElements()
    {
        $config = (new HtmlSanitizerConfig())->allowSafeElements();

        $input = '<p>';
        for ($i = 0; $i < 400; ++$i) {
            $input .= '<b id='.$i.'>';
        }
        $input .= str_repeat('<p>x', 1000);

        $this->assertLessThan(2 * \strlen($input), \strlen($this->sanitize($config, $input)));
        $this->assertLessThan(2 * \strlen($input), \strlen((new HtmlSanitizer($config))->sanitizeFor('td', $input)));
    }

    public function testSanitizeNullByte()
    {
        $this->assertSame('Null byte�', $this->sanitize(new HtmlSanitizerConfig(), "Null byte\0"));
        $this->assertSame('Null byte�', $this->sanitize(new HtmlSanitizerConfig(), 'Null byte&#0;'));
    }

    public function testSanitizeInvalidUtf8()
    {
        $this->assertSame('', $this->sanitize(new HtmlSanitizerConfig(), "Invalid \xFF byte"));
        $this->assertSame('Hello ', $this->sanitize((new HtmlSanitizerConfig())->withMaxInputLength(7), 'Hello é'));
    }

    public function testSanitizePlainTextForOtherContexts()
    {
        $sanitizer = new HtmlSanitizer((new HtmlSanitizerConfig())->allowElement('pre'));

        $this->assertSame('', $sanitizer->sanitizeFor('head', 'Hello world'));
        $this->assertSame('Hello world', $sanitizer->sanitizeFor('pre', "\nHello world"));
    }

    public function testSanitizePlainTextWithCustomParser()
    {
        $parser = new class implements ParserInterface {
            public function parse(string $html, string $context = 'body'): ?\Dom\Node
            {
                return (new NativeParser())->parse(strtoupper($html), $context);
            }
        };

        $this->assertSame('HELLO WORLD', (new HtmlSanitizer(new HtmlSanitizerConfig(), $parser))->sanitize('Hello world'));
    }

    public function testSanitizeDefaultBody()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertSame(
            '<div>Hello</div> world',
            (new HtmlSanitizer($config))->sanitize('<div style="width: 100px">Hello</div> world')
        );
    }

    public function testAllowElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
        ;

        $this->assertSame(
            '<div>Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            ' world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testAllowElementWithAttribute()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div', ['style'])
        ;

        $this->assertSame(
            '<div style="width: 100px">Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            ' world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testBlockElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->blockElement('div')
        ;

        $this->assertSame(
            'Hello world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            ' world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testDropElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->blockElement('div')
            ->dropElement('div')
        ;

        $this->assertSame(
            ' world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            ' world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testAllowSafeElementsAfterDropElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->dropElement('span')
            ->allowSafeElements()
        ;

        $this->assertSame(
            '<span>Hello</span> world',
            $this->sanitize($config, '<span>Hello</span> world')
        );
    }

    public function testAllowAttributeOnElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('span')
            ->allowAttribute('style', ['div'])
        ;

        $this->assertSame(
            '<div style="width: 100px">Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            '<span>Hello</span> world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testAllowAttributeEverywhere()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('span')
            ->allowAttribute('style', '*')
        ;

        $this->assertSame(
            '<div style="width: 100px">Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            '<span style="width: 100px">Hello</span> world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testDropAttributeOnElement()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('span')
            ->allowAttribute('style', '*')
            ->dropAttribute('style', 'span')
        ;

        $this->assertSame(
            '<div style="width: 100px">Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            '<span>Hello</span> world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testDropAttributeEverywhere()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('span')
            ->allowAttribute('style', '*')
            ->dropAttribute('style', '*')
        ;

        $this->assertSame(
            '<div>Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            '<span>Hello</span> world',
            $this->sanitize($config, '<span style="width: 100px">Hello</span> world')
        );
    }

    public function testSiblingOrderIsPreservedAcrossIgnoredAndDroppedNodes()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p')
            ->allowElement('b')
            ->blockElement('span')
            ->dropElement('script')
        ;

        $this->assertSame(
            '<p>One <b>two</b> three</p> four',
            $this->sanitize($config, '<p>One <!-- ignored --><span><b>two</b></span><script>removed</script> three</p> four')
        );
    }

    public function testForcedAttributesAreAppliedWhenNoInputAttributesCanBeCopied()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p')
            ->allowElement('span', ['title'])
            ->forceAttribute('p', 'class', 'intro')
            ->forceAttribute('span', 'lang', 'fr')
        ;

        $this->assertSame(
            '<p class="intro"><span lang="fr">Bonjour</span><span title="Hello" lang="fr">Salut</span></p>',
            $this->sanitize($config, '<p title="Ignored"><span>Bonjour</span><span title="Hello">Salut</span></p>')
        );
    }

    public function testForceAttribute()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div')
            ->allowElement('img', '*')
            ->allowElement('a', ['href'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->forceAttribute('img', 'loading', 'lazy')
        ;

        $this->assertSame(
            '<img title="My image" src="https://example.com/image.png" loading="lazy" />',
            $this->sanitize($config, '<img title="My image" src="https://example.com/image.png" loading="eager" onerror="alert(\'1234\')" />')
        );

        $this->assertSame(
            '<a rel="noopener noreferrer">Hello</a> world',
            $this->sanitize($config, '<a>Hello</a> world')
        );

        $this->assertSame(
            '<a href="https://symfony.com" rel="noopener noreferrer">Hello</a> world',
            $this->sanitize($config, '<a href="https://symfony.com">Hello</a> world')
        );

        $this->assertSame(
            '<div>Hello</div> world',
            $this->sanitize($config, '<div style="width: 100px">Hello</div> world')
        );

        $this->assertSame(
            '<a href="https://symfony.com" rel="noopener noreferrer">Hello</a> world',
            $this->sanitize($config, '<a href="https://symfony.com" rel="noopener">Hello</a> world')
        );
    }

    public function testForceHttps()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->forceHttpsUrls()
        ;

        $this->assertSame(
            '<a href="https://symfony.com">Hello world</a>',
            $this->sanitize($config, '<a href="http://symfony.com">Hello world</a>')
        );

        $this->assertSame(
            '<a href="https://symfony.com">Hello world</a>',
            $this->sanitize($config, '<a href="https://symfony.com">Hello world</a>')
        );

        $this->assertSame(
            '<a>Hello world</a>',
            $this->sanitize($config, '<a href="/index.php">Hello world</a>')
        );
    }

    public function testAllowLinksSchemes()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['https'])
        ;

        $this->assertSame(
            '<a href="https://trusted.com">Hello world</a>',
            $this->sanitize($config, '<a href="https://trusted.com">Hello world</a>')
        );

        $this->assertSame(
            '<a>Hello world</a>',
            $this->sanitize($config, '<a href="mailto:galopintitouan@gmail.com">Hello world</a>')
        );
    }

    public function testAllowLinksHosts()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowLinkHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<a href="https://trusted.com">Hello world</a>',
            $this->sanitize($config, '<a href="https://trusted.com">Hello world</a>')
        );

        $this->assertSame(
            '<a>Hello world</a>',
            $this->sanitize($config, '<a href="https://untrusted.com">Hello world</a>')
        );
    }

    public function testAreaUsesLinkPolicy()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('area', ['href'])
            ->allowLinkHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<area href="https://trusted.com" />',
            $this->sanitize($config, '<area href="https://trusted.com">')
        );

        $this->assertSame(
            '<area />',
            $this->sanitize($config, '<area href="https://untrusted.com">')
        );
    }

    public function testAllowLinksRelative()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowRelativeLinks()
        ;

        $this->assertSame(
            '<a href="/index.php">Hello world</a>',
            $this->sanitize($config, '<a href="/index.php">Hello world</a>')
        );

        $this->assertSame(
            '<a href="https://symfony.com">Hello world</a>',
            $this->sanitize($config, '<a href="https://symfony.com">Hello world</a>')
        );
    }

    public function testAllowLinksRelativeDoesNotAllowSchemeRelativeHosts()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowLinkHosts(['trusted.com'])
            ->allowRelativeLinks()
        ;

        foreach (['https:untrusted.com', 'https:untrusted.com/login', 'http:untrusted.com', 'https:/untrusted.com', 'https:///untrusted.com', '///untrusted.com', '//untrusted.com', 'https://://untrusted.com/', 'https://:/untrusted.com/', '//:/untrusted.com/'] as $href) {
            $this->assertSame(
                '<a>Hello world</a>',
                $this->sanitize($config, \sprintf('<a href="%s">Hello world</a>', $href))
            );
        }

        $this->assertSame(
            '<a href="/index.php">Hello world</a>',
            $this->sanitize($config, '<a href="/index.php">Hello world</a>')
        );

        $this->assertSame(
            '<a href="https://trusted.com/index.php">Hello world</a>',
            $this->sanitize($config, '<a href="https://trusted.com/index.php">Hello world</a>')
        );
    }

    public function testAllowMediaSchemes()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src'])
            ->allowMediaSchemes(['https'])
        ;

        $this->assertSame(
            '<img src="https://trusted.com" />',
            $this->sanitize($config, '<img src="https://trusted.com" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img src="http://trusted.com" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img src="/image.png" />')
        );
    }

    public function testAllowMediasHosts()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img src="https://trusted.com" />',
            $this->sanitize($config, '<img src="https://trusted.com" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img src="https://untrusted.com" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img src="/image.png" />')
        );
    }

    #[DataProvider('provideDataUrlsWithAllowedMediaHosts')]
    public function testAllowMediasHostsWithDataUrls(string $context, string $element, string $attribute, string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement($element, [$attribute])
            ->allowMediaHosts(['trusted.com'])
        ;
        $sanitizer = new HtmlSanitizer($config);

        $output = $sanitizer->sanitizeFor($context, $input);

        $this->assertSame($expected, $output);
    }

    public static function provideDataUrlsWithAllowedMediaHosts(): iterable
    {
        yield 'iframe' => ['body', 'iframe', 'src', '<iframe src="data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>', '<iframe></iframe>'];
        yield 'iframe with an upper case scheme' => ['body', 'iframe', 'src', '<iframe src="DATA:text/html,x"></iframe>', '<iframe></iframe>'];
        yield 'embed' => ['body', 'embed', 'src', '<embed src="data:text/html;base64,eA==">', '<embed />'];
        yield 'object' => ['body', 'object', 'data', '<object data="data:text/html,x"></object>', '<object></object>'];
        yield 'portal' => ['body', 'portal', 'src', '<portal src="data:text/html,x"></portal>', '<portal></portal>'];
        yield 'link' => ['head', 'link', 'href', '<link href="data:text/css,a{}">', '<link />'];
        yield 'iframe from an allowed host' => ['body', 'iframe', 'src', '<iframe src="https://trusted.com/embed"></iframe>', '<iframe src="https://trusted.com/embed"></iframe>'];
        yield 'image' => ['body', 'img', 'src', '<img src="data:image/png;base64,eA==">', '<img src="data:image/png;base64,eA&#61;&#61;" />'];
    }

    public function testDataUrlsInIframesWithoutAllowedMediaHosts()
    {
        $config = (new HtmlSanitizerConfig())->allowElement('iframe', ['src']);
        $sanitizer = new HtmlSanitizer($config);

        $output = $sanitizer->sanitize('<iframe src="data:text/html,x"></iframe>');

        $this->assertSame('<iframe src="data:text/html,x"></iframe>', $output);
    }

    public function testAllowMediasRelative()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src'])
            ->allowRelativeMedias()
        ;

        $this->assertSame(
            '<img src="/image.png" />',
            $this->sanitize($config, '<img src="/image.png" />')
        );

        $this->assertSame(
            '<img src="https://trusted.com" />',
            $this->sanitize($config, '<img src="https://trusted.com" />')
        );
    }

    public function testAllowMediasRelativeDoesNotAllowSchemeRelativeHosts()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src'])
            ->allowMediaHosts(['trusted.com'])
            ->allowRelativeMedias()
        ;

        foreach (['https:untrusted.com/image.png', 'https:/untrusted.com/image.png', 'https:///untrusted.com/image.png', '///untrusted.com/image.png', '//untrusted.com/image.png', 'https://://untrusted.com/image.png', '//:/untrusted.com/image.png'] as $src) {
            $this->assertSame(
                '<img />',
                $this->sanitize($config, \sprintf('<img src="%s" />', $src))
            );
        }

        $this->assertSame(
            '<img src="/image.png" />',
            $this->sanitize($config, '<img src="/image.png" />')
        );

        $this->assertSame(
            '<img src="//trusted.com/image.png" />',
            $this->sanitize($config, '<img src="//trusted.com/image.png" />')
        );
    }

    public function testAllowedHostsApplyToHostZero()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowElement('img', ['src'])
            ->allowLinkHosts(['trusted.com'])
            ->allowRelativeLinks()
            ->allowMediaHosts(['trusted.com'])
            ->allowRelativeMedias()
        ;

        $this->assertSame('<a>Hello world</a>', $this->sanitize($config, '<a href="https://0/">Hello world</a>'));
        $this->assertSame('<a>Hello world</a>', $this->sanitize($config, '<a href="//0/login">Hello world</a>'));
        $this->assertSame('<img />', $this->sanitize($config, '<img src="https://0/image.png" />'));
    }

    #[DataProvider('provideAllowedCss')]
    public function testAllowCssProperties(string $style, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p', ['style'])
            ->allowCssProperties(['color', 'background', 'font', 'font-family', 'width', '--Progress'])
        ;

        $this->assertSame(\sprintf('<p style="%s">Hello</p>', $expected), $this->sanitize($config, \sprintf('<p style="%s">Hello</p>', $style)));
    }

    public static function provideAllowedCss(): iterable
    {
        yield 'keyword and length' => ['color: red; width: 50.5%', 'color: red; width: 50.5%'];
        yield 'negative number' => ['width: -.5em', 'width: -.5em'];
        yield 'hex color' => ['color: #1a1f36', 'color: #1a1f36'];
        yield 'rgb color' => ['color: rgb(1 2 3 / 50%)', 'color: rgb(1 2 3 / 50%)'];
        yield 'hsla color' => ['color: HSLA(120deg, 50%, 50%, .5)', 'color: HSLA(120deg, 50%, 50%, .5)'];
        yield 'oklch color' => ['color: oklch(0.7 0.1 200)', 'color: oklch(0.7 0.1 200)'];
        yield 'slash' => ['font: 12px/1.5 Arial, sans-serif', 'font: 12px/1.5 Arial, sans-serif'];
        yield 'single quotes' => ["font-family: 'Segoe UI'", 'font-family: &#039;Segoe UI&#039;'];
        yield 'double quotes' => ['font-family: &quot;Segoe UI&quot;, serif', 'font-family: &#34;Segoe UI&#34;, serif'];
        yield 'underscores' => ['font-family: __Inter_d65c78', 'font-family: __Inter_d65c78'];
        yield 'non-ASCII letters' => ["font-family: 微软雅黑, 'ＭＳ Ｐゴシック'", 'font-family: 微软雅黑, &#039;ＭＳ Ｐゴシック&#039;'];
        yield 'no spaces, and one semicolon too many' => ['color:red;;width:1px;', 'color: red; width: 1px'];
        yield 'line breaks' => ["\n  font:\r\n    12px\n\tArial;\n", 'font: 12px Arial'];
        yield 'upper case' => ['COLOR: Red', 'color: Red'];
        yield 'custom property' => ['--Progress: 50%; --progress: 10%', '--Progress: 50%'];
        yield 'important' => ['color: red !important; width: 1px ! IMPORTANT', 'color: red; width: 1px'];
        yield 'comment' => ['color: /* red; width: 1px; */ blue', 'color: blue'];
        yield 'unclosed comment' => ['color: red /*; width: 1px', 'color: red'];
    }

    #[DataProvider('provideDroppedCss')]
    public function testAllowCssPropertiesDropsOtherDeclarations(string $declaration)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p', ['style'])
            ->allowCssProperties(['color', 'background', 'font-family', 'width'])
        ;

        $this->assertSame('<p>Hello</p>', $this->sanitize($config, \sprintf('<p style="%s">Hello</p>', $declaration)));
        $this->assertSame('<p style="color: red; width: 1px">Hello</p>', $this->sanitize($config, \sprintf('<p style="color: red; %s; width: 1px">Hello</p>', $declaration)));
    }

    public static function provideDroppedCss(): iterable
    {
        yield 'other property' => ['position: fixed'];
        yield 'other property with an escape' => ['\\70osition: fixed'];
        yield 'other property split by a comment' => ['pos/**/ition: fixed'];
        yield 'allowed property split by a comment' => ['co/**/lor: blue'];
        yield 'url' => ['background: url(https://evil.example/t.gif)'];
        yield 'quoted url' => ["background: red url('https://evil.example/t.gif')"];
        yield 'upper case url' => ['background: URL(https://evil.example/t.gif)'];
        yield 'url with an escape' => ['background: u\\72l(https://evil.example/t.gif)'];
        yield 'relative url' => ['background: url(t.gif)'];
        yield 'image-set' => ["background: image-set('t.gif' 1x)"];
        yield 'src' => ["background: src('t.gif')"];
        yield 'variable' => ['color: var(--color)'];
        yield 'expression' => ['width: expression(alert)'];
        yield 'url in a color' => ['color: rgb(url(t.gif))'];
        yield 'function with the name of a color at the end' => ['color: x-rgb(1 2 3)'];
        yield 'other property in quotes' => ["font-family: 'a;position: fixed'"];
        yield 'unclosed quote' => ["font-family: 'a"];
        yield 'colon in quotes' => ["font-family: 'a: b'"];
        yield 'escape' => ['width: 1px\\9'];
        yield 'escape in quotes' => ["font-family: 'a\\' b'"];
        yield 'block' => ['color: {red}'];
        yield 'closing brace' => ['color: red}'];
        yield 'unclosed parenthesis' => ['color: rgb(1 2 3'];
        yield 'less-than sign' => ['color: &lt;red'];
        yield 'at sign' => ['color: @red'];
        yield 'no value' => ['color:'];
        yield 'only important' => ['color: !important'];
        yield 'no colon' => ['color'];
    }

    public function testAllowCssPropertiesWithAnEmptyList()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p', ['style'])
            ->allowCssProperties([])
        ;

        $this->assertSame('<p>Hello</p>', $this->sanitize($config, '<p style="color: red">Hello</p>'));
    }

    public function testAllowCssPropertiesDoesNotAllowTheStyleAttribute()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('p')
            ->allowCssProperties(['color'])
        ;

        $this->assertSame('<p>Hello</p>', $this->sanitize($config, '<p style="color: red">Hello</p>'));
    }

    public function testAllowMediasHostsInSrcset()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src', 'srcset'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/b.png 2x" />',
            $this->sanitize($config, '<img srcset="https://untrusted.com/a.png 1x, https://trusted.com/b.png 2x" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img srcset="https://untrusted.com/a.png 1x" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img src="https://untrusted.com/a.png" />')
        );
    }

    public function testAllowMediasSchemesInSrcset()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('picture')
            ->allowElement('source', ['srcset'])
            ->allowElement('img', ['src'])
            ->allowMediaSchemes(['https'])
        ;

        $this->assertSame(
            '<picture><source /><img /></picture>',
            $this->sanitize($config, '<picture><source srcset="http://trusted.com/a.png 1x"><img src="http://trusted.com/a.png"></picture>')
        );

        $this->assertSame(
            '<picture><source srcset="https://trusted.com/a.png 1x" /></picture>',
            $this->sanitize($config, '<picture><source srcset="https://trusted.com/a.png 1x, ftp://trusted.com/b.png 2x"></picture>')
        );
    }

    public function testAllowMediasHostsInImageSrcset()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('link', ['rel', 'as', 'href', 'imagesrcset'])
            ->allowMediaHosts(['trusted.com'])
            ->allowLinkHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<link rel="preload" as="image" imagesrcset="https://trusted.com/b.png 2x" href="https://trusted.com/fallback.png" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<link rel="preload" as="image" imagesrcset="https://untrusted.com/a.png 1x, https://trusted.com/b.png 2x" href="https://trusted.com/fallback.png">')
        );

        $this->assertSame(
            '<link rel="preload" as="image" href="https://trusted.com/fallback.png" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<link rel="preload" as="image" imagesrcset="https://untrusted.com/a.png 1x" href="https://trusted.com/fallback.png">')
        );
    }

    public function testAllowedSrcsetIsPreservedWithItsDescriptors()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['src', 'srcset'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png 1x, https://trusted.com/b.png 2x, https://trusted.com/c.png 640w, https://trusted.com/d.png" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png 1x, https://trusted.com/b.png 2x, https://trusted.com/c.png 640w, https://trusted.com/d.png" />')
        );
    }

    public function testSrcsetCommasInsideUrlsAreNotCandidateSeparators()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/a,b.png 1x, https://trusted.com/c,d.png 2x" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a,b.png 1x,https://trusted.com/c,d.png 2x" />')
        );

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png, https://trusted.com/b.png 2x" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png,,, https://trusted.com/b.png 2x" />')
        );
    }

    public function testSrcsetCommasInsideDescriptorParenthesesAreNotCandidateSeparators()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png (a,b)" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png (a,b) , https://evil.com/x.png 1x" />')
        );

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png (a,b), https://trusted.com/c.png 1x" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png (a,b), https://trusted.com/c.png 1x" />')
        );

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png 1x" />',
            $this->sanitize($config, '<img srcset="https://evil.com/x.png (a,b) , https://trusted.com/a.png 1x" />')
        );

        // An unterminated parenthesis swallows the rest of the value, as the specification requires
        $this->assertSame(
            '<img srcset="https://trusted.com/a.png (a,b" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png (a,b" />')
        );

        // Parentheses do not nest, so the first one closes the run and the next comma separates
        $this->assertSame(
            '<img srcset="https://trusted.com/a.png (a(b)" />',
            $this->sanitize($config, '<img srcset="https://trusted.com/a.png (a(b),c) 2x, https://evil.com/x.png 1x" />')
        );
    }

    #[DataProvider('provideSrcsetCandidatesWhoseUrlIsRebuiltWithATrailingComma')]
    public function testSrcsetCandidateWhoseUrlIsRebuiltWithATrailingCommaIsDropped(HtmlSanitizerConfig $config, string $input, string $expected)
    {
        $sanitizer = new HtmlSanitizer($config);

        $output = $sanitizer->sanitize($input);

        $this->assertSame($expected, $output);
    }

    public static function provideSrcsetCandidatesWhoseUrlIsRebuiltWithATrailingComma(): iterable
    {
        $config = (new HtmlSanitizerConfig())->allowElement('img', ['srcset']);
        $restrictedConfig = $config->allowMediaHosts(['trusted.com']);

        yield 'empty port' => [$config, '<img srcset="https://trusted.com,: /a.png 2x" />', '<img />'];
        yield 'empty port before a valid candidate' => [$config, '<img srcset="https://trusted.com,: /a.png 2x, https://trusted.com/b.png 1x" />', '<img srcset="https://trusted.com/b.png 1x" />'];
        yield 'empty port in a nested URL' => [$config->allowMediaSchemes(['https', 'view-source']), '<img srcset="view-source:https://trusted.com,: /a.png 2x" />', '<img />'];
        yield 'empty port without descriptors' => [$config, '<img srcset="https://trusted.com,:, https://trusted.com/b.png 1x" />', '<img srcset="https://trusted.com/b.png 1x" />'];
        yield 'hostless scheme with a host list' => [$restrictedConfig, '<img srcset="data://x,: https://evil.com/x.png 2x" />', '<img />'];
        yield 'descriptors in parentheses' => [$restrictedConfig, '<img srcset="data://x,: (a, https://evil.com/x.png 1x, https://evil.com/y.png 2x" />', '<img />'];
    }

    public function testSrcsetDescriptorWhitespaceIsNormalized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
            ->allowMediaHosts(['trusted.com'])
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png 100w 2x, https://trusted.com/b.png 1x" />',
            $this->sanitize($config, "<img srcset=\"https://trusted.com/a.png \t 100w\n\n2x ,\t https://trusted.com/b.png   1x\" />")
        );
    }

    public function testForceHttpsUrlsInSrcset()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
            ->forceHttpsUrls()
        ;

        $this->assertSame(
            '<img srcset="https://trusted.com/a.png 1x" />',
            $this->sanitize($config, '<img srcset="http://trusted.com/a.png 1x" />')
        );
    }

    public function testAllowRelativeMediasInSrcset()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
        ;

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img srcset="/a.png 1x" />')
        );

        $this->assertSame(
            '<img srcset="/a.png 1x" />',
            $this->sanitize($config->allowRelativeMedias(), '<img srcset="/a.png 1x" />')
        );
    }

    public function testAllowRelativeMediasInSrcsetDoesNotAllowSchemeRelativeHosts()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('img', ['srcset'])
            ->allowMediaHosts(['trusted.com'])
            ->allowRelativeMedias()
        ;

        $this->assertSame(
            '<img srcset="/b.png 2x" />',
            $this->sanitize($config, '<img srcset="https:untrusted.com/a.png 1x, /b.png 2x" />')
        );

        $this->assertSame(
            '<img srcset="https://trusted.com/c.png 3x" />',
            $this->sanitize($config, '<img srcset="https:/untrusted.com/a.png 1x, ///untrusted.com/b.png 2x, https://trusted.com/c.png 3x" />')
        );

        $this->assertSame(
            '<img />',
            $this->sanitize($config, '<img srcset="https:untrusted.com/a.png 1x" />')
        );
    }

    public function testActionAttributeIsSanitized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('form', ['action'])
        ;

        $this->assertSame(
            '<form>Hello world</form>',
            $this->sanitize($config, '<form action="javascript:alert(1)">Hello world</form>')
        );

        $this->assertSame(
            '<form>Hello world</form>',
            $this->sanitize($config, '<form action="data:text/html,foo">Hello world</form>')
        );

        $this->assertSame(
            '<form action="https://symfony.com">Hello world</form>',
            $this->sanitize($config, '<form action="https://symfony.com">Hello world</form>')
        );
    }

    public function testFormactionAttributeIsSanitized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('button', ['formaction'])
            ->allowElement('input', ['type', 'formaction'])
        ;

        $this->assertSame(
            '<button>Submit</button>',
            $this->sanitize($config, '<button formaction="javascript:alert(1)">Submit</button>')
        );

        $this->assertSame(
            '<input type="image" />',
            $this->sanitize($config, '<input type="image" formaction="javascript:alert(1)">')
        );

        $this->assertSame(
            '<button formaction="https://symfony.com">Submit</button>',
            $this->sanitize($config, '<button formaction="https://symfony.com">Submit</button>')
        );
    }

    public function testPosterAttributeIsSanitized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('video', ['poster'])
        ;

        $this->assertSame(
            '<video>Hello world</video>',
            $this->sanitize($config, '<video poster="javascript:alert(1)">Hello world</video>')
        );

        $this->assertSame(
            '<video poster="https://symfony.com/poster.jpg">Hello world</video>',
            $this->sanitize($config, '<video poster="https://symfony.com/poster.jpg">Hello world</video>')
        );
    }

    public function testCiteAttributeIsSanitized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('blockquote', ['cite'])
            ->allowElement('q', ['cite'])
        ;

        $this->assertSame(
            '<blockquote>Hello world</blockquote>',
            $this->sanitize($config, '<blockquote cite="javascript:alert(1)">Hello world</blockquote>')
        );

        $this->assertSame(
            '<q cite="https://symfony.com">Hello world</q>',
            $this->sanitize($config, '<q cite="https://symfony.com">Hello world</q>')
        );
    }

    #[DataProvider('provideSvgAnimationsOfLinks')]
    public function testSvgAnimationsCannotSetLinks(string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('svg')
            ->allowElement('a', ['href', 'id'])
            ->allowElement('circle', ['r'])
            ->allowElement('set', ['attributename', 'to', 'href'])
            ->allowElement('animate', ['attributename', 'values', 'from', 'to', 'dur'])
            ->allowRelativeMedias()
        ;

        $this->assertSame($expected, $this->sanitize($config, $input));
    }

    public static function provideSvgAnimationsOfLinks(): iterable
    {
        yield 'set' => [
            '<svg><a><set attributeName="href" to="javascript:alert(1)"/><circle r="5"/></a></svg>',
            '<svg><a><set to="javascript:alert(1)"></set><circle r="5"></circle></a></svg>',
        ];
        yield 'animate with values' => [
            '<svg><a><animate attributeName="href" values="javascript:alert(1)" dur="1s"/><circle r="5"/></a></svg>',
            '<svg><a><animate values="javascript:alert(1)" dur="1s"></animate><circle r="5"></circle></a></svg>',
        ];
        yield 'animate with from and to' => [
            '<svg><a><animate attributeName="href" from="javascript:alert(1)" to="javascript:alert(2)" dur="1s"/><circle r="5"/></a></svg>',
            '<svg><a><animate from="javascript:alert(1)" to="javascript:alert(2)" dur="1s"></animate><circle r="5"></circle></a></svg>',
        ];
        yield 'link of another element' => [
            '<svg><a id="link"><circle r="5"/></a><set href="#link" attributeName="href" to="javascript:alert(1)"/></svg>',
            '<svg><a id="link"><circle r="5"></circle></a><set href="#link" to="javascript:alert(1)"></set></svg>',
        ];
        yield 'xlink:href' => [
            '<svg><a><set attributeName="xlink:href" to="javascript:alert(1)"/><circle r="5"/></a></svg>',
            '<svg><a><set to="javascript:alert(1)"></set><circle r="5"></circle></a></svg>',
        ];
        yield 'character references' => [
            '<svg><a><set attributeName="&#104;&#x72;ef" to="javascript:alert(1)"/><circle r="5"/></a></svg>',
            '<svg><a><set to="javascript:alert(1)"></set><circle r="5"></circle></a></svg>',
        ];
        yield 'case and white space' => [
            '<svg><a><set attributeName=" HREF " to="javascript:alert(1)"/><circle r="5"/></a></svg>',
            '<svg><a><set to="javascript:alert(1)"></set><circle r="5"></circle></a></svg>',
        ];
        yield 'another attribute' => [
            '<svg><circle r="5"><animate attributeName="r" values="5;9" dur="1s"/></circle></svg>',
            '<svg><circle r="5"><animate attributename="r" values="5;9" dur="1s"></animate></circle></svg>',
        ];
    }

    #[RequiresPhp('>=8.4.0')]
    #[DataProvider('provideXlinkHrefAttributes')]
    public function testXlinkHrefAttributeIsSanitized(string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('svg')
            ->allowElement('a')
            ->allowElement('image')
            ->allowElement('text', ['y'])
            ->allowAttribute('xlink:href', '*')
            ->allowLinkHosts(['trusted.com'])
            ->allowMediaHosts(['trusted.com'])
        ;
        $sanitizer = new HtmlSanitizer($config, new NativeParser());

        $output = $sanitizer->sanitize($input);

        $this->assertSame($expected, $output);
    }

    public static function provideXlinkHrefAttributes(): iterable
    {
        yield 'javascript: link' => [
            '<svg><a xlink:href="javascript:alert(1)"><text y="20">x</text></a></svg>',
            '<svg><a><text y="20">x</text></a></svg>',
        ];
        yield 'upper case javascript: link' => [
            '<svg><a XLINK:HREF="javascript:alert(1)"><text y="20">x</text></a></svg>',
            '<svg><a><text y="20">x</text></a></svg>',
        ];
        yield 'link to another host' => [
            '<svg><a xlink:href="https://evil.com/"><text y="20">x</text></a></svg>',
            '<svg><a><text y="20">x</text></a></svg>',
        ];
        yield 'link to an allowed host' => [
            '<svg><a xlink:href="https://trusted.com/"><text y="20">x</text></a></svg>',
            '<svg><a xlink:href="https://trusted.com/"><text y="20">x</text></a></svg>',
        ];
        yield 'image from another host' => [
            '<svg><image xlink:href="https://evil.com/a.png" /></svg>',
            '<svg><image></image></svg>',
        ];
        yield 'image from an allowed host' => [
            '<svg><image xlink:href="https://trusted.com/a.png" /></svg>',
            '<svg><image xlink:href="https://trusted.com/a.png"></image></svg>',
        ];
    }

    #[DataProvider('provideUrlAttributesSanitizedAcrossEmbeddingElements')]
    public function testUrlAttributesAreSanitizedAcrossEmbeddingElements(string $element, string $attribute, string $input, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement($element, [$attribute])
        ;

        $this->assertSame($expected, $this->sanitize($config, $input));
    }

    public static function provideUrlAttributesSanitizedAcrossEmbeddingElements(): iterable
    {
        yield 'object data javascript:' => [
            'object', 'data',
            '<object data="javascript:alert(1)">x</object>',
            '<object>x</object>',
        ];
        yield 'object data http kept' => [
            'object', 'data',
            '<object data="https://symfony.com/x">x</object>',
            '<object data="https://symfony.com/x">x</object>',
        ];
        yield 'applet codebase javascript:' => [
            'applet', 'codebase',
            '<applet codebase="javascript:alert(1)">x</applet>',
            '<applet>x</applet>',
        ];
        yield 'applet archive javascript:' => [
            'applet', 'archive',
            '<applet archive="javascript:alert(1)">x</applet>',
            '<applet>x</applet>',
        ];
        yield 'object codebase javascript:' => [
            'object', 'codebase',
            '<object codebase="javascript:alert(1)">x</object>',
            '<object>x</object>',
        ];
        yield 'iframe longdesc javascript:' => [
            'iframe', 'longdesc',
            '<iframe longdesc="javascript:alert(1)">x</iframe>',
            '<iframe>x</iframe>',
        ];
        yield 'img longdesc javascript:' => [
            'img', 'longdesc',
            '<img longdesc="javascript:alert(1)">',
            '<img />',
        ];
    }

    public function testMetaRefreshContentIsSanitized()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('meta', ['http-equiv', 'content'])
        ;

        $this->assertSame(
            '<meta http-equiv="refresh" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="0; url=javascript:alert(1)">')
        );

        $this->assertSame(
            '<meta http-equiv="refresh" content="5; url&#61;https://symfony.com/" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="5; url=https://symfony.com/">')
        );

        $this->assertSame(
            '<meta http-equiv="refresh" content="5" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="5">')
        );
    }

    #[DataProvider('provideMetaRefreshContent')]
    public function testMetaRefreshContentGrammar(string $content, string $expected)
    {
        $config = (new HtmlSanitizerConfig())
            ->allowStaticElements()
            ->allowLinkHosts(['trusted.example'])
        ;

        $this->assertSame(
            $expected,
            (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="'.$content.'">')
        );
    }

    public static function provideMetaRefreshContent(): iterable
    {
        yield 'canonical' => ['0;url=https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'whitespace separator' => ['0 url=https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'no url keyword' => ['0;https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'whitespace around comma' => ['9 , https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'comma separator' => ['0,https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'fractional time' => ['.5;url=https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'incomplete url keyword' => ['0;uhttps://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'quoted url' => ['0;url=&#039;https://evil.example/&#039;', '<meta http-equiv="refresh" />'];
        yield 'unparsable directive' => ['0:https://evil.example/', '<meta http-equiv="refresh" />'];
        yield 'vertical tab in the url keyword' => ["0;url\x0B=https://trusted.example/x", '<meta http-equiv="refresh" />'];
        yield 'vertical tab as separator' => ["0\x0Bhttps://trusted.example/x", '<meta http-equiv="refresh" />'];
        yield 'vertical tab before the time' => ["\x0B0;url=https://evil.example/", '<meta http-equiv="refresh" />'];
        yield 'unicode whitespace before the time' => ["\u{3000}0;url=https://evil.example/", '<meta http-equiv="refresh" />'];
        yield 'mixed whitespace before the time' => [" \u{2028}\x0B\u{205F}.5,https://evil.example/", '<meta http-equiv="refresh" />'];
        yield 'control character before the time' => ["\x1F0;url=https://evil.example/", '<meta http-equiv="refresh" />'];
        yield 'invisible character before the time' => ["\u{FEFF}0;url=https://evil.example/", '<meta http-equiv="refresh" />'];
        yield 'long whitespace before the time' => [str_repeat(' ', 10000)."\u{3000}0;url=https://evil.example/", '<meta http-equiv="refresh" />'];

        yield 'allowed host' => [
            '0;url=https://trusted.example/x',
            '<meta http-equiv="refresh" content="0;url&#61;https://trusted.example/x" />',
        ];
        yield 'allowed host without url keyword' => [
            '9 , https://trusted.example/x',
            '<meta http-equiv="refresh" content="9 , https://trusted.example/x" />',
        ];
        yield 'allowed host after unicode whitespace' => [
            "\u{3000}0;url=https://trusted.example/x",
            "<meta http-equiv=\"refresh\" content=\"\u{3000}0;url&#61;https://trusted.example/x\" />",
        ];
        yield 'long trailing whitespace' => [
            '0;url=https://trusted.example/x'.str_repeat(' ', 2000).'y',
            '<meta http-equiv="refresh" content="0;url&#61;https://trusted.example/x'.str_repeat('%20', 2000).'y" />',
        ];
        yield 'reload' => ['5', '<meta http-equiv="refresh" content="5" />'];
        yield 'reload with an empty url' => ['0;url&#61;', '<meta http-equiv="refresh" content="0;url&#61;" />'];
        yield 'reload with an empty quoted url' => [
            '0;url&#61;&#039;&#039;',
            '<meta http-equiv="refresh" content="0;url&#61;&#039;&#039;" />',
        ];
        yield 'empty quoted url followed by another quote' => [
            '0;url=&#039;&#039;/../admin/&#039;',
            '<meta http-equiv="refresh" content="0;url&#61;&#039;&#039;" />',
        ];
        yield 'empty double quoted url followed by another quote' => [
            '0;&#34;&#34;/../admin/&#34;',
            '<meta http-equiv="refresh" content="0;&#34;&#34;" />',
        ];
        yield 'not a refresh directive' => ['some text', '<meta http-equiv="refresh" content="some text" />'];
        yield 'letters before a number' => ['第2回', '<meta http-equiv="refresh" content="第2回" />'];
    }

    /**
     * An incomplete "url=" keyword is part of the URL rather than a keyword, so the
     * browser navigates to a relative URL that allowRelativeLinks() opts into.
     */
    public function testMetaRefreshIncompleteUrlKeyword()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowStaticElements()
            ->allowLinkHosts(['trusted.example'])
            ->allowRelativeLinks()
        ;

        foreach (['0;u//evil.example/', '0;ur//evil.example/', '0;url//evil.example/'] as $content) {
            $this->assertSame(
                '<meta http-equiv="refresh" content="'.$content.'" />',
                (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="'.$content.'">')
            );
        }

        $this->assertSame(
            '<meta http-equiv="refresh" />',
            (new HtmlSanitizer($config))->sanitizeFor('head', '<meta http-equiv="refresh" content="0;url=https://evil.example/">')
        );
    }

    public function testCustomAttributeSanitizer()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div', ['data-attr'])
            ->withAttributeSanitizer(new class implements AttributeSanitizerInterface {
                public function getSupportedElements(): ?array
                {
                    return ['div'];
                }

                public function getSupportedAttributes(): ?array
                {
                    return ['data-attr'];
                }

                public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
                {
                    return 'new value';
                }
            })
        ;

        $this->assertSame(
            '<div data-attr="new value">Hello world</div>',
            $this->sanitize($config, '<div data-attr="old value">Hello world</div>')
        );
    }

    public function testWildcardAttributeSanitizerIsCalled()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('div', ['data-foo', 'data-bar'])
            ->withAttributeSanitizer(new class implements AttributeSanitizerInterface {
                public function getSupportedElements(): ?array
                {
                    return null;
                }

                public function getSupportedAttributes(): ?array
                {
                    return null;
                }

                public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
                {
                    return strrev($value);
                }
            })
        ;

        $this->assertSame(
            '<div data-foo="cba" data-bar="zyx">Hello world</div>',
            $this->sanitize($config, '<div data-foo="abc" data-bar="xyz">Hello world</div>')
        );
    }

    public function testMaxInputLengthIsAppliedToTextContext()
    {
        $config = (new HtmlSanitizerConfig());

        $input = str_repeat('A', $config->getMaxInputLength() + 100);
        $expected = str_repeat('A', $config->getMaxInputLength());

        $this->assertSame($expected, (new HtmlSanitizer($config))->sanitizeFor('textarea', $input));
        $this->assertSame($expected, (new HtmlSanitizer($config))->sanitizeFor('title', $input));
    }

    public function testMaxInputLengthDoesNotCutAMultibyteCharacter()
    {
        $config = (new HtmlSanitizerConfig())->allowSafeElements();

        $this->assertSame('<p>abcde</p>', $this->sanitize($config->withMaxInputLength(9), '<p>abcde§f</p>'));
        $this->assertSame('<p>abcde</p>', $this->sanitize($config->withMaxInputLength(10), '<p>abcde日f</p>'));
        $this->assertSame('<p>abcde日</p>', $this->sanitize($config->withMaxInputLength(11), '<p>abcde日f</p>'));
        $this->assertSame('abcde', (new HtmlSanitizer($config->withMaxInputLength(6)))->sanitizeFor('textarea', 'abcde日'));
    }

    private function sanitize(HtmlSanitizerConfig $config, string $input): string
    {
        return (new HtmlSanitizer($config))->sanitize($input);
    }

    public function testSpacesAroundUrlsAreStripped()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowElement('img', ['src'])
            ->allowRelativeMedias()
        ;
        $sanitizer = new HtmlSanitizer($config);

        $this->assertSame('<a href="https://trusted.com/link">Hello</a>', $sanitizer->sanitize('<a href="https://trusted.com/link ">Hello</a>'));
        $this->assertSame('<a href="https://trusted.com/a%20b">Hello</a>', $sanitizer->sanitize("<a href=\"\n    https://trusted.com/a b\t\n\">Hello</a>"));
        $this->assertSame('<img src="/image.png" />', $sanitizer->sanitize('<img src=" /image.png">'));
        $this->assertSame('<a>Hello</a>', $sanitizer->sanitize('<a href=" javascript:alert(1)">Hello</a>'));
    }

    public function testAllowRelativeLinksRejectsColonInFirstPathSegment()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowElement('a', ['href'])
            ->allowRelativeLinks()
        ;

        foreach ([':', '::', ':link.php'] as $href) {
            $this->assertSame(
                '<a>Hello world</a>',
                $this->sanitize($config, \sprintf('<a href="%s">Hello world</a>', $href))
            );
        }

        $this->assertSame(
            '<a href="./:link.php">Hello world</a>',
            $this->sanitize($config, '<a href="./:link.php">Hello world</a>')
        );
    }
}
