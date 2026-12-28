<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\WebLink\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\WebLink\HttpHeaderParser;

class HttpHeaderParserTest extends TestCase
{
    public function testParse()
    {
        $parser = new HttpHeaderParser();

        $header = [
            '</1>; rel="prerender",</2>; rel="dns-prefetch"; pr="0.7",</3>; rel="preload"; as="script"',
            '</4>; rel="preload"; as="image"; nopush,</5>; rel="alternate next"; hreflang="fr"; hreflang="de"; title="Hello"',
        ];
        $provider = $parser->parse($header);
        $links = $provider->getLinks();

        self::assertCount(5, $links);

        self::assertSame(['prerender'], $links[0]->getRels());
        self::assertSame('/1', $links[0]->getHref());
        self::assertSame([], $links[0]->getAttributes());

        self::assertSame(['dns-prefetch'], $links[1]->getRels());
        self::assertSame('/2', $links[1]->getHref());
        self::assertSame(['pr' => '0.7'], $links[1]->getAttributes());

        self::assertSame(['preload'], $links[2]->getRels());
        self::assertSame('/3', $links[2]->getHref());
        self::assertSame(['as' => 'script'], $links[2]->getAttributes());

        self::assertSame(['preload'], $links[3]->getRels());
        self::assertSame('/4', $links[3]->getHref());
        self::assertSame(['as' => 'image', 'nopush' => true], $links[3]->getAttributes());

        self::assertSame(['alternate', 'next'], $links[4]->getRels());
        self::assertSame('/5', $links[4]->getHref());
        self::assertSame(['hreflang' => ['fr', 'de'], 'title' => 'Hello'], $links[4]->getAttributes());
    }

    public function testParseEmpty()
    {
        $parser = new HttpHeaderParser();
        $provider = $parser->parse('');
        self::assertCount(0, $provider->getLinks());
    }

    public function testParseDoesNotCarryRelsOverToTheNextLink()
    {
        $links = (new HttpHeaderParser())->parse('</1>; rel="next", </2>, </3>; title="Hello"')->getLinks();

        self::assertCount(3, $links);
        self::assertSame(['next'], $links[0]->getRels());
        self::assertSame([], $links[1]->getRels());
        self::assertSame([], $links[2]->getRels());
        self::assertSame(['title' => 'Hello'], $links[2]->getAttributes());
    }

    public function testParsedLinksAndProviderCanEvolve()
    {
        $provider = (new HttpHeaderParser())->parse('</1>; rel="next prev"; title="One", </2>; title="Two"');
        [$link1, $link2] = $provider->getLinks();

        self::assertSame([$link2], $provider->withoutLink($link1)->getLinks());
        self::assertSame(['prev'], $link1->withoutRel('next')->getRels());
        self::assertSame([], $link1->withoutAttribute('title')->getAttributes());
    }

    #[DataProvider('provideHeadersOfGrowingSize')]
    public function testParseTimeGrowsLinearly(string $header, string $sixteenTimesLongerHeader, int $linkCount)
    {
        $parser = new HttpHeaderParser();
        $time = static function (string $header, int $times) use ($parser): int {
            $start = hrtime(true);
            for ($i = 0; $i < $times; ++$i) {
                $parser->parse($header);
            }

            return hrtime(true) - $start;
        };

        self::assertCount($linkCount, $parser->parse($sixteenTimesLongerHeader)->getLinks());

        // Linear parsing takes as long for the long header as for 16 short ones, quadratic parsing takes 16 times longer
        $shortTime = $longTime = \INF;
        for ($i = 0; $i < 5 && $longTime >= 4 * $shortTime; ++$i) {
            $shortTime = min($shortTime, $time($header, 16));
            $longTime = min($longTime, $time($sixteenTimesLongerHeader, 1));
        }

        self::assertLessThan(4 * $shortTime, $longTime);
    }

    public static function provideHeadersOfGrowingSize(): iterable
    {
        yield 'links' => [str_repeat('<>', 1250), str_repeat('<>', 20000), 20000];

        $parameters = static fn (int $count) => implode(', ', array_fill(0, 20, '<>'.implode('', \array_map(static fn ($i) => ';p'.$i, range(1, $count)))));
        yield 'parameters' => [$parameters(250), $parameters(4000), 20];
    }

    /**
     * A long list of relation types must not be copied to the links that follow it.
     */
    public function testParseMemoryGrowsLinearly()
    {
        $parser = new HttpHeaderParser();
        $memory = static function (int $size) use ($parser): int {
            $header = '<>; rel="'.implode(' ', \array_map(static fn ($i) => 'r'.$i, range(1, $size))).'"'.str_repeat(', <>', 10 * $size);
            $before = memory_get_usage();
            $links = $parser->parse($header);

            return memory_get_usage() - $before;
        };

        self::assertLessThan(8 * $memory(50), $memory(200));
    }

    #[DataProvider('provideHeaderParsingCases')]
    public function testParseVariousAttributes(string $header, array $expectedRels, array $expectedAttributes)
    {
        $parser = new HttpHeaderParser();
        $links = $parser->parse($header)->getLinks();

        self::assertCount(1, $links);
        self::assertSame('/foo', $links[0]->getHref());
        self::assertSame($expectedRels, $links[0]->getRels());
        self::assertSame($expectedAttributes, $links[0]->getAttributes());
    }

    public static function provideHeaderParsingCases()
    {
        yield 'double_quotes_in_attribute_value' => [
            '</foo>; rel="alternate"; title="\"escape me\" \"already escaped\" \"\"\""',
            ['alternate'],
            ['title' => '"escape me" "already escaped" """'],
        ];

        yield 'backslashes_in_attribute_value' => [
            '</foo>; rel="alternate"; title="C:\\\\temp\\\\new, \\a\\101\\x41"',
            ['alternate'],
            ['title' => 'C:\temp\new, a101x41'],
        ];

        yield 'empty_quoted_attribute_value' => [
            '</foo>; rel="alternate"; title=""; hreflang',
            ['alternate'],
            ['title' => '', 'hreflang' => true],
        ];

        yield 'unquoted_attribute_value' => [
            '</foo>; rel=alternate; type=text/html',
            ['alternate'],
            ['type' => 'text/html'],
        ];

        yield 'attribute_with_punctuation' => [
            '</foo>; rel="alternate"; title=">; hello, world; test:case"',
            ['alternate'],
            ['title' => '>; hello, world; test:case'],
        ];

        yield 'no_rel' => [
            '</foo>; type=text/html',
            [],
            ['type' => 'text/html'],
        ];

        yield 'empty_rel' => [
            '</foo>; rel',
            [],
            [],
        ];

        yield 'multiple_rel_attributes_get_first' => [
            '</foo>; rel="alternate" rel="next"',
            ['alternate'],
            [],
        ];

        yield 'extended_attribute_before_rel' => [
            '</foo>; title*=UTF-8\'de\'n%c3%a4chstes%20Kapitel; rel="next"',
            ['next'],
            ['title*' => 'UTF-8\'de\'n%c3%a4chstes%20Kapitel'],
        ];

        yield 'attribute_names_with_token_characters' => [
            '</foo>; rel="next"; ext.name=a; x~y="b"; title*=UTF-8\'\'c',
            ['next'],
            ['ext.name' => 'a', 'x~y' => 'b', 'title*' => 'UTF-8\'\'c'],
        ];

        yield 'attribute_names_are_case_insensitive' => [
            '</foo>; REL="next"; Title="Hello"; HrefLang=fr',
            ['next'],
            ['title' => 'Hello', 'hreflang' => 'fr'],
        ];

        yield 'relation_types_are_case_insensitive' => [
            '</foo>; rel="Next PRELOAD next"',
            ['next', 'preload'],
            [],
        ];
    }

    public function testParseExtendedAttributesOfSeveralLinks()
    {
        $links = (new HttpHeaderParser())->parse('</TheBook/chapter2>; rel="previous"; title*=UTF-8\'de\'letztes%20Kapitel, </TheBook/chapter4>; rel="next"; title*=UTF-8\'de\'n%c3%a4chstes%20Kapitel')->getLinks();

        self::assertCount(2, $links);
        self::assertSame('/TheBook/chapter2', $links[0]->getHref());
        self::assertSame(['previous'], $links[0]->getRels());
        self::assertSame(['title*' => 'UTF-8\'de\'letztes%20Kapitel'], $links[0]->getAttributes());
        self::assertSame('/TheBook/chapter4', $links[1]->getHref());
        self::assertSame(['next'], $links[1]->getRels());
        self::assertSame(['title*' => 'UTF-8\'de\'n%c3%a4chstes%20Kapitel'], $links[1]->getAttributes());
    }
}
