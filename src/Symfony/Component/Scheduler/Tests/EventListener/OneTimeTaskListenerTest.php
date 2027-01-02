<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Scheduler\EventListener\OneTimeTaskListener;
use Symfony\Component\Scheduler\Messenger\OneTimeTaskStamp;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\InMemoryStore;

class OneTimeTaskListenerTest extends TestCase
{
    private InMemoryStore $store;
    private MockClock $clock;
    private OneTimeTaskListener $listener;

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
        $this->clock = new MockClock('2026-12-06 03:12:44');
        $this->listener = new OneTimeTaskListener($this->store, $this->clock);

        $this->store->create('2026-12-a', OneTimeTaskState::Dispatched, new \DateTimeImmutable('2026-12-06 03:00:00'));
    }

    public function testAHandledTaskIsDone()
    {
        $this->listener->onMessageHandled(new WorkerMessageHandledEvent($this->createEnvelope(), 'async'));

        $record = $this->store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Done, $record->state);
        $this->assertSame($this->clock->now()->getTimestamp(), $record->updatedAt->getTimestamp());
    }

    public function testAFailedTaskThatIsHandledLaterIsDone()
    {
        $this->store->transition('2026-12-a', OneTimeTaskState::Failed, $this->clock->now(), [], 'RuntimeException: The index is not reachable.');

        $this->listener->onMessageHandled(new WorkerMessageHandledEvent($this->createEnvelope(), 'failed'));

        $record = $this->store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Done, $record->state);
        $this->assertNull($record->error);
    }

    public function testATaskThatIsDoneAlreadyStaysAsItIs()
    {
        $doneAt = new \DateTimeImmutable('2026-12-06 03:05:00');
        $this->store->transition('2026-12-a', OneTimeTaskState::Done, $doneAt);

        $this->listener->onMessageHandled(new WorkerMessageHandledEvent($this->createEnvelope(), 'async'));

        $record = $this->store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Done, $record->state);
        $this->assertSame($doneAt->getTimestamp(), $record->updatedAt->getTimestamp());
    }

    public function testATaskThatIsRetriedStaysDispatched()
    {
        $event = new WorkerMessageFailedEvent($this->createEnvelope(), 'async', new \RuntimeException('The index is not reachable.'));
        $event->setForRetry();

        $this->listener->onMessageFailed($event);

        $this->assertSame(OneTimeTaskState::Dispatched, $this->store->get('2026-12-a')->state);
    }

    public function testATaskThatIsNotRetriedAnymoreIsFailed()
    {
        $envelope = $this->createEnvelope();

        $this->listener->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [new \RuntimeException('The index is not reachable.')])));

        $record = $this->store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Failed, $record->state);
        $this->assertSame('RuntimeException: The index is not reachable.', $record->error);
        $this->assertSame($this->clock->now()->getTimestamp(), $record->updatedAt->getTimestamp());
    }

    public function testATaskThatIsDoneIsNotFailedByARedeliveredMessage()
    {
        $this->store->transition('2026-12-a', OneTimeTaskState::Done, $this->clock->now());

        $this->listener->onMessageFailed(new WorkerMessageFailedEvent($this->createEnvelope(), 'async', new \RuntimeException('The index is not reachable.')));

        $record = $this->store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Done, $record->state);
        $this->assertNull($record->error);
    }

    public function testOtherMessagesAreIgnored()
    {
        $envelope = new Envelope(new ServiceCallMessage('service'));

        $this->listener->onMessageHandled(new WorkerMessageHandledEvent($envelope, 'async'));
        $this->listener->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('The index is not reachable.')));

        $this->assertSame(OneTimeTaskState::Dispatched, $this->store->get('2026-12-a')->state);
    }

    public function testTheFailureIsRecordedOnceTheRetryIsDecided()
    {
        $events = OneTimeTaskListener::getSubscribedEvents();

        $this->assertSame('onMessageHandled', $events[WorkerMessageHandledEvent::class]);
        $this->assertSame(['onMessageFailed', -100], $events[WorkerMessageFailedEvent::class]);
    }

    private function createEnvelope(): Envelope
    {
        return new Envelope(new ServiceCallMessage('service'), [new OneTimeTaskStamp('2026-12-a')]);
    }
}
