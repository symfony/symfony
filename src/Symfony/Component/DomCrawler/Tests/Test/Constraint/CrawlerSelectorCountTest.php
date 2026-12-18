<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Tests\Test\Constraint;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Test\Constraint\CrawlerSelectorCount;

class CrawlerSelectorCountTest extends TestCase
{
    public function testCountsDistinctMatchesAcrossContexts()
    {
        $crawler = new Crawler('<main><div><span>one</span></div><span>two</span></main>');
        $constraint = new CrawlerSelectorCount(2, 'span, div span');

        $this->assertThat($crawler, $constraint);
        $this->assertThat($crawler->filter('main, div'), $constraint);
        $this->assertThat(new Crawler(), new CrawlerSelectorCount(0, 'span'));
    }

    public function testCountRespectsXmlCase()
    {
        $crawler = new Crawler();
        $crawler->addXmlContent('<root><Item/><item/><item/></root>');

        $this->assertThat($crawler, new CrawlerSelectorCount(1, 'Item'));
    }

    public function testCountUsesOverriddenFilter()
    {
        $crawler = new class('<p>one</p><p>two</p>') extends Crawler {
            public function filter(string $selector): static
            {
                return parent::filter($selector)->first();
            }
        };

        $this->assertThat($crawler, new CrawlerSelectorCount(1, 'p'));
    }

    public function testFailureReportsActualCount()
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('was expected to be found 1 time(s) but was found 2 time(s)');

        (new CrawlerSelectorCount(1, 'p'))->evaluate(new Crawler('<p>one</p><p>two</p>'));
    }
}
