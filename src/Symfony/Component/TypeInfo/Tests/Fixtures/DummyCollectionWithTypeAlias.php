<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Tests\Fixtures;

/**
 * @phpstan-type CustomInt int
 *
 * @implements \IteratorAggregate<int, CustomInt>
 */
final class DummyCollectionWithTypeAlias implements \IteratorAggregate
{
    public function getIterator(): \Traversable
    {
        return new \ArrayIterator([1]);
    }
}
