<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Symfony\Component\CssSelector\Exception\ExpressionErrorException;
use Symfony\Component\CssSelector\Exception\ParseException;

class CssSelectorConverterTest extends TestCase
{
    public function testCssToXPath()
    {
        $converter = new CssSelectorConverter();

        $this->assertEquals('descendant-or-self::*', $converter->toXPath(''));
        $this->assertEquals('descendant-or-self::h1', $converter->toXPath('h1'));
        $this->assertEquals("descendant-or-self::h1[@id = 'foo']", $converter->toXPath('h1#foo'));
        $this->assertEquals("descendant-or-self::h1[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]", $converter->toXPath('h1.foo'));
        $this->assertEquals('descendant-or-self::foo:h1', $converter->toXPath('foo|h1'));
        $this->assertEquals('descendant-or-self::h1', $converter->toXPath('H1'));

        // Test the cache layer
        $converter = new CssSelectorConverter();
        $this->assertEquals('descendant-or-self::h1', $converter->toXPath('H1'));
    }

    #[DataProvider('provideExtraFunctionArguments')]
    public function testRejectsExtraFunctionArguments(string $selector, bool $html)
    {
        $this->expectException(ExpressionErrorException::class);

        (new CssSelectorConverter($html))->toXPath($selector);
    }

    public static function provideExtraFunctionArguments(): iterable
    {
        yield ['p:contains(foo bar)', true];
        yield ['p:lang(en fr)', true];
        yield ['p:lang(en fr)', false];
    }

    public function testCssToXPathXml()
    {
        $converter = new CssSelectorConverter(false);

        $this->assertEquals('descendant-or-self::H1', $converter->toXPath('H1'));
        $this->assertEquals('descendant-or-self::ns:*', $converter->toXPath('ns|*'));
        $this->assertEquals("descendant-or-self::ns:*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]", $converter->toXPath('ns|*.foo'));
        $this->assertEquals("descendant-or-self::ns:*[@id = 'bar']", $converter->toXPath('ns|*#bar'));

        $converter = new CssSelectorConverter(false);
        // Test the cache layer
        $this->assertEquals('descendant-or-self::H1', $converter->toXPath('H1'));
    }

    public function testParseExceptions()
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Expected identifier, but <eof at 3> found.');
        (new CssSelectorConverter())->toXPath('h1:');
    }

    public function testLruCacheMovesRecentlyUsedToEnd()
    {
        CssSelectorConverter::$maxCachedItems = 5;
        $htmlCacheProperty = new \ReflectionProperty(CssSelectorConverter::class, 'htmlCache');
        $htmlCacheProperty->setValue(null, []);

        $converter = new CssSelectorConverter(true);

        // Fill cache with 5 entries (h0-h4)
        for ($i = 0; $i < 5; ++$i) {
            $converter->toXPath("h$i");
        }

        // Access h0 to move it to end (most recently used)
        $converter->toXPath('h0');

        // Trigger eviction
        $converter->toXPath('h5');

        $cache = $htmlCacheProperty->getValue();

        // h0 was accessed recently (moved to end), so it survives eviction
        $this->assertArrayHasKey("descendant-or-self::\0h0", $cache);
        // h5 is the newest entry
        $this->assertArrayHasKey("descendant-or-self::\0h5", $cache);
        // h1 was the oldest untouched entry, should be evicted
        $this->assertArrayNotHasKey("descendant-or-self::\0h1", $cache);

        CssSelectorConverter::$maxCachedItems = 1024;
    }

    #[DataProvider('getCssToXPathWithoutPrefixTestData')]
    public function testCssToXPathWithoutPrefix($css, $xpath)
    {
        $converter = new CssSelectorConverter();

        $this->assertEquals($xpath, $converter->toXPath($css, ''), '->parse() parses an input string and returns a node');
    }

    public static function getCssToXPathWithoutPrefixTestData(): array
    {
        return [
            ['h1', 'h1'],
            ['foo|h1', 'foo:h1'],
            ['h1, h2, h3', 'h1 | h2 | h3'],
            ['h1:nth-child(3n+1)', "*/*[(name() = 'h1') and (position() - 1 >= 0 and (position() - 1) mod 3 = 0)]"],
            ['h1 > p', 'h1/p'],
            ['h1#foo', "h1[@id = 'foo']"],
            ['h1.foo', "h1[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]"],
            ['h1[class*="foo bar"]', "h1[@class and contains(@class, 'foo bar')]"],
            ['h1[foo|class*="foo bar"]', "h1[@foo:class and contains(@foo:class, 'foo bar')]"],
            ['h1[class]', 'h1[@class]'],
            ['h1 .foo', "h1/descendant-or-self::*/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]"],
            ['h1 #foo', "h1/descendant-or-self::*/*[@id = 'foo']"],
            ['h1 [class*=foo]', "h1/descendant-or-self::*/*[@class and contains(@class, 'foo')]"],
            ['div>.foo', "div/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]"],
            ['div > .foo', "div/*[@class and contains(concat(' ', normalize-space(@class), ' '), ' foo ')]"],
        ];
    }
}
