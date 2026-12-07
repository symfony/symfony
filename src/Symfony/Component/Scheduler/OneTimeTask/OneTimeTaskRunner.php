<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\OneTimeTask;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\EnvelopeAwareExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

/**
 * Dispatches the one-time tasks that did not run in this environment yet.
 *
 * A task is claimed in the store before its message is dispatched, so that several processes running at the same time dispatch it only once.
 * The message is then handled as any other one: Messenger retries it when it fails, and its outcome is recorded when it is handled.
 * A task whose message cannot be dispatched did not run: it stays pending, and the next run dispatches it again.
 * A task that ran before something else failed, as a message it dispatched to be handled after it, is done: it does not run again.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OneTimeTaskRunner
{
    /**
     * @param array<string, object> $tasks The messages that run the tasks, keyed by task id
     */
    public function __construct(
        private readonly array $tasks,
        private readonly OneTimeTaskStoreInterface $store,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * @return array<string, object> The messages that run the tasks, keyed and ordered by task id
     */
    public function getTasks(): array
    {
        $tasks = $this->tasks;
        ksort($tasks, \SORT_STRING);

        return $tasks;
    }

    /**
     * Dispatches the tasks that have no record, in the order of their ids.
     *
     * @param string[]                       $ids    The tasks to consider, all of them when empty
     * @param bool                           $force  Whether to also dispatch the given tasks that have a record, whatever their state
     * @param array<string, \Throwable>|null $errors Why the tasks that have no record in the returned ones stay pending,
     *                                               and what failed after the other ones ran, keyed by task id
     *
     * @param-out array<string, \Throwable> $errors
     *
     * @return array<string, OneTimeTaskRecord> The records of the dispatched tasks, keyed by task id
     */
    public function run(array $ids = [], bool $force = false, ?array &$errors = null): array
    {
        if ($force && !$ids) {
            throw new InvalidArgumentException('Tasks can only be forced to run again one by one: pass their ids.');
        }

        $records = $errors = [];

        foreach ($this->select($ids) as $id => $message) {
            // PHP turns the numeric keys of an array into integers
            $id = (string) $id;
            $now = $this->clock->now();
            $previous = null;

            if (!$this->store->create($id, OneTimeTaskState::Dispatched, $now)) {
                if (!$force) {
                    continue;
                }

                $previous = $this->store->get($id);
                $this->store->transition($id, OneTimeTaskState::Dispatched, $now);
            }

            try {
                $envelope = $this->bus->dispatch(Envelope::wrap($message, [new OneTimeTaskStamp($id)]));
            } catch (HandlerFailedException $e) {
                // the task ran and failed; the other tasks do not depend on this one: they still run
                $envelope = null;
                $this->store->transition($id, OneTimeTaskState::Failed, $this->clock->now(), [OneTimeTaskState::Dispatched], self::describeError($e));
            } catch (\Throwable $e) {
                $errors[$id] = $e;
                $envelope = $e instanceof EnvelopeAwareExceptionInterface ? $e->getEnvelope() : null;

                // unless the task ran before something else failed, as a message it dispatched to be handled after it,
                // it did not run, as when its transport is down: it gets back the record it had before, if any
                if (!$envelope?->last(HandledStamp::class)) {
                    if ($previous) {
                        $this->store->transition($id, $previous->state, $previous->updatedAt, [OneTimeTaskState::Dispatched], $previous->error);
                    } else {
                        $this->store->forget($id, [OneTimeTaskState::Dispatched]);
                    }

                    continue;
                }
            }

            // the message was handled before the bus returned, as when no transport is configured for it:
            // no worker will report the outcome
            if ($envelope?->last(HandledStamp::class)) {
                $this->store->transition($id, OneTimeTaskState::Done, $this->clock->now(), [OneTimeTaskState::Dispatched]);
            }

            if ($record = $this->store->get($id)) {
                $records[$id] = $record;
            }
        }

        return $records;
    }

    /**
     * Records the tasks that have no record as skipped, without running them.
     *
     * @param string[] $ids The tasks to consider, all of them when empty
     *
     * @return array<string, OneTimeTaskRecord> The records of the skipped tasks, keyed by task id
     */
    public function skip(array $ids = []): array
    {
        $records = [];

        foreach ($this->select($ids) as $id => $message) {
            $id = (string) $id;
            $now = $this->clock->now();

            if ($this->store->create($id, OneTimeTaskState::Skipped, $now)) {
                $records[$id] = new OneTimeTaskRecord($id, OneTimeTaskState::Skipped, $now, $now);
            }
        }

        return $records;
    }

    /**
     * @internal
     */
    public static function describeError(\Throwable $error): string
    {
        while ($error instanceof WrappedExceptionsInterface && $previous = $error->getPrevious()) {
            $error = $previous;
        }

        return $error::class.': '.$error->getMessage();
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, object>
     */
    private function select(array $ids): array
    {
        $tasks = $this->getTasks();

        if (!$ids) {
            return $tasks;
        }

        if ($unknown = array_diff($ids, array_map(strval(...), array_keys($tasks)))) {
            throw new InvalidArgumentException(\sprintf('Unknown one-time task "%s"%s.', reset($unknown), $tasks ? \sprintf(': the declared tasks are "%s"', implode('", "', array_keys($tasks))) : ': no task is declared'));
        }

        return array_intersect_key($tasks, array_flip($ids));
    }
}
