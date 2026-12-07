<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\EventListener;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

/**
 * Records the outcome of the one-time tasks that workers handle.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OneTimeTaskListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly OneTimeTaskStoreInterface $store,
        private readonly ClockInterface $clock = new Clock(),
    ) {
    }

    public function onMessageHandled(WorkerMessageHandledEvent $event): void
    {
        if (!$stamp = $event->getEnvelope()->last(OneTimeTaskStamp::class)) {
            return;
        }

        // also when the task is recorded as failed: the message was retried from the failure transport;
        // a task that is done already stays as it is: the middleware skipped the handlers of a redelivered message
        $this->store->transition($stamp->id, OneTimeTaskState::Done, $this->clock->now(), [OneTimeTaskState::Dispatched, OneTimeTaskState::Failed]);
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        // a message that is retried keeps its task dispatched, until it is handled or given up
        if ($event->willRetry() || !$stamp = $event->getEnvelope()->last(OneTimeTaskStamp::class)) {
            return;
        }

        // a redelivered message that fails after the task was done must not undo it
        $this->store->transition($stamp->id, OneTimeTaskState::Failed, $this->clock->now(), [OneTimeTaskState::Dispatched, OneTimeTaskState::Failed], OneTimeTaskRunner::describeError($event->getThrowable()));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageHandledEvent::class => 'onMessageHandled',
            // after the listener that decides whether the message is retried
            WorkerMessageFailedEvent::class => ['onMessageFailed', -100],
        ];
    }
}
