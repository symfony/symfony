<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Store;

function sem_get(int $key): false
{
    static $called = false;

    if ($called) {
        throw new \LogicException('Retried a failed semaphore allocation.');
    }
    $called = true;

    return false;
}
