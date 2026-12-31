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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\HtmlToTextConverter\LeagueHtmlToMarkdownConverter;

class LeagueHtmlToMarkdownConverterTest extends TestCase
{
    public function testConvert()
    {
        $converter = new LeagueHtmlToMarkdownConverter();
        $this->assertSame('**HTML**', $converter->convert('<head><meta charset="utf-8"></head><b>HTML</b><style>css</style>', 'UTF-8'));
    }

    public function testConvertRemovesScripts()
    {
        $converter = new LeagueHtmlToMarkdownConverter();
        $this->assertSame('**HTML**', $converter->convert('<b>HTML</b><script type="application/ld+json">{"@type":"Order"}</script>', 'UTF-8'));
    }

    public function testConvertDecodesEntities()
    {
        $converter = new LeagueHtmlToMarkdownConverter();
        $this->assertSame('Tom & Jerry: 1 < 2, <b> is a tag, &lt; is an entity', $converter->convert('<p>Tom &amp; Jerry: 1 &lt; 2, &lt;b&gt; is a tag, &amp;lt; is an entity</p>', 'UTF-8'));
        $this->assertSame('[R&D](https://example.com/?a=1&b=2)', $converter->convert('<a href="https://example.com/?a=1&amp;b=2">R&amp;D</a>', 'UTF-8'));
    }
}
