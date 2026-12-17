<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Policy;

use Symfony\Component\Lock\LockInterface;
use Symfony\Component\RateLimiter\Exception\InvalidIntervalException;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Reservation;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Symfony\Component\RateLimiter\Util\TimeUtil;

/**
 * The sliding window algorithm will look at your last window and the current one.
 * It is good algorithm to reduce bursts.
 *
 * Example:
 * Last time window we did 8 hits. We are currently 25% into
 * the current window. We have made 3 hits in the current window so far.
 * That means our sliding window hit count is (75% * 8) + 3 = 9.
 *
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class SlidingWindowLimiter implements LimiterInterface
{
    use ResetLimiterTrait;

    private int $interval;

    public function __construct(
        string $id,
        private readonly int $limit,
        \DateInterval $interval,
        StorageInterface $storage,
        ?LockInterface $lock = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('Cannot set the limit of "%s" to 0, as that would never accept any hit.', __CLASS__));
        }

        $this->storage = $storage;
        $this->lock = $lock;
        $this->id = $id;
        $this->interval = TimeUtil::dateIntervalToSeconds($interval);
        if ($this->interval < 1) {
            throw new InvalidIntervalException(\sprintf('The interval must be positive integer, "%d" given.', $this->interval));
        }
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        return $this->reserveTokens($tokens, $maxTime, false);
    }

    /**
     * @return ($consume is true ? Reservation|RateLimit : Reservation)
     */
    private function reserveTokens(int $tokens, ?float $maxTime, bool $consume): Reservation|RateLimit
    {
        if ($tokens > $this->limit) {
            throw new \InvalidArgumentException(\sprintf('Cannot reserve more tokens (%d) than the size of the rate limiter (%d).', $tokens, $this->limit));
        }

        $this->lock?->acquire(true);

        try {
            $window = $this->storage->fetch($this->id);
            if (!$window instanceof SlidingWindow) {
                $window = new SlidingWindow($this->id, $this->interval);
            }

            // before the expiry check, so that the next window gets the size too
            $window->configure($this->limit);

            if ($window->isExpired()) {
                $window = SlidingWindow::createFromPreviousWindow($window, $this->interval);
            }

            $now = microtime(true);
            $hitCount = $window->getHitCount();
            $availableTokens = $this->getAvailableTokens($hitCount);
            if (0 === $tokens) {
                $resetDuration = $window->calculateTimeForTokens($this->limit, 1);
                $resetTime = \DateTimeImmutable::createFromTimestamp($availableTokens > 0 ? floor($now) : ceil($now + $resetDuration));

                return new Reservation($now, new RateLimit($availableTokens, $resetTime, true, $this->limit, $this->resetAt($window, $now)));
            }
            if ($availableTokens >= $tokens) {
                $window->add($tokens);

                $retryAfter = $now;
                if ($availableTokens === $tokens) {
                    $retryAfter += $window->calculateTimeForTokens($this->limit, 1);
                }

                $reservation = new Reservation($now, new RateLimit($this->getAvailableTokens($window->getHitCount()), \DateTimeImmutable::createFromTimestamp($availableTokens === $tokens ? ceil($retryAfter) : floor($retryAfter)), true, $this->limit, $this->resetAt($window, $now)));
            } else {
                $waitDuration = $window->calculateTimeForTokens($this->limit, $tokens);

                // the tokens are not available yet, even when the computed wait is 0 at the end of a window
                if (null !== $maxTime && (0.0 === $maxTime || $waitDuration > $maxTime)) {
                    // process needs to wait longer than set interval
                    $rateLimit = new RateLimit($this->getAvailableTokens($window->getHitCount()), \DateTimeImmutable::createFromTimestamp(ceil($now + $waitDuration)), false, $this->limit, $this->resetAt($window, $now));
                    if ($consume) {
                        return $rateLimit;
                    }

                    throw new MaxWaitDurationExceededException(\sprintf('The rate limiter wait time ("%d" seconds) is longer than the provided maximum time ("%d" seconds).', $waitDuration, $maxTime), $rateLimit);
                }

                $window->add($tokens);

                $reservation = new Reservation($now + $waitDuration, new RateLimit($this->getAvailableTokens($window->getHitCount()), \DateTimeImmutable::createFromTimestamp(ceil($now + $waitDuration)), false, $this->limit, $this->resetAt($window, $now)));
            }

            if (0 !== $tokens) {
                $this->storage->save($window);
            }
        } finally {
            $this->lock?->release();
        }

        return $reservation;
    }

    public function consume(int $tokens = 1): RateLimit
    {
        $result = $this->reserveTokens($tokens, 0, true);

        return $result instanceof RateLimit ? $result : $result->getRateLimit();
    }

    private function getAvailableTokens(int $hitCount): int
    {
        return $this->limit - $hitCount;
    }

    private function resetAt(SlidingWindow $window, float $now): \DateTimeImmutable
    {
        if (!$window->getHitCount()) {
            return \DateTimeImmutable::createFromTimestamp((int) $now);
        }

        // the decay crosses below one hit strictly after that instant
        return \DateTimeImmutable::createFromTimestamp((int) max($now, $window->getFullCapacityTime()) + 1);
    }
}
