<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Fixtures;

class RedisClusterSpy extends \RedisCluster
{
    public $seeds;
    public $context;

    public function __construct($name, $seeds = null, $timeout = 0, $readTimeout = 0, $persistent = false, $auth = null, $context = null)
    {
        $this->seeds = $seeds;
        $this->context = $context;
    }

    public function setOption($option, $value): bool
    {
        return true;
    }
}
