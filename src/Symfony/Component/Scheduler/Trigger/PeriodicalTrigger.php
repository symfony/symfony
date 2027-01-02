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
    private ?string $relativeFrom = null;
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
        $this->from = \is_string($from) ? new \DateTimeImmutable($from) : $from;
        $this->until = \is_string($until) ? new \DateTimeImmutable($until) : $until;

        // with a relative end, both dates define a time window of the current day
        if (\is_string($from) && (!\is_string($until) || date_parse($until)['year'])) {
            $this->relativeFrom = $from;
        }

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
        if (null !== $this->relativeFrom) {
            $date = date_parse($this->relativeFrom);
            $isTimeOfDay = false !== $date['hour'] && !isset($date['relative']);

            // the start must not move each time a worker restarts; only a time of day with an interval
            // of up to 24 hours follows the current day, so that clock changes don't shift the runs
            if (!$isTimeOfDay || !$this->intervalInSeconds || 86400 < $this->intervalInSeconds) {
                $this->from = new DatePoint($this->relativeFrom, new \DateTimeZone(date_default_timezone_get()), $startedAt);
            }
        }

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
            $from = (float) $fromDate->format('U.u');
            $delta = $run->format('U.u') - $from;
            $recurrencesPassed = floor($delta / $this->intervalInSeconds);
            $nextRunTimestamp = \sprintf('%.6F', ($recurrencesPassed + 1) * $this->intervalInSeconds + $from);
            $nextRun = \DateTimeImmutable::createFromFormat('U.u', $nextRunTimestamp)->setTimezone($fromDate->getTimezone());

            if ($nextRun <= $run) {
                // floor() can be one too low because of rounding errors, for example with an interval of 0.1 seconds
                $nextRunTimestamp = \sprintf('%.6F', ($recurrencesPassed + 2) * $this->intervalInSeconds + $from);
                $nextRun = \DateTimeImmutable::createFromFormat('U.u', $nextRunTimestamp)->setTimezone($fromDate->getTimezone());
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
        $this->period ??= new \DatePeriod(new \DateTimeImmutable($fromWallClock, $utc), $this->interval, (new \DateTimeImmutable($this->until->setTimezone($timezone)->format('Y-m-d H:i:s.u'), $utc))->modify('+1 day'));
        // whatever the UTC offsets, a wall clock time two days before $run is before $run: such runs are skipped without converting them
        $skipUntil = (new \DateTimeImmutable($run->setTimezone($timezone)->format('Y-m-d H:i:s.u'), $utc))->modify('-2 days');
        $previous = null;

        foreach ($this->period as $wallClock) {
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
            $first = $date->sub(new \DateInterval(\sprintf('PT%dS', $previousOffset - $offset)));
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
        $seconds = (float) (new \DateTimeImmutable('@0'))->add($interval)->format('U.u');

        if (0.0 >= $seconds) {
            throw new InvalidArgumentException('The "$interval" argument must be greater than zero.');
        }

        return $seconds;
    }
}
