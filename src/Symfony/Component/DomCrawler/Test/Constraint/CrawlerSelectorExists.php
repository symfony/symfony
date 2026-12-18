<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Test\Constraint;

use PHPUnit\Framework\Constraint\Constraint;
use Symfony\Component\DomCrawler\Crawler;

final class CrawlerSelectorExists extends Constraint
{
    public private(set) ?Crawler $selection = null;

    private ?bool $firstOnly;

    public function __construct(
        private string $selector,
        bool $keepSelection = false,
        bool $firstOnly = false,
    ) {
        $this->firstOnly = $keepSelection ? $firstOnly : null;
    }

    public function toString(): string
    {
        return \sprintf('matches selector "%s"', $this->selector);
    }

    /**
     * @param Crawler $crawler
     */
    protected function matches($crawler): bool
    {
        if (null === $this->firstOnly) {
            return 0 < $crawler->countSelector($this->selector);
        }

        $this->selection = $this->firstOnly && Crawler::class === $crawler::class
            ? $crawler->filterFirst($this->selector)
            : $crawler->filter($this->selector);

        return 0 < \count($this->selection);
    }

    /**
     * @param Crawler $crawler
     */
    protected function failureDescription($crawler): string
    {
        return 'the Crawler '.$this->toString();
    }
}
