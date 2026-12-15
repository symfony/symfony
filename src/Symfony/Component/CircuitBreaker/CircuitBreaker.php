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

use Symfony\Component\CircuitBreaker\Storage\StateStoreInterface;

/**
 * @experimental
 */
final class CircuitBreaker implements CircuitBreakerInterface
{
    public function __construct(
        private readonly StateStoreInterface $store,
        private readonly ?FailureClassifierInterface $classifier = null,
    ) {
    }

    public function execute(callable $operation): mixed
    {
        $permit = $this->acquire();

        try {
            $result = $operation();
        } catch (\Throwable $e) {
            $this->complete($permit, false === $this->classifier?->isFailure($e) ? Outcome::Ignored : Outcome::Failure);

            throw $e;
        }

        $this->complete($permit, Outcome::Success);

        return $result;
    }

    public function acquire(): Permit
    {
        return $this->store->acquire();
    }

    public function complete(Permit $permit, Outcome $outcome): void
    {
        $this->store->complete($permit, $outcome);
    }
}
