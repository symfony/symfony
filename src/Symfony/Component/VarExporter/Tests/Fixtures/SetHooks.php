<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarExporter\Tests\Fixtures;

class SetHooks
{
    public int $price = 0 {
        set(int|float $value) => (int) round($value * 100);
    }

    protected string $name = '' {
        set => $value.'!';
    }

    private array $tags = [] {
        set(string|array $value) => (array) $value + ['hooked' => true];
    }

    public string $label = '';

    public function __construct(int|float $price, string $name, string $tag)
    {
        $this->price = $price;
        $this->name = $name;
        $this->tags = $tag;
        $this->label = $name;
    }
}
