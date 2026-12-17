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
use Symfony\Component\Mime\HtmlToTextConverter\DefaultHtmlToTextConverter;

class DefaultHtmlToTextConverterTest extends TestCase
{
    public function testConvert()
    {
        $converter = new DefaultHtmlToTextConverter();
        $this->assertSame('HTML', $converter->convert('<head><meta charset="utf-8"></head><b>HTML</b><style>css</style>', 'UTF-8'));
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
}
