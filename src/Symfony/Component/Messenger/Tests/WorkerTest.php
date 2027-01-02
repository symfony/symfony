<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Sync\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DependencyInjection\ServicesResetter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Cooldown\CooldownStatus;
use Symfony\Component\Messenger\Cooldown\CooldownStrategyInterface;
use Symfony\Component\Messenger\Cooldown\MultiplierCooldownStrategy;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRateLimitedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Event\WorkerTransportCoolingDownEvent;
use Symfony\Component\Messenger\EventListener\ResetMemoryUsageListener;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnFailureLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnIdleListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Execution\DeferredBatchMessageQueue;
use Symfony\Component\Messenger\Execution\Message\DeferredEnvelopeMessage;
use Symfony\Component\Messenger\Execution\Message\HandledEnvelopeMessage;
use Symfony\Component\Messenger\Execution\MessageExecutionStrategyInterface;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentForRetryStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Tests\Fixtures\App\ConnectionStamp;
use Symfony\Component\Messenger\Tests\Fixtures\App\ConnectStamp;
use Symfony\Component\Messenger\Tests\Fixtures\App\FailingResetStamp;
use Symfony\Component\Messenger\Tests\Fixtures\App\HandledByBusStamp;
use Symfony\Component\Messenger\Tests\Fixtures\App\SeenByWorkerStamp;
use Symfony\Component\Messenger\Tests\Fixtures\ChildDummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Messenger\Tests\Fixtures\DummyReceiver;
use Symfony\Component\Messenger\Tests\Fixtures\ResettableDummyReceiver;
use Symfony\Component\Messenger\Tests\Fixtures\ThirdMessage;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\BatchAcknowledgingReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\BatchKeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ConnectionKeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\RateLimiter\Policy\TokenBucketLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[Group('time-sensitive')]
class WorkerTest extends TestCase
{
    private string $console = __DIR__.'/Fixtures/App/bin/console';

    public function testWorkerDispatchTheReceivedMessage()
    {
        $apiMessage = new DummyMessage('API');
        $ipaMessage = new DummyMessage('IPA');

        $receiver = new DummyReceiver([
            [new Envelope($apiMessage), new Envelope($ipaMessage)],
        ]);

        $bus = $this->createMock(MessageBusInterface::class);
        $envelopes = [];

        $bus->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function ($envelope) use (&$envelopes) {
                return $envelopes[] = $envelope;
            });

        $dispatcher = new class implements EventDispatcherInterface {
            private StopWorkerOnMessageLimitListener $listener;

            public function __construct()
            {
                $this->listener = new StopWorkerOnMessageLimitListener(2);
            }

            public function dispatch(object $event): object
            {
                if ($event instanceof WorkerRunningEvent) {
                    $this->listener->onWorkerRunning($event);
                }

                return $event;
            }
        };

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame($apiMessage, $envelopes[0]->getMessage());
        $this->assertSame($ipaMessage, $envelopes[1]->getMessage());
        $this->assertCount(1, $envelopes[0]->all(ReceivedStamp::class));
        $this->assertCount(1, $envelopes[0]->all(ConsumedByWorkerStamp::class));
        $this->assertSame('transport', $envelopes[0]->last(ReceivedStamp::class)->getTransportName());

        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    public function testBusNameOptionOverridesTheStampedBusName()
    {
        $envelope = new Envelope(new DummyMessage('Hello'), [new BusNameStamp('origin.bus')]);
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(
                static fn (Envelope $e) => 1 === \count($e->all(BusNameStamp::class))
                    && 'forced.bus' === $e->last(BusNameStamp::class)->getBusName()
            ))
            ->willReturnArgument(0);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run(['bus_name' => 'forced.bus']);
    }

    public function testFuturesAreAcknowledgedOnTheirOriginatingTransport()
    {
        $receiverWithoutMessages = new DummyReceiver([
            [],
            [],
        ]);
        $receiverWithFuture = new DummyReceiver([
            [
                new Envelope(new DummyMessage('API')),
            ],
            [],
        ]);

        $bus = new MessageBus();

        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof WorkerRunningEvent && $event->isWorkerIdle()) {
                    $event->getWorker()->stop();
                }

                return $event;
            }
        };

        $worker = new Worker([
            'secondary' => $receiverWithoutMessages,
            'primary' => $receiverWithFuture,
        ], $bus, $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy = new ParallelExecutionStrategy($this->console));
        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(0, $receiverWithoutMessages->getAcknowledgeCount());
        $this->assertSame(1, $receiverWithFuture->getAcknowledgeCount());
    }

    public function testParallelExecutionPreservesWorkerStamps()
    {
        $apiMessage = new DummyMessage('API');
        $ipaMessage = new DummyMessage('IPA');

        $receiver = new DummyReceiver([
            [new Envelope($apiMessage), new Envelope($ipaMessage)],
        ]);

        $dispatcher = new class implements EventDispatcherInterface {
            private StopWorkerOnMessageLimitListener $listener;
            public array $handledEnvelopes = [];

            public function __construct()
            {
                $this->listener = new StopWorkerOnMessageLimitListener(2);
            }

            public function dispatch(object $event): object
            {
                if ($event instanceof WorkerMessageHandledEvent) {
                    $this->handledEnvelopes[] = $event->getEnvelope();
                }

                if ($event instanceof WorkerRunningEvent) {
                    $this->listener->onWorkerRunning($event);
                }

                return $event;
            }
        };

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $envelope = $dispatcher->handledEnvelopes[0];
        $envelopeOther = $dispatcher->handledEnvelopes[1];

        $this->assertSame($apiMessage->getMessage(), $envelope->getMessage()->getMessage());
        $this->assertSame($ipaMessage->getMessage(), $envelopeOther->getMessage()->getMessage());
        $this->assertCount(1, $envelope->all(ReceivedStamp::class));
        $this->assertCount(1, $envelope->all(ConsumedByWorkerStamp::class));
        $this->assertSame('transport', $envelope->last(ReceivedStamp::class)->getTransportName());
    }

    public function testParallelExecutionUsesExplicitBusName()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'))],
        ]);

        $dispatcher = new class implements EventDispatcherInterface {
            private StopWorkerOnMessageLimitListener $listener;

            public function __construct()
            {
                $this->listener = new StopWorkerOnMessageLimitListener(1);
            }

            public function dispatch(object $event): object
            {
                if ($event instanceof WorkerRunningEvent) {
                    $this->listener->onWorkerRunning($event);
                }

                return $event;
            }
        };

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run([
            'bus_name' => 'other.bus',
        ]);
        $messageExecutionStrategy->shutdown();

        $this->assertSame('other.bus', $receiver->getAcknowledgedEnvelopes()[0]->last(HandledByBusStamp::class)?->getBusName());
    }

    public function testParallelExecutionFlushesBatchOnMessageLimit()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getAcknowledgedEnvelopes()[0]->last(HandledStamp::class)?->getResult());
    }

    public function testParallelExecutionAcknowledgesOnceAMessageThatSeveralBatchHandlersHandle()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new ChildDummyMessage('API'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertCount(2, $receiver->getAcknowledgedEnvelopes()[0]->all(HandledStamp::class));
    }

    public function testParallelExecutionFlushesBatchWhenChildMemoryLimitIsReached()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'))],
            [],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console, memoryLimit: 1);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getAcknowledgedEnvelopes()[0]->last(HandledStamp::class)?->getResult());
    }

    public function testParallelExecutionSendsTheNextMessageToAnotherChildOnceTheMemoryLimitIsReached()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console, 1, 1, 1);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(0, $receiver->getRejectCount());
        $this->assertSame([1, 1], \array_map(static fn (Envelope $envelope) => $envelope->last(HandledStamp::class)?->getResult(), $receiver->getAcknowledgedEnvelopes()));
    }

    public function testParallelExecutionSendsTheNextMessageToAnotherChildOnceTheResetOfServicesFails()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'), [new FailingResetStamp()])],
            [new Envelope(new DummyMessage('Bob'))],
            [],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(0, $receiver->getRejectCount());
        $this->assertSame([1, 1], \array_map(static fn (Envelope $envelope) => $envelope->last(HandledStamp::class)?->getResult(), $receiver->getAcknowledgedEnvelopes()));
    }

    public function testParallelExecutionFailsTheMessagesOfAChildWhoseTaskFailed()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $failure = null;
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failure) {
            $failure = $event->getThrowable();
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('A parallel worker failed: {error}');

        $messageExecutionStrategy = new ParallelExecutionStrategy(__DIR__.'/Fixtures/App/bin/missing', 1, 1, null, $logger);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertSame('The parallel worker stopped before returning a result.', $failure?->getMessage());
        $this->assertStringContainsString('Unable to bootstrap the Messenger worker', $failure->getPrevious()?->getMessage());
    }

    public function testParallelExecutionBatchesMessagesOnTheSameTask()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [],
        ]);

        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                static $calls = 0;

                if ($event instanceof WorkerRunningEvent && 3 <= ++$calls) {
                    $event->getWorker()->stop();
                }

                return $event;
            }
        };

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame([2, 2], \array_map(static fn (Envelope $envelope) => $envelope->last(HandledStamp::class)?->getResult(), $receiver->getAcknowledgedEnvelopes()));
    }

    public function testParallelExecutionRemembersBatchingKeysAfterThePreviousBatchWasFlushed()
    {
        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);

        $firstReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('first'))],
        ]);

        $firstDispatcher = new EventDispatcher();
        $firstDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $firstWorker = new Worker(['transport' => $firstReceiver], new MessageBus(), $firstDispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $firstWorker->run();

        $this->assertSame(1, $firstReceiver->getAcknowledgedEnvelopes()[0]->last(HandledStamp::class)?->getResult());

        $secondReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))],
            [],
        ]);

        $secondDispatcher = new EventDispatcher();
        $secondDispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($secondReceiver) {
            if ($event->isWorkerIdle() && 0 < $secondReceiver->getAcknowledgeCount()) {
                $event->getWorker()->stop();
            }
        });

        $secondWorker = new Worker(['transport' => $secondReceiver], new MessageBus(), $secondDispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $secondWorker->run();
        $messageExecutionStrategy->shutdown();

        $handledBatches = [];

        foreach ($secondReceiver->getAcknowledgedEnvelopes() as $envelope) {
            $handledBatches[$envelope->getMessage()->getMessage()] = $envelope->last(HandledStamp::class)?->getResult();
        }

        $this->assertSame(['second' => 2, 'third' => 2], $handledBatches);
    }

    public function testWorkerFetchesAgainWhenTheBufferedEnvelopesAreDrained()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))],
            [new Envelope(new DummyMessage('third')), new Envelope(new DummyMessage('fourth'))],
            [],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), new PausingExecutionStrategy());
        $worker->run(['fetch_size' => 2]);

        $this->assertSame(4, $receiver->getAcknowledgeCount());
    }

    public function testDrainedBufferedEnvelopesDoNotDelayHigherPriorityReceivers()
    {
        $highPriorityReceiver = new DummyReceiver([
            [],
            [new Envelope(new DummyMessage('high'))],
        ]);
        $lowPriorityReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('low1')), new Envelope(new DummyMessage('low2'))],
            [new Envelope(new DummyMessage('low3')), new Envelope(new DummyMessage('low4'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());

        $strategy = new PausingExecutionStrategy();
        $worker = new Worker(['high' => $highPriorityReceiver, 'low' => $lowPriorityReceiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $strategy);
        $worker->run(['fetch_size' => 2]);

        $this->assertSame(['low1', 'low2', 'high', 'low3', 'low4'], $strategy->executed);
    }

    public function testStopWhenEmptyHandlesTheMessagesDispatchedByPendingBatches()
    {
        $receiver = new AppendableReceiver([new Envelope(new DummyMessage('first'))]);
        $handler = new FollowUpBatchHandler($receiver);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [new HandlerDescriptor($handler)]]))]);

        $worker = new Worker(['transport' => $receiver], $bus, null, null, null, new MockClock());
        $worker->run(['stop_when_empty' => true, 'time_limit' => 10]);

        $this->assertSame(['first', 'follow-up'], $receiver->acked);
        $this->assertSame([], $receiver->queue);
    }

    public function testStopWhenEmptyHandlesTheMessagesDispatchedByTheMessagesInFlight()
    {
        $receiver = new AppendableReceiver([new Envelope(new DummyMessage('first'))]);
        $strategy = new DeferringExecutionStrategy(static function (Envelope $envelope) use ($receiver) {
            if ('first' === $envelope->getMessage()->getMessage()) {
                $receiver->queue[] = new Envelope(new DummyMessage('follow-up'));
            }
        });

        $worker = new Worker(['transport' => $receiver], new MessageBus(), null, null, null, new MockClock(), $strategy);
        $worker->run(['stop_when_empty' => true, 'time_limit' => 10]);

        $this->assertSame(['first', 'follow-up'], $receiver->acked);
        $this->assertSame([], $receiver->queue);
    }

    #[DataProvider('provideIdleWaits')]
    public function testIdleWorkerWaitsForTheMessagesInFlightInsteadOfSleeping(float $waited, bool $handled, float $expectedElapsed)
    {
        $clock = new MockClock();
        $strategy = new class($clock, $waited, $handled) implements MessageExecutionStrategyInterface {
            public array $timeouts = [];

            public function __construct(
                private MockClock $clock,
                private float $waited,
                private bool $handled,
            ) {
            }

            public function execute(Envelope $envelope, string $transportName, callable $onHandled): void
            {
            }

            public function shouldPauseConsumption(): bool
            {
                return false;
            }

            public function wait(callable $onHandled, ?float $timeout = null): bool
            {
                $this->timeouts[] = $timeout;
                $this->clock->sleep($this->waited);

                return $this->handled;
            }

            public function flush(callable $onHandled, bool|float $force = false): bool
            {
                return false;
            }

            public function shutdown(): void
            {
            }
        };

        $idleEvents = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$idleEvents) {
            if ($event->isWorkerIdle() && 2 <= ++$idleEvents) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker(['transport' => new DummyReceiver([])], new MessageBus(), $dispatcher, clock: $clock, messageExecutionStrategy: $strategy);
        $now = $clock->now();
        $start = $now->getTimestamp() + $now->getMicrosecond() / 1e6;
        $worker->run(['sleep' => 1000000]);
        $now = $clock->now();

        $this->assertSame([1.0], $strategy->timeouts);
        $this->assertEqualsWithDelta($expectedElapsed, $now->getTimestamp() + $now->getMicrosecond() / 1e6 - $start, 0.001);
    }

    public static function provideIdleWaits(): iterable
    {
        yield 'a message was handled' => [0.0, true, 0.0];
        yield 'nothing was handled before the timeout' => [1.0, false, 1.0];
        yield 'nothing was in flight' => [0.0, false, 1.0];
    }

    public function testParallelExecutionFailureKeepsDebugInfoWithoutLeakingControlStamp()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('fail'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $failedEvent = null;
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failedEvent) {
            $failedEvent = $event;
        });

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertInstanceOf(WorkerMessageFailedEvent::class, $failedEvent);
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertNull($failedEvent->getEnvelope()->last(NoAutoAckStamp::class));

        $throwable = $failedEvent->getThrowable();
        $this->assertInstanceOf(HandlerFailedException::class, $throwable);
        $this->assertNull($throwable->getEnvelope()?->last(NoAutoAckStamp::class));
        $this->assertSame([], $throwable->getEnvelope()->all(HandledStamp::class));
        $this->assertSame(['Parallel handler failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($throwable->getWrappedExceptions())));
    }

    public function testParallelExecutionSendsNonSendableStampsAndAcknowledgesWithTheParentInstances()
    {
        $stamp = new ConnectionStamp('42');
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'), [$stamp])],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $envelope = $receiver->getAcknowledgedEnvelopes()[0];
        $this->assertContains(ConnectionStamp::class, $envelope->last(SeenByWorkerStamp::class)?->stampClasses ?? []);
        $this->assertSame($stamp, $envelope->last(ConnectionStamp::class));
    }

    public function testParallelExecutionDropsTheNonSendableStampsThatTheChildAdded()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new ThirdMessage(), [new ConnectStamp()])],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertNull($receiver->getAcknowledgedEnvelopes()[0]->last(ConnectionStamp::class));
    }

    #[DataProvider('provideTrustStamps')]
    public function testParallelExecutionTellsTheWorkerWhetherTheEnvelopeIsTrusted(TrustStamp $trustStamp, bool $trusted)
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'), [$trustStamp])],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);

        $worker->run();
        $messageExecutionStrategy->shutdown();

        $envelope = $receiver->getAcknowledgedEnvelopes()[0];
        $this->assertSame($trusted, $envelope->last(SeenByWorkerStamp::class)?->trusted);
        $this->assertSame($trustStamp, $envelope->last(TrustStamp::class));
    }

    public static function provideTrustStamps(): iterable
    {
        yield 'trusted' => [TrustStamp::trusted(), true];
        yield 'untrusted' => [TrustStamp::untrusted(), false];
    }

    #[DataProvider('provideEnvelopesThatCannotBeSerialized')]
    public function testParallelExecutionStopsOnAnEnvelopeThatCannotBeSerialized(Envelope $envelope, string $expectedMessage)
    {
        $receiver = new DummyReceiver([[$envelope]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $messageExecutionStrategy = new ParallelExecutionStrategy($this->console);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock(), messageExecutionStrategy: $messageExecutionStrategy);
        $failure = null;

        try {
            $worker->run();
        } catch (LogicException $failure) {
        } finally {
            $messageExecutionStrategy->shutdown();
        }

        $this->assertInstanceOf(LogicException::class, $failure);
        $this->assertSame($expectedMessage, $failure->getMessage());
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public static function provideEnvelopesThatCannotBeSerialized(): iterable
    {
        yield 'stamp' => [
            new Envelope(new DummyMessage('live'), [new ConnectionStamp(static fn () => null)]),
            'Cannot send message "'.DummyMessage::class.'" to a parallel worker: its "'.ConnectionStamp::class.'" stamp cannot be serialized. Make the stamp serializable, for example by implementing "__serialize()", or consume its transport without the "--concurrency" option.',
        ];
        yield 'message' => [
            new Envelope(new \ArrayObject([static fn () => null])),
            'Cannot send message "ArrayObject" to a parallel worker: it cannot be serialized.',
        ];
    }

    public function testHandlingErrorCausesReject()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hello'), [new SentStamp('Some\Sender', 'transport1')])],
        ]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \InvalidArgumentException('Why not'));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport1' => $receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertSame(0, $receiver->getAcknowledgeCount());
    }

    public function testRetriedMessageIsAcknowledged()
    {
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hello'))]]);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Retry me.'));
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->willReturnArgument(0);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $sender]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy()])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public function testRedeliveredMessageIsRejectedBeforeBeingRetried()
    {
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hello'))]]);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new RejectRedeliveredMessageException('Redelivered.'));
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->willReturnArgument(0);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $sender]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy()])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
    }

    public function testFailedRetrySendDoesNotAcknowledgeMessage()
    {
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hello'))]]);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Retry me.'));
        $sender = $this->createStub(SenderInterface::class);
        $sender->method('send')->willThrowException(new \LogicException('Send failed.'));
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $sender]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy()])));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Send failed.');

        try {
            $worker->run();
        } finally {
            $this->assertSame(0, $receiver->getAcknowledgeCount());
            $this->assertSame(0, $receiver->getRejectCount());
        }
    }

    public function testWorkerResetsConnectionIfReceiverIsResettable()
    {
        $resettableReceiver = new ResettableDummyReceiver([]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ResetServicesListener(new ServicesResetter(new \ArrayIterator([$resettableReceiver]), ['reset'])));

        $worker = new Worker([$resettableReceiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->stop();
        $worker->run();
        $this->assertTrue($resettableReceiver->hasBeenReset());
    }

    public function testWorkerResetsTransportsIfResetServicesListenerIsCalled()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $resettableReceiver = new ResettableDummyReceiver([[$envelope]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ResetServicesListener(new ServicesResetter(new \ArrayIterator([$resettableReceiver]), ['reset'])));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $worker = new Worker([$resettableReceiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run();
        $this->assertTrue($resettableReceiver->hasBeenReset());
    }

    public function testWorkerDoesNotResetTransportsIfResetServicesListenerIsNotCalled()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $resettableReceiver = new ResettableDummyReceiver([[$envelope]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $worker = new Worker([$resettableReceiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run();
        $this->assertFalse($resettableReceiver->hasBeenReset());
    }

    public function testWorkerDoesNotSendNullMessagesToTheBus()
    {
        $receiver = new DummyReceiver([
            null,
        ]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();
    }

    public function testWorkerDispatchesEventsOnSuccess()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturn($envelope);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);

        $series = [
            $this->isInstanceOf(WorkerStartedEvent::class),
            $this->isInstanceOf(WorkerMessageReceivedEvent::class),
            $this->isInstanceOf(WorkerMessageHandledEvent::class),
            $this->isInstanceOf(WorkerRunningEvent::class),
            $this->isInstanceOf(WorkerStoppedEvent::class),
        ];

        $eventDispatcher->expects($this->exactly(5))
            ->method('dispatch')
            ->willReturnCallback(static function ($event) use (&$series) {
                array_shift($series)->evaluate($event);

                if ($event instanceof WorkerRunningEvent) {
                    $event->getWorker()->stop();
                }

                return $event;
            });

        $worker = new Worker([$receiver], $bus, $eventDispatcher, clock: new MockClock());
        $worker->run();
    }

    public function testWorkerWithoutDispatcher()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = $this->createMock(MessageBusInterface::class);
        $worker = new Worker([$receiver], $bus, clock: new MockClock());

        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function () use ($worker, $envelope) {
                $worker->stop();

                return $envelope;
            });

        $worker->run();
    }

    public function testWorkerDispatchesEventsOnError()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = $this->createStub(MessageBusInterface::class);
        $exception = new \InvalidArgumentException('Oh no!');
        $bus->method('dispatch')->willThrowException($exception);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);

        $series = [
            $this->isInstanceOf(WorkerStartedEvent::class),
            $this->isInstanceOf(WorkerMessageReceivedEvent::class),
            $this->isInstanceOf(WorkerMessageFailedEvent::class),
            $this->isInstanceOf(WorkerRunningEvent::class),
            $this->isInstanceOf(WorkerStoppedEvent::class),
        ];

        $eventDispatcher->expects($this->exactly(5))
            ->method('dispatch')
            ->willReturnCallback(static function ($event) use (&$series) {
                array_shift($series)->evaluate($event);

                if ($event instanceof WorkerRunningEvent) {
                    $event->getWorker()->stop();
                }

                return $event;
            });

        $worker = new Worker([$receiver], $bus, $eventDispatcher, clock: new MockClock());
        $worker->run();
    }

    public function testWorkerContainsMetadata()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $receiver = new DummyQueueReceiver([[$envelope]]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturn($envelope);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $worker = new Worker(['dummyReceiver' => $receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run(['queues' => ['queue1', 'queue2']]);

        $workerMetadata = $worker->getMetadata();

        $this->assertSame(['queue1', 'queue2'], $workerMetadata->getQueueNames());
        $this->assertSame(['dummyReceiver'], $workerMetadata->getTransportNames());
    }

    public function testTimeoutIsConfigurable()
    {
        $apiMessage = new DummyMessage('API');
        $receiver = new DummyReceiver([
            [new Envelope($apiMessage), new Envelope($apiMessage)],
            [], // will cause a wait
            [], // will cause a wait
            [new Envelope($apiMessage)],
            [new Envelope($apiMessage)],
            [], // will cause a wait
            [new Envelope($apiMessage)],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(5));

        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, clock: $clock);
        $worker->run(['sleep' => 1000000]);
        $this->assertEquals(new \DateTimeImmutable('2023-03-19 14:00:03+00:00'), $clock->now());
    }

    public function testWorkerDoesNotSleepWhenStoppedDuringIdleRunningEvent()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $receiver = new DummyReceiver([[]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, clock: $clock);
        $worker->run(['sleep' => 1000000]);

        $this->assertEquals(new \DateTimeImmutable('2023-03-19 14:00:00+00:00'), $clock->now());
    }

    public function testWorkerCapsIdleSleepToRemainingTimeLimitAfterMessageConsumption()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'))],
            [],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock) {
            if (!$event->isWorkerIdle()) {
                $clock->sleep(50);
            }
        });

        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, clock: $clock);
        $worker->run(['sleep' => 20000000, 'time_limit' => 60]);

        $this->assertEquals(new \DateTimeImmutable('2023-03-19 14:01:00+00:00'), $clock->now());
    }

    public function testTimeLimitStopsTheWorkerBetweenMessagesFromOneReceiver()
    {
        $clock = new MockClock();
        $receiver = new DummyReceiver([[
            new Envelope(new DummyMessage('first')),
            new Envelope(new DummyMessage('second')),
        ]]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function () use ($clock) {
            $clock->sleep(1);
        });

        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, null, null, $clock);
        $worker->run(['time_limit' => 1]);

        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testWorkerLogsWhenStoppedDueToTimeLimit()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $receiver = new DummyReceiver([[]]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('info')
            ->willReturnCallback(function (string $message, array $context = []) use (&$timeLimitLogged) {
                if ('Worker stopped due to time limit of {timeLimit}s exceeded' === $message) {
                    $this->assertSame(['timeLimit' => 60], $context);
                    $timeLimitLogged = true;
                }
            });

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock) {
            if ($event->isWorkerIdle()) {
                $clock->sleep(70);
            }
        });

        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, $logger, clock: $clock);
        $worker->run(['sleep' => 1000000, 'time_limit' => 60]);

        $this->assertTrue($timeLimitLogged ?? false);
    }

    public function testWorkerClosesCloseableReceiversAfterItStopped()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $closeableReceiver = new DummyCloseableReceiver([[]]);
        $receiver = new DummyReceiver([[]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock) {
            if ($event->isWorkerIdle()) {
                $clock->sleep(70);
            }
        });
        $dispatcher->addListener(WorkerStoppedEvent::class, static function () use ($closeableReceiver, &$closeCountWhenStopped) {
            $closeCountWhenStopped = $closeableReceiver->closeCount;
        });

        $worker = new Worker(['closeable' => $closeableReceiver, 'other' => $receiver], new MessageBus(), $dispatcher, null, null, $clock);
        $worker->run(['sleep' => 1000000, 'time_limit' => 60]);

        $this->assertSame(0, $closeCountWhenStopped, 'Listeners of WorkerStoppedEvent can still use the receivers.');
        $this->assertSame(1, $closeableReceiver->closeCount);
    }

    public function testWorkerClosesCloseableReceiversWhenItFails()
    {
        $closeableReceiver = new DummyCloseableReceiver([[]]);
        $failingReceiver = $this->createStub(ReceiverInterface::class);
        $failingReceiver->method('get')->willThrowException(new TransportException('Connection refused.'));

        $worker = new Worker(['closeable' => $closeableReceiver, 'failing' => $failingReceiver], new MessageBus(), null, null, null, new MockClock());
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection refused.');

        try {
            $worker->run();
        } finally {
            $this->assertSame(1, $closeableReceiver->closeCount);
        }
    }

    public function testFailingToCloseAReceiverIsLoggedAndDoesNotPreventClosingTheOthers()
    {
        $failingReceiver = new DummyCloseableReceiver([[new Envelope(new DummyMessage('Hey'))]], new TransportException('Connection lost.'));
        $receiver = new DummyCloseableReceiver([[]]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Closing the transport "{transport}" failed: {error}', $this->callback(static fn (array $context) => 'failing' === $context['transport'] && 'Connection lost.' === $context['error']));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['failing' => $failingReceiver, 'other' => $receiver], new MessageBus(), $dispatcher, $logger, null, new MockClock());
        $worker->run();

        $this->assertSame(1, $failingReceiver->closeCount);
        $this->assertSame(1, $receiver->closeCount);
    }

    #[DataProvider('provideReleasableReceivers')]
    public function testWorkerReleasesTheFetchedMessagesItDidNotStartHandlingWhenItStops(\Closure $createReceiver)
    {
        $envelopes = [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))];
        $receiver = $createReceiver($envelopes);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        $this->assertSame([$envelopes[1], $envelopes[2]], $receiver->releasedEnvelopes);
        $this->assertSame([$envelopes[0]->getMessage()], \array_map(static fn (Envelope $envelope) => $envelope->getMessage(), $receiver->getAcknowledgedEnvelopes()));
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public static function provideReleasableReceivers(): iterable
    {
        yield 'a receiver that returns an array' => [static fn (array $envelopes) => new DummyReleasableReceiver([$envelopes])];
        yield 'a receiver that returns a generator' => [static fn (array $envelopes) => new DummyReleasableReceiver([(static fn () => yield from $envelopes)()])];
        yield 'a receiver that supports keepalive too' => [static fn (array $envelopes) => new DummyReleasableKeepaliveReceiver([$envelopes])];
    }

    #[DataProvider('provideStopsInTheMiddleOfABatch')]
    public function testWorkerReleasesTheRestOfTheBatchWhateverStopsIt(?EventSubscriberInterface $listener, ?string $failing, ?string $stopping, array $expectedReleased)
    {
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);

        $worker = null;
        $handler = static function (DummyMessage $message) use (&$worker, $failing, $stopping) {
            if ($stopping === $message->getMessage()) {
                // what a signal does
                $worker->stop();
            }

            if ($failing === $message->getMessage()) {
                throw new \RuntimeException('The handler failed.');
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        if ($listener) {
            $dispatcher->addSubscriber($listener);
        }

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        $this->assertSame($expectedReleased, $receiver->getReleasedMessages());
        $this->assertSame(3 - \count($expectedReleased), $receiver->getAcknowledgeCount() + $receiver->getRejectCount());
        $this->assertSame(null === $failing ? 0 : 1, $receiver->getRejectCount());

        $worker->keepalive(2);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
    }

    public static function provideStopsInTheMiddleOfABatch(): iterable
    {
        yield 'the message limit' => [new StopWorkerOnMessageLimitListener(2), null, null, ['third']];
        yield 'the memory limit' => [new StopWorkerOnMemoryLimitListener(1, null, static fn () => 2), null, null, ['second', 'third']];
        yield 'the failure limit' => [new StopWorkerOnFailureLimitListener(1), 'second', null, ['third']];
        yield 'a signal while the first message is handled' => [null, null, 'first', ['second', 'third']];
        yield 'a signal while the second message is handled' => [null, null, 'second', ['third']];
        yield 'a limit reached with the last message of the batch' => [new StopWorkerOnMessageLimitListener(3), null, null, []];
    }

    public function testWorkerReleasesTheRestOfTheBatchWhenTheTimeLimitIsReached()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function () use ($clock) {
                $clock->sleep(100);
            })],
        ]))]);

        $worker = new Worker(['transport' => $receiver], $bus, new EventDispatcher(), null, null, $clock);
        $worker->run(['fetch_size' => 3, 'time_limit' => 60]);

        $this->assertSame(['second', 'third'], $receiver->getReleasedMessages());
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    #[DataProvider('provideFailuresThatEndTheWorker')]
    public function testWorkerReleasesTheMessagesThatFollowTheOneItFailedOn(string $failure, string $failing, array $expectedReleased)
    {
        $envelopes = [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))];
        $receiver = new class([$envelopes], 'ack' === $failure ? $failing : null) extends DummyReleasableKeepaliveReceiver {
            public function __construct(
                array $deliveriesOfEnvelopes,
                private ?string $failingAck,
            ) {
                parent::__construct($deliveriesOfEnvelopes);
            }

            public function ack(Envelope $envelope): void
            {
                if ($this->failingAck === $envelope->getMessage()->getMessage()) {
                    throw new TransportException('Could not acknowledge the message.');
                }

                parent::ack($envelope);
            }
        };
        $handler = static function (DummyMessage $message) use ($failure, $failing) {
            if (WorkerMessageFailedEvent::class === $failure && $failing === $message->getMessage()) {
                throw new \RuntimeException('The handler failed.');
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        if ('ack' !== $failure) {
            $dispatcher->addListener($failure, static function ($event) use ($failing) {
                if ($failing === $event->getEnvelope()->getMessage()->getMessage()) {
                    throw new \LogicException('A listener failed.');
                }
            });
        }

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());

        try {
            $worker->run(['fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (TransportException|\LogicException) {
        }

        $this->assertSame($expectedReleased, $receiver->getReleasedMessages());
        // the message the worker failed on is neither acknowledged, rejected nor released
        $this->assertSame(2 - \count($expectedReleased), $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());

        $worker->keepalive(2);
        foreach ($receiver->releasedEnvelopes as $envelope) {
            $this->assertNotContains($envelope, $receiver->keepaliveEnvelopes);
        }
    }

    public static function provideFailuresThatEndTheWorker(): iterable
    {
        $failures = [
            'ack' => 'the acknowledgement',
            WorkerMessageReceivedEvent::class => 'a listener of the received event',
            WorkerMessageHandledEvent::class => 'a listener of the handled event',
            WorkerMessageFailedEvent::class => 'a listener of the failed event',
        ];

        foreach ($failures as $failure => $description) {
            yield $description.' of the first message' => [$failure, 'first', ['second', 'third']];
            yield $description.' of the second message' => [$failure, 'second', ['third']];
            yield $description.' of the third message' => [$failure, 'third', []];
        }
    }

    public function testWorkerReleasesNothingWhenAHandlerFails()
    {
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function (DummyMessage $message) {
                if ('second' === $message->getMessage()) {
                    throw new \RuntimeException('The handler failed.');
                }
            })],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        // the failure of a handler does not stop the worker
        $this->assertSame([], $receiver->getReleasedMessages());
        $this->assertSame(2, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
    }

    public function testWorkerDoesNotReleaseAMessageThatIsNotHandled()
    {
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) {
            if ('first' === $event->getEnvelope()->getMessage()->getMessage()) {
                $event->shouldHandle(false);
            }
        });
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        $this->assertSame(['third'], $receiver->getReleasedMessages());
        $this->assertSame(['second'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $receiver->getAcknowledgedEnvelopes()));
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public function testWorkerDoesNotReleaseTheMessagesOfABatchItFlushesWhenItStops()
    {
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $handler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [$job, $ack]) {
                $ack->ack($job);
            }
        });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);

        $worker = new Worker(['transport' => $receiver], $bus, $this->createStoppingDispatcher(2), null, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        $this->assertSame(['third'], $receiver->getReleasedMessages());
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    public function testWorkerDoesNotReleaseTheMessagesABatchHandlerHoldsWhenItFails()
    {
        $receiver = new DummyReleasableKeepaliveReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $handler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [$job, $ack]) {
                $ack->ack($job);
            }
        });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function () use (&$running) {
            if (2 === ++$running) {
                throw new \LogicException('A listener failed.');
            }
        });

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock());

        try {
            $worker->run(['fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (\LogicException) {
            $this->assertSame(['third'], $receiver->getReleasedMessages());
            $this->assertSame(0, $receiver->getAcknowledgeCount() + $receiver->getRejectCount());
        } finally {
            // the acknowledgers of the batch complain when they are destroyed without an outcome
            $handler->flush(true);
        }
    }

    public function testWorkerDoesNotCallReleaseOnAReceiverThatIsNotReleasable()
    {
        $receiver = new class([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))]]) extends DummyKeepaliveReceiver {
            public array $releasedEnvelopes = [];

            public function release(Envelope $envelope): void
            {
                $this->releasedEnvelopes[] = $envelope;
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);

        $this->assertSame([], $receiver->releasedEnvelopes);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testWorkerReleasesNothingWhenItFetchesOneMessageAtATime()
    {
        $receiver = new DummyReleasableKeepaliveReceiver([
            [new Envelope(new DummyMessage('first'))],
            [new Envelope(new DummyMessage('second'))],
        ]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame([1], $receiver->getFetchSizes());
        $this->assertSame([], $receiver->getReleasedMessages());
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testWorkerReleasesOnlyTheMessagesOfTheBatchItStoppedIn()
    {
        $receiver = new DummyReleasableReceiver([
            [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))],
            [new Envelope(new DummyMessage('third')), new Envelope(new DummyMessage('fourth'))],
        ]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);

        $this->assertSame(['fourth'], $receiver->getReleasedMessages());
        $this->assertSame(3, $receiver->getAcknowledgeCount());
    }

    public function testWorkerReleasesTheBufferedMessagesWhenItStopsWhileConsumptionIsPaused()
    {
        $receiver = new DummyReleasableReceiver([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]]);
        $strategy = new PausingExecutionStrategy();

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $this->createStoppingDispatcher(1), null, null, new MockClock(), $strategy);
        $worker->run(['fetch_size' => 3]);

        $this->assertSame(['first'], $strategy->executed);
        $this->assertSame(['second', 'third'], $receiver->getReleasedMessages());
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testWorkerReleasesTheMessagesItReadBeforeFetchingFailed()
    {
        $envelopes = [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))];
        $receiver = new DummyReleasableKeepaliveReceiver([(static function () use ($envelopes) {
            yield from $envelopes;

            throw new TransportException('Connection lost.');
        })()]);

        $worker = new Worker(['transport' => $receiver], new MessageBus(), new EventDispatcher(), null, null, new MockClock());

        try {
            $worker->run(['fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (TransportException) {
        }

        $this->assertSame($envelopes, $receiver->releasedEnvelopes);
        $this->assertSame(0, $receiver->getAcknowledgeCount());

        $worker->keepalive(2);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
    }

    #[DataProvider('provideReleasableKeepaliveReceivers')]
    public function testWorkerReleasesTheMessageAFailingRateLimiterHeldBack(\Closure $createReceiver)
    {
        $receiver = $createReceiver([new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))]);
        $limiter = (new RateLimiterFactory(['id' => 'transport', 'policy' => 'no_limit'], new InMemoryStorage()))->create();
        $rateLimiterFactory = $this->createStub(RateLimiterFactoryInterface::class);
        $rateLimiterFactory->method('create')->willReturnCallback(static function () use ($limiter, &$created) {
            if (1 < ++$created) {
                throw new \LogicException('The storage of the rate limiter failed.');
            }

            return $limiter;
        });

        $worker = new Worker(['transport' => $receiver], new MessageBus(), new EventDispatcher(), null, ['transport' => $rateLimiterFactory], new MockClock());

        try {
            $worker->run(['fetch_size' => 3]);
            $this->fail('The worker should fail.');
        } catch (\LogicException) {
        }

        $this->assertSame(['second', 'third'], $receiver->getReleasedMessages());
        $this->assertSame(1, $receiver->getAcknowledgeCount());

        $worker->keepalive(2);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
    }

    public static function provideReleasableKeepaliveReceivers(): iterable
    {
        yield 'a receiver that keeps each message alive' => [static fn (array $envelopes) => new DummyReleasableKeepaliveReceiver([$envelopes])];
        yield 'a receiver that keeps its connection alive' => [static fn (array $envelopes) => new class([$envelopes]) extends DummyReleasableKeepaliveReceiver implements ConnectionKeepaliveReceiverInterface {
        }];
    }

    public function testWorkerReleasesTheMessagesBeforeItClosesTheReceivers()
    {
        $receiver = new class([[new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))]]) extends DummyReleasableReceiver implements CloseableTransportInterface {
            public array $calls = [];

            public function release(Envelope $envelope): void
            {
                $this->calls[] = 'release';
            }

            public function close(): void
            {
                $this->calls[] = 'close';
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);

        $this->assertSame(['release', 'close'], $receiver->calls);
    }

    public function testFailingToReleaseAMessageIsLoggedAndDoesNotPreventClosingTheReceivers()
    {
        $envelopes = [new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second')), new Envelope(new DummyMessage('third'))];
        $failingReceiver = new DummyReleasableReceiver([$envelopes], new TransportException('Connection lost.'));
        $closeableReceiver = new DummyCloseableReceiver([[]]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Releasing the messages of the transport "{transport}" failed: {error}', $this->callback(static fn (array $context) => 'failing' === $context['transport'] && 'Connection lost.' === $context['error']));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerStoppedEvent::class, static function () use (&$stopped) {
            $stopped = true;
        });

        $worker = new Worker(['failing' => $failingReceiver, 'closeable' => $closeableReceiver], new MessageBus(), $dispatcher, $logger, null, new MockClock());
        $worker->run(['fetch_size' => 3]);

        // a transport that failed to release a message is not asked to release the next ones
        $this->assertSame([$envelopes[1]], $failingReceiver->releasedEnvelopes);
        $this->assertTrue($stopped);
        $this->assertSame(1, $closeableReceiver->closeCount);
    }

    public function testWorkerReachesTheTimeLimitWhenOneMicrosecondRemains()
    {
        $clock = new MockClock('2023-03-19 14:00:00+00:00');
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('API'))],
        ]);

        $idleCount = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock, &$idleCount) {
            if (!$event->isWorkerIdle()) {
                $clock->sleep(59.999999);
            } elseif (10 < ++$idleCount) {
                // the worker would loop forever without sleeping otherwise
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, null, null, $clock);
        $worker->run(['sleep' => 1000000, 'time_limit' => 60]);

        $this->assertEquals(new \DateTimeImmutable('2023-03-19 14:01:00+00:00'), $clock->now());
        $this->assertSame(1, $idleCount);
    }

    public function testWorkerWithMultipleReceivers()
    {
        // envelopes, in their expected delivery order
        $envelope1 = new Envelope(new DummyMessage('message1'));
        $envelope2 = new Envelope(new DummyMessage('message2'));
        $envelope3 = new Envelope(new DummyMessage('message3'));
        $envelope4 = new Envelope(new DummyMessage('message4'));
        $envelope5 = new Envelope(new DummyMessage('message5'));
        $envelope6 = new Envelope(new DummyMessage('message6'));

        /*
         * Round 1) receiver 1 & 2 have nothing, receiver 3 processes envelope1 and envelope2
         * Round 2) receiver 1 has nothing, receiver 2 processes envelope3, receiver 3 is not called
         * Round 3) receiver 1 processes envelope 4, receivers 2 & 3 are not called
         * Round 4) receiver 1 processes envelope 5, receivers 2 & 3 are not called
         * Round 5) receiver 1 has nothing, receiver 2 has nothing, receiver 3 has envelope 6
         */
        $receiver1 = new DummyReceiver([
            [],
            [],
            [$envelope4],
            [$envelope5],
            [],
        ]);
        $receiver2 = new DummyReceiver([
            [],
            [$envelope3],
            [],
        ]);
        $receiver3 = new DummyReceiver([
            [$envelope1, $envelope2],
            [],
            [$envelope6],
        ]);

        $processedEnvelopes = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(6));
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) use (&$processedEnvelopes) {
            $processedEnvelopes[] = $event->getEnvelope();
        });
        $worker = new Worker([$receiver1, $receiver2, $receiver3], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run();

        // make sure they were processed in the correct order
        $this->assertSame([$envelope1, $envelope2, $envelope3, $envelope4, $envelope5, $envelope6], $processedEnvelopes);
    }

    public function testWorkerLimitQueues()
    {
        $envelope = [new Envelope(new DummyMessage('message1'))];
        $receiver = new DummyQueueReceiver([$envelope]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run(['queues' => ['foo']]);

        $this->assertSame([['foo']], $receiver->queueNames);
        $this->assertSame([1], $receiver->getFromQueuesFetchSizes);
    }

    public function testWorkerPassesFetchSizeToReceiver()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('message1'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run(['fetch_size' => 7]);

        $this->assertSame([7], $receiver->getFetchSizes());
    }

    public function testWorkerPassesFetchSizeToQueueReceiver()
    {
        $receiver = new DummyQueueReceiver([
            [new Envelope(new DummyMessage('message1'))],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: new MockClock());
        $worker->run(['queues' => ['foo'], 'fetch_size' => 7]);

        $this->assertSame([['foo']], $receiver->queueNames);
        $this->assertSame([7], $receiver->getFromQueuesFetchSizes);
    }

    public function testWorkerLimitQueuesUnsupported()
    {
        $receiver1 = $this->createStub(QueueReceiverInterface::class);
        $receiver2 = $this->createStub(ReceiverInterface::class);

        $worker = new Worker(['transport1' => $receiver1, 'transport2' => $receiver2], new MessageBus(), clock: new MockClock());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Receiver for "transport2" does not implement "%s".', QueueReceiverInterface::class));
        $worker->run(['queues' => ['foo']]);
    }

    public function testWorkerMessageReceivedEventMutability()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $stamp = new class implements StampInterface {
        };
        $listener = static function (WorkerMessageReceivedEvent $event) use ($stamp) {
            $event->addStamps($stamp);
        };

        $eventDispatcher->addListener(WorkerMessageReceivedEvent::class, $listener);

        $worker = new Worker([$receiver], $bus, $eventDispatcher, clock: new MockClock());
        $worker->run();

        $envelope = current($receiver->getAcknowledgedEnvelopes());
        $this->assertCount(1, $envelope->all($stamp::class));
    }

    public function testWorkerRateLimitMessages()
    {
        $envelope = [
            new Envelope(new DummyMessage('message1')),
            new Envelope(new DummyMessage('message2')),
            new Envelope(new DummyMessage('message3')),
            new Envelope(new DummyMessage('message4')),
        ];
        $receiver = new DummyReceiver([$envelope]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(4));

        $rateLimitCount = 0;
        $eventDispatcher->addListener(WorkerRateLimitedEvent::class, static function () use (&$rateLimitCount) {
            ++$rateLimitCount;
        });

        $rateLimitFactory = new RateLimiterFactory([
            'id' => 'bus',
            'policy' => 'fixed_window',
            'limit' => 1,
            'interval' => '1 minute',
        ], new InMemoryStorage());

        ClockMock::register(Reservation::class);
        ClockMock::register(InMemoryStorage::class);

        $worker = new Worker(['bus' => $receiver], $bus, $eventDispatcher, null, ['bus' => $rateLimitFactory], new MockClock());
        $worker->run();

        $this->assertSame(4, $receiver->getAcknowledgeCount());
        $this->assertSame(3, $rateLimitCount);
    }

    public function testWorkerKeepsConsumingOtherTransportsWhileOneCoolsDown()
    {
        $failingReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('fails'))],
            [new Envelope(new DummyMessage('fails'))],
            [new Envelope(new DummyMessage('succeeds'))],
        ]);
        $otherReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('other 1'))],
            [new Envelope(new DummyMessage('other 2'))],
        ]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) {
            if ('fails' === $envelope->getMessage()->getMessage()) {
                throw new \RuntimeException('Failure.');
            }

            return $envelope;
        });

        $cooldownEvents = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(5));
        $dispatcher->addListener(WorkerTransportCoolingDownEvent::class, static function (WorkerTransportCoolingDownEvent $event) use (&$cooldownEvents) {
            $cooldownEvents[] = [$event->getTransportName(), $event->getStatus()->getEnd()];
        });

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(1, 10000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['failing' => $failingReceiver, 'other' => $otherReceiver], $bus, $dispatcher, null, null, $clock, null, ['failing' => $cooldownStrategy]);
        $worker->run(['sleep' => 20000000]);

        // the failing transport is fetched again as soon as each cooldown ends, not after the 20s of the sleep option,
        // and the second cooldown lasts twice as long as the first
        $this->assertEquals(new \DateTimeImmutable('2026-10-14 10:00:30+00:00'), $clock->now());
        $this->assertCount(3, $failingReceiver->getFetchSizes());
        $this->assertSame(2, $failingReceiver->getRejectCount());
        $this->assertSame(1, $failingReceiver->getAcknowledgeCount());
        $this->assertSame(2, $otherReceiver->getAcknowledgeCount());

        $this->assertEquals([
            ['failing', new \DateTimeImmutable('2026-10-14 10:00:10+00:00')],
            ['failing', new \DateTimeImmutable('2026-10-14 10:00:30+00:00')],
        ], $cooldownEvents);
    }

    public function testWorkerReportsOutcomesToTheCooldownStrategy()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('fails'))],
            [new Envelope(new DummyMessage('succeeds'))],
        ]);

        $exception = new \RuntimeException('Failure.');
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use ($exception) {
            if ('fails' === $envelope->getMessage()->getMessage()) {
                throw $exception;
            }

            return $envelope;
        });

        $cooldownStrategy = new class implements CooldownStrategyInterface {
            public array $calls = [];

            public function checkStatus(string $transportName): CooldownStatus
            {
                $this->calls[] = ['checkStatus', $transportName];

                return CooldownStatus::inactive();
            }

            public function recordSuccess(string $transportName, Envelope $envelope): void
            {
                $this->calls[] = ['recordSuccess', $transportName, $envelope->getMessage()->getMessage()];
            }

            public function recordFailure(string $transportName, ?Envelope $envelope, \Throwable $throwable): void
            {
                $this->calls[] = ['recordFailure', $transportName, $envelope->getMessage()->getMessage(), $envelope->last(SentForRetryStamp::class)?->isSent, $throwable];
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) {
            $event->addStamps(new SentForRetryStamp(true));
        });
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, null, null, new MockClock(), null, ['transport' => $cooldownStrategy]);
        $worker->run();

        // the failure is recorded after the listeners of the failed event, so the strategy sees the retry stamps
        $this->assertSame([
            ['checkStatus', 'transport'],
            ['recordFailure', 'transport', 'fails', true, $exception],
            ['checkStatus', 'transport'],
            ['recordSuccess', 'transport', 'succeeds'],
        ], $cooldownStrategy->calls);
    }

    public function testWorkerSleepsAsUsualDuringACooldownWithoutAKnownEnd()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hello'))],
        ]);

        $cooldownStrategy = new class implements CooldownStrategyInterface {
            private int $checks = 0;

            public function checkStatus(string $transportName): CooldownStatus
            {
                return 3 >= ++$this->checks ? CooldownStatus::indefinite() : CooldownStatus::inactive();
            }

            public function recordSuccess(string $transportName, Envelope $envelope): void
            {
            }

            public function recordFailure(string $transportName, ?Envelope $envelope, \Throwable $throwable): void
            {
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, $clock, null, ['transport' => $cooldownStrategy]);
        $worker->run(['sleep' => 1000000]);

        // one regular idle sleep for each of the three checks that found the transport cooling down
        $this->assertEquals(new \DateTimeImmutable('2026-10-14 10:00:03+00:00'), $clock->now());
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testWorkerStoppingWhenEmptyTreatsATransportCoolingDownAsEmpty()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('fails'))],
            [new Envelope(new DummyMessage('waits for the next run'))],
        ]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Failure.'));

        $logs = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$logs) {
            $logs[] = [$message, $context];
        });

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(1, 10000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['transport' => $receiver], $bus, null, $logger, null, $clock, null, ['transport' => $cooldownStrategy]);
        $worker->run(['stop_when_empty' => true]);

        $this->assertEquals(new \DateTimeImmutable('2026-10-14 10:00:00+00:00'), $clock->now());
        $this->assertCount(1, $receiver->getFetchSizes());
        $this->assertSame([
            ['Starting worker.', ['transport_names' => ['transport']]],
            ['Worker stopped because no message was available outside of the transports that are cooling down: {transports}', ['transports' => 'transport']],
        ], $logs);
    }

    public function testWorkerSkipsATransportWhileFetchingFromItFails()
    {
        $failure = new TransportException('Connection refused.');
        $receiver = new DummyReceiver([
            $failure,
            $failure,
            $failure,
            [new Envelope(new DummyMessage('Hello'))],
        ]);

        $cooldownEvents = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerTransportCoolingDownEvent::class, static function (WorkerTransportCoolingDownEvent $event) use (&$cooldownEvents) {
            $cooldownEvents[] = [$event->getTransportName(), $event->getStatus()->getEnd()];
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(3))
            ->method('warning')
            ->with('Fetching messages from transport {transport} failed: {error}', ['transport' => 'transport', 'error' => 'Connection refused.', 'exception' => $failure]);

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(2, 10000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, $logger, null, $clock, null, ['transport' => $cooldownStrategy]);
        $worker->run(['sleep' => 1000000]);

        // fetches at 10:00:00 and 10:00:01, a cooldown of 10s, a fetch at 10:00:11, a cooldown of 20s
        $this->assertEquals(new \DateTimeImmutable('2026-10-14 10:00:31+00:00'), $clock->now());
        $this->assertCount(4, $receiver->getFetchSizes());
        $this->assertSame(1, $receiver->getAcknowledgeCount());

        $this->assertEquals([
            ['transport', new \DateTimeImmutable('2026-10-14 10:00:11+00:00')],
            ['transport', new \DateTimeImmutable('2026-10-14 10:00:31+00:00')],
        ], $cooldownEvents);
    }

    public function testWorkerKeepsConsumingOtherTransportsWhileFetchingFromOneFails()
    {
        $failingReceiver = new DummyReceiver([
            new TransportException('Connection refused.'),
            new TransportException('Connection refused.'),
        ]);
        $otherReceiver = new DummyReceiver([
            [new Envelope(new DummyMessage('other 1'))],
            [new Envelope(new DummyMessage('other 2'))],
            [new Envelope(new DummyMessage('other 3'))],
        ]);

        $cooldownEvents = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerTransportCoolingDownEvent::class, static function (WorkerTransportCoolingDownEvent $event) use (&$cooldownEvents) {
            $cooldownEvents[] = [$event->getTransportName(), $event->getStatus()->getEnd()];
        });

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(2, 10000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['failing' => $failingReceiver, 'other' => $otherReceiver], new MessageBus(), $dispatcher, null, null, $clock, null, ['failing' => $cooldownStrategy]);
        $worker->run();

        $this->assertEquals(new \DateTimeImmutable('2026-10-14 10:00:00+00:00'), $clock->now());
        $this->assertCount(2, $failingReceiver->getFetchSizes());
        $this->assertSame(3, $otherReceiver->getAcknowledgeCount());
        $this->assertEquals([['failing', new \DateTimeImmutable('2026-10-14 10:00:10+00:00')]], $cooldownEvents);
    }

    public function testWorkerStopsWhenFetchingFailsFromATransportWithoutCooldownStrategy()
    {
        $exception = new TransportException('Connection refused.');
        $failingReceiver = new DummyReceiver([$exception]);
        $otherReceiver = new DummyReceiver([[new Envelope(new DummyMessage('other'))]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(1, 1000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['failing' => $failingReceiver, 'other' => $otherReceiver], new MessageBus(), $dispatcher, null, null, $clock, null, ['other' => $cooldownStrategy]);
        $failure = null;

        try {
            $worker->run();
        } catch (TransportException $failure) {
        }

        $this->assertSame($exception, $failure);
        $this->assertSame(0, $otherReceiver->getAcknowledgeCount());
    }

    public function testWorkerReportsTheFetchFailuresOfLazyReceiversToTheCooldownStrategy()
    {
        $receiver = new DummyQueueReceiver([
            (static function () {
                yield new Envelope(new DummyMessage('first'));

                throw new TransportException('Connection lost.');
            })(),
            [new Envelope(new DummyMessage('second'))],
        ]);

        $cooldownStrategy = new class implements CooldownStrategyInterface {
            public array $calls = [];

            public function checkStatus(string $transportName): CooldownStatus
            {
                $this->calls[] = ['checkStatus', $transportName];

                return CooldownStatus::inactive();
            }

            public function recordSuccess(string $transportName, Envelope $envelope): void
            {
                $this->calls[] = ['recordSuccess', $transportName, $envelope->getMessage()->getMessage()];
            }

            public function recordFailure(string $transportName, ?Envelope $envelope, \Throwable $throwable): void
            {
                $this->calls[] = ['recordFailure', $transportName, $envelope, $throwable->getMessage()];
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), null, ['transport' => $cooldownStrategy]);
        $worker->run(['queues' => ['foo'], 'fetch_size' => 2]);

        $this->assertSame([
            ['checkStatus', 'transport'],
            ['recordSuccess', 'transport', 'first'],
            ['recordFailure', 'transport', null, 'Connection lost.'],
            ['checkStatus', 'transport'],
            ['recordSuccess', 'transport', 'second'],
        ], $cooldownStrategy->calls);
        $this->assertSame([['foo'], ['foo']], $receiver->queueNames);
    }

    public function testWorkerStoppingWhenEmptyTreatsATransportFailingToFetchAsEmpty()
    {
        $receiver = new DummyReceiver([
            new TransportException('Connection refused.'),
            [new Envelope(new DummyMessage('waits for the next run'))],
        ]);

        $clock = new MockClock('2026-10-14 10:00:00+00:00');
        $cooldownStrategy = new MultiplierCooldownStrategy(5, 1000, 2, 60000, 0, null, $clock);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), null, null, null, $clock, null, ['transport' => $cooldownStrategy]);
        $worker->run(['stop_when_empty' => true]);

        $this->assertCount(1, $receiver->getFetchSizes());
        $this->assertSame(0, $receiver->getAcknowledgeCount());
    }

    public function testWorkerShouldLogOnStart()
    {
        $logs = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context = []) use (&$logs) {
            $logs[] = [$message, $context];
        });

        $worker = new Worker(['transport1' => new DummyReceiver([]), 'transport2' => new DummyReceiver([])], new MessageBus(), null, $logger, null, new MockClock());
        $worker->run(['stop_when_empty' => true]);

        $this->assertSame([
            ['Starting worker.', ['transport_names' => ['transport1', 'transport2']]],
            ['Worker stopped because no message was available', []],
        ], $logs);
    }

    #[RequiresPhpExtension('pcntl')]
    #[TestWith([false, '2 seconds', 1.9, 30])]
    #[TestWith([true, '1 hour', 0, 30])]
    public function testOnlySignalsThatStopTheWorkerEndTheRateLimitWait(bool $stop, string $interval, float $minDuration, float $maxDuration)
    {
        ClockMock::withClockMock(false);

        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('message1')), new Envelope(new DummyMessage('message2'))]]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        $start = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        $eventDispatcher->addListener(WorkerRateLimitedEvent::class, static function () use (&$start) {
            $start = microtime(true);
            exec(\sprintf('(sleep 0.2; kill -USR1 %d) > /dev/null 2>&1 &', getmypid()));
        });

        $rateLimitFactory = new RateLimiterFactory([
            'id' => 'bus',
            'policy' => 'fixed_window',
            'limit' => 1,
            'interval' => $interval,
        ], new InMemoryStorage());

        $worker = new Worker(['bus' => $receiver], $bus, $eventDispatcher, null, ['bus' => $rateLimitFactory]);

        $signals = 0;
        $asyncSignals = pcntl_async_signals(true);
        $handler = pcntl_signal_get_handler(\SIGUSR1);
        pcntl_signal(\SIGUSR1, static function () use ($worker, $stop, &$signals) {
            ++$signals;

            if ($stop) {
                $worker->stop();
            }
        });

        try {
            $worker->run();
            $duration = microtime(true) - $start;
        } finally {
            pcntl_signal(\SIGUSR1, $handler);
            pcntl_async_signals($asyncSignals);
        }

        $this->assertSame(1, $signals);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
        $this->assertGreaterThanOrEqual($minDuration, $duration);
        $this->assertLessThan($maxDuration, $duration);
    }

    public function testWorkerReachesTheConfiguredRateLimit()
    {
        $receiver = new DummyReceiver([array_fill(0, 6, new Envelope(new DummyMessage('message')))]);

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnArgument(0);

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(6));

        $rateLimitFactory = new RateLimiterFactory([
            'id' => 'bus',
            'policy' => 'token_bucket',
            'limit' => 2,
            'rate' => ['interval' => '1 minute', 'amount' => 2],
        ], new InMemoryStorage());

        ClockMock::register(Reservation::class);
        ClockMock::register(InMemoryStorage::class);
        ClockMock::register(TokenBucketLimiter::class);

        $start = microtime(true);
        $worker = new Worker(['bus' => $receiver], $bus, $eventDispatcher, null, ['bus' => $rateLimitFactory], new MockClock());
        $worker->run();

        $this->assertSame(6, $receiver->getAcknowledgeCount());
        $this->assertEqualsWithDelta(120, microtime(true) - $start, 1);
    }

    public function testWorkerShouldLogOnStop()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('Stopping worker.');
        $worker = new Worker([], new MessageBus(), new EventDispatcher(), $logger, clock: new MockClock());

        $worker->stop();
    }

    public function testBatchProcessing()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
            new DummyMessage('Bob'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
            [new Envelope($expectedMessages[1])],
        ]);

        $handler = new DummyBatchHandler();

        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]));

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver) {
            static $i = 0;
            if (1 < ++$i) {
                $event->getWorker()->stop();
                $this->assertSame(2, $receiver->getAcknowledgeCount());
            } else {
                $this->assertSame(0, $receiver->getAcknowledgeCount());
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
    }

    public function testWorkerAcknowledgesOnlySuccessfulMessagesTogether()
    {
        $receiver = $this->createMock(BatchAcknowledgingReceiverInterface::class);
        $receiver->method('get')->willReturn([
            new Envelope(new DummyMessage('first')),
            new Envelope(new DummyMessage('second')),
            new Envelope(new DummyMessage('third')),
        ], []);
        $handled = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled) {
            $event->addStamps(new BusNameStamp('handled'));
            $handled[] = $event->getEnvelope();
        });
        $receiver->expects($this->once())->method('ackBatch')->willReturnCallback(function (array $envelopes) use (&$handled) {
            $this->assertSame($handled, $envelopes);
            $this->assertSame(['first', 'second'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes));
        });
        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->once())->method('reject')->with($this->callback(static fn (Envelope $envelope) => 'third' === $envelope->getMessage()->getMessage()));
        $handler = $this->createBatchHandler(static function (array $jobs) {
            $jobs[0][1]->ack();
            $jobs[1][1]->ack();
            $jobs[2][1]->nack(new \RuntimeException('Failed.'));
        });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);

        (new Worker(['queue' => $receiver], $bus, $dispatcher))->run(['stop_when_empty' => true]);
    }

    public function testWorkerAcknowledgesEarlierMessagesWhenAHandledListenerThrows()
    {
        $receiver = $this->createMock(BatchAcknowledgingReceiverInterface::class);
        $receiver->method('get')->willReturn([new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))], []);
        $receiver->expects($this->once())->method('ackBatch')->with($this->callback(static fn (array $envelopes) => 1 === \count($envelopes) && 'first' === $envelopes[0]->getMessage()->getMessage()));
        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->never())->method('reject');
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler())],
        ]))]);
        $dispatcher = new EventDispatcher();
        $failure = new \RuntimeException('Listener failed.');
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use ($failure) {
            if ('second' === $event->getEnvelope()->getMessage()->getMessage()) {
                throw $failure;
            }
        });

        try {
            (new Worker(['queue' => $receiver], $bus, $dispatcher))->run(['stop_when_empty' => true]);
            $this->fail('The listener should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testWorkerDoesNotReplayAPartiallyAcknowledgedBatch()
    {
        $receiver = $this->createMock(BatchAcknowledgingReceiverInterface::class);
        $receiver->method('get')->willReturn([new Envelope(new DummyMessage('first')), new Envelope(new DummyMessage('second'))], []);
        $receiver->expects($this->once())->method('ackBatch')->willThrowException(new TransportException('Connection lost.'));
        $receiver->expects($this->never())->method('ack');
        $receiver->expects($this->never())->method('reject');
        $cooldown = $this->createMock(CooldownStrategyInterface::class);
        $cooldown->method('checkStatus')->willReturn(CooldownStatus::inactive());
        $cooldown->expects($this->never())->method('recordSuccess');
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler())],
        ]))]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection lost.');
        (new Worker(['queue' => $receiver], $bus, null, null, null, new MockClock(), null, ['queue' => $cooldown]))->run(['stop_when_empty' => true]);
    }

    public function testWorkerKeepsBatchAcknowledgementsSeparateByTransport()
    {
        $receivers = [];
        foreach (['first', 'second'] as $name) {
            $receiver = $receivers[$name] = $this->createMock(BatchAcknowledgingReceiverInterface::class);
            $messages = new DummyReceiver([[new Envelope(new DummyMessage($name)), new Envelope(new DummyMessage($name))]]);
            $receiver->method('get')->willReturnCallback($messages->get(...));
            $receiver->expects($this->once())->method('ackBatch')->willReturnCallback(function (array $envelopes) use ($name) {
                $this->assertSame([$name, $name], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes));
            });
            $receiver->expects($this->never())->method('ack');
        }
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler(null, 5))],
        ]))]);

        (new Worker($receivers, $bus))->run(['stop_when_empty' => true]);
    }

    public function testWorkerUsesTheBatchAcknowledgementForTheLastDeferredDelivery()
    {
        $receiver = $this->createMock(BatchAcknowledgingReceiverInterface::class);
        $messages = new DummyReceiver([[new Envelope(new DummyMessage('last'))]]);
        $receiver->method('get')->willReturnCallback($messages->get(...));
        $receiver->expects($this->once())->method('ackBatch')->with($this->countOf(1));
        $receiver->expects($this->never())->method('ack');
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler())],
        ]))]);

        (new Worker(['queue' => $receiver], $bus))->run(['stop_when_empty' => true]);
    }

    public function testFullBatchIsProcessedInADispatchOfItsOwn()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [new Envelope(new DummyMessage('Joe'))],
            [new Envelope(new DummyMessage('Ann'))],
        ]);

        $transaction = new class implements MiddlewareInterface {
            public array $log = [];

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $name = $envelope->last(FlushBatchHandlersStamp::class) ? 'flush' : $envelope->getMessage()->getMessage();
                $this->log[] = 'begin '.$name;
                $envelope = $stack->next()->handle($envelope, $stack);
                $this->log[] = 'commit '.$name;

                return $envelope;
            }
        };

        $batchHandler = $this->createBatchHandler(static function (array $jobs) use ($transaction) {
            $transaction->log[] = 'process '.implode(',', \array_map(static fn (array $job) => $job[0]->getMessage(), $jobs));

            foreach ($jobs as [, $ack]) {
                $ack->ack();
            }
        });

        $bus = new MessageBus([$transaction, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function (DummyMessage $message) use ($transaction) {
                    $transaction->log[] = 'handle '.$message->getMessage();
                },
            ],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(4));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame([
            'begin Hey', 'handle Hey', 'commit Hey',
            'begin Bob', 'handle Bob', 'commit Bob',
            'begin Joe', 'handle Joe', 'commit Joe',
            'begin flush', 'process Hey,Bob,Joe', 'commit flush',
            'begin Ann', 'handle Ann', 'commit Ann',
            'begin flush', 'process Ann', 'commit flush',
        ], $transaction->log);
        $this->assertSame(4, $receiver->getAcknowledgeCount());
    }

    public function testFullBatchIsNotRolledBackWhenTheMessageThatFillsItFails()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [new Envelope(new DummyMessage('Joe'))],
        ]);

        $transaction = $this->createTransactionMiddleware();

        $batchHandler = $this->createBatchHandler(static function (array $jobs) use ($transaction) {
            foreach ($jobs as [$message, $ack]) {
                $transaction->pending[] = $message->getMessage();
                $ack->ack();
            }
        });

        $bus = new MessageBus([$transaction, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function (DummyMessage $message) {
                    if ('Joe' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }
                },
            ],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $messages = static fn (array $envelopes) => \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $envelopes);

        $this->assertSame(['Hey', 'Bob', 'Joe'], $transaction->committed);
        $this->assertSame(['Hey', 'Bob'], $messages($receiver->getAcknowledgedEnvelopes()));
        $this->assertSame(['Joe'], $messages($receiver->getRejectedEnvelopes()));
    }

    public function testMessagesOfAFullBatchThatFailsAreRetriedWithTheBatchHandler()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [new Envelope(new DummyMessage('Joe'))],
        ]);

        $batchHandler = $this->createBatchHandler(static function () {
            throw new \RuntimeException('Batch failed.');
        });

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                new HandlerDescriptor(static fn () => null, ['alias' => 'other']),
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[$event->getEnvelope()->getMessage()->getMessage()] = \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $event->getEnvelope()->all(HandledStamp::class));
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(['Hey' => ['Closure@other'], 'Bob' => ['Closure@other'], 'Joe' => ['Closure@other']], $failures);
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(3, $receiver->getRejectCount());
    }

    public function testFullBatchWhoseDispatchFailsIsFlushedAgainLater()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [new Envelope(new DummyMessage('Joe'))],
        ]);

        $failingFlush = new class implements MiddlewareInterface {
            private bool $failed = false;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if (!$this->failed && $envelope->last(FlushBatchHandlersStamp::class)) {
                    $this->failed = true;

                    throw new \RuntimeException('Flush dispatch failed.');
                }

                return $stack->next()->handle($envelope, $stack);
            }
        };

        $processed = [];
        $batchHandler = $this->createBatchHandler(static function (array $jobs) use (&$processed) {
            foreach ($jobs as [$message, $ack]) {
                $processed[] = $message->getMessage();
                $ack->ack();
            }
        });

        $bus = new MessageBus([$failingFlush, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($batchHandler)],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(['Hey', 'Bob', 'Joe'], $processed);
        $this->assertSame(3, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public function testAcksOfAFullBatchBecomeFailuresWhenItsDispatchFails()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
            [new Envelope(new DummyMessage('Joe'))],
        ]);

        $failingCommit = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $envelope = $stack->next()->handle($envelope, $stack);

                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Commit failed.');
                }

                return $envelope;
            }
        };

        $batchHandler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [, $ack]) {
                $ack->ack();
            }
        });

        $bus = new MessageBus([$failingCommit, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($batchHandler)],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(['Hey', 'Bob', 'Joe'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $receiver->getRejectedEnvelopes()));
    }

    public function testBatchHandlerWithoutTheTraitStillFlushesWhenItWants()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $transaction = new class implements MiddlewareInterface {
            public array $log = [];

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $name = $envelope->last(FlushBatchHandlersStamp::class) ? 'flush' : $envelope->getMessage()->getMessage();
                $this->log[] = 'begin '.$name;
                $envelope = $stack->next()->handle($envelope, $stack);
                $this->log[] = 'commit '.$name;

                return $envelope;
            }
        };

        $batchHandler = $this->createSynchronousBatchHandler(2, static function (array $jobs) use ($transaction) {
            $transaction->log[] = 'process '.implode(',', \array_map(static fn (array $job) => $job[0]->getMessage(), $jobs));

            foreach ($jobs as [, $ack]) {
                $ack->ack();
            }
        });

        $bus = new MessageBus([$transaction, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($batchHandler)],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(['begin Hey', 'commit Hey', 'begin Bob', 'process Hey,Bob', 'commit Bob'], $transaction->log);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    public function testCompletedBatchIsNotRedispatchedWhileWorkerIsIdle()
    {
        $expectedMessages = [];
        $receivedEnvelopes = [];
        for ($i = 1; $i <= 10; ++$i) {
            $message = new DummyMessage('message'.$i);
            $expectedMessages[] = $message;
            $receivedEnvelopes[] = [new Envelope($message)];
        }

        $receiver = new DummyReceiver($receivedEnvelopes);
        $handler = new DummyBatchHandler(batchSize: 10);
        $clock = new MockClock();
        $bus = new TraceableMessageBus(new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([
                DummyMessage::class => [new HandlerDescriptor($handler)],
            ]), clock: $clock),
        ]));

        $worker = new Worker(['transport' => $receiver], $bus, clock: $clock);
        $worker->run(['time_limit' => 30]);

        $this->assertSame($expectedMessages, $handler->processedMessages);
        $this->assertSame(10, $receiver->getAcknowledgeCount());
        $flushes = array_filter($bus->getDispatchedMessages(), static fn (array $dispatch) => array_filter($dispatch['stamps'], static fn (StampInterface $stamp) => $stamp instanceof FlushBatchHandlersStamp));
        $this->assertCount(11, $bus->getDispatchedMessages());
        $this->assertSame([10], array_keys($flushes));
    }

    public function testFlushFailureRejectsAlreadyAckedBatchMessageOnce()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
            [],
            [],
        ]);

        $handler = new DummyBatchHandler();

        $clock = new MockClock();
        $throwAfterFlush = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $envelope = $stack->next()->handle($envelope, $stack);

                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Flush dispatch failed.');
                }

                return $envelope;
            }
        };
        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]), clock: $clock);

        $bus = new MessageBus([$throwAfterFlush, $middleware]);
        $clock = new MockClock();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock) {
            static $i = 0;
            if (1 === ++$i) {
                $clock->sleep(30);
            } else {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: $clock);
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
    }

    public function testBatchAckDoesNotHideTheFailureOfAnotherHandler()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($this->createSynchronousBatchHandler(2, static function (array $jobs) {
                    foreach ($jobs as [$message, $ack]) {
                        $ack->ack($message);
                    }
                })),
                static function (DummyMessage $message) {
                    if ('Bob' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }
                },
            ],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(['Hey', 'Bob'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $receiver->getRejectedEnvelopes()));
    }

    public function testMultipleBatchHandlersAcknowledgeTheMessageOnce()
    {
        foreach ([
            'both synchronous' => [1, 1, false, false],
            'first synchronous' => [1, 2, false, false],
            'second synchronous' => [2, 1, false, false],
            'both deferred' => [2, 3, false, false],
            'first deferred fails' => [2, 1, true, false],
            'second deferred fails' => [1, 2, false, true],
            'both synchronous fail' => [1, 1, true, true],
            'first synchronous fails' => [1, 1, true, false],
            'second synchronous fails' => [1, 1, false, true],
            'first fails before second is flushed' => [1, 2, true, false],
            'second fails before first is flushed' => [2, 1, false, true],
            'both fail with first synchronous' => [1, 2, true, true],
            'both fail with second synchronous' => [2, 1, true, true],
            'first fails' => [2, 3, true, false],
            'second fails' => [2, 3, false, true],
            'both fail' => [2, 3, true, true],
        ] as $case => [$firstSize, $secondSize, $firstFails, $secondFails]) {
            $first = $this->createCoordinatedBatchHandler($firstSize, $firstFails);
            $second = $this->createCoordinatedBatchHandler($secondSize, $secondFails);
            $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hey'))]]);
            $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
                DummyMessage::class => [
                    new HandlerDescriptor($first, ['alias' => 'first']),
                    new HandlerDescriptor($second, ['alias' => 'second']),
                ],
            ]))]);
            $dispatcher = new EventDispatcher();
            $handled = [];
            $failed = [];
            $whilePending = null;
            $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled) {
                $handled[] = $event->getEnvelope();
            });
            $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failed) {
                $failed[] = $event->getThrowable();
            });
            $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver, &$whilePending) {
                $whilePending = [$receiver->getAcknowledgeCount(), $receiver->getRejectCount()];
                $event->getWorker()->stop();
            });

            (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

            $fails = $firstFails || $secondFails;
            $this->assertSame($fails ? 0 : 1, $receiver->getAcknowledgeCount(), $case);
            $this->assertSame($fails ? 1 : 0, $receiver->getRejectCount(), $case);
            $this->assertCount($fails ? 0 : 1, $handled, $case);
            $this->assertCount($fails ? 1 : 0, $failed, $case);
            $this->assertSame(1, $first->calls, $case);
            $this->assertSame(1, $second->calls, $case);
            $dispatchFails = ($firstFails && 1 === $firstSize) || ($secondFails && 1 === $secondSize);
            if (!$dispatchFails && ($firstSize > 1 || $secondSize > 1)) {
                $this->assertSame([0, 0], $whilePending, $case);
            }
            if ($fails) {
                $this->assertInstanceOf(HandlerFailedException::class, $failed[0], $case);
                $this->assertCount((int) $firstFails + (int) $secondFails, $failed[0]->getWrappedExceptions(), $case);
                $envelope = $failed[0]->getEnvelope();
            } else {
                $envelope = $handled[0];
            }
            $results = \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $envelope->all(HandledStamp::class));
            $this->assertSame(!$firstFails, \in_array((new HandlerDescriptor($first, ['alias' => 'first']))->getName(), $results, true), $case);
            $this->assertSame(!$secondFails, \in_array((new HandlerDescriptor($second, ['alias' => 'second']))->getName(), $results, true), $case);
            $this->assertCount(2 - (int) $firstFails - (int) $secondFails, $results, $case);
            $this->assertSame(array_fill(0, \count($results), 'Hey'), \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $envelope->all(HandledStamp::class)), $case);
        }
    }

    public function testDifferentBatchSizesDoNotAcknowledgeMessagesBeforeAllHandlersFinish()
    {
        $first = $this->createCoordinatedBatchHandler(2, false);
        $second = $this->createCoordinatedBatchHandler(3, false);
        $receiver = new DummyReceiver([[
            new Envelope(new DummyMessage('One')),
            new Envelope(new DummyMessage('Two')),
            new Envelope(new DummyMessage('Three')),
        ]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($first, ['alias' => 'first']),
                new HandlerDescriptor($second, ['alias' => 'second']),
            ],
        ]))]);
        $counts = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver, &$counts) {
            $counts[] = $receiver->getAcknowledgeCount();
            if (3 === \count($counts)) {
                $event->getWorker()->stop();
            }
        });

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame([0, 0, 2], $counts);
        $this->assertSame(3, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
        $this->assertSame(3, $first->calls);
        $this->assertSame(3, $second->calls);
        foreach ($receiver->getAcknowledgedEnvelopes() as $envelope) {
            $this->assertCount(2, $envelope->all(HandledStamp::class));
        }
    }

    public function testRetrySkipsTheBatchHandlerThatAlreadySucceeded()
    {
        $first = $this->createCoordinatedBatchHandler(2, true);
        $second = $this->createCoordinatedBatchHandler(2, false);
        $ordinaryCalls = 0;
        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($first, ['alias' => 'first']),
                new HandlerDescriptor($second, ['alias' => 'second']),
                static function () use (&$ordinaryCalls) {
                    ++$ordinaryCalls;
                },
            ],
        ]));
        $bus = new MessageBus([$middleware]);
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hey'))]]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
        $first->fails = false;
        $retry = $receiver->getRejectedEnvelopes()[0]->withoutAll(AckStamp::class)->withoutAll(NoAutoAckStamp::class);
        $receiver = new DummyReceiver([[$retry]]);

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
        $this->assertSame(2, $first->calls);
        $this->assertSame(1, $second->calls);
        $this->assertSame(1, $ordinaryCalls);
    }

    public function testBatchHandlersFlushedDuringAFailedDispatchRunAgainOnRetry()
    {
        $process = static function (array $jobs) {
            foreach ($jobs as [$message, $ack]) {
                $ack->ack($message->getMessage());
            }
        };
        $first = $this->createSynchronousBatchHandler(2, $process);
        $second = $this->createSynchronousBatchHandler(2, $process);
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($first, ['alias' => 'first']),
                new HandlerDescriptor($second, ['alias' => 'second']),
                new HandlerDescriptor(static function (DummyMessage $message) {
                    if ('Bob' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }

                    return 'handler result';
                }, ['alias' => 'handler']),
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[$event->getEnvelope()->getMessage()->getMessage()] = $event->getThrowable();
        });

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(['Hey', 'Bob'], array_keys($failures));
        $this->assertCount(2, $failures['Hey']->getWrappedExceptions());
        $this->assertSame(['handler result'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $failures['Hey']->getEnvelope()->all(HandledStamp::class)));
    }

    public function testRetrySkipsTheHandlerThatSucceededWhenTheDispatchThatFlushedTheBatchFails()
    {
        $batchHandler = $this->createCoordinatedBatchHandler(2, false);
        $failOnFlush = new class implements MiddlewareInterface {
            public bool $fails = true;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $envelope = $stack->next()->handle($envelope, $stack);

                if ($this->fails && $envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Commit failed.');
                }

                return $envelope;
            }
        };
        $ordinaryCalls = 0;
        $bus = new MessageBus([$failOnFlush, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function () use (&$ordinaryCalls) {
                    ++$ordinaryCalls;
                },
            ],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hey'))]]);
        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(1, $receiver->getRejectCount());
        $failOnFlush->fails = false;
        $retry = $receiver->getRejectedEnvelopes()[0]->withoutAll(AckStamp::class)->withoutAll(NoAutoAckStamp::class);
        $receiver = new DummyReceiver([[$retry]]);

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(2, $batchHandler->calls);
        $this->assertSame(1, $ordinaryCalls);
    }

    public function testEveryPendingBatchHandlerIsFlushed()
    {
        $first = $this->createCoordinatedBatchHandler(2, false);
        $second = $this->createCoordinatedBatchHandler(3, false);
        $one = new DummyReceiver([[new Envelope(new DummyMessage('One'))]]);
        $two = new DummyReceiver([[new Envelope(new DummyMessage('Two'))]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($first, ['alias' => 'first', 'from_transport' => 'one']),
                new HandlerDescriptor($second, ['alias' => 'second']),
            ],
        ]))]);
        $dispatcher = new EventDispatcher();
        $runs = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$runs) {
            if (2 === ++$runs) {
                $event->getWorker()->stop();
            }
        });

        (new Worker(['one' => $one, 'two' => $two], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(1, $one->getAcknowledgeCount());
        $this->assertSame(['One', 'One'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $one->getAcknowledgedEnvelopes()[0]->all(HandledStamp::class)));
        $this->assertSame(1, $two->getAcknowledgeCount());
        $this->assertSame(['Two'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $two->getAcknowledgedEnvelopes()[0]->all(HandledStamp::class)));
    }

    public function testMessageStaysPendingForEachBatchHandlerWhileWorkerIsIdle()
    {
        $first = new DummyBatchHandler(batchSize: 3, idleTimeout: 10);
        $second = new class implements BatchHandlerInterface {
            use BatchHandlerTrait;

            public function __invoke(DummyMessage|SecondHandlerDummyMessage $message, ?Acknowledger $ack = null)
            {
                return $this->handle($message, $ack);
            }

            private function getBatchSize(): int
            {
                return 3;
            }

            private function process(array $jobs): void
            {
                foreach ($jobs as [, $ack]) {
                    $ack->ack();
                }
            }
        };
        $receiver = new DummyReceiver([
            [new Envelope($message = new DummyMessage('Hey'))],
            [],
            [new Envelope(new SecondHandlerDummyMessage('Bob'))],
        ]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($first, ['alias' => 'first']), new HandlerDescriptor($second, ['alias' => 'second'])],
            SecondHandlerDummyMessage::class => [new HandlerDescriptor($second, ['alias' => 'second'])],
        ]))]);

        (new Worker([$receiver], $bus, $this->createStoppingDispatcher(4), null, null, new MockClock()))->run();

        $this->assertSame([$message], $first->processedMessages);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    public function testBatchHandlerCannotAcknowledgeAMessageWhoseDispatchFailed()
    {
        $batchHandler = $this->createCoordinatedBatchHandler(2, false);
        $failOnce = new class implements MiddlewareInterface {
            private bool $failed = false;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('Failure after the handlers.');
                }

                return $stack->next()->handle($envelope, $stack);
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [new HandlerDescriptor($batchHandler, ['alias' => 'batch'])]])), $failOnce]);
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('One')), new Envelope(new DummyMessage('Two'))]]);
        $dispatcher = new EventDispatcher();
        $runs = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$runs) {
            if (2 === ++$runs) {
                $event->getWorker()->stop();
            }
        });

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertSame('One', $receiver->getRejectedEnvelopes()[0]->getMessage()->getMessage());
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame('Two', $receiver->getAcknowledgedEnvelopes()[0]->getMessage()->getMessage());
    }

    public function testWorkerReleasesTheEnvelopeOfAHandledMessage()
    {
        $message = new DummyMessage('Hey');
        $handledMessage = \WeakReference::create($message);
        $receiver = new class([new Envelope($message)]) implements ReceiverInterface {
            public function __construct(
                private array $envelopes,
            ) {
            }

            public function get(): iterable
            {
                $envelopes = $this->envelopes;
                $this->envelopes = [];

                return $envelopes;
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };
        unset($message);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                static fn () => null,
                new HandlerDescriptor($this->createCoordinatedBatchHandler(1, false), ['alias' => 'batch']),
            ],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        (new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock()))->run();

        $this->assertNull($handledMessage->get());
    }

    public function testBatchWithAFailedMessageIsFlushedInADispatchOfItsOwn()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $transaction = $this->createTransactionMiddleware();

        $batchHandler = $this->createBatchHandler(static function (array $jobs) use ($transaction) {
            foreach ($jobs as [$message, $ack]) {
                $transaction->pending[] = $message->getMessage();
                $ack->ack('batch result');
            }
        });

        $bus = new MessageBus([$transaction, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function (DummyMessage $message) {
                    if ('Bob' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }
                },
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getEnvelope();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(['Hey', 'Bob'], $transaction->committed);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertCount(1, $failures);
        $this->assertSame(['batch result'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $failures[0]->all(HandledStamp::class)));
    }

    public function testBatchHandlerNackJoinsTheFailureOfTheMessage()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $processed = [];
        $batchHandler = $this->createBatchHandler(static function (array $jobs) use (&$processed) {
            foreach ($jobs as [$message, $ack]) {
                $processed[] = $message->getMessage();
                $ack->nack(new \RuntimeException('Batch failed.'));
            }
        });

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor(static fn () => null, ['alias' => 'before']),
                new HandlerDescriptor($batchHandler),
                static fn () => throw new \RuntimeException('Handler failed.'),
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(['Bob'], $processed);
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertCount(1, $failures);
        $this->assertSame(['Handler failed.', 'Batch failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures[0]->getWrappedExceptions())));
        $this->assertSame(['Closure@before'], \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $failures[0]->getEnvelope()->all(HandledStamp::class)));
    }

    public function testFailedFlushJoinsTheFailureOfTheMessage()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $bus = new class(new HandlerDescriptor(new DummyBatchHandler())) implements MessageBusInterface {
            public function __construct(
                private HandlerDescriptor $batchHandler,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);

                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Flush failed.');
                }

                $envelope->last(AckStamp::class)->ack($envelope->with(new HandledStamp('rolled back', 'other batch handler')));

                throw new HandlerFailedException($envelope->with(new NoAutoAckStamp($this->batchHandler)), ['handler' => new \RuntimeException('Handler failed.')]);
            }
        };

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertCount(1, $failures);
        $this->assertSame(['Handler failed.', 'Flush failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures[0]->getWrappedExceptions())));
        $this->assertSame([], $failures[0]->getEnvelope()->all(HandledStamp::class));
    }

    public function testAcksOfABatchFlushedDuringAFailedDispatchBecomeFailures()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Joe'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $transaction = $this->createTransactionMiddleware();

        $batchHandler = $this->createSynchronousBatchHandler(3, static function (array $jobs) use ($transaction) {
            foreach ($jobs as [$message, $ack]) {
                $transaction->pending[] = $message->getMessage();

                if ('Joe' === $message->getMessage()) {
                    $ack->nack(new \RuntimeException('Batch failed.'));
                } else {
                    $ack->ack('batch result');
                }
            }
        });

        $bus = new MessageBus([$transaction, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function (DummyMessage $message) {
                    if ('Bob' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }
                },
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[$event->getEnvelope()->getMessage()->getMessage()] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame([], $transaction->committed);
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(3, $receiver->getRejectCount());
        $this->assertSame(['Hey', 'Joe', 'Bob'], array_keys($failures));

        $this->assertSame(['Closure'], \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $failures['Hey']->getEnvelope()->all(HandledStamp::class)));
        $this->assertStringContainsString('was flushed during the dispatch of another message, and that dispatch failed.', $failures['Hey']->getMessage());
        $this->assertSame(['Batch failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures['Joe']->getWrappedExceptions())));
    }

    public function testAcksSentDuringAFailedFlushBecomeFailures()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new SecondHandlerDummyMessage('Ho'))],
        ]);

        $throwAfterFlush = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $envelope = $stack->next()->handle($envelope, $stack);

                if ($envelope->last(FlushBatchHandlersStamp::class) && $envelope->getMessage() instanceof SecondHandlerDummyMessage) {
                    throw new \RuntimeException('Flush dispatch failed.');
                }

                return $envelope;
            }
        };

        $bus = new MessageBus([$throwAfterFlush, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler())],
            SecondHandlerDummyMessage::class => [new HandlerDescriptor(new SecondDummyBatchHandler())],
        ]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(['Ho'], \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $receiver->getRejectedEnvelopes()));
    }

    public function testBatchFlushedForAFailedMessageRunsAgainWhenTheFlushFails()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        $throwAfterFirstFlush = new class implements MiddlewareInterface {
            private bool $thrown = false;

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $envelope = $stack->next()->handle($envelope, $stack);

                if (!$this->thrown && $envelope->last(FlushBatchHandlersStamp::class)) {
                    $this->thrown = true;

                    throw new \RuntimeException('Flush dispatch failed.');
                }

                return $envelope;
            }
        };

        $batchHandler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [, $ack]) {
                $ack->ack('batch result');
            }
        });

        $bus = new MessageBus([$throwAfterFirstFlush, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                static function (DummyMessage $message) {
                    if ('Bob' === $message->getMessage()) {
                        throw new \RuntimeException('Handler failed.');
                    }
                },
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[$event->getEnvelope()->getMessage()->getMessage()] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(['Hey', 'Bob'], array_keys($failures));
        $this->assertSame(['Handler failed.', 'Flush dispatch failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures['Bob']->getWrappedExceptions())));
        $this->assertSame([], $failures['Bob']->getEnvelope()->all(HandledStamp::class));
    }

    public function testBatchHandlerThatFailsToFlushRunsAgainOnRetry()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
        ]);

        $batchHandler = $this->createBatchHandler(static function () {
            throw new \RuntimeException('Batch failed.');
        });

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                new HandlerDescriptor(static fn () => 'handler result', ['alias' => 'handler']),
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertCount(1, $failures);
        $this->assertSame(['Batch failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures[0]->getWrappedExceptions())));
        $this->assertSame(['handler result'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $failures[0]->getEnvelope()->all(HandledStamp::class)));
    }

    public function testFailedFlushDropsTheHandledStampOfTheBatchHandlersThatFailed()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
        ]);

        $bus = new class(new HandlerDescriptor(new DummyBatchHandler())) implements MessageBusInterface {
            public function __construct(
                private HandlerDescriptor $batchHandler,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);

                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new HandlerFailedException($envelope, [$this->batchHandler->getName() => new \RuntimeException('Flush failed.')]);
                }

                return $envelope->with(new HandledStamp('handler result', 'handler'), new NoAutoAckStamp($this->batchHandler), HandledStamp::fromDescriptor($this->batchHandler, 1));
            }
        };

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertCount(1, $failures);
        $this->assertSame(['Flush failed.'], \array_map(static fn (\Throwable $e) => $e->getMessage(), array_values($failures[0]->getWrappedExceptions())));
        $this->assertSame(['handler'], \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $failures[0]->getEnvelope()->all(HandledStamp::class)));
        $this->assertSame(['handler'], \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $receiver->getRejectedEnvelopes()[0]->all(HandledStamp::class)));
    }

    public function testFailedFlushDropsTheHandledStampOfTheBatchHandlersThatAMiddlewarePreventedFromRunning()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
        ]);

        $failToBegin = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Database is down.');
                }

                return $stack->next()->handle($envelope, $stack);
            }
        };

        $batchHandler = new DummyBatchHandler();
        $bus = new MessageBus([$failToBegin, new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($batchHandler),
                new HandlerDescriptor(static fn () => 'handler result', ['alias' => 'handler']),
            ],
        ]))]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable()->getMessage();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        // the batch handler still has the message
        $batchHandler->flush(true);

        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertSame(['Database is down.'], $failures);
        $this->assertSame(['handler result'], \array_map(static fn (HandledStamp $stamp) => $stamp->getResult(), $receiver->getRejectedEnvelopes()[0]->all(HandledStamp::class)));
    }

    public function testFailedFlushRejectsTheMessageWhenNoBatchHandlerReported()
    {
        $receiver = new DummyReceiver([
            [new Envelope(new DummyMessage('Hey'))],
        ]);

        $bus = new class(new HandlerDescriptor(new DummyBatchHandler())) implements MessageBusInterface {
            public function __construct(
                private HandlerDescriptor $batchHandler,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);

                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Flush failed.');
                }

                return $envelope->with(new NoAutoAckStamp($this->batchHandler), HandledStamp::fromDescriptor($this->batchHandler, 1));
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
    }

    public function testFlushBatchOnIdle()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
            [],
            [],
        ]);

        $handler = new DummyBatchHandler();

        $clock = new MockClock();
        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]), clock: $clock);

        $bus = new MessageBus([$middleware]);
        $clock = new MockClock();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, $clock) {
            static $i = 0;
            if (1 === ++$i) {
                $this->assertSame(0, $receiver->getAcknowledgeCount());
                $clock->sleep(30);
            } elseif (2 === $i) {
                $event->getWorker()->stop();
                $this->assertSame(1, $receiver->getAcknowledgeCount());
            } else {
                $this->assertSame(0, $receiver->getAcknowledgeCount());
                $clock->sleep(1);
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: $clock);
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
    }

    public function testFlushBatchWithIdleTimeout()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
            new DummyMessage('Bob'),
            new DummyMessage('Hello'),
            new DummyMessage('John'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
            [new Envelope($expectedMessages[1])],
            [new Envelope($expectedMessages[2])],
            [new Envelope($expectedMessages[3])],
        ]);

        $handler = new DummyBatchHandler(batchSize: 5, idleTimeout: 3);

        $clock = new MockClock();
        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]), clock: $clock);

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, $clock) {
            static $i = 0;
            if (6 < ++$i) { // 6 seconds = 4 messages + 3 idle timeout - 1 sec that overlaps (last message)
                $this->assertSame(4, $receiver->getAcknowledgeCount());
                $event->getWorker()->stop();
            } else {
                $this->assertSame(0, $receiver->getAcknowledgeCount());
                $clock->sleep(1);
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: $clock);
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
    }

    public function testFlushBatchWithoutIdleTimeout()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
            [],
        ]);

        $handler = new DummyBatchHandler(idleTimeout: null);

        $clock = new MockClock();
        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]), clock: $clock);

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, $clock) {
            static $i = 0;
            if (2 < ++$i) {
                $event->getWorker()->stop();
            }
            $this->assertSame(0, $receiver->getAcknowledgeCount());
            $clock->sleep(1);
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: $clock);
        $worker->run();

        $this->assertSame(1, $receiver->getAcknowledgeCount());

        $this->assertSame($expectedMessages, $handler->processedMessages);
    }

    #[TestWith([2, 2])]
    #[TestWith([35, 30])]
    public function testSkippedIdleFlushIsForcedOnStopOrAfterInactivity(int $timeLimit, int $expectedTime)
    {
        $clock = new MockClock('@0');
        $handler = new class($clock) extends DummyBatchHandler {
            public array $flushedAt = [];

            public function __construct(private MockClock $clock)
            {
                parent::__construct();
            }

            public function flush(bool $force): void
            {
                if ($force) {
                    $this->flushedAt[] = $this->clock->now()->getTimestamp();
                    parent::flush(true);
                }
            }
        };
        $receiver = new DummyReceiver([[new Envelope(new DummyMessage('Hey'))]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [$handler]]))]);

        try {
            (new Worker([$receiver], $bus, null, null, null, $clock))->run(['time_limit' => $timeLimit]);

            $this->assertSame([$expectedTime], $handler->flushedAt);
            $this->assertSame(1, $receiver->getAcknowledgeCount());
        } finally {
            $handler->flush(true);
        }
    }

    #[TestWith([false, 0])]
    #[TestWith([true, 30])]
    public function testCompletedBatchKeepsTheOtherMessagesOfTheHandlerPending(bool $skipIdleFlush, int $expectedTime)
    {
        $clock = new MockClock('@0');
        // completes a batch for each pair of equal messages
        $handler = new class($clock, $skipIdleFlush) implements BatchHandlerInterface {
            public array $handled = [];
            private array $jobs = [];

            public function __construct(
                private MockClock $clock,
                private bool $skipIdleFlush,
            ) {
            }

            public function __invoke(DummyMessage $message, ?Acknowledger $ack = null): int
            {
                $this->jobs[$message->getMessage()][] = $ack;
                if (2 === \count($this->jobs[$message->getMessage()])) {
                    $this->process($message->getMessage());
                }

                return \count($this->jobs);
            }

            public function flush(bool $force): void
            {
                if ($force || !$this->skipIdleFlush) {
                    \array_map($this->process(...), array_keys($this->jobs));
                }
            }

            private function process(string $key): void
            {
                foreach ($this->jobs[$key] as $ack) {
                    $ack->ack();
                    $this->handled[] = [$key, $this->clock->now()->getTimestamp()];
                }
                unset($this->jobs[$key]);
            }
        };
        $receiver = new DummyReceiver(\array_map(static fn ($key) => [new Envelope(new DummyMessage($key))], ['a', 'b', 'b']));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [$handler]]))]);

        try {
            (new Worker([$receiver], $bus, null, null, null, $clock))->run(['time_limit' => 35]);

            $this->assertSame([['b', 0], ['b', 0], ['a', $expectedTime]], $handler->handled);
            $this->assertSame(3, $receiver->getAcknowledgeCount());
        } finally {
            $handler->flush(true);
        }
    }

    public function testFlushBatchOnStop()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
        ]);

        $handler = new DummyBatchHandler(idleTimeout: null);

        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]));

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver) {
            $event->getWorker()->stop();
            $this->assertSame(0, $receiver->getAcknowledgeCount());
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
    }

    public function testFlushMultipleBatchOnStop()
    {
        $expectedMessages = [
            new DummyMessage('Hey'),
        ];

        $secondHandlerExpectedMessages = [
            new SecondHandlerDummyMessage('Ho'),
        ];

        $receiver = new DummyReceiver([
            [new Envelope($expectedMessages[0])],
        ]);

        $secondHandlerReceiver = new DummyReceiver([
            [new Envelope($secondHandlerExpectedMessages[0])],
        ]);

        $handler = new DummyBatchHandler();
        $secondHandler = new SecondDummyBatchHandler();

        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
            SecondHandlerDummyMessage::class => [new HandlerDescriptor($secondHandler)],
        ]));

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, $secondHandlerReceiver) {
            static $i = 0;
            if (1 < ++$i) {
                $event->getWorker()->stop();
            }

            $this->assertSame(0, $receiver->getAcknowledgeCount());
            $this->assertSame(0, $secondHandlerReceiver->getAcknowledgeCount());
        });

        $worker = new Worker(['first' => $receiver, 'second' => $secondHandlerReceiver], $bus, $dispatcher, clock: new MockClock());
        $worker->run();

        $this->assertSame($expectedMessages, $handler->processedMessages);
        $this->assertSame($secondHandlerExpectedMessages, $secondHandler->processedMessages);
    }

    public function testBatchFlushOnInactivityWhileWorkerIsBusy()
    {
        $batchHandler = new LargeBatchHandler();

        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($batchHandler)],
            SecondHandlerDummyMessage::class => [new HandlerDescriptor(static function (SecondHandlerDummyMessage $message) {})],
        ]));

        $bus = new MessageBus([$middleware]);
        $clock = new MockClock('2024-01-01 00:00:00+00:00');

        // 1 batch message, then 34 non-batch messages keeping the worker busy.
        // The batch handler requires 100 messages to flush on its own,
        // so shouldFlush() never triggers. The worker is never idle either.
        $envelopes = [[new Envelope(new DummyMessage('batch'))]];
        for ($i = 0; $i < 34; ++$i) {
            $envelopes[] = [new Envelope(new SecondHandlerDummyMessage('regular'.$i))];
        }
        $receiver = new DummyReceiver($envelopes);

        $loopCount = 0;
        $flushedAtLoop = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($clock, &$loopCount, &$flushedAtLoop, $batchHandler) {
            ++$loopCount;
            $clock->sleep(1);

            if ($batchHandler->processedMessages) {
                $flushedAtLoop ??= $loopCount;
            }

            if (43 <= $loopCount) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, clock: $clock);
        $worker->run();

        // The batch message was received at t=0, then only non-batch messages arrived.
        // After 30s of batch inactivity, the worker should force-flush.
        $this->assertNotNull($flushedAtLoop, 'Batch should have been flushed after inactivity timeout');
        $this->assertGreaterThanOrEqual(30, $flushedAtLoop);
        $this->assertLessThanOrEqual(33, $flushedAtLoop);
        $this->assertSame(['batch'], \array_map(static fn ($m) => $m->getMessage(), $batchHandler->processedMessages));
    }

    public function testFlushRemovesNoAutoAckStampOnException()
    {
        $envelope = new Envelope(new DummyMessage('Test'));
        $receiver = new DummyReceiver([[$envelope]]);

        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Flush failed');
                }

                return $envelope;
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            static $calls = 0;
            if (++$calls >= 2) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker(['transport' => $receiver], $bus, $dispatcher, clock: new MockClock());

        $dummyHandler = new DummyBatchHandler();
        $envelopeWithNoAutoAck = $envelope->with(new NoAutoAckStamp(new HandlerDescriptor($dummyHandler)));
        $acked = false;
        $unacks = new DeferredBatchMessageQueue();
        $unacks->add($dummyHandler, 'transport', $envelopeWithNoAutoAck, $acked, 0.0);
        (new \ReflectionProperty($worker, 'unacks'))->setValue($worker, $unacks);
        $receipts = new \WeakMap();
        $receipts[$envelopeWithNoAutoAck->last(NoAutoAckStamp::class)] = new \stdClass();
        (new \ReflectionProperty($worker, 'batchReceipts'))->setValue($worker, $receipts);

        $worker->run();

        $this->assertSame(1, $receiver->getRejectCount());
        $rejectedEnvelopes = $receiver->getRejectedEnvelopes();
        $this->assertCount(1, $rejectedEnvelopes);
        $rejectedEnvelope = $rejectedEnvelopes[0];
        $this->assertNull($rejectedEnvelope->last(NoAutoAckStamp::class));
    }

    public function testGcCollectCyclesIsCalledOnIdleWorker()
    {
        $apiMessage = new DummyMessage('API');

        $receiver = new DummyReceiver([[new Envelope($apiMessage)]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ResetMemoryUsageListener());
        $before = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use (&$before) {
            static $i = 0;

            $after = gc_status()['runs'];
            if (0 === $i) {
                $this->assertFalse($event->isWorkerIdle());
                $this->assertSame(0, $after - $before);
            } elseif (1 === $i) {
                $this->assertTrue($event->isWorkerIdle());
                $this->assertSame(1, $after - $before);
            } elseif (3 === $i) {
                // Wait a few idle phases before stopping.
                $this->assertSame(1, $after - $before);
                $event->getWorker()->stop();
            }

            ++$i;
        }, \PHP_INT_MIN);

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher);

        gc_collect_cycles();
        $before = gc_status()['runs'];

        $worker->run([
            'sleep' => 0,
        ]);
    }

    public function testMemoryUsageIsResetOnMessageHandle()
    {
        $apiMessage = new DummyMessage('API');

        $receiver = new DummyReceiver([[new Envelope($apiMessage)]]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ResetMemoryUsageListener());
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        // Allocate and deallocate 4 MB. The use of random_int() is to
        // prevent compile-time optimization.
        $memory = str_repeat(random_int(0, 1), 4 * 1024 * 1024);
        unset($memory);

        $before = memory_get_peak_usage();

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher);
        $worker->run();

        // This should be roughly 4 MB smaller than $before.
        $after = memory_get_peak_usage();

        $this->assertLessThan($before, $after);
    }

    public function testKeepaliveTracksEachDeliveryOfTheSameEnvelope()
    {
        $envelope = new Envelope(new DummyMessage('Hey'));
        $receiver = new DummyKeepaliveReceiver([[$envelope, $envelope]]);
        $handler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [$message, $ack]) {
                $ack->ack();
            }
        });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        $keepalives = [];
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver, &$keepalives) {
            $event->getWorker()->keepalive(2);
            $keepalives[] = $receiver->keepaliveEnvelopes;
            $receiver->keepaliveEnvelopes = [];

            if (2 === \count($keepalives)) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([[$envelope, $envelope], [$envelope, $envelope]], $keepalives);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    #[DataProvider('provideKeepaliveDeliveryOutcomes')]
    public function testSettlingOneDeliveryKeepsAnotherDeliveryOfTheSameMessageAlive(?\Throwable $error, bool $retry)
    {
        $envelope = new Envelope(new DummyMessage('Hey'));
        $receiver1 = new DummyKeepaliveReceiver([[$envelope]]);
        $receiver2 = new DummyKeepaliveReceiver([[$envelope]]);
        $handler = new class($error) implements BatchHandlerInterface {
            private array $acks = [];

            public function __construct(private ?\Throwable $error)
            {
            }

            public function __invoke(DummyMessage $message, ?Acknowledger $ack = null): int
            {
                $this->acks[] = $ack;
                if (2 === \count($this->acks)) {
                    $first = array_shift($this->acks);
                    if (null === $this->error) {
                        $first->ack();
                    } else {
                        $first->nack($this->error);
                    }
                }

                return \count($this->acks);
            }

            public function flush(bool $force): void
            {
                foreach ($this->acks as $ack) {
                    $ack->ack();
                }
                $this->acks = [];
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        if ($retry) {
            $sender = $this->createMock(SenderInterface::class);
            $sender->expects($this->once())->method('send')->willReturnArgument(0);
            $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['a' => static fn () => $sender]), new ServiceLocator(['a' => static fn () => new MultiplierRetryStrategy()])));
        }
        $keepalives = [];
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver1, $receiver2, &$keepalives) {
            $event->getWorker()->keepalive(2);
            $keepalives[] = [$receiver1->keepaliveEnvelopes, $receiver2->keepaliveEnvelopes];
            $receiver1->keepaliveEnvelopes = $receiver2->keepaliveEnvelopes = [];

            if (2 === \count($keepalives)) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker(['a' => $receiver1, 'b' => $receiver2], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([[[$envelope], []], [[], [$envelope]]], $keepalives);
        $this->assertSame([], $receiver1->keepaliveEnvelopes);
        $this->assertSame([], $receiver2->keepaliveEnvelopes);
        $this->assertSame(null === $error || $retry ? 1 : 0, $receiver1->getAcknowledgeCount());
        $this->assertSame(null !== $error && !$retry ? 1 : 0, $receiver1->getRejectCount());
        $this->assertSame(1, $receiver2->getAcknowledgeCount());
    }

    public static function provideKeepaliveDeliveryOutcomes(): iterable
    {
        yield 'handled' => [null, false];
        yield 'failed' => [new \RuntimeException('Batch failed.'), false];
        yield 'retried' => [new \RuntimeException('Retry the batch.'), true];
    }

    public function testKeepaliveIsRemovedWhenMiddlewareReplacesTheMessage()
    {
        $receiver = new DummyKeepaliveReceiver([[new Envelope(new DummyMessage('Hey'))]]);
        $bus = new MessageBus([new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                return new Envelope(new DummyMessage('Changed'));
            }
        }]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame('Changed', $receiver->getAcknowledgedEnvelopes()[0]->getMessage()->getMessage());
    }

    public function testRejectingRedeliveryKeepsAnotherDeliveryOfTheSameMessageAlive()
    {
        $envelope = new Envelope(new DummyMessage('Hey'));
        $receiver = new DummyKeepaliveReceiver([[$envelope, $envelope]]);
        $handler = $this->createBatchHandler(static function (array $jobs) {
            foreach ($jobs as [$message, $ack]) {
                $ack->ack();
            }
        });
        $bus = new MessageBus([
            new class implements MiddlewareInterface {
                private int $calls = 0;

                public function handle(Envelope $envelope, StackInterface $stack): Envelope
                {
                    if (2 === ++$this->calls) {
                        throw new RejectRedeliveredMessageException('Redelivered.');
                    }

                    return $stack->next()->handle($envelope, $stack);
                }
            },
            new HandleMessageMiddleware(new HandlersLocator([
                DummyMessage::class => [new HandlerDescriptor($handler)],
            ])),
        ]);
        $dispatcher = new EventDispatcher();
        $keepalives = [];
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver, &$keepalives) {
            $event->getWorker()->keepalive(2);
            $keepalives[] = $receiver->keepaliveEnvelopes;
            $receiver->keepaliveEnvelopes = [];

            if (2 === \count($keepalives)) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([[$envelope, $envelope], [$envelope]], $keepalives);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(1, $receiver->getRejectCount());
    }

    public function testKeepaliveIsRemovedAfterFailedFlushWithoutAckStamp()
    {
        $receiver = new DummyKeepaliveReceiver([[new Envelope(new DummyMessage('Hey'))]]);
        $bus = new MessageBus([new class(new HandlerDescriptor(new DummyBatchHandler())) implements MiddlewareInterface {
            public function __construct(private HandlerDescriptor $batchHandler)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if ($envelope->last(FlushBatchHandlersStamp::class)) {
                    throw new \RuntimeException('Flush failed.');
                }

                return new Envelope(new DummyMessage('Changed'), [new NoAutoAckStamp($this->batchHandler)]);
            }
        }]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(1, $receiver->getRejectCount());
        $this->assertSame('Changed', $receiver->getRejectedEnvelopes()[0]->getMessage()->getMessage());
    }

    public function testKeepaliveTracksEachParallelDeliveryWhileTheWorkerWaitsForAChannel()
    {
        $envelope = new Envelope(new DummyMessage('Hey'));
        $receiver = new DummyKeepaliveReceiver([[$envelope, $envelope]]);
        $channel = new class implements Channel {
            private array $queue = [];
            private ?DeferredFuture $waiter = null;

            public function push(mixed $response): void
            {
                if ($waiter = $this->waiter) {
                    $this->waiter = null;
                    $waiter->complete($response);
                } else {
                    $this->queue[] = $response;
                }
            }

            public function send(mixed $data): void
            {
            }

            public function receive(?Cancellation $cancellation = null): mixed
            {
                if ($this->queue) {
                    return array_shift($this->queue);
                }

                $keepAlive = EventLoop::repeat(60, static fn () => null);
                $this->waiter = new DeferredFuture();

                try {
                    return $this->waiter->getFuture()->await($cancellation);
                } finally {
                    EventLoop::cancel($keepAlive);
                }
            }

            public function close(): void
            {
            }

            public function isClosed(): bool
            {
                return false;
            }

            public function onClose(\Closure $onClose): void
            {
            }
        };
        $strategy = new ParallelExecutionStrategy($this->console);
        (new \ReflectionProperty($strategy, 'channels'))->setValue($strategy, [spl_object_id($channel) => $channel]);

        $dispatcher = new EventDispatcher();
        $keepalives = [];
        $handled = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($receiver, $channel, $envelope, &$keepalives, &$handled) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->keepalive(2);
                $keepalives[] = $receiver->keepaliveEnvelopes;
                $receiver->keepaliveEnvelopes = [];
                $channel->push(new HandledEnvelopeMessage(1, $envelope, null));
                $event->getWorker()->stop();
            } elseif (1 === ++$handled) {
                $channel->push(new DeferredEnvelopeMessage(1));
            } else {
                // the delay lets the flush that follows the dispatch pass, so that the worker reads this result while it waits for a free channel
                EventLoop::delay(0.05, static fn () => $channel->push(new HandledEnvelopeMessage(2, $envelope, null)));
            }
        });

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, null, new MockClock(), $strategy);
        $worker->run();
        $worker->keepalive(2);

        $this->assertSame([[$envelope], []], [$keepalives[0], $receiver->keepaliveEnvelopes]);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testKeepalive()
    {
        ClockMock::withClockMock(false);

        $expectedEnvelopes = [
            new Envelope(new DummyMessage('Hey')),
            new Envelope(new DummyMessage('Bob')),
        ];

        $receiver = new DummyKeepaliveReceiver([
            [$expectedEnvelopes[0]],
            [$expectedEnvelopes[1]],
        ]);

        $handler = new DummyBatchHandler(3);

        $middleware = new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]));

        $bus = new MessageBus([$middleware]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver) {
            static $i = 0;
            if (1 < ++$i) {
                $event->getWorker()->stop();
                $this->assertSame(2, $receiver->getAcknowledgeCount());
            } else {
                $this->assertSame(0, $receiver->getAcknowledgeCount());
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());

        try {
            $oldAsync = pcntl_async_signals(true);
            pcntl_signal(\SIGALRM, static fn () => $worker->keepalive(2));
            pcntl_alarm(2);

            $worker->run();
        } finally {
            pcntl_async_signals($oldAsync);
            pcntl_signal(\SIGALRM, \SIG_DFL);
        }

        $this->assertCount(2, $receiver->keepaliveEnvelopes);
        $this->assertSame($expectedEnvelopes, $receiver->keepaliveEnvelopes);

        $receiver->keepaliveEnvelopes = [];
        $worker->keepalive(2);

        $this->assertCount(0, $receiver->keepaliveEnvelopes);
    }

    public function testBatchKeepaliveIncludesWaitingMessagesUntilTheyAreAcknowledged()
    {
        $first = new Envelope(new DummyMessage('first'));
        $second = new Envelope(new DummyMessage('second'));
        $receiver = $this->createMock(BatchKeepaliveReceiverInterface::class);
        $receiver->method('get')->willReturn([$first, $second]);
        $receiver->expects($this->once())->method('keepaliveBatch')->with([$first, $second], 5);
        $receiver->expects($this->once())->method('keepalive')->with($second, 5);

        $dispatcher = $this->createStoppingDispatcher(2);
        $worker = new Worker([$receiver], new MessageBus(), $dispatcher, null, null, new MockClock());
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static fn () => $worker->keepalive(5));
        $worker->run(['fetch_size' => 2]);
        $worker->keepalive(5);
    }

    public function testFailedBatchKeepaliveDoesNotPreventKeepingAnotherReceiverAlive()
    {
        $first = new Envelope(new DummyMessage('first'));
        $second = new Envelope(new DummyMessage('second'));
        $receiver = $this->createMock(BatchKeepaliveReceiverInterface::class);
        $receiver->method('get')->willReturn([$first], [$second], []);
        $receiver->expects($this->once())->method('keepaliveBatch')->with([$first, $second], 2)->willThrowException(new TransportException('Connection lost.'));
        $receiver->expects($this->never())->method('keepalive');
        $third = new Envelope(new DummyMessage('third'));
        $other = new DummyKeepaliveReceiver([[$third]]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Keepalive request failed: {error}');

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler(null, 3))],
        ]))]);
        $dispatcher = $this->createStoppingDispatcher(3);
        $worker = new Worker(['first' => $receiver, 'second' => $other], $bus, $dispatcher, $logger, null, new MockClock());
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) use ($worker) {
            if ('second' === $event->getReceiverName()) {
                $worker->keepalive(2);
            }
        });
        $worker->run();

        $this->assertSame([$third], $other->keepaliveEnvelopes);
    }

    public function testKeepaliveIsSentForTheFetchedMessagesThatWaitForTheirTurn()
    {
        $first = new Envelope(new DummyMessage('Hey'));
        $second = new Envelope(new DummyMessage('Bob'));
        $receiver = new DummyKeepaliveReceiver([[$first, $second]]);

        $keepalives = [];
        $worker = null;
        $handler = static function () use ($receiver, &$keepalives, &$worker) {
            $worker->keepalive(2);
            $keepalives[] = $receiver->keepaliveEnvelopes;
            $receiver->keepaliveEnvelopes = [];
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);
        $worker->keepalive(2);

        $this->assertSame([[$first, $second], [$second]], $keepalives);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    public function testConnectionKeepaliveReceiverIsReadOnlyWhenTheWorkerIsReadyForTheNextMessage()
    {
        $first = new Envelope(new DummyMessage('Hey'));
        $second = new Envelope(new DummyMessage('Bob'));
        $fetched = [];
        $batch = (static function () use ($first, $second, &$fetched) {
            foreach ([$first, $second] as $envelope) {
                $fetched[] = $envelope;
                yield $envelope;
            }
        })();
        $receiver = new class([$batch]) extends DummyKeepaliveReceiver implements ConnectionKeepaliveReceiverInterface {
        };

        $keepalives = [];
        $worker = null;
        $handler = static function () use ($receiver, &$fetched, &$keepalives, &$worker) {
            $worker->keepalive(2);
            $keepalives[] = [$fetched, $receiver->keepaliveEnvelopes];
            $receiver->keepaliveEnvelopes = [];
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($handler)],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);
        $worker->keepalive(2);

        $this->assertSame([[[$first], [$first]], [[$first, $second], [$second]]], $keepalives);
        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(2, $receiver->getAcknowledgeCount());
    }

    #[DataProvider('provideConnectionKeepaliveReceivers')]
    public function testConnectionKeepaliveIsSentWhileTheWorkerWaitsForTheRateLimiter(\Closure $createReceiver)
    {
        ClockMock::register(Reservation::class);
        ClockMock::register(InMemoryStorage::class);

        $envelope = new Envelope(new DummyMessage('Hey'));
        $receiver = $createReceiver([$envelope]);
        $rateLimiterFactory = new RateLimiterFactory(['id' => 'transport', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
        $rateLimiterFactory->create()->consume();

        $worker = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerRateLimitedEvent::class, static function () use (&$worker) {
            // what the alarm does while the worker waits for a token
            $worker->keepalive(2);
        });

        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, null, ['transport' => $rateLimiterFactory], new MockClock());
        $worker->run();

        $this->assertSame([$envelope], $receiver->keepaliveEnvelopes);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public static function provideConnectionKeepaliveReceivers(): iterable
    {
        yield 'a receiver' => [static fn (array $envelopes) => new class([$envelopes]) extends DummyKeepaliveReceiver implements ConnectionKeepaliveReceiverInterface {
        }];
        yield 'a releasable receiver' => [static fn (array $envelopes) => new class([$envelopes]) extends DummyReleasableKeepaliveReceiver implements ConnectionKeepaliveReceiverInterface {
        }];
    }

    public function testKeepaliveIsNotSentForTheFetchedMessagesThatAStoppedWorkerLeaves()
    {
        $receiver = new DummyKeepaliveReceiver([[new Envelope(new DummyMessage('Hey')), new Envelope(new DummyMessage('Bob'))]]);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function () {})],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            $event->getWorker()->stop();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run(['fetch_size' => 2]);
        $worker->keepalive(2);

        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
    }

    public function testKeepaliveIsNotSentForTheFetchedMessagesThatAFailedWorkerLeaves()
    {
        $receiver = new class([[new Envelope(new DummyMessage('Hey')), new Envelope(new DummyMessage('Bob'))]]) extends DummyKeepaliveReceiver {
            public function ack(Envelope $envelope): void
            {
                throw new TransportException('Could not acknowledge the message.');
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function () {})],
        ]))]);

        $worker = new Worker([$receiver], $bus, new EventDispatcher(), null, null, new MockClock());

        try {
            $worker->run(['fetch_size' => 2]);
            $this->fail('The worker should fail when the message cannot be acknowledged.');
        } catch (TransportException) {
        }

        $worker->keepalive(2);

        $this->assertSame([], $receiver->keepaliveEnvelopes);
    }

    public function testKeepaliveIsNotSentForAMessageThatIsNotHandled()
    {
        $receiver = new DummyKeepaliveReceiver([
            $envelopes = [new Envelope(new DummyMessage('Hey')), new Envelope(new DummyMessage('Bob'))],
        ]);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, function (WorkerMessageReceivedEvent $event) use ($receiver, &$worker, &$envelopes) {
            $event->shouldHandle(false);

            $worker->keepalive(2);
            $this->assertSame($envelopes, $receiver->keepaliveEnvelopes);
            $this->assertSame($envelopes[0], $event->getEnvelope());
            array_shift($envelopes);
            $receiver->keepaliveEnvelopes = [];
        });
        $received = 0;
        $dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, &$received, &$envelopes) {
            $event->getWorker()->keepalive(2);
            $this->assertSame($envelopes, $receiver->keepaliveEnvelopes);
            $receiver->keepaliveEnvelopes = [];

            if (2 === ++$received) {
                $event->getWorker()->stop();
            }
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, null, null, new MockClock());
        $worker->run();

        $worker->keepalive(2);

        $this->assertSame([], $receiver->keepaliveEnvelopes);
        $this->assertSame(0, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAFailingKeepaliveDoesNotStopTheWorker()
    {
        ClockMock::withClockMock(false);

        $receiver = new ThrowingKeepaliveReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);
        // the alarm lands while the worker polls, with the first message still held by the batch
        $receiver->raiseAlarmOnGet = true;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('warning')->with('Keepalive request failed: {error}');

        $worker = new Worker([$receiver], $this->createBatchBus(), $this->createStoppingDispatcher(2), $logger, clock: new MockClock());

        $this->runWithKeepaliveOnAlarm($worker);

        $this->assertSame(2, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAFailingKeepaliveIsNotChargedToTheMessageBeingHandled()
    {
        ClockMock::withClockMock(false);

        $receiver = new ThrowingKeepaliveReceiver([[new Envelope(new DummyMessage('Hey'))]]);

        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function () {
                // the alarm lands in the middle of the handler, which is what keepalive is for
                posix_kill(posix_getpid(), \SIGALRM);
                usleep(1000);
            })],
        ]))]);

        $failures = [];
        $dispatcher = $this->createStoppingDispatcher(1);
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = $event->getThrowable()->getMessage();
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());

        $this->runWithKeepaliveOnAlarm($worker);

        $this->assertSame([], $failures);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAFailingKeepaliveIsNotChargedToTheBatchBeingFlushed()
    {
        ClockMock::withClockMock(false);

        $receiver = new ThrowingKeepaliveReceiver([
            [new Envelope(new DummyMessage('Hey'))],
            [new Envelope(new DummyMessage('Bob'))],
        ]);

        // the batch takes long enough for the alarm to land inside its flush
        $worker = new Worker([$receiver], $this->createBatchBus(3), $this->createStoppingDispatcher(2), clock: new MockClock());

        $this->runWithKeepaliveOnAlarm($worker, 2);

        $this->assertSame(2, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    public function testAFailingAckIsNotReportedAsAHandlingFailure()
    {
        $receiver = new ThrowingAckReceiver([[new Envelope(new DummyMessage('Hey'))]]);

        $handlerCalls = 0;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(static function () use (&$handlerCalls) {
                ++$handlerCalls;
            })],
        ]))]);

        $events = [];
        $dispatcher = $this->createStoppingDispatcher(1);
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function () use (&$events) {
            $events[] = WorkerMessageHandledEvent::class;
        });
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function () use (&$events) {
            $events[] = WorkerMessageFailedEvent::class;
        });

        $worker = new Worker([$receiver], $bus, $dispatcher, clock: new MockClock());
        $failure = null;

        try {
            $worker->run();
        } catch (TransportException $failure) {
        }

        $this->assertInstanceOf(TransportException::class, $failure);
        $this->assertSame('Could not acknowledge the message.', $failure->getMessage());

        $this->assertSame(1, $handlerCalls);
        $this->assertSame([WorkerMessageHandledEvent::class], $events);
        $this->assertSame(1, $receiver->getAcknowledgeCount());
        $this->assertSame(0, $receiver->getRejectCount());
    }

    private function createBatchBus(?int $delay = null): MessageBus
    {
        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor(new DummyBatchHandler($delay))],
        ]))]);
    }

    private function createStoppingDispatcher(int $afterRunningEvents): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use ($afterRunningEvents) {
            static $i = 0;
            if ($afterRunningEvents <= ++$i) {
                $event->getWorker()->stop();
            }
        });

        return $dispatcher;
    }

    private function runWithKeepaliveOnAlarm(Worker $worker, int $alarm = 0): void
    {
        $previousHandler = pcntl_signal_get_handler(\SIGALRM);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, static fn () => $worker->keepalive(2));

        if ($alarm) {
            pcntl_alarm($alarm);
        }

        try {
            $worker->run();
        } finally {
            pcntl_alarm(0);
            pcntl_async_signals($previousAsync);
            pcntl_signal(\SIGALRM, $previousHandler);
        }
    }

    private function createTransactionMiddleware(): MiddlewareInterface
    {
        // like doctrine_transaction: rolls back on failure and strips the handled stamps
        return new class implements MiddlewareInterface {
            public array $pending = [];
            public array $committed = [];

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                try {
                    $envelope = $stack->next()->handle($envelope, $stack);
                    array_push($this->committed, ...$this->pending);

                    return $envelope;
                } catch (HandlerFailedException $e) {
                    throw new HandlerFailedException($e->getEnvelope()->withoutAll(HandledStamp::class), $e->getWrappedExceptions());
                } finally {
                    $this->pending = [];
                }
            }
        };
    }

    private function createCoordinatedBatchHandler(int $batchSize, bool $fails): BatchHandlerInterface
    {
        return new class($batchSize, $fails) implements BatchHandlerInterface {
            use BatchHandlerTrait;

            public int $calls = 0;

            public function __construct(
                private int $batchSize,
                public bool $fails,
            ) {
            }

            public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
            {
                ++$this->calls;

                return $this->handle($message, $ack);
            }

            private function getBatchSize(): int
            {
                return $this->batchSize;
            }

            private function getIdleTimeout(): ?int
            {
                return null;
            }

            private function process(array $jobs): void
            {
                foreach ($jobs as [$message, $ack]) {
                    if ($this->fails) {
                        $ack->nack(new \RuntimeException('Batch failed.'));
                    } else {
                        $ack->ack($message->getMessage());
                    }
                }
            }
        };
    }

    /**
     * Creates a batch handler that processes its batch during the dispatch of the message that fills it, as the batch handlers that don't defer their flush do.
     */
    private function createSynchronousBatchHandler(int $batchSize, \Closure $process): BatchHandlerInterface
    {
        return new class($batchSize, $process) implements BatchHandlerInterface {
            private array $jobs = [];

            public function __construct(
                private int $batchSize,
                private \Closure $process,
            ) {
            }

            public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
            {
                $this->jobs[] = [$message, $ack];

                if (\count($this->jobs) < $this->batchSize) {
                    return \count($this->jobs);
                }

                $this->flush(true);

                return 0;
            }

            public function flush(bool $force): void
            {
                if ($force && $jobs = $this->jobs) {
                    $this->jobs = [];
                    ($this->process)($jobs);
                }
            }
        };
    }

    private function createBatchHandler(\Closure $process): BatchHandlerInterface
    {
        return new class($process) implements BatchHandlerInterface {
            use BatchHandlerTrait;

            public function __construct(
                private \Closure $process,
            ) {
            }

            public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
            {
                return $this->handle($message, $ack);
            }

            private function getBatchSize(): int
            {
                return 3;
            }

            private function getIdleTimeout(): ?int
            {
                return null;
            }

            private function process(array $jobs): void
            {
                ($this->process)($jobs);
            }
        };
    }

    #[DataProvider('provideSkippedSleeps')]
    public function testIdleWorkerPollsAgainInsteadOfSleepingWhenAListenerSkipsTheSleep(bool $skipSleep, float $expectedElapsed)
    {
        $clock = new MockClock();
        $idleEvents = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$idleEvents, $clock, $skipSleep) {
            if (!$event->isWorkerIdle()) {
                return;
            }

            if (2 <= ++$idleEvents) {
                $event->getWorker()->stop();

                return;
            }

            // a listener that blocks until a message is available, like the PostgreSQL LISTEN/NOTIFY one, and returns early
            $clock->sleep(0.2);

            if ($skipSleep) {
                $event->skipSleep();
            }
        });

        $receiver = new DummyReceiver([]);
        $worker = new Worker(['transport' => $receiver], new MessageBus(), $dispatcher, clock: $clock);
        $now = $clock->now();
        $start = $now->getTimestamp() + $now->getMicrosecond() / 1e6;
        $worker->run(['sleep' => 1000000]);
        $now = $clock->now();

        $this->assertSame(2, $idleEvents);
        $this->assertEqualsWithDelta($expectedElapsed, $now->getTimestamp() + $now->getMicrosecond() / 1e6 - $start, 0.001);
    }

    public static function provideSkippedSleeps(): iterable
    {
        yield 'the listener skips the sleep: the receivers are polled right away' => [true, 0.2];
        yield 'the listener does not skip the sleep: the worker sleeps the rest of its idle timeout' => [false, 1.0];
    }
}

class PausingExecutionStrategy implements MessageExecutionStrategyInterface
{
    public array $executed = [];
    private array $inFlight = [];

    public function execute(Envelope $envelope, string $transportName, callable $onHandled): void
    {
        $this->executed[] = $envelope->getMessage()->getMessage();
        $this->inFlight[] = [$envelope, $transportName];
    }

    public function shouldPauseConsumption(): bool
    {
        return (bool) $this->inFlight;
    }

    public function wait(callable $onHandled, ?float $timeout = null): bool
    {
        return $this->flush($onHandled);
    }

    public function flush(callable $onHandled, bool|float $force = false): bool
    {
        if (!$this->inFlight) {
            return false;
        }

        foreach ($this->inFlight as [$envelope, $transportName]) {
            $acked = false;
            $onHandled($envelope, $transportName, $acked, null);
        }
        $this->inFlight = [];

        return true;
    }

    public function shutdown(): void
    {
    }
}

class AppendableReceiver implements ReceiverInterface
{
    public array $acked = [];

    public function __construct(
        public array $queue = [],
    ) {
    }

    public function get(/* int $fetchSize = 1 */): iterable
    {
        return array_splice($this->queue, 0, \func_num_args() > 0 ? func_get_arg(0) : 1);
    }

    public function ack(Envelope $envelope): void
    {
        $this->acked[] = $envelope->getMessage()->getMessage();
    }

    public function reject(Envelope $envelope): void
    {
    }
}

class FollowUpBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public function __construct(
        private AppendableReceiver $receiver,
    ) {
    }

    public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
    {
        return $this->handle($message, $ack);
    }

    private function getIdleTimeout(): ?int
    {
        return null;
    }

    private function process(array $jobs): void
    {
        foreach ($jobs as [$job, $ack]) {
            if ('first' === $job->getMessage()) {
                $this->receiver->queue[] = new Envelope(new DummyMessage('follow-up'));
            }

            $ack->ack();
        }
    }
}

class DeferringExecutionStrategy implements MessageExecutionStrategyInterface
{
    private array $inFlight = [];

    public function __construct(
        private \Closure $handler,
    ) {
    }

    public function execute(Envelope $envelope, string $transportName, callable $onHandled): void
    {
        $this->inFlight[] = [$envelope, $transportName];
    }

    public function shouldPauseConsumption(): bool
    {
        return false;
    }

    public function wait(callable $onHandled, ?float $timeout = null): bool
    {
        return false;
    }

    public function flush(callable $onHandled, bool|float $force = false): bool
    {
        if (true !== $force || !$this->inFlight) {
            return false;
        }

        foreach (array_splice($this->inFlight, 0) as [$envelope, $transportName]) {
            ($this->handler)($envelope);
            $acked = false;
            $onHandled($envelope, $transportName, $acked, null);
        }

        return true;
    }

    public function shutdown(): void
    {
    }
}

class ThrowingKeepaliveReceiver extends DummyReceiver implements KeepaliveReceiverInterface
{
    public bool $raiseAlarmOnGet = false;

    public function get(): iterable
    {
        $envelopes = parent::get();

        if ($this->raiseAlarmOnGet) {
            posix_kill(posix_getpid(), \SIGALRM);
            usleep(1000);
        }

        return $envelopes;
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        throw new TransportException('Connection to the broker was lost.');
    }
}

class ThrowingAckReceiver extends DummyReceiver
{
    public function ack(Envelope $envelope): void
    {
        parent::ack($envelope);

        throw new TransportException('Could not acknowledge the message.');
    }
}

class DummyQueueReceiver extends DummyReceiver implements QueueReceiverInterface
{
    public array $queueNames = [];
    public array $getFromQueuesFetchSizes = [];

    /**
     * @param int $fetchSize
     */
    public function getFromQueues(array $queueNames/* , int $fetchSize = 1 */): iterable
    {
        $this->queueNames[] = $queueNames;
        $this->getFromQueuesFetchSizes[] = 1 < \func_num_args() ? func_get_arg(1) : 1;

        return $this->get(...\func_num_args() > 1 ? [func_get_arg(1)] : []);
    }
}

class DummyKeepaliveReceiver extends DummyReceiver implements KeepaliveReceiverInterface
{
    public array $keepaliveEnvelopes = [];

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->keepaliveEnvelopes[] = $envelope;
    }
}

class DummyCloseableReceiver extends DummyReceiver implements CloseableTransportInterface
{
    public int $closeCount = 0;

    public function __construct(
        array $deliveriesOfEnvelopes,
        private ?\Throwable $closeException = null,
    ) {
        parent::__construct($deliveriesOfEnvelopes);
    }

    public function close(): void
    {
        ++$this->closeCount;

        if ($this->closeException) {
            throw $this->closeException;
        }
    }
}

class DummyReleasableReceiver extends DummyReceiver implements ReleasableReceiverInterface
{
    public array $releasedEnvelopes = [];

    public function __construct(
        array $deliveriesOfEnvelopes,
        private ?\Throwable $releaseException = null,
    ) {
        parent::__construct($deliveriesOfEnvelopes);
    }

    public function release(Envelope $envelope): void
    {
        $this->releasedEnvelopes[] = $envelope;

        if ($this->releaseException) {
            throw $this->releaseException;
        }
    }

    public function getReleasedMessages(): array
    {
        return \array_map(static fn (Envelope $envelope) => $envelope->getMessage()->getMessage(), $this->releasedEnvelopes);
    }
}

class DummyReleasableKeepaliveReceiver extends DummyReleasableReceiver implements KeepaliveReceiverInterface
{
    public array $keepaliveEnvelopes = [];

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->keepaliveEnvelopes[] = $envelope;
    }
}

class DummyBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public array $processedMessages;

    public function __construct(
        private ?int $delay = null,
        private int $batchSize = 2,
        private ?int $idleTimeout = null,
    ) {
    }

    public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
    {
        return $this->handle($message, $ack);
    }

    private function getBatchSize(): int
    {
        return $this->batchSize;
    }

    private function getIdleTimeout(): ?int
    {
        return $this->idleTimeout;
    }

    private function process(array $jobs): void
    {
        $this->processedMessages = array_column($jobs, 0);

        if (null !== $this->delay) {
            for ($i = 0; $i < $this->delay; ++$i) {
                sleep(1);
            }
        }

        foreach ($jobs as [$job, $ack]) {
            $ack->ack($job);
        }
    }
}

class SecondDummyBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public array $processedMessages;

    public function __invoke(SecondHandlerDummyMessage $message, ?Acknowledger $ack = null)
    {
        return $this->handle($message, $ack);
    }

    private function getBatchSize(): int
    {
        return 5;
    }

    private function getIdleTimeout(): ?int
    {
        return null;
    }

    private function process(array $jobs): void
    {
        $this->processedMessages = array_column($jobs, 0);

        foreach ($jobs as [$job, $ack]) {
            $ack->ack($job);
        }
    }
}

class LargeBatchHandler implements BatchHandlerInterface
{
    use BatchHandlerTrait;

    public array $processedMessages = [];

    public function __invoke(DummyMessage $message, ?Acknowledger $ack = null)
    {
        return $this->handle($message, $ack);
    }

    private function shouldFlush(): bool
    {
        return 100 <= \count($this->jobs);
    }

    private function process(array $jobs): void
    {
        $this->processedMessages = array_merge($this->processedMessages, array_column($jobs, 0));

        foreach ($jobs as [$job, $ack]) {
            $ack->ack($job);
        }
    }
}

class SecondHandlerDummyMessage implements DummyMessageInterface
{
    private string $message;

    public function __construct(string $message)
    {
        $this->message = $message;
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}
