<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\HtmlToTextConverter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\HtmlToTextConverter\DefaultHtmlToTextConverter;

class DefaultHtmlToTextConverterTest extends TestCase
{
    public function testConvert()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame('HTML', $converter->convert('<head><meta charset="utf-8"></head><b>HTML</b><style>css</style>', 'UTF-8'));
    }

    public function testConvertRemovesScripts()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame('HTML', $converter->convert('<b>HTML</b><script type="application/ld+json">{"@type":"Order"}</script>', 'UTF-8'));
    }

    public function testConvertWithManyUnclosedTags()
    {
        $converter = new DefaultHtmlToTextConverter();
        $html = str_repeat('<style>', 40000).'<head>head</head><b>HTML</b>';

        $start = microtime(true);
        $text = $converter->convert($html, 'UTF-8');

        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertSame('HTML', $text);
    }

    public function testConvertDecodesEntities()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame('Tom & Jerry\'s "café" © <b>', $converter->convert('<p>Tom &amp; Jerry&#039;s &quot;caf&eacute;&quot; &copy; &lt;b&gt;</p>', 'UTF-8'));
    }

    public function testConvertDecodesEntitiesInTheCharsetOfTheHtml()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame(mb_convert_encoding('Zażółć & gęślą jaźń', 'ISO-8859-2', 'UTF-8'), $converter->convert(mb_convert_encoding('<p>Zażółć &amp; gęślą ja&zacute;ń</p>', 'ISO-8859-2', 'UTF-8'), 'iso-8859-2'));
    }

    #[RequiresPhpExtension('mbstring')]
    public function testConvertKeepsEntitiesInACharsetUnknownToMbstring()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame('Tom &amp; Jerry', $converter->convert('<p>Tom &amp; Jerry</p>', 'windows-1250'));
    }
}
