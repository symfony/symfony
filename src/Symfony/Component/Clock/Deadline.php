<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Clock;

use Symfony\Component\Clock\Exception\DeadlineExceededException;

/**
 * A fixed cutoff shared by operations running on the same clock.
 */
final class Deadline
{
    private function __construct(
        private readonly ClockInterface $clock,
        private readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * Uses Clock::get() by default. Pass a MonotonicClock to ignore system clock adjustments.
     * Durations are rounded down to whole microseconds.
     */
    public static function after(float $seconds, ?ClockInterface $clock = null): self
    {
        if (!is_finite($seconds) || $seconds < 0 || $seconds >= \PHP_INT_MAX) {
            throw new \InvalidArgumentException('The duration must be a finite, non-negative number of seconds within the supported range.');
        }

        $now = ($clock ??= Clock::get())->now();
        $seconds = round($seconds, 6, \RoundingMode::NegativeInfinity);
        $us = $now->getMicrosecond() + (int) round(fmod($seconds, 1) * 1e6);
        $timestamp = $now->getTimestamp();
        $duration = (int) $seconds + intdiv($us, 1000000);
        if ($timestamp > \PHP_INT_MAX - $duration) {
            throw new \InvalidArgumentException('The deadline exceeds the supported timestamp range.');
        }

        return new self($clock, $now->setTimestamp($timestamp + $duration)->setMicrosecond($us % 1000000));
    }

    /**
     * Returns the remaining time in seconds, or zero once the deadline has passed.
     */
    public function remaining(): float
    {
        $now = $this->clock->now();
        $seconds = $this->expiresAt->getTimestamp() - $now->getTimestamp();

        return max(0, $seconds * 1e6 + $this->expiresAt->getMicrosecond() - $now->getMicrosecond()) / 1e6;
    }

    public function isExpired(): bool
    {
        return $this->clock->now() >= $this->expiresAt;
    }

    public function throwIfExpired(): void
    {
        if ($this->isExpired()) {
            throw new DeadlineExceededException('The deadline has been reached.');
        }
    }

    /**
     * Returns a deadline that expires in at most the given time, no later than this one.
     */
    #[\NoDiscard]
    public function withTimeout(float $seconds): self
    {
        $child = self::after($seconds, $this->clock);

        return $child->expiresAt < $this->expiresAt ? $child : $this;
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize a local deadline.');
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize a local deadline.');
    }
}
