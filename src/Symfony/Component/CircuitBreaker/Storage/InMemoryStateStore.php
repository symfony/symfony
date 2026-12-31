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

use Psr\Clock\ClockInterface;
use Symfony\Component\CircuitBreaker\CircuitState;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\CircuitBreaker\Permit;
use Symfony\Component\Clock\MonotonicClock;

/**
 * Tracks one dependency within a single process.
 *
 * @experimental
 */
final class InMemoryStateStore implements StateStoreInterface
{
    private CircuitState $state = CircuitState::Closed;
    private int $failures = 0;
    private float $deadline = 0;

    /**
     * Replacing the map invalidates all outstanding permits from the previous generation.
     * Abandoned permits do not keep entries alive.
     *
     * @var \WeakMap<Permit, true>
     */
    private \WeakMap $pending;

    /**
     * @param int $recoveryTimeout Seconds to wait before allowing a probe
     * @param int $probeLease      Seconds for which a probe owns the recovery attempt
     */
    public function __construct(
        private readonly int $failureThreshold = 5,
        private readonly int $recoveryTimeout = 30,
        private readonly int $probeLease = 30,
        private readonly ClockInterface $clock = new MonotonicClock(),
    ) {
        if (min($failureThreshold, $recoveryTimeout, $probeLease) < 1) {
            throw new \InvalidArgumentException('The failure threshold, recovery timeout and probe lease must be positive.');
        }

        $this->pending = new \WeakMap();
    }

    public function __clone()
    {
        $this->pending = new \WeakMap();
        if (CircuitState::HalfOpen === $this->state) {
            $this->deadline = -\INF;
        }
    }

    public function acquire(): Permit
    {
        if (CircuitState::Closed !== $this->state) {
            $now = $this->now();
            if ($now < $this->deadline) {
                throw new CircuitOpenException('The circuit is open or a recovery probe is in progress.');
            }

            $this->state = CircuitState::HalfOpen;
            $this->deadline = $now + $this->probeLease;
            $this->pending = new \WeakMap();
        }

        $this->pending[$permit = new Permit()] = true;

        return $permit;
    }

    public function complete(Permit $permit, Outcome $outcome): void
    {
        if (!isset($this->pending[$permit])) {
            return;
        }
        unset($this->pending[$permit]);

        if (CircuitState::HalfOpen === $this->state) {
            if ($this->now() >= $this->deadline) {
                return;
            }

            if (Outcome::Ignored === $outcome) {
                $this->deadline = -\INF;

                return;
            }
        }

        if (Outcome::Success === $outcome) {
            $this->state = CircuitState::Closed;
            $this->failures = 0;
        } elseif (Outcome::Failure === $outcome && ++$this->failures >= $this->failureThreshold) {
            $this->state = CircuitState::Open;
            $this->deadline = $this->now() + $this->recoveryTimeout;
            $this->pending = new \WeakMap();
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
