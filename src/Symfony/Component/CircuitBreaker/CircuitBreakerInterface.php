<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker;

use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;

/**
 * @experimental
 */
interface CircuitBreakerInterface
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     *
     * @throws CircuitOpenException If the operation cannot start
     */
    public function execute(callable $operation): mixed;

    /**
     * @throws CircuitOpenException If the operation cannot start
     */
    public function acquire(): Permit;

    public function complete(Permit $permit, Outcome $outcome): void;
}
