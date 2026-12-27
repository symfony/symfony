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

use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Exception\LogicException;

/**
 * Skips runs falling on specific calendar dates in the given timezone.
 */
final class ExcludeDatesTrigger extends AbstractDecoratedTrigger
{
    private readonly array $dates;

    /**
     * @param list<string>       $dates    Dates in YYYY-MM-DD format
     * @param \DateTimeZone|null $timezone Defaults to the timezone of the next run
     */
    public function __construct(
        private readonly TriggerInterface $inner,
        array $dates,
        private readonly ?\DateTimeZone $timezone = null,
    ) {
        parent::__construct($inner);

        $excluded = [];
        foreach ($dates as $date) {
            if (!\is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('Excluded dates must be valid calendar dates in YYYY-MM-DD format.');
            }
            $excluded[$date] = true;
        }

        ksort($excluded);
        $this->dates = $excluded;
    }

    public function __toString(): string
    {
        if (!$this->dates) {
            return (string) $this->inner;
        }

        return \sprintf('%s, excluding %s%s', $this->inner, implode(', ', array_keys($this->dates)), $this->timezone ? ' in '.$this->timezone->getName() : '');
    }

    public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
    {
        while (null !== $next = $this->inner->getNextRunDate($run)) {
            if ($next <= $run) {
                throw new LogicException(\sprintf('The "%s" trigger does not move the run date forward. Its "getNextRunDate()" method must return a date strictly after the given one.', $this->inner));
            }

            $local = $this->timezone ? $next->setTimezone($this->timezone) : $next;
            if (!isset($this->dates[$local->format('Y-m-d')])) {
                return $next;
            }

            // The last hour of the day can occur twice. Step back from the next local midnight in UTC.
            $midnight = \DateTimeImmutable::createFromTimestamp($local->modify('tomorrow')->getTimestamp());
            $run = $midnight->modify('-1 microsecond')->setTimezone($next->getTimezone());
        }

        return null;
    }
}
