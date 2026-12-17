<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Middleware;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyInbox;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

class DispatchAfterCurrentBusMiddlewareTest extends TestCase
{
    public function testEventsInNewTransactionAreHandledAfterMainMessage()
    {
        $message = new DummyMessage('Hello');

        $firstEvent = new DummyEvent('First event');
        $secondEvent = new DummyEvent('Second event');
        $thirdEvent = new DummyEvent('Third event');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($firstEvent, [new DispatchAfterCurrentBusStamp()]),
                new Envelope($secondEvent, [new DispatchAfterCurrentBusStamp()]),
                $thirdEvent, // Not in a new transaction
            ]),
            $handlingMiddleware,
        ]);

        $series = [
            // Third event is dispatch within main dispatch, but before its handling:
            $thirdEvent,
            // Then expect main dispatched message to be handled first:
            $message,
            // Then, expect events in new transaction to be handled next, in dispatched order:
            $firstEvent,
            $secondEvent,
        ];

        $handlingMiddleware->expects($this->exactly(4))
            ->method('handle')
            ->with($this->callback(static function (Envelope $envelope) use (&$series) {
                return $envelope->getMessage() === array_shift($series);
            }))
            ->willReturnCallback($this->handleMessageCallback());

        $messageBus->dispatch($message);
    }

    public function testThrowingEventsHandlingWontStopExecution()
    {
        $message = new DummyMessage('Hello');

        $firstEvent = new DummyEvent('First event');
        $secondEvent = new DummyEvent('Second event');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($firstEvent, [new DispatchAfterCurrentBusStamp()]),
                new Envelope($secondEvent, [new DispatchAfterCurrentBusStamp()]),
            ]),
            $handlingMiddleware,
        ]);

        $series = [
            // Expect main dispatched message to be handled first:
            $message,
            // Then, expect events in new transaction to be handled next, in dispatched order:
            $firstEvent,
            // Next event is still handled despite the previous exception:
            $secondEvent,
        ];

        $handlingMiddleware->expects($this->exactly(3))
            ->method('handle')
            ->with($this->callback(static function (Envelope $envelope) use (&$series) {
                return $envelope->getMessage() === array_shift($series);
            }))
            ->willReturnCallback(static function ($envelope, StackInterface $stack) {
                static $call = 0;

                if (2 === ++$call) {
                    throw new \RuntimeException('Some exception while handling first event');
                }

                return $stack->next()->handle($envelope, $stack);
            });

        $this->expectException(DelayedMessageHandlingException::class);
        $this->expectExceptionMessage('RuntimeException: Some exception while handling first event');

        $messageBus->dispatch($message);
    }

    public function testLongChainWithExceptions()
    {
        $command = new DummyMessage('Level 0');

        $eventL1a = new DummyEvent('Event level 1A');
        $eventL1b = new DummyEvent('Event level 1B'); // will dispatch 2 more events
        $eventL1c = new DummyEvent('Event level 1C');

        $eventL2a = new DummyEvent('Event level 2A'); // Will dispatch 1 event and throw exception
        $eventL2b = new DummyEvent('Event level 2B'); // Will dispatch 1 event

        $eventL3a = new DummyEvent('Event level 3A'); // This should never get handled.
        $eventL3b = new DummyEvent('Event level 3B');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        // The command bus will dispatch 3 events.
        $commandBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($eventL1a, [new DispatchAfterCurrentBusStamp()]),
                new Envelope($eventL1b, [new DispatchAfterCurrentBusStamp()]),
                new Envelope($eventL1c, [new DispatchAfterCurrentBusStamp()]),
            ]),
            $handlingMiddleware,
        ]);

        // Handling $eventL1b will dispatch 2 more events
        $series = [
            // Expect main dispatched message to be handled first:
            $command,
            $eventL1a,
            $eventL1b,
            $eventL1c,
            // Handle $eventL2a will dispatch event and throw exception
            $eventL2a,
            // Make sure $eventL2b is handled, since it was dispatched from $eventL1b
            $eventL2b,
            // We don't handle exception L3a since L2a threw an exception.
            $eventL3b,
            // Note: $eventL3a should not be handled.
        ];

        $handlingMiddleware->expects($this->exactly(7))
            ->method('handle')
            ->with($this->callback(static function (Envelope $envelope) use (&$series) {
                return $envelope->getMessage() === array_shift($series);
            }))
            ->willReturnCallback(static function ($envelope, StackInterface $stack) use ($eventBus, $eventL2a, $eventL2b, $eventL3a, $eventL3b) {
                static $call = 0;

                switch (++$call) {
                    case 1:
                    case 2:
                    case 4:
                    case 7:
                        return $stack->next()->handle($envelope, $stack);

                    case 3:
                        $envelope1 = new Envelope($eventL2a, [new DispatchAfterCurrentBusStamp()]);
                        $eventBus->dispatch($envelope1);
                        $eventBus->dispatch(new Envelope($eventL2b, [new DispatchAfterCurrentBusStamp()]));

                        return $stack->next()->handle($envelope, $stack);

                    case 5:
                        $eventBus->dispatch(new Envelope($eventL3a, [new DispatchAfterCurrentBusStamp()]));

                        throw new \RuntimeException('Some exception while handling Event level 2a');
                    case 6:
                        $eventBus->dispatch(new Envelope($eventL3b, [new DispatchAfterCurrentBusStamp()]));

                        return $stack->next()->handle($envelope, $stack);
                }

                throw new AssertionFailedError('Unexpected call to handle');
            });

        $this->expectException(DelayedMessageHandlingException::class);
        $this->expectExceptionMessage('RuntimeException: Some exception while handling Event level 2a');

        $commandBus->dispatch($command);
    }

    public function testHandleDelayedEventFromQueue()
    {
        $message = new DummyMessage('Hello');
        $event = new DummyEvent('Event on queue');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $commandHandlingMiddleware = $this->createMock(MiddlewareInterface::class);
        $eventHandlingMiddleware = $this->createMock(MiddlewareInterface::class);

        // This bus simulates the bus that are used when messages come back form the queue
        $messageBusAfterQueue = new MessageBus([
            // Create a new middleware
            new DispatchAfterCurrentBusMiddleware(),
            $eventHandlingMiddleware,
        ]);

        $fakePutMessageOnQueue = $this->createMock(MiddlewareInterface::class);
        $fakePutMessageOnQueue
            ->expects($this->once())
            ->method('handle')
            ->with($this->callback(static function ($envelope) use ($messageBusAfterQueue) {
                // Fake putting the message on the queue
                // Fake reading the queue
                // Now, we add the message back to a new bus.
                $messageBusAfterQueue->dispatch($envelope);

                return true;
            }))
            ->willReturnArgument(0);

        $eventBus = new MessageBus([
            $middleware,
            $fakePutMessageOnQueue,
        ]);

        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($event, [new DispatchAfterCurrentBusStamp()]),
            ]),
            $commandHandlingMiddleware,
        ]);

        $commandHandlingMiddleware->expects($this->once())
            ->method('handle')
            ->with($this->expectHandledMessage($message))
            ->willReturnCallback(static fn ($envelope, StackInterface $stack): Envelope => $stack->next()->handle($envelope, $stack));
        $eventHandlingMiddleware->expects($this->once())
            ->method('handle')
            ->with($this->expectHandledMessage($event))
            ->willReturnCallback(static fn ($envelope, StackInterface $stack): Envelope => $stack->next()->handle($envelope, $stack));
        $messageBus->dispatch($message);
    }

    public function testDispatchOutOfAnotherHandlerDispatchesAndRemoveStamp()
    {
        $event = new DummyEvent('First event');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $handlingMiddleware
            ->expects($this->once())
            ->method('handle')
            ->with($this->expectHandledMessage($event))
            ->willReturnCallback($this->handleMessageCallback());

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        $envelope = $eventBus->dispatch($event, [new DispatchAfterCurrentBusStamp()]);

        self::assertNull($envelope->last(DispatchAfterCurrentBusStamp::class));
    }

    public function testMessagesQueuedByAFailedNestedDispatchAreDropped()
    {
        $message = new DummyMessage('Hello');
        $nestedMessage = new DummyMessage('Nested');
        $event = new DummyEvent('Event queued by the failed nested dispatch');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        $nestedBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($event, [new DispatchAfterCurrentBusStamp()]),
            ]),
            $handlingMiddleware,
        ]);

        $messageBus = new MessageBus([
            $middleware,
            new FailingDispatchingMiddleware($nestedBus, $nestedMessage),
            $handlingMiddleware,
        ]);

        // the nested message fails after queueing the event, then the main message is
        // handled: the event queued by the failed dispatch must not be handled
        $series = [$nestedMessage, $message];

        $handlingMiddleware->expects($this->exactly(2))
            ->method('handle')
            ->with($this->callback(static function (Envelope $envelope) use (&$series) {
                return $envelope->getMessage() === array_shift($series);
            }))
            ->willReturnCallback(static function (Envelope $envelope, StackInterface $stack) use ($nestedMessage) {
                if ($envelope->getMessage() === $nestedMessage) {
                    throw new \RuntimeException('Some exception while handling the nested message');
                }

                return $stack->next()->handle($envelope, $stack);
            });

        $messageBus->dispatch($message);
    }

    public function testDispatchAfterNestedFailureAppendsToTheRestoredQueue()
    {
        $handled = [];
        $stamps = [new DispatchAfterCurrentBusStamp()];
        $bus = new MessageBus([
            new DispatchAfterCurrentBusMiddleware(),
            new CallbackMiddleware(static function (Envelope $envelope) use (&$bus, &$handled, $stamps) {
                $handled[] = $name = $envelope->getMessage()->getMessage();
                if ('root' === $name) {
                    $bus->dispatch(new DummyMessage('first'), $stamps);
                    try {
                        $bus->dispatch(new DummyMessage('nested'));
                    } catch (\RuntimeException) {
                    }
                    $bus->dispatch(new DummyMessage('second'), $stamps);
                } elseif ('nested' === $name) {
                    $bus->dispatch(new DummyMessage('discarded'), $stamps);
                    throw new \RuntimeException('Nested dispatch failed.');
                } elseif ('second' === $name) {
                    $bus->dispatch(new DummyMessage('last'), $stamps);
                }
            }),
        ]);

        $bus->dispatch(new DummyMessage('root'));

        $this->assertSame(['root', 'nested', 'first', 'second', 'last'], $handled);
    }

    public function testErrorWhileHandlingAQueuedMessageDoesNotBreakNextDispatches()
    {
        $message = new DummyMessage('Hello');
        $event = new DummyEvent('Event');

        $middleware = new DispatchAfterCurrentBusMiddleware();
        $handlingMiddleware = $this->createMock(MiddlewareInterface::class);

        $eventBus = new MessageBus([
            $middleware,
            $handlingMiddleware,
        ]);

        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [
                new Envelope($event, [new DispatchAfterCurrentBusStamp()]),
            ]),
            $handlingMiddleware,
        ]);

        $series = [$message, $event, $message, $event];

        $handlingMiddleware->expects($this->exactly(4))
            ->method('handle')
            ->with($this->callback(static function (Envelope $envelope) use (&$series) {
                return $envelope->getMessage() === array_shift($series);
            }))
            ->willReturnCallback(static function ($envelope, StackInterface $stack) {
                static $call = 0;

                if (2 === ++$call) {
                    throw new \TypeError('Some error while handling the event');
                }

                return $stack->next()->handle($envelope, $stack);
            });

        try {
            $messageBus->dispatch($message);
            $this->fail('An exception should have been thrown.');
        } catch (DelayedMessageHandlingException $e) {
            $this->assertInstanceOf(\TypeError::class, $e->getWrappedExceptions()[0]);
        }

        $messageBus->dispatch($message);
    }

    public function testAMessageForAnOutboxIsStoredAtOnceWhileTheInboxRecordsTheCurrentMessage()
    {
        $outbox = new InMemoryTransport();
        $sendersLocator = new SendersLocator([DummyEvent::class => ['orders']], new ServiceLocator(['orders' => static fn (): OutboxSender => new OutboxSender(new InMemoryTransport(), $outbox, 'orders', 'outbox')]));
        $middleware = new DispatchAfterCurrentBusMiddleware($sendersLocator, new InboxMiddleware(new ServiceLocator(['orders' => static fn (): DummyInbox => new DummyInbox()])));
        $eventBus = new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator)]);

        $storedDuringTheHandling = null;
        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [new Envelope(new DummyEvent('Event'), [new DispatchAfterCurrentBusStamp()])]),
            new CallbackMiddleware(static function () use ($outbox, &$storedDuringTheHandling) {
                $storedDuringTheHandling = \count($outbox->getSent());
            }),
        ]);

        $messageBus->dispatch(new Envelope(new DummyMessage('Hello'), [new ReceivedStamp('orders'), new MessageIdStamp('id-1')]));

        $this->assertSame(1, $storedDuringTheHandling);
        $this->assertNull($outbox->getSent()[0]->last(DispatchAfterCurrentBusStamp::class));
    }

    public function testAMessageForAnOutboxIsDelayedWhenTheInboxDoesNotRecordTheCurrentMessage()
    {
        $outbox = new InMemoryTransport();
        $sendersLocator = new SendersLocator([DummyEvent::class => ['orders']], new ServiceLocator(['orders' => static fn (): OutboxSender => new OutboxSender(new InMemoryTransport(), $outbox, 'orders', 'outbox')]));
        $middleware = new DispatchAfterCurrentBusMiddleware($sendersLocator, new InboxMiddleware(new ServiceLocator(['orders' => static fn (): DummyInbox => new DummyInbox()])));
        $eventBus = new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator)]);

        $storedDuringTheHandling = null;
        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [new Envelope(new DummyEvent('Event'), [new DispatchAfterCurrentBusStamp()])]),
            new CallbackMiddleware(static function () use ($outbox, &$storedDuringTheHandling) {
                $storedDuringTheHandling = \count($outbox->getSent());
            }),
        ]);

        $messageBus->dispatch(new Envelope(new DummyMessage('Hello'), [new ReceivedStamp('orders')]));

        $this->assertSame(0, $storedDuringTheHandling);
        $this->assertCount(1, $outbox->getSent());
    }

    public function testAMessageForATransportWithoutOutboxIsRefusedWhileTheInboxRecordsTheCurrentMessage()
    {
        $invoices = new InMemoryTransport();
        $sendersLocator = new SendersLocator([DummyEvent::class => ['invoices']], new ServiceLocator(['invoices' => static fn (): InMemoryTransport => $invoices]));
        $middleware = new DispatchAfterCurrentBusMiddleware($sendersLocator, new InboxMiddleware(new ServiceLocator(['orders' => static fn (): DummyInbox => new DummyInbox()])));
        $eventBus = new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator)]);
        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [new Envelope(new DummyEvent('Event'), [new DispatchAfterCurrentBusStamp()])]),
        ]);

        try {
            $messageBus->dispatch(new Envelope(new DummyMessage('Hello'), [new ReceivedStamp('orders'), new MessageIdStamp('id-1')]));
            $this->fail('An exception should have been thrown.');
        } catch (LogicException $e) {
            $this->assertSame('Cannot dispatch message "Symfony\Component\Messenger\Tests\Middleware\DummyEvent" after the current message. The inbox of the "orders" transport records the current message in a database transaction. A message dispatched after that transaction would be lost if its dispatch failed. Send that message to a transport that has an outbox. Or dispatch the message without "Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp", to handle it in the same transaction.', $e->getMessage());
        }

        $this->assertSame([], $invoices->getSent());

        $eventBus->dispatch(new DummyEvent('Event'), [new DispatchAfterCurrentBusStamp()]);

        $this->assertCount(1, $invoices->getSent(), 'the refused dispatch ended the root dispatch');
    }

    public function testAMessageHandledInTheProcessIsRefusedWhileTheInboxRecordsTheCurrentMessage()
    {
        $sendersLocator = new SendersLocator([], new ServiceLocator([]));
        $middleware = new DispatchAfterCurrentBusMiddleware($sendersLocator, new InboxMiddleware(new ServiceLocator(['orders' => static fn (): DummyInbox => new DummyInbox()])));
        $eventBus = new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator)]);
        $messageBus = new MessageBus([
            $middleware,
            new DispatchingMiddleware($eventBus, [new Envelope(new DummyEvent('Event'), [new DispatchAfterCurrentBusStamp()])]),
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The inbox of the "orders" transport records the current message');

        $messageBus->dispatch(new Envelope(new DummyMessage('Hello'), [new ReceivedStamp('orders'), new MessageIdStamp('id-1')]));
    }

    private function expectHandledMessage($message): Callback
    {
        return $this->callback(static fn (Envelope $envelope): bool => $envelope->getMessage() === $message);
    }

    private function handleMessageCallback(): \Closure
    {
        return static fn ($envelope, StackInterface $stack): Envelope => $stack->next()->handle($envelope, $stack);
    }
}

class DummyEvent
{
    public function __construct(
        private string $message,
    ) {
    }

    public function getMessage(): string
    {
        return $this->message;
    }
}

class DispatchingMiddleware implements MiddlewareInterface
{
    public function __construct(
        private MessageBusInterface $bus,
        private array $messages,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        foreach ($this->messages as $event) {
            $this->bus->dispatch($event);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}

class FailingDispatchingMiddleware implements MiddlewareInterface
{
    private MessageBusInterface $bus;
    private object $message;

    public function __construct(MessageBusInterface $bus, object $message)
    {
        $this->bus = $bus;
        $this->message = $message;
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            $this->bus->dispatch($this->message);
        } catch (\RuntimeException $e) {
        }

        return $stack->next()->handle($envelope, $stack);
    }
}

class CallbackMiddleware implements MiddlewareInterface
{
    public function __construct(
        private \Closure $callback,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        ($this->callback)($envelope);

        return $stack->next()->handle($envelope, $stack);
    }
}
