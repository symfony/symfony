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

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * @author Kevin Bond <kevinbond@gmail.com>
 */
final class JitterTrigger extends AbstractDecoratedTrigger
{
    private ?\DateTimeImmutable $startedAt = null;

    /**
     * @param positive-int $maxSeconds
     * @param string|null  $messageId  When set, a run keeps the same jitter after the worker restarts
     */
    public function __construct(
        private readonly TriggerInterface $trigger,
        private readonly int $maxSeconds = 60,
        private readonly ?string $messageId = null,
    ) {
        parent::__construct($trigger);
    }

    public function __toString(): string
    {
        return \sprintf('%s with 0-%d second jitter', $this->trigger, $this->maxSeconds);
    }

    public function continue(\DateTimeImmutable $startedAt): void
    {
        parent::continue($startedAt);

        if (null !== $this->messageId) {
            $this->startedAt = $startedAt;
        }
    }

    public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
    {
        // the provided execution time includes jitter, try to get back to the actual time
        $plannedRun = $run->sub(new \DateInterval(\sprintf('PT%sS', $this->maxSeconds)));

        // the runs that were planned before the schedule started are not due
        if ($this->startedAt && $this->startedAt > $plannedRun) {
            $plannedRun = $this->startedAt->setTimezone($run->getTimezone());
        }

        while ($nextRun = $this->trigger->getNextRunDate($plannedRun)) {
            $jitteredRun = $nextRun->add(new \DateInterval(\sprintf('PT%sS', $this->getJitter($nextRun))));

            // when the jitter is random, the run that is planned before the provided time might be the one that just ran
            if ($run < ($this->startedAt ? $jitteredRun : $nextRun)) {
                return $jitteredRun;
            }

            // the decorated trigger no longer advances: stop to avoid an infinite loop
            if ($nextRun <= $plannedRun) {
                return $jitteredRun;
            }

            $plannedRun = $nextRun;
        }

        return null;
    }

    private function getJitter(\DateTimeImmutable $plannedRun): int
    {
        if (!$this->startedAt) {
            return random_int(0, $this->maxSeconds);
        }

        $seed = $this->messageId.$this->startedAt->format('U.u').$plannedRun->format('U.u');

        return (new Randomizer(new Xoshiro256StarStar(hash('sha256', $seed, true))))->getInt(0, $this->maxSeconds);
    }
}
