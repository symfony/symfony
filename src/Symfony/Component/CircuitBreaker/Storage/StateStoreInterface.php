<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Storage;

use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\CircuitBreaker\Permit;

/**
 * Owns the state of one dependency. Each operation must be atomic.
 *
 * @experimental
 */
interface StateStoreInterface
{
    /**
     * @throws CircuitOpenException If the cooldown or a recovery probe is active
     */
    public function acquire(): Permit;

    /**
     * Duplicate, foreign and stale permits must have no effect.
     */
    public function complete(Permit $permit, Outcome $outcome): void;
}
