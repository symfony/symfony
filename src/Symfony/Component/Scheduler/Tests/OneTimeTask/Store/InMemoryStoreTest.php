<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\OneTimeTask\Store;

use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

class InMemoryStoreTest extends OneTimeTaskStoreTestCase
{
    protected function createStore(): OneTimeTaskStoreInterface
    {
        return new InMemoryStore();
    }
}
