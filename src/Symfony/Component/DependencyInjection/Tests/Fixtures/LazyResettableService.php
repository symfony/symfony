<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Fixtures;

class LazyResettableService extends \stdClass implements LazyResettableServiceInterface
{
    public static $counter = 0;

    public function foo(): bool
    {
        return true;
    }

    public function reset(): void
    {
        ++self::$counter;
    }
}
