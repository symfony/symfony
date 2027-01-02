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
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;

final class MessageGenerator implements MessageGeneratorInterface
{
    private ?Schedule $schedule = null;
    private TriggerHeap $triggerHeap;
    private bool $heapInitialized = false;
    /** @var array<string, \DateTimeImmutable|null> */
    private array $addedAt = [];
    /** @var array{\DateTimeImmutable, string, int|true}|null */
    private ?array $unsavedRun = null;
    private ?\DateTimeImmutable $waitUntil;

    public function __construct(
        private readonly ScheduleProviderInterface $scheduleProvider,
        private readonly string $name,
        private readonly ClockInterface $clock = new Clock(),
        private ?CheckpointInterface $checkpoint = null,
    ) {
        $this->waitUntil = \DateTimeImmutable::createFromTimestamp(0);
    }

    /**
     * @return \Generator<MessageContext, object>
     */
    public function getMessages(): \Generator
    {
        $checkpoint = $this->checkpoint();

        if ($restart = $this->schedule?->shouldRestart()) {
            $this->waitUntil = \DateTimeImmutable::createFromTimestamp(0);
        }

        if (!$this->waitUntil
            || $this->waitUntil > ($now = $this->clock->now())
            || !$checkpoint->acquire($now)
        ) {
            return;
        }

        $previousHeap = null;
        if ($restart) {
            $previousHeap = $this->triggerHeap ?? null;
            unset($this->triggerHeap);
            $this->schedule->setRestart(false);
        }

        $startTime = $checkpoint->from();
        // the checkpoint has the timezone of the last run, and triggers without one use the timezone of the date they get
        $lastTime = $checkpoint->time()->setTimezone($now->getTimezone());
        $lastIndex = $checkpoint->index();
        if (null === $done = $checkpoint->progress()) {
            // all runs that were due at the checkpoint are done, or an older version only saved the index of the last one
            $done = [];
            foreach ($this->getSchedule()->getRecurringMessages() as $index => $recurringMessage) {
                if ($index <= $lastIndex) {
                    $done[$recurringMessage->getId()] = true;
                }
            }
        }
        $heap = $this->heap($lastTime, $startTime, $lastIndex, $now, $previousHeap, $done);
        $lock = $this->getSchedule()->getLock();
        $lockTtl = $lock?->getRemainingLifetime();
        $failure = null;

        while (!$heap->isEmpty() && $heap->top()[0] <= $now) {
            /** @var \DateTimeImmutable $time */
            /** @var int $index */
            /** @var RecurringMessage $recurringMessage */
            [$time, $index, $recurringMessage] = $heap->extract();
            $id = $recurringMessage->getId();
            $trigger = $recurringMessage->getTrigger();
            $yield = true;

            if ($time < $lastTime) {
                // another worker did these runs, but it might have left some of the ones that are due at the checkpoint
                $time = 0 <= $lastIndex ? $this->justBefore($lastTime) : $lastTime;
                $yield = false;
            } elseif ($time > $lastTime) {
                $lastTime = $time;
                $done = [];
            } elseif (true === ($done[$id] ?? null)) {
                $yield = false;
            }

            if ($nextTime = $trigger->getNextRunDate($time)) {
                if ($nextTime <= $time) {
                    throw new LogicException(\sprintf('The "%s" trigger does not move the run date forward. Its "getNextRunDate()" method must return a date strictly after the given one.', $trigger));
                }

                if ($nextTime <= $now && $this->schedule->shouldProcessOnlyLastMissedRun()) {
                    $yield = false;
                }
            }

            if (!$yield) {
                if ($nextTime) {
                    $heap->insert([$nextTime, $index, $recurringMessage]);
                }
            } else {
                $context = new MessageContext($this->name, $id, $trigger, $time, $nextTime);
                $lockLost = false;
                // this worker might have done this run already, but it couldn't save it because another one had the lock
                $unsaved = $this->unsavedRun && $id === $this->unsavedRun[1] && $time == $this->unsavedRun[0] ? $this->unsavedRun[2] : 0;
                $sent = true === $unsaved ? 0 : max($unsaved, $done[$id] ?? 0);
                // a run that would start later than the maximum delay is skipped, the next one will come; a run that already started goes on
                // the clock is read again because the previous runs were handled in between, and the delay is added in UTC to be elapsed time when the clocks change
                $skip = !$sent && ($maxRunDelay = $this->schedule->getMaxRunDelay()) && $time->setTimezone(new \DateTimeZone('UTC'))->add($maxRunDelay) < $this->clock->now();
                $size = 0;
                $started = $failed = false;
                $retried = 0 === ($done[$id] ?? null);
                try {
                    // a skipped run sends nothing, and is saved in the checkpoint as a run that is done: it doesn't start after a restart either
                    $messages = $skip || true === $unsaved ? [] : $recurringMessage->getMessages($context);
                    // other providers might not return the same messages after a restart
                    if (!$skip && $recurringMessage->getProvider() instanceof StaticMessageProvider) {
                        $size = \count($messages);
                        $messages = \array_slice($messages, $sent);
                    }

                    foreach ($messages as $message) {
                        $started = true;
                        if ($lock && !$this->keepLock($lock, $lockTtl) && (!$checkpoint->acquire($now) || [$checkpoint->time(), $checkpoint->index()] >= [$time, $index])) {
                            $lockLost = true;
                            break;
                        }

                        ++$sent;
                        yield $context => $message;
                    }
                } catch (\Throwable $e) {
                    if ($started) {
                        throw $e;
                    }

                    // Let the other due tasks run before the exception stops the worker.
                    $failure ??= $e;
                    $failed = true;

                    // Rebuild from the checkpoint on the next poll instead of retrying in this loop.
                    unset($this->triggerHeap);
                } finally {
                    // only static providers tell which messages are left when the lock is lost between two of them
                    $resumable = !$failed && (!$lockLost || $size);

                    // when the lock expired during the run and another worker acquired it, that worker continues from the checkpoint
                    if (!$lockLost && $lock?->isExpired()) {
                        $lockLost = !$checkpoint->acquire($now) || [$checkpoint->time(), $checkpoint->index()] > [$time, $index];
                        if (!$lockLost && $checkpoint->time() == $time) {
                            $progress = $checkpoint->progress()[$id] ?? 0;
                            $lockLost = true === $progress || $progress > $sent;
                        }
                    }

                    // a run whose provider failed is tried only once more, so that a broken provider doesn't stop the worker again and again
                    $done[$id] = ($failed && !$retried) || $sent < $size ? $sent : true;
                    $isLast = ($heap->isEmpty() || $heap->top()[0] > $time) && !\in_array(0, $done, true);
                    // without this, workers would repeat a run that takes longer than the TTL of the lock in turns
                    $this->unsavedRun = $lockLost && $resumable ? [$time, $id, $done[$id]] : null;

                    if ($lockLost || $sent < $size) {
                        $heap->insert([$time, $index, $recurringMessage]);
                    } elseif ($nextTime) {
                        $heap->insert([$nextTime, $index, $recurringMessage]);
                    }

                    if (!$lockLost) {
                        // the index of the messages can change with the next deployment, so it doesn't tell which ones are left
                        $isLast && true === $done[$id] ? $checkpoint->save($time, \PHP_INT_MAX) : $checkpoint->save($time, $index, $done);
                    }
                }

                if ($lockLost) {
                    if ($failure) {
                        break;
                    }

                    return;
                }
            }
        }

        if ($failure) {
            throw $failure;
        }

        $this->waitUntil = $heap->isEmpty() ? null : $heap->top()[0];

        $checkpoint->release($now, $this->waitUntil);
    }

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= $this->scheduleProvider->getSchedule();
    }

    /**
     * @param array<string, int|true> $done
     */
    private function heap(\DateTimeImmutable $time, \DateTimeImmutable $startTime, int $lastIndex, \DateTimeImmutable $now, ?TriggerHeap $previousHeap, array $done): TriggerHeap
    {
        if (isset($this->triggerHeap) && $this->triggerHeap->time <= $time) {
            return $this->triggerHeap;
        }

        $heap = new TriggerHeap($time);

        $pending = [];
        while ($previousHeap && !$previousHeap->isEmpty() && $previousHeap->top()[0] == $time) {
            [, , $message] = $previousHeap->extract();
            if (true !== ($done[$message->getId()] ?? null)) {
                $pending[$message->getId()] = true;
            }
        }

        // On startup, after a provider failure or when another worker did the last runs, recover unfinished runs at the checkpoint.
        $behind = !$previousHeap || (!$previousHeap->isEmpty() && $previousHeap->top()[0] < $time);
        $probeTime = $behind && $lastIndex >= 0 ? $this->justBefore($time) : $time;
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

    /**
     * Extends the lock between two messages, so that its TTL only has to outlast the longest one instead of all those that are due.
     */
    private function keepLock(LockInterface $lock, ?float $ttl): bool
    {
        // don't call the store for each message when they are fast
        if ($ttl && !$lock->isExpired() && $lock->getRemainingLifetime() < $ttl - 1) {
            try {
                $lock->refresh($ttl);
            } catch (LockConflictedException) {
                return false;
            } catch (LockAcquiringException) {
                // the store failed, the lock is kept until it expires
            }
        }

        return !$lock->isExpired();
    }

    private function justBefore(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->modify('-1 microsecond')->setTimezone($time->getTimezone());
    }

    private function checkpoint(): Checkpoint
    {
        return $this->checkpoint ??= new Checkpoint('scheduler_checkpoint_'.$this->name, $this->getSchedule()->getLock(), $this->getSchedule()->getState());
    }
}
