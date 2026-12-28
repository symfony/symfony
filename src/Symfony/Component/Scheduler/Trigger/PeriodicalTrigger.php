<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Trigger;

use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;

class PeriodicalTrigger implements StatefulTriggerInterface
{
    private float $intervalInSeconds = 0.0;
    private ?\DateTimeImmutable $from;
    private \DateTimeImmutable $until;
    private \DatePeriod $period;
    private string $description;
    private string $scheduleBounds = '';
    private string|int|float|\DateInterval $interval;

    public function __construct(
        string|int|float|\DateInterval $interval,
        string|\DateTimeImmutable|null $from = null,
        string|\DateTimeImmutable $until = new \DateTimeImmutable('3000-01-01'),
    ) {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $this->from = \is_string($from) ? new DatePoint($from, $timezone) : $from;
        $this->until = \is_string($until) ? new DatePoint($until, $timezone) : $until;

        $bounds = [
            $from instanceof \DateTimeImmutable ? $from->format('U.u e') : $from,
            $this->until == new \DateTimeImmutable('3000-01-01') ? null : ($until instanceof \DateTimeImmutable ? $until->format('U.u e') : $until),
        ];

        if ([null, null] !== $bounds) {
            $this->scheduleBounds = serialize($bounds);
        }

        if (\is_int($interval) || \is_float($interval) || \is_string($interval) && ctype_digit($interval)) {
            if (!is_finite($seconds = (float) $interval) || 0 >= $seconds) {
                throw new InvalidArgumentException('The "$interval" argument must be greater than zero.');
            }

            $this->intervalInSeconds = $seconds;
            $this->description = \sprintf('every %s seconds', $seconds);

            return;
        }

        try {
            if (\is_string($interval) && 'P' === ($interval[0] ?? '')) {
                $i = new \DateInterval($interval);

                if (!$this->canBeConvertedToSeconds($i)) {
                    $this->interval = $i;
                    $this->description = \sprintf('every %s', $interval);

                    return;
                }

                $this->intervalInSeconds = $this->calcInterval($i);
                $this->description = \sprintf('every %d seconds (%s)', $this->intervalInSeconds, $interval);

                return;
            }

            $i = $interval;
            if (\is_string($interval)) {
                $this->description = \sprintf('every %s', $interval);
                $i = @\DateInterval::createFromDateString($interval);

                if (false === $i) {
                    throw new InvalidArgumentException(\sprintf('Invalid interval "%s": ', $interval).error_get_last()['message']);
                }
            } else {
                $a = (array) $interval;
                $this->description = $a['from_string'] ? $a['date_string'] : 'DateInterval';
            }

            if ($this->canBeConvertedToSeconds($i)) {
                $this->intervalInSeconds = $this->calcInterval($i);
                if ('DateInterval' === $this->description) {
                    $this->description = \sprintf('every %s seconds', $this->intervalInSeconds);
                }
            } else {
                $this->interval = $i;
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new InvalidArgumentException(\sprintf('Invalid interval "%s": ', $interval instanceof \DateInterval ? 'instance of \DateInterval' : $interval).$e->getMessage(), 0, $e);
        }
    }

    public function __toString(): string
    {
        return $this->description;
    }

    /**
     * @internal
     */
    public function getScheduleBounds(): string
    {
        return $this->scheduleBounds;
    }

    public function continue(\DateTimeImmutable $startedAt): void
    {
        $this->from ??= $startedAt;
    }

    public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
    {
        $this->from ??= $run;

        if ($this->intervalInSeconds) {
            if ($this->until <= $run) {
                return null;
            }

            $fromDate = $this->from;
            $from = self::toTimestamp($fromDate);
            $delta = self::toTimestamp($run) - $from;
            $recurrencesPassed = floor($delta / $this->intervalInSeconds);
            $nextRunTimestamp = ($recurrencesPassed + 1) * $this->intervalInSeconds + $from;
            $nextRun = (\PHP_INT_SIZE >= 8 ? \DateTimeImmutable::createFromTimestamp($nextRunTimestamp) : \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $nextRunTimestamp)))->setTimezone($fromDate->getTimezone());

            if ($nextRun <= $run) {
                // floor() can be one too low because of rounding errors, for example with an interval of 0.1 seconds
                $nextRunTimestamp = ($recurrencesPassed + 2) * $this->intervalInSeconds + $from;
                $nextRun = (\PHP_INT_SIZE >= 8 ? \DateTimeImmutable::createFromTimestamp($nextRunTimestamp) : \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $nextRunTimestamp)))->setTimezone($fromDate->getTimezone());
            }

            if ($this->from > $nextRun) {
                $nextRun = $this->from;
            }

            return $this->until > $nextRun ? $nextRun : null;
        }

        // iterate on the wall clock time of the "from" date, so that a run moved by a clock change does not shift the following ones;
        // the end date is loose (one more day), the real time comparison with "until" is done on the result
        $utc = new \DateTimeZone('UTC');
        $from = $this->from;
        $timezone = $from->getTimezone();
        $fromWallClock = $from->format('Y-m-d H:i:s.u');
        $periodStart = new \DateTimeImmutable($fromWallClock, $utc);
        $periodEnd = (new \DateTimeImmutable($this->until->setTimezone($timezone)->format('Y-m-d H:i:s.u'), $utc))->modify('+1 day');
        // whatever the UTC offsets, a wall clock time two days before $run is before $run: such runs are skipped without converting them
        $skipUntil = (new \DateTimeImmutable($run->setTimezone($timezone)->format('Y-m-d H:i:s.u'), $utc))->modify('-2 days');
        $period = $this->period ??= new \DatePeriod($periodStart, $this->interval, $periodEnd);

        // Without years or months, every recurrence is the same duration in
        // wall clock time, and adding the interval k times in UTC is adding
        // k durations: jump straight to a recurrence near $run instead of
        // iterating every recurrence since the start date. Months and years
        // keep the full iteration, repeated addition is not associative there.
        $interval = $this->interval;
        if (!$interval->y && !$interval->m && !$interval->invert
            && 0 <= $interval->d && 0 <= $interval->h && 0 <= $interval->i && 0 <= $interval->s && 0 <= $interval->f
            && 0 < $seconds = $interval->d * 86400 + $interval->h * 3600 + $interval->i * 60 + $interval->s + $interval->f) {
            $skip = (int) floor((self::toTimestamp($skipUntil) - self::toTimestamp($periodStart)) / $seconds) - 2;

            if (0 < $skip) {
                $startTimestamp = self::toTimestamp($periodStart) + $skip * $seconds;
                $startSecond = (int) floor($startTimestamp);
                $startMicrosecond = (int) round(($startTimestamp - $startSecond) * 1e6);
                $period = new \DatePeriod(\DateTimeImmutable::createFromTimestamp($startSecond)->modify('+'.$startMicrosecond.' microseconds'), $interval, $periodEnd);
            }
        }

        $previous = null;

        foreach ($period as $wallClock) {
            if (null !== $previous && $wallClock <= $previous) {
                throw new InvalidArgumentException(\sprintf('The interval of the "%s" trigger does not move the run date forward. Consider using a cron expression instead.', $this->description));
            }
            $previous = $wallClock;

            // a day skipped by the timezone (e.g. Pacific/Apia on 2011-12-30) maps two elements to the same instant: such a run is skipped
            if ($wallClock > $skipUntil && $run < $next = $this->toTimezone($wallClock, $fromWallClock, $from)) {
                // a run moved out of a nonexistent time can end up after the end date
                return $this->until > $next ? $next : null;
            }
        }

        return null;
    }

    private function toTimezone(\DateTimeInterface $wallClock, string $fromWallClock, \DateTimeImmutable $from): \DateTimeImmutable
    {
        $formatted = $wallClock->format('Y-m-d H:i:s.u');

        // keep the exact start date, it can be the second occurrence of a repeated time
        if ($formatted === $fromWallClock) {
            return $from;
        }

        $date = new \DateTimeImmutable($formatted, $from->getTimezone());

        // PHP can resolve a repeated time to its second occurrence, use the first one
        $offset = $date->getOffset();
        $previousOffset = $date->modify('-1 day')->getOffset();
        if ($previousOffset > $offset) {
            $first = $date->setTimestamp($date->getTimestamp() + $offset - $previousOffset);
            if ($first->format('Y-m-d H:i:s.u') === $formatted && $first->getOffset() === $previousOffset) {
                return $first;
            }
        }

        return $date;
    }

    private function canBeConvertedToSeconds(\DateInterval $interval): bool
    {
        $a = (array) $interval;
        if ($a['from_string']) {
            return preg_match('#^\s*(?:\d+\s*(?:sec|second|min|minute|hour)s?\s*)+$#', $a['date_string']);
        }

        return !$interval->y && !$interval->m && !$interval->d;
    }

    private function calcInterval(\DateInterval $interval): float
    {
        $seconds = self::toTimestamp(\DateTimeImmutable::createFromTimestamp(0)->add($interval));

        if (0.0 >= $seconds) {
            throw new InvalidArgumentException('The "$interval" argument must be greater than zero.');
        }

        return $seconds;
    }

    private static function toTimestamp(\DateTimeInterface $date): float
    {
        return \PHP_INT_SIZE >= 8 ? $date->getTimestamp() + $date->getMicrosecond() / 1e6 : (float) $date->format('U.u');
    }
}
