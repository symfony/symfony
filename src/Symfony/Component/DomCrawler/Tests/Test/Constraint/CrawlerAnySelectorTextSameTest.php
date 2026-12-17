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
use Symfony\Component\DomCrawler\Test\Constraint\CrawlerAnySelectorTextSame;

final class CrawlerAnySelectorTextSameTest extends TestCase
{
    public function testConstraint()
    {
        $constraint = new CrawlerAnySelectorTextSame('ul li', 'Foo');

        self::assertTrue($constraint->evaluate(new Crawler('<ul><li>Foo</li>'), '', true));
        self::assertTrue($constraint->evaluate(new Crawler('<ul><li>Bar</li><li>Foo'), '', true));
        self::assertFalse($constraint->evaluate(new Crawler('<ul><li>Bar</li><li>Foo Bar Baz'), '', true));
        self::assertFalse($constraint->evaluate(new Crawler('<ul><li>Bar</li><li>Baz'), '', true));

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Failed asserting that the Crawler has at least a node matching selector "ul li" with content "Foo".');

        $constraint->evaluate(new Crawler('<ul><li>Bar</li><li>Baz'));
    }

    public function testStopsReadingTextAfterFirstMatch()
    {
        $crawler = new class('<ul><li>Foo</li><li>Bar</li></ul>') extends Crawler {
            public function text(?string $default = null, bool $normalizeWhitespace = true): string
            {
                $text = parent::text($default, $normalizeWhitespace);
                if ('Bar' === $text) {
                    throw new \LogicException('The second node should not be read.');
                }

                return $text;
            }
        };

        self::assertTrue((new CrawlerAnySelectorTextSame('li', 'Foo'))->evaluate($crawler, '', true));
    }

    public function testUsesTheGivenSelection()
    {
        $selection = (new Crawler('<ul><li>Bar</li><li>Foo'))->filter('li');

        self::assertTrue((new CrawlerAnySelectorTextSame('ul li', 'Foo', $selection))->evaluate(new Crawler('<html><body>'), '', true));
    }
}
