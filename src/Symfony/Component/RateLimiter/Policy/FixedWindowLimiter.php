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
 * @author Wouter de Jong <wouter@wouterj.nl>
 */
final class FixedWindowLimiter implements LimiterInterface
{
    use ResetLimiterTrait;

    private int $intervalInSeconds;
    private \DateInterval $interval;

    /**
     * @param \DateTimeImmutable|null $anchorAt When set, the window is aligned to a calendar starting at this datetime
     *                                          and resetting every $interval, instead of starting on the first hit.
     *                                          The anchor's timezone is preserved so period boundaries are DST-correct
     *                                          (e.g. a midnight anchor in "America/New_York" stays at local midnight
     *                                          across DST transitions). The anchor may sit in the past or in the future;
     *                                          the active period is normalized so it contains "now". $interval must be
     *                                          made of days, weeks, months or years when $anchorAt is set; shorter
     *                                          intervals throw \InvalidArgumentException.
     */
    public function __construct(
        string $id,
        private int $limit,
        \DateInterval $interval,
        StorageInterface $storage,
        ?LockInterface $lock = null,
        private readonly ?\DateTimeImmutable $anchorAt = null,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('Cannot set the limit of "%s" to 0, as that would never accept any hit.', __CLASS__));
        }

        if (null !== $anchorAt && 0 === $interval->y && 0 === $interval->m && (0 === $interval->d || $interval->h || $interval->i || $interval->s || $interval->f)) {
            throw new \InvalidArgumentException(\sprintf('The "anchorAt" option of "%s" requires an interval of days, weeks, months or years.', __CLASS__));
        }

        $this->intervalInSeconds = TimeUtil::dateIntervalToSeconds($interval);
        if ($this->intervalInSeconds < 1) {
            throw new InvalidIntervalException(\sprintf('The interval must be positive integer, "%d" given.', $this->intervalInSeconds));
        }

        $this->storage = $storage;
        $this->lock = $lock;
        $this->id = $id;
        $this->interval = $interval;
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        return $this->reserveTokens($tokens, $maxTime, false);
    }

    /**
     * @return ($consume is true ? RateLimit : Reservation)
     */
    private function reserveTokens(int $tokens, ?float $maxTime, bool $consume): Reservation|RateLimit
    {
        if ($tokens > $this->limit) {
            throw new \InvalidArgumentException(\sprintf('Cannot reserve more tokens (%d) than the size of the rate limiter (%d).', $tokens, $this->limit));
        }

        $this->lock?->acquire(true);

        try {
            $now = microtime(true);
            $window = $this->storage->fetch($this->id);

            if (null !== $this->anchorAt) {
                $nowDt = \DateTimeImmutable::createFromTimestamp((int) $now);
                if (!$window instanceof CalendarAlignedWindow || $nowDt < $window->getPeriodStart()) {
                    [$periodStart, $periodEnd] = $this->computePeriod($nowDt);
                    $window = new CalendarAlignedWindow($this->id, $this->limit, $periodStart, $periodEnd, $this->interval);
                }
                $window->configure($this->interval, $this->limit, $this->anchorAt, $now);
            } elseif (!$window instanceof Window) {
                $window = new Window($this->id, $this->intervalInSeconds, $this->limit, $now);
            } else {
                $window->configure($this->intervalInSeconds, $this->limit);
            }

            $availableTokens = $window->getAvailableTokens($now);
            // the window rounds waits up to the second, so measuring them from the start of the current second gives the instant rounded up
            $second = floor($now);

            $waitDuration = 0;
            if (0 === $tokens) {
                $waitDuration = $consume ? 0 : $window->calculateTimeForTokens(1, $now);
                $rateLimit = new RateLimit($availableTokens, \DateTimeImmutable::createFromTimestamp($availableTokens > 0 ? $second : $second + $window->calculateTimeForTokens(1, $second)), true, $this->limit, $this->resetAt($window, $now, $availableTokens));
            } elseif ($availableTokens >= $tokens) {
                $window->add($tokens, $now);

                $retryAfter = $second;
                if ($availableTokens === $tokens) {
                    $retryAfter += $window->calculateTimeForTokens(1, $second);
                }

                $availableTokens = $window->getAvailableTokens($now);
                $rateLimit = new RateLimit($availableTokens, \DateTimeImmutable::createFromTimestamp($retryAfter), true, $this->limit, $this->resetAt($window, $now, $availableTokens));
            } else {
                $waitDuration = $consume ? 0 : $window->calculateTimeForTokens($tokens, $now);
                $retryAfter = \DateTimeImmutable::createFromTimestamp($second + $window->calculateTimeForTokens($tokens, $second));

                // the tokens are not available yet, even when the computed wait is 0 at the end of a window
                if (null !== $maxTime && (0.0 === $maxTime || $waitDuration > $maxTime)) {
                    // process needs to wait longer than set interval
                    $rateLimit = new RateLimit($availableTokens, $retryAfter, false, $this->limit, $this->resetAt($window, $now, $availableTokens));
                    if ($consume) {
                        return $rateLimit;
                    }

                    throw new MaxWaitDurationExceededException(\sprintf('The rate limiter wait time ("%d" seconds) is longer than the provided maximum time ("%d" seconds).', $waitDuration, $maxTime), $rateLimit);
                }

                $window->add($tokens, $now);

                $availableTokens = $window->getAvailableTokens($now);
                $rateLimit = new RateLimit($availableTokens, $retryAfter, false, $this->limit, $this->resetAt($window, $now, $availableTokens));
            }

            if (0 !== $tokens) {
                $this->storage->save($window);
            }
        } finally {
            $this->lock?->release();
        }

        return $consume ? $rateLimit : new Reservation($now + $waitDuration, $rateLimit);
    }

    public function consume(int $tokens = 1): RateLimit
    {
        return $this->reserveTokens($tokens, 0, true);
    }

    public function getAvailableTokens(int $hitCount): int
    {
        return $this->limit - $hitCount;
    }

    private function resetAt(Window|CalendarAlignedWindow $window, float $now, int $availableTokens): \DateTimeImmutable
    {
        if ($availableTokens >= $this->limit) {
            return \DateTimeImmutable::createFromTimestamp((int) $now);
        }

        // the window's end is fixed, so the reset must not drift as the clock advances inside it
        return \DateTimeImmutable::createFromTimestamp((int) ceil($window->calculateAvailabilityTime($this->limit, $now)));
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private function computePeriod(\DateTimeImmutable $now): array
    {
        if (0 === $this->interval->y && 0 === $this->interval->m) {
            $period = (int) floor(($now->getTimestamp() - $this->anchorAt->getTimestamp()) / (86400 * $this->interval->d));

            // the UTC offset can differ between the anchor and now, which moves the boundaries by some hours
            $period += TimeUtil::addPeriodsOfDays($this->anchorAt, $this->interval, $period + 1) <= $now ? 1 : 0;
            $period -= TimeUtil::addPeriodsOfDays($this->anchorAt, $this->interval, $period) > $now ? 1 : 0;

            return [
                TimeUtil::addPeriodsOfDays($this->anchorAt, $this->interval, $period),
                TimeUtil::addPeriodsOfDays($this->anchorAt, $this->interval, $period + 1),
            ];
        }

        $periodStart = $this->anchorAt;
        $periodEnd = $periodStart->add($this->interval);

        if ($periodEnd <= $now) {
            do {
                $periodStart = $periodEnd;
                $periodEnd = $periodStart->add($this->interval);
            } while ($periodEnd <= $now);

            return [$periodStart, $periodEnd];
        }

        while ($periodStart > $now) {
            $periodEnd = $periodStart;
            $periodStart = $periodEnd->sub($this->interval);
        }

        return [$periodStart, $periodEnd];
    }
}
