<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Generator;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;

final class MessageGenerator implements MessageGeneratorInterface
{
    private ?Schedule $schedule = null;
    private TriggerHeap $triggerHeap;
    private bool $heapInitialized = false;
    /** @var array<string, \DateTimeImmutable|null> */
    private array $addedAt = [];
    private ?\DateTimeImmutable $waitUntil;

    public function __construct(
        private readonly ScheduleProviderInterface $scheduleProvider,
        private readonly string $name,
        private readonly ClockInterface $clock = new Clock(),
        private ?CheckpointInterface $checkpoint = null,
    ) {
        $this->waitUntil = new \DateTimeImmutable('@0');
    }

    /**
     * @return \Generator<MessageContext, object>
     */
    public function getMessages(): \Generator
    {
        $checkpoint = $this->checkpoint();

        $previousHeap = null;
        if ($this->schedule?->shouldRestart()) {
            $previousHeap = $this->triggerHeap ?? null;
            unset($this->triggerHeap);
            $this->waitUntil = new \DateTimeImmutable('@0');
            $this->schedule->setRestart(false);
        }

        if (!$this->waitUntil
            || $this->waitUntil > ($now = $this->clock->now())
            || !$checkpoint->acquire($now)
        ) {
            return;
        }

        $startTime = $checkpoint->from();
        // the checkpoint has the timezone of the last run, and triggers without one use the timezone of the date they get
        $lastTime = $checkpoint->time()->setTimezone($now->getTimezone());
        $lastIndex = $checkpoint->index();
        $resuming = null !== $checkpoint->completed();
        $completed = $checkpoint->completed() ?? [];
        if (!$resuming && $lastIndex >= 0) {
            // Older checkpoints only recorded the position in the schedule.
            foreach (\array_slice($this->getSchedule()->getRecurringMessages(), 0, $lastIndex + 1) as $message) {
                $completed[$message->getId()] = true;
            }
        }
        $heap = $this->heap($lastTime, $startTime, $lastIndex, $now, $previousHeap, $completed);
        $lock = $this->getSchedule()->getLock();

        while (!$heap->isEmpty() && $heap->top()[0] <= $now) {
            /** @var \DateTimeImmutable $time */
            /** @var int $index */
            /** @var RecurringMessage $recurringMessage */
            [$time, $index, $recurringMessage] = $heap->extract();
            $id = $recurringMessage->getId();
            $trigger = $recurringMessage->getTrigger();
            $yield = true;

            if ($time < $lastTime) {
                $time = $lastTime;
                $yield = false;
            } elseif ($time > $lastTime) {
                $resuming = false;
                $lastTime = $time;
                $completed = [];
            } elseif (isset($completed[$id])) {
                $yield = false;
            }

            if ($nextTime = $trigger->getNextRunDate($time)) {
                if ($nextTime <= $time) {
                    throw new LogicException(\sprintf('The "%s" trigger does not move the run date forward. Its "getNextRunDate()" method must return a date strictly after the given one.', $trigger));
                }

                $heap->insert([$nextTime, $index, $recurringMessage]);

                if ($nextTime <= $now && $this->schedule->shouldProcessOnlyLastMissedRun()) {
                    $yield = false;
                }
            }

            if ($yield) {
                $context = new MessageContext($this->name, $id, $trigger, $time, $nextTime);
                $lockLost = false;
                $finished = false;
                try {
                    foreach ($recurringMessage->getMessages($context) as $message) {
                        if ($lock?->isExpired() && !$this->reacquire($checkpoint, $now)) {
                            $lockLost = true;
                            break;
                        }

                        yield $context => $message;
                    }
                    $finished = true;
                } finally {
                    // when the lock expired during the run and another worker acquired it, that worker continues from the checkpoint
                    $lockLost = $lockLost || ($lock?->isExpired() && !$this->reacquire($checkpoint, $now));

                    if (!$lockLost) {
                        $completed[$id] = true;
                        // Persist the set only when interrupted or resuming an interrupted tick.
                        $checkpoint->saveProgress($time, $index, $resuming || !$finished ? $completed : null);
                    }
                }

                if ($lockLost) {
                    return;
                }
            }
        }

        $this->waitUntil = $heap->isEmpty() ? null : $heap->top()[0];

        $checkpoint->release($now, $this->waitUntil);
    }

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= $this->scheduleProvider->getSchedule();
    }

    private function reacquire(Checkpoint $checkpoint, \DateTimeImmutable $now): bool
    {
        $time = $checkpoint->time();
        $index = $checkpoint->index();
        $completed = $checkpoint->completed();

        return $checkpoint->acquire($now) && $time == $checkpoint->time() && $index === $checkpoint->index() && $completed === $checkpoint->completed();
    }

    /**
     * @param array<string, true> $completed
     */
    private function heap(\DateTimeImmutable $time, \DateTimeImmutable $startTime, int $lastIndex, \DateTimeImmutable $now, ?TriggerHeap $previousHeap, array $completed): TriggerHeap
    {
        if (isset($this->triggerHeap) && $this->triggerHeap->time <= $time) {
            return $this->triggerHeap;
        }

        $heap = new TriggerHeap($time);

        $pending = [];
        while ($previousHeap && !$previousHeap->isEmpty() && $previousHeap->top()[0] == $time) {
            [, , $message] = $previousHeap->extract();
            if (!isset($completed[$message->getId()])) {
                $pending[$message->getId()] = true;
            }
        }

        // On startup, probe just before the checkpoint to recover unfinished runs.
        $probeTime = !$this->heapInitialized && $lastIndex >= 0 ? $time->setTimezone(new \DateTimeZone('UTC'))->modify('-1 microsecond')->setTimezone($time->getTimezone()) : $time;
        $rebuilt = $this->heapInitialized;
        $this->heapInitialized = true;
        $addedAt = [];

        foreach ($this->getSchedule()->getRecurringMessages() as $index => $recurringMessage) {
            $trigger = $recurringMessage->getTrigger();
            $id = $recurringMessage->getId();

            if ($trigger instanceof StatefulTriggerInterface) {
                $trigger->continue($startTime);
            }

            // a message added to a running schedule starts from the time it was added, its earlier runs were never due
            $added = $addedAt[$id] = $rebuilt ? (\array_key_exists($id, $this->addedAt) ? $this->addedAt[$id] : $now) : null;

            if (isset($pending[$id])) {
                $heap->insert([$time, $index, $recurringMessage]);
                continue;
            }

            if (!$nextTime = $trigger->getNextRunDate($added && $added > $probeTime ? $added : $probeTime)) {
                continue;
            }

            $heap->insert([$nextTime, $index, $recurringMessage]);
        }

        $this->addedAt = $addedAt;

        return $this->triggerHeap = $heap;
    }

    private function checkpoint(): Checkpoint
    {
        return $this->checkpoint ??= new Checkpoint('scheduler_checkpoint_'.$this->name, $this->getSchedule()->getLock(), $this->getSchedule()->getState());
    }
}
