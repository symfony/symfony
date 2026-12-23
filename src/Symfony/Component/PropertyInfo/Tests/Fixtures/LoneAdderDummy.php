<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Fixtures;

class LoneAdderDummy
{
    public int $credits = 0;
    public array $labels = [];
    private int $points = 0;
    private ?Dummy $parents = null;
    private int $coins = 0;
    private array $items = [];
    private \ArrayObject $children;
    private $values = [];
    private array $tags = [];
    private array $dummies = [];
    private int $votes = 0;

    public function __construct(
        private int $stocks = 0,
    ) {
    }

    public function __set(string $name, mixed $value): void
    {
    }

    public function setStocks(int $stocks): void
    {
        $this->stocks = $stocks;
    }

    public function addStock(int $stock): void
    {
        $this->stocks += $stock;
    }

    public function addPhoto(string $photo): void
    {
    }

    public function addCredits(int $credits): void
    {
        $this->credits += $credits;
    }

    public function addLabel(string $label): void
    {
        $this->labels[] = $label;
    }

    public function setPoints(int $points): void
    {
        $this->points = $points;
    }

    public function addPoint(int $point): void
    {
        $this->points += $point;
    }

    public function setParents(?Dummy $parents): void
    {
        $this->parents = $parents;
    }

    public function removeParent(string $name): void
    {
    }

    public function setCoins(int $coins): void
    {
        $this->coins = $coins;
    }

    public function addCoins(int $coins): void
    {
        $this->coins += $coins;
    }

    public function removeCoins(int $coins): void
    {
        $this->coins -= $coins;
    }

    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    public function addItem(Dummy $item): void
    {
        $this->items[] = $item;
    }

    public function setChildren(\ArrayObject $children): void
    {
        $this->children = $children;
    }

    public function addChild(Dummy $child): void
    {
        $this->children[] = $child;
    }

    public function setValues($values): void
    {
        $this->values = $values;
    }

    public function addValue(int $value): void
    {
        $this->values[] = $value;
    }

    public function setTags(string|array $tags): void
    {
        $this->tags = (array) $tags;
    }

    public function addTag(string $tag): void
    {
        $this->tags[] = $tag;
    }

    public function setDummies(Dummy ...$dummies): void
    {
        $this->dummies = $dummies;
    }

    public function addDummy(Dummy $dummy): void
    {
        $this->dummies[] = $dummy;
    }

    public function setVotes(int $votes): void
    {
        $this->votes = $votes;
    }

    public function addVote(int $vote): void
    {
        $this->votes += $vote;
    }

    public function removeVote(int $vote): void
    {
        $this->votes -= $vote;
    }
}
