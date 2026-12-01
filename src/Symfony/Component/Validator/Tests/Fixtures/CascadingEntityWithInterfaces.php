<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Fixtures;

class CascadingEntityWithInterfaces
{
    public string $scalar;

    public \IteratorAggregate $interface;

    public ?\Countable $nullableInterface;

    public \Countable&\Stringable $interfaces;

    public iterable $iterable;

    public ?iterable $nullableIterable;

    public \Countable|int $interfaceAndScalar;
}
