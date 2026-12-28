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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\InvalidMessageSignatureException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\Message\DefaultStampsProviderInterface;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\AddBusNameStampMiddleware;
use Symfony\Component\Messenger\Middleware\AddDefaultStampsMiddleware;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\ValidationMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class FailureIntegrationTest extends TestCase
{
    public function testRequeueMechanism()
    {
        $transport1 = new DummyFailureTestSenderAndReceiver();
        $transport2 = new DummyFailureTestSenderAndReceiver();
        $failureTransport = new DummyFailureTestSenderAndReceiver();
        $sendersLocatorFailureTransport = new ServiceLocator([
            'transport1' => static fn () => $failureTransport,
            'transport2' => static fn () => $failureTransport,
        ]);

        $transports = [
            'transport1' => $transport1,
            'transport2' => $transport2,
            'the_failure_transport' => $failureTransport,
        ];

        $locator = new Container();

        foreach ($transports as $transportName => $transport) {
            $locator->set($transportName, $transport);
        }

        $senderLocator = new SendersLocator(
            [DummyMessage::class => ['transport1', 'transport2']],
            $locator
        );

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('the_failure_transport', new MultiplierRetryStrategy(1));
        $retryStrategyLocator->set('transport1', new MultiplierRetryStrategy(1));

        // using to so we can lazily get the bus later and avoid circular problem
        $transport1HandlerThatFails = new DummyTestHandler(true);
        $allTransportHandlerThatWorks = new DummyTestHandler(false);
        $transport2HandlerThatWorks = new DummyTestHandler(false);
        $handlerLocator = new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($transport1HandlerThatFails, [
                    'from_transport' => 'transport1',
                    'alias' => 'handler_that_fails',
                ]),
                new HandlerDescriptor($allTransportHandlerThatWorks, [
                    'alias' => 'handler_that_works1',
                ]),
                new HandlerDescriptor($transport2HandlerThatWorks, [
                    'from_transport' => 'transport2',
                    'alias' => 'handler_that_works2',
                ]),
            ],
        ]);

        $dispatcher = new EventDispatcher();
        $bus = new MessageBus([
            new FailedMessageProcessingMiddleware(),
            new SendMessageMiddleware($senderLocator),
            new HandleMessageMiddleware($handlerLocator),
        ]);
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));

        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener($sendersLocatorFailureTransport));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $runWorker = static function (string $transportName) use ($transports, $bus, $dispatcher): ?\Throwable {
            $throwable = null;
            $failedListener = static function (WorkerMessageFailedEvent $event) use (&$throwable) {
                $throwable = $event->getThrowable();
            };
            $dispatcher->addListener(WorkerMessageFailedEvent::class, $failedListener);

            $worker = new Worker([$transportName => $transports[$transportName]], $bus, $dispatcher);

            $worker->run();

            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $failedListener);

            return $throwable;
        };

        // send the message
        $envelope = new Envelope(new DummyMessage('API'));
        $bus->dispatch($envelope);

        // message has been sent
        $this->assertCount(1, $transport1->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $transport2->getMessagesWaitingToBeReceived());
        $this->assertCount(0, $failureTransport->getMessagesWaitingToBeReceived());

        // receive the message - one handler will fail and the message
        // will be sent back to transport1 to be retried
        /*
         * Receive the message from "transport1"
         */
        $throwable = $runWorker('transport1');
        // make sure this is failing for the reason we think
        $this->assertInstanceOf(HandlerFailedException::class, $throwable);
        // handler for transport1 and all transports were called
        $this->assertSame(1, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(1, $allTransportHandlerThatWorks->getTimesCalled());
        $this->assertSame(0, $transport2HandlerThatWorks->getTimesCalled());
        // one handler failed and the message is retried (resent to transport1)
        $this->assertCount(1, $transport1->getMessagesWaitingToBeReceived());
        $this->assertSame([], $failureTransport->getMessagesWaitingToBeReceived());

        /*
         * Receive the message for a (final) retry
         */
        $runWorker('transport1');
        // only the "failed" handler is called a 2nd time
        $this->assertSame(2, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(1, $allTransportHandlerThatWorks->getTimesCalled());
        // handling fails again, message is sent to failure transport
        $this->assertCount(0, $transport1->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $failureTransport->getMessagesWaitingToBeReceived());
        /** @var Envelope $failedEnvelope */
        $failedEnvelope = $failureTransport->getMessagesWaitingToBeReceived()[0];
        /** @var SentToFailureTransportStamp $sentToFailureStamp */
        $sentToFailureStamp = $failedEnvelope->last(SentToFailureTransportStamp::class);
        $this->assertNotNull($sentToFailureStamp);
        /** @var ErrorDetailsStamp $errorDetailsStamp */
        $errorDetailsStamp = $failedEnvelope->last(ErrorDetailsStamp::class);
        $this->assertNotNull($errorDetailsStamp);
        $this->assertSame('Failure from call 1', $errorDetailsStamp->getExceptionMessage());

        /*
         * Failed message is handled, fails, and sent for a retry
         */
        $throwable = $runWorker('the_failure_transport');
        // make sure this is failing for the reason we think
        $this->assertInstanceOf(HandlerFailedException::class, $throwable);
        // only the "failed" handler is called a 3rd time
        $this->assertSame(3, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(1, $allTransportHandlerThatWorks->getTimesCalled());
        // handling fails again, message is retried
        $this->assertCount(1, $failureTransport->getMessagesWaitingToBeReceived());
        // transport2 still only holds the original message
        // a new message was never mistakenly delivered to it
        $this->assertCount(1, $transport2->getMessagesWaitingToBeReceived());

        /*
         * Message is retried on failure transport then discarded
         */
        $runWorker('the_failure_transport');
        // only the "failed" handler is called a 4th time
        $this->assertSame(4, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(1, $allTransportHandlerThatWorks->getTimesCalled());
        // handling fails again, message is discarded
        $this->assertCount(0, $failureTransport->getMessagesWaitingToBeReceived());

        /*
         * Execute handlers on transport2
         */
        $runWorker('transport2');
        // transport1 handler is not called again
        $this->assertSame(4, $transport1HandlerThatFails->getTimesCalled());
        // all transport handler is now called again
        $this->assertSame(2, $allTransportHandlerThatWorks->getTimesCalled());
        // transport1 handler called for the first time
        $this->assertSame(1, $transport2HandlerThatWorks->getTimesCalled());
        // all transport should be empty
        $this->assertSame([], $transport1->getMessagesWaitingToBeReceived());
        $this->assertSame([], $transport2->getMessagesWaitingToBeReceived());
        $this->assertSame([], $failureTransport->getMessagesWaitingToBeReceived());

        /*
         * Dispatch the original message again
         */
        $bus->dispatch($envelope);
        // handle the failing message so it goes into the failure transport
        $runWorker('transport1');
        $runWorker('transport1');
        // now make the handler work!
        $transport1HandlerThatFails->setShouldThrow(false);
        $runWorker('the_failure_transport');
        // the failure transport is empty because it worked
        $this->assertSame([], $failureTransport->getMessagesWaitingToBeReceived());
    }

    public function testMultipleFailedTransportsWithoutGlobalFailureTransport()
    {
        $transport1 = new DummyFailureTestSenderAndReceiver();
        $transport2 = new DummyFailureTestSenderAndReceiver();
        $failureTransport1 = new DummyFailureTestSenderAndReceiver();
        $failureTransport2 = new DummyFailureTestSenderAndReceiver();

        $sendersLocatorFailureTransport = new ServiceLocator([
            'transport1' => static fn () => $failureTransport1,
            'transport2' => static fn () => $failureTransport2,
        ]);

        $transports = [
            'transport1' => $transport1,
            'transport2' => $transport2,
            'the_failure_transport1' => $failureTransport1,
            'the_failure_transport2' => $failureTransport2,
        ];

        $locator = new Container();

        foreach ($transports as $transportName => $transport) {
            $locator->set($transportName, $transport);
        }

        $senderLocator = new SendersLocator(
            [DummyMessage::class => ['transport1', 'transport2']],
            $locator
        );

        // using to so we can lazily get the bus later and avoid circular problem
        $transport1HandlerThatFails = new DummyTestHandler(true);
        $transport2HandlerThatFails = new DummyTestHandler(true);
        $handlerLocator = new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor($transport1HandlerThatFails, [
                    'from_transport' => 'transport1',
                ]),
                new HandlerDescriptor($transport2HandlerThatFails, [
                    'from_transport' => 'transport2',
                ]),
            ],
        ]);

        $dispatcher = new EventDispatcher();
        $bus = new MessageBus([
            new FailedMessageProcessingMiddleware(),
            new SendMessageMiddleware($senderLocator),
            new HandleMessageMiddleware($handlerLocator),
        ]);

        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, new Container()));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(
            $sendersLocatorFailureTransport,
            new NullLogger()
        ));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $runWorker = static function (string $transportName) use ($transports, $bus, $dispatcher): ?\Throwable {
            $throwable = null;
            $failedListener = static function (WorkerMessageFailedEvent $event) use (&$throwable) {
                $throwable = $event->getThrowable();
            };
            $dispatcher->addListener(WorkerMessageFailedEvent::class, $failedListener);

            $worker = new Worker([$transportName => $transports[$transportName]], $bus, $dispatcher);

            $worker->run();

            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $failedListener);

            return $throwable;
        };

        // send the message
        $envelope = new Envelope(new DummyMessage('API'));
        $bus->dispatch($envelope);

        // message has been sent
        $this->assertCount(1, $transport1->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $transport2->getMessagesWaitingToBeReceived());
        $this->assertCount(0, $failureTransport1->getMessagesWaitingToBeReceived());
        $this->assertCount(0, $failureTransport2->getMessagesWaitingToBeReceived());

        // Receive the message from "transport1"
        $throwable = $runWorker('transport1');
        $this->assertInstanceOf(HandlerFailedException::class, $throwable);
        // handler for transport1 is called
        $this->assertSame(1, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(0, $transport2HandlerThatFails->getTimesCalled());
        // one handler failed and the message is sent to the failed transport of transport1
        $this->assertCount(1, $failureTransport1->getMessagesWaitingToBeReceived());
        $this->assertCount(0, $failureTransport2->getMessagesWaitingToBeReceived());

        // consume the failure message failed on "transport1"
        $runWorker('the_failure_transport1');
        // "transport1" handler is called again from the "the_failed_transport1" and it fails
        $this->assertSame(2, $transport1HandlerThatFails->getTimesCalled());
        $this->assertSame(0, $transport2HandlerThatFails->getTimesCalled());
        $this->assertCount(0, $failureTransport1->getMessagesWaitingToBeReceived());
        $this->assertCount(0, $failureTransport2->getMessagesWaitingToBeReceived());

        // Receive the message from "transport2"
        $throwable = $runWorker('transport2');
        $this->assertInstanceOf(HandlerFailedException::class, $throwable);
        $this->assertSame(2, $transport1HandlerThatFails->getTimesCalled());
        // handler for "transport2" is called
        $this->assertSame(1, $transport2HandlerThatFails->getTimesCalled());
        $this->assertCount(0, $failureTransport1->getMessagesWaitingToBeReceived());
        // the failure transport "the_failure_transport2" has 1 new message failed from "transport2"
        $this->assertCount(1, $failureTransport2->getMessagesWaitingToBeReceived());

        // Consume the failure message failed on "transport2"
        $runWorker('the_failure_transport2');
        $this->assertSame(2, $transport1HandlerThatFails->getTimesCalled());
        // "transport2" handler is called again from the "the_failed_transport2" and it fails
        $this->assertSame(2, $transport2HandlerThatFails->getTimesCalled());
        $this->assertCount(0, $failureTransport1->getMessagesWaitingToBeReceived());
        // After the message fails again, the message is discarded from the "the_failure_transport2"
        $this->assertCount(0, $failureTransport2->getMessagesWaitingToBeReceived());
    }

    public function testStampsAddedByMiddlewaresDontDisappearWhenDelayedMessageFails()
    {
        $transport1 = new DummyFailureTestSenderAndReceiver();

        $transports = [
            'transport1' => $transport1,
        ];

        $locator = new Container();

        foreach ($transports as $transportName => $transport) {
            $locator->set($transportName, $transport);
        }

        $senderLocator = new SendersLocator([], $locator);

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('transport1', new MultiplierRetryStrategy(1));

        $syncHandlerThatFails = new DummyTestHandler(true);

        $middlewareStack = new \ArrayIterator([
            new AddBusNameStampMiddleware('some.bus'),
            new DispatchAfterCurrentBusMiddleware(),
            new SendMessageMiddleware($senderLocator),
        ]);

        $bus = new MessageBus($middlewareStack);

        $transport1Handler = static fn () => $bus->dispatch(new \stdClass(), [new DispatchAfterCurrentBusStamp()]);

        $handlerLocator = new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($transport1Handler)],
            \stdClass::class => [new HandlerDescriptor($syncHandlerThatFails)],
        ]);

        $middlewareStack->append(new HandleMessageMiddleware($handlerLocator));

        $dispatcher = new EventDispatcher();

        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $runWorker = static function (string $transportName) use ($transports, $bus, $dispatcher): ?\Throwable {
            $throwable = null;
            $failedListener = static function (WorkerMessageFailedEvent $event) use (&$throwable) {
                $throwable = $event->getThrowable();
            };
            $dispatcher->addListener(WorkerMessageFailedEvent::class, $failedListener);

            $worker = new Worker([$transportName => $transports[$transportName]], $bus, $dispatcher);

            $worker->run();

            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $failedListener);

            return $throwable;
        };

        // Simulate receive from external source
        $transport1->send(new Envelope(new DummyMessage('API')));

        // Receive the message from "transport1"
        $throwable = $runWorker('transport1');

        $this->assertInstanceOf(DelayedMessageHandlingException::class, $throwable, $throwable->getMessage());
        $this->assertSame(1, $syncHandlerThatFails->getTimesCalled());

        $messagesWaiting = $transport1->getMessagesWaitingToBeReceived();

        // Stamps should not be dropped on message that's queued for retry
        $this->assertCount(1, $messagesWaiting);
        $this->assertSame('some.bus', $messagesWaiting[0]->last(BusNameStamp::class)?->getBusName());
    }

    public function testDelayedMessageIsDispatchedAgainWhenTheMessageThatDispatchedItIsRetried()
    {
        $transport = new DummyFailureTestSenderAndReceiver();
        $locator = new ServiceLocator(['transport' => static fn () => $transport]);
        $retryStrategyLocator = new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)]);

        $delayedHandler = new DummyTestHandler(true);
        $handler = new DummyTestHandler(false);

        $middlewareStack = new \ArrayIterator([
            new DispatchAfterCurrentBusMiddleware(),
            new SendMessageMiddleware(new SendersLocator([], $locator)),
        ]);
        $bus = new MessageBus($middlewareStack);
        $middlewareStack->append(new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [static function () use ($bus, $handler) {
                $handler();
                $bus->dispatch(new \stdClass(), [new DispatchAfterCurrentBusStamp()]);
            }],
            \stdClass::class => [$delayedHandler],
        ])));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $previous = new HandledStamp(null, 'previous');
        $transport->send(new Envelope(new DummyMessage('API'), [$previous]));
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame(1, $handler->getTimesCalled());
        $this->assertSame(1, $delayedHandler->getTimesCalled());
        $this->assertCount(1, $transport->getMessagesWaitingToBeReceived());
        $this->assertEquals([$previous], $transport->getMessagesWaitingToBeReceived()[0]->all(HandledStamp::class));

        $delayedHandler->setShouldThrow(false);
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame(2, $handler->getTimesCalled());
        $this->assertSame(2, $delayedHandler->getTimesCalled());
        $this->assertCount(0, $transport->getMessagesWaitingToBeReceived());
    }

    public function testDelayedMessageIsDispatchedAgainWhenAnotherHandlerOfTheMessageThatDispatchedItFails()
    {
        $transport = new DummyFailureTestSenderAndReceiver();
        $locator = new ServiceLocator(['transport' => static fn () => $transport]);
        $retryStrategyLocator = new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)]);

        $delayedHandler = new DummyTestHandler(false);
        $handler = new DummyTestHandler(false);
        $failingHandler = new DummyTestHandler(true);

        $middlewareStack = new \ArrayIterator([
            new DispatchAfterCurrentBusMiddleware(),
            new SendMessageMiddleware(new SendersLocator([], $locator)),
        ]);
        $bus = new MessageBus($middlewareStack);
        $middlewareStack->append(new HandleMessageMiddleware(new HandlersLocator([
            DummyMessage::class => [
                new HandlerDescriptor(static function () use ($bus, $handler) {
                    $handler();
                    $bus->dispatch(new \stdClass(), [new DispatchAfterCurrentBusStamp()]);
                }, ['alias' => 'dispatching']),
                new HandlerDescriptor($failingHandler, ['alias' => 'failing']),
            ],
            \stdClass::class => [$delayedHandler],
        ])));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $previous = new HandledStamp(null, 'previous');
        $transport->send(new Envelope(new DummyMessage('API'), [$previous]));
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame(1, $handler->getTimesCalled());
        $this->assertSame(0, $delayedHandler->getTimesCalled());
        $this->assertCount(1, $transport->getMessagesWaitingToBeReceived());
        $this->assertEquals([$previous], $transport->getMessagesWaitingToBeReceived()[0]->all(HandledStamp::class));

        $failingHandler->setShouldThrow(false);
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame(2, $handler->getTimesCalled());
        $this->assertSame(1, $delayedHandler->getTimesCalled());
        $this->assertCount(0, $transport->getMessagesWaitingToBeReceived());
    }

    public function testHandlersThatSucceededAreSkippedOnRetryWhenNoMessageWasDelayed()
    {
        $transport = new DummyFailureTestSenderAndReceiver();
        $locator = new ServiceLocator(['transport' => static fn () => $transport]);
        $retryStrategyLocator = new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)]);

        $handler = new DummyTestHandler(false);
        $failingHandler = new DummyTestHandler(true);

        $bus = new MessageBus([
            new DispatchAfterCurrentBusMiddleware(),
            new SendMessageMiddleware(new SendersLocator([], $locator)),
            new HandleMessageMiddleware(new HandlersLocator([
                DummyMessage::class => [
                    new HandlerDescriptor($handler, ['alias' => 'succeeding']),
                    new HandlerDescriptor($failingHandler, ['alias' => 'failing']),
                ],
            ])),
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $transport->send(new Envelope(new DummyMessage('API')));
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();
        $failingHandler->setShouldThrow(false);
        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame(1, $handler->getTimesCalled());
        $this->assertSame(2, $failingHandler->getTimesCalled());
    }

    public function testStampsAddedByMiddlewaresDontDisappearWhenValidationFails()
    {
        $transport1 = new DummyFailureTestSenderAndReceiver();

        $transports = [
            'transport1' => $transport1,
        ];

        $locator = new Container();
        $locator->set('transport1', $transport1);

        $senderLocator = new SendersLocator([], $locator);

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('transport1', new MultiplierRetryStrategy(1));

        $violationList = new ConstraintViolationList([new ConstraintViolation('validation failed', null, [], null, null, null)]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())->method('validate')->willReturn($violationList);

        $middlewareStack = new \ArrayIterator([
            new AddBusNameStampMiddleware('some.bus'),
            new ValidationMiddleware($validator),
            new SendMessageMiddleware($senderLocator),
        ]);

        $bus = new MessageBus($middlewareStack);

        $transport1Handler = static fn () => $bus->dispatch(new \stdClass(), [new DispatchAfterCurrentBusStamp()]);

        $handlerLocator = new HandlersLocator([
            DummyMessage::class => [new HandlerDescriptor($transport1Handler)],
        ]);

        $middlewareStack->append(new HandleMessageMiddleware($handlerLocator));

        $dispatcher = new EventDispatcher();

        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $runWorker = static function (string $transportName) use ($transports, $bus, $dispatcher): ?\Throwable {
            $throwable = null;
            $failedListener = static function (WorkerMessageFailedEvent $event) use (&$throwable) {
                $throwable = $event->getThrowable();
            };
            $dispatcher->addListener(WorkerMessageFailedEvent::class, $failedListener);

            $worker = new Worker([$transportName => $transports[$transportName]], $bus, $dispatcher);

            $worker->run();

            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $failedListener);

            return $throwable;
        };

        // Simulate receive from external source
        $transport1->send(new Envelope(new DummyMessage('API')));

        // Receive the message from "transport1"
        $throwable = $runWorker('transport1');

        $this->assertInstanceOf(ValidationFailedException::class, $throwable, $throwable->getMessage());

        $messagesWaiting = $transport1->getMessagesWaitingToBeReceived();

        // Stamps should not be dropped on message that's queued for retry
        $this->assertCount(1, $messagesWaiting);
        $this->assertSame('some.bus', $messagesWaiting[0]->last(BusNameStamp::class)?->getBusName());
    }

    #[DataProvider('provideMessagesRejectedForTheirSignature')]
    public function testMessageRejectedForItsSignatureIsSentToTheFailureTransportWithoutRetry(SerializerInterface $inner, array $encodedEnvelope)
    {
        $serializer = new SigningSerializer($inner, 'signing-key', [DummyMessage::class]);
        $transport = new SerializingFailureTestSenderAndReceiver($serializer, [$encodedEnvelope]);
        $failureTransport = new DummyFailureTestSenderAndReceiver();

        $locator = new Container();
        $locator->set('transport', $transport);

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('transport', new MultiplierRetryStrategy(2));

        $handler = new DummyTestHandler(false);
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['transport' => static fn () => $serializer])),
            new FailedMessageProcessingMiddleware(),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [new HandlerDescriptor($handler)]])),
        ]);

        $throwables = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$throwables) {
            $throwables[] = $event->getThrowable();
        });

        for ($i = 0; $i < 10 && $transport->getMessagesWaitingToBeReceived(); ++$i) {
            (new Worker(['transport' => $transport], $bus, $dispatcher))->run();
        }

        $this->assertCount(1, $throwables);
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $throwables[0]);
        $this->assertSame(0, $handler->getTimesCalled());
        $this->assertSame([], $transport->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $failedEnvelopes = $failureTransport->getMessagesWaitingToBeReceived());
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failedEnvelopes[0]->getMessage());
        $this->assertSame($encodedEnvelope, $failedEnvelopes[0]->getMessage()->encodedEnvelope);
    }

    public static function provideMessagesRejectedForTheirSignature(): iterable
    {
        $envelope = new Envelope(new DummyMessage('API'));

        foreach (['JSON' => new Serializer(), 'PHP' => new PhpSerializer()] as $format => $inner) {
            yield $format.' without signature' => [$inner, $inner->encode($envelope)];
            yield $format.' signed with another key' => [$inner, (new SigningSerializer($inner, 'another-key', [DummyMessage::class]))->encode($envelope)];
        }
    }

    public function testRetryThroughTransportUsingTheStandaloneSerializer()
    {
        $transport = new InMemoryTransport(Serializer::create());
        $failureTransport = new InMemoryTransport(Serializer::create());

        $calls = 0;
        $handler = static function () use (&$calls) {
            if (1 === ++$calls) {
                throw new \RuntimeException('Failure from call 1');
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [$handler]]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)])));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $transport->send(new Envelope(new DummyMessage('Hello')));

        (new Worker(['transport' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);

        $this->assertSame(2, $calls);
        $this->assertSame([], $failureTransport->getSent());

        $acknowledged = $transport->getAcknowledged();
        $this->assertCount(2, $acknowledged);
        $this->assertSame([], $transport->getRejected());
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($acknowledged[1]));
        $this->assertSame('Failure from call 1', $acknowledged[1]->last(ErrorDetailsStamp::class)->getExceptionMessage());
    }

    #[DataProvider('provideUndecodableMessages')]
    public function testUndecodableMessageIsRetriedThenSentToTheFailureTransport(array $encodedEnvelope)
    {
        $serializer = new Serializer();
        $transport = new SerializingFailureTestSenderAndReceiver($serializer, [$encodedEnvelope]);
        $failureTransport = new DummyFailureTestSenderAndReceiver();

        $locator = new Container();
        $locator->set('transport', $transport);

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('transport', new MultiplierRetryStrategy(2));

        $bus = new MessageBus([new DecodeFailedMessageMiddleware(new ServiceLocator(['transport' => static fn () => $serializer]))]);

        $retryCounts = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$retryCounts) {
            $retryCounts[] = RedeliveryStamp::getRetryCountFromEnvelope($event->getEnvelope());
        });

        for ($i = 0; $i < 10 && $transport->getMessagesWaitingToBeReceived(); ++$i) {
            (new Worker(['transport' => $transport], $bus, $dispatcher))->run();
        }

        $this->assertSame([0, 1, 2], $retryCounts);
        $this->assertSame([], $transport->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $failedEnvelopes = $failureTransport->getMessagesWaitingToBeReceived());
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failedEnvelopes[0]->getMessage());
        $this->assertSame($encodedEnvelope['body'], $failedEnvelopes[0]->getMessage()->encodedEnvelope['body']);
    }

    #[DataProvider('provideFailureTransportSerializers')]
    public function testMessageWithoutTypeKeepsItsPayloadUntilTheFailureTransport(SerializerInterface $failureSerializer)
    {
        $serializer = new Serializer();
        $encodedEnvelope = $serializer->encode(new Envelope(new DummyMessage('API')));
        unset($encodedEnvelope['headers']['type']);
        $transport = new SerializingFailureTestSenderAndReceiver($serializer, [$encodedEnvelope]);
        $failureTransport = new SerializingFailureTestSenderAndReceiver($failureSerializer, []);

        $locator = new Container();
        $locator->set('transport', $transport);

        $retryStrategyLocator = new Container();
        $retryStrategyLocator->set('transport', new MultiplierRetryStrategy(2));

        $bus = new MessageBus([new DecodeFailedMessageMiddleware(new ServiceLocator(['transport' => static fn () => $serializer]))]);

        $errors = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener($locator, $retryStrategyLocator));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$errors) {
            $errors[RedeliveryStamp::getRetryCountFromEnvelope($event->getEnvelope())] = $event->getThrowable()->getMessage();
        });

        for ($i = 0; $i < 10 && $transport->getMessagesWaitingToBeReceived(); ++$i) {
            (new Worker(['transport' => $transport], $bus, $dispatcher))->run();
        }

        $this->assertSame(array_fill(0, 3, 'Encoded envelope does not have a "type" header.'), $errors);
        $this->assertSame([], $transport->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $failedEnvelopes = $failureTransport->getMessagesWaitingToBeReceived());

        $failure = $failureSerializer->decode($failedEnvelopes[0])->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($encodedEnvelope['body'], $failure->encodedEnvelope['body']);
        $this->assertArrayNotHasKey('type', $failure->encodedEnvelope['headers']);
    }

    public static function provideFailureTransportSerializers(): iterable
    {
        yield 'JSON' => [new Serializer()];
        yield 'PHP' => [new PhpSerializer()];
    }

    public static function provideUndecodableMessages(): iterable
    {
        $encodedEnvelope = (new Serializer())->encode(new Envelope(new DummyMessage('API')));

        yield 'empty body' => [['body' => ''] + $encodedEnvelope];
        yield 'body "0"' => [['body' => '0'] + $encodedEnvelope];
        yield 'stamp class not found' => [['headers' => $encodedEnvelope['headers'] + ['X-Message-Stamp-App\NonExistentStamp' => '[{}]']] + $encodedEnvelope];
        yield 'stamp header that is not a stamp' => [['headers' => $encodedEnvelope['headers'] + ['X-Message-Stamp-'.DummyMessage::class => '[{"message":"injected"}]']] + $encodedEnvelope];
        yield 'message class not found' => [['headers' => ['type' => 'App\NonExistentMessage'] + $encodedEnvelope['headers']] + $encodedEnvelope];
    }

    #[DataProvider('provideMessagesThatFailToDecodeUntilTheirClassIsDeployed')]
    public function testMessageThatFailedToDecodeIsHandledOnItsOwnBus(string $messageClass, string $serializerClass, string $failureSerializerClass, int $maxRetries)
    {
        $encodedEnvelope = (new $serializerClass())->encode(new Envelope(new DummyMessage('API'), [new BusNameStamp('command.bus')]));

        if (PhpSerializer::class === $serializerClass) {
            $encodedEnvelope['body'] = addslashes(str_replace('O:'.\strlen(DummyMessage::class).':"'.DummyMessage::class.'"', 'O:'.\strlen($messageClass).':"'.$messageClass.'"', stripslashes($encodedEnvelope['body'])));
        } else {
            $encodedEnvelope['headers']['type'] = $messageClass;
        }

        $queues = ['transport' => [$encodedEnvelope], 'failed' => []];
        $calls = [];
        $handled = [];

        $runWorkers = static function (int $messageLimit) use (&$queues, &$calls, &$handled, $serializerClass, $failureSerializerClass, $maxRetries) {
            $serializer = new $serializerClass();
            $failureSerializer = new $failureSerializerClass();
            $transport = new SerializingFailureTestSenderAndReceiver($serializer, $queues['transport']);
            $failureTransport = new SerializingFailureTestSenderAndReceiver($failureSerializer, $queues['failed']);
            $serializerLocator = new ServiceLocator(['transport' => static fn () => $serializer, 'failed' => static fn () => $failureSerializer]);

            $commandBus = new MessageBus([
                new AddBusNameStampMiddleware('command.bus'),
                new DecodeFailedMessageMiddleware($serializerLocator),
                new FailedMessageProcessingMiddleware(),
                new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [static function () use (&$calls) { $calls[] = 'command.bus'; }]])),
            ]);
            $eventBus = new MessageBus([
                new AddBusNameStampMiddleware('event.bus'),
                new DecodeFailedMessageMiddleware($serializerLocator),
                new FailedMessageProcessingMiddleware(),
                new HandleMessageMiddleware(new HandlersLocator([]), true),
            ]);
            $bus = new RoutableMessageBus(new ServiceLocator(['command.bus' => static fn () => $commandBus, 'event.bus' => static fn () => $eventBus]), $eventBus);

            $dispatcher = new EventDispatcher();
            $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy($maxRetries, 0)])));
            $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
            $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
            $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled) {
                $handled[] = $event->getEnvelope();
            });

            for ($i = 0; $i < $messageLimit && $receivers = array_filter(['transport' => $transport, 'failed' => $failureTransport], static fn ($receiver) => $receiver->getMessagesWaitingToBeReceived()); ++$i) {
                (new Worker($receivers, $bus, $dispatcher))->run();
            }

            $queues = ['transport' => $transport->getMessagesWaitingToBeReceived(), 'failed' => $failureTransport->getMessagesWaitingToBeReceived()];
        };

        $runWorkers(1);

        $this->assertSame([], $handled);

        class_alias(DummyMessage::class, $messageClass);
        $runWorkers(10);

        $this->assertSame(['command.bus'], $calls);
        $this->assertCount(1, $handled);
        $this->assertSame('command.bus', $handled[0]->last(BusNameStamp::class)?->getBusName());
        $this->assertSame(['transport' => [], 'failed' => []], $queues);
    }

    public static function provideMessagesThatFailToDecodeUntilTheirClassIsDeployed(): iterable
    {
        yield 'PHP, retried' => ['App\PhpMessageRetried', PhpSerializer::class, PhpSerializer::class, 1];
        yield 'PHP, from a PHP failure transport' => ['App\PhpMessageFromPhpFailureTransport', PhpSerializer::class, PhpSerializer::class, 0];
        yield 'PHP, from a JSON failure transport' => ['App\PhpMessageFromJsonFailureTransport', PhpSerializer::class, Serializer::class, 0];
        yield 'JSON, retried' => ['App\JsonMessageRetried', Serializer::class, Serializer::class, 1];
        yield 'JSON, from a JSON failure transport' => ['App\JsonMessageFromJsonFailureTransport', Serializer::class, Serializer::class, 0];
        yield 'JSON, from a PHP failure transport' => ['App\JsonMessageFromPhpFailureTransport', Serializer::class, PhpSerializer::class, 0];
    }

    #[DataProvider('provideMessagesThatFailToDecodeUntilTheirClassIsDeployedAndHaveDefaultStamps')]
    public function testMessageThatFailedToDecodeGetsItsDefaultStampsWhenReplayed(string $messageClass, string $serializerClass)
    {
        $serializer = new $serializerClass();
        $encodedEnvelope = $serializer->encode(new Envelope(new DummyMessage('API')));

        if (PhpSerializer::class === $serializerClass) {
            $encodedEnvelope['body'] = addslashes(str_replace('O:'.\strlen(DummyMessage::class).':"'.DummyMessage::class.'"', 'O:'.\strlen($messageClass).':"'.$messageClass.'"', stripslashes($encodedEnvelope['body'])));
        } else {
            $encodedEnvelope['headers']['type'] = $messageClass;
        }

        $transport = new SerializingFailureTestSenderAndReceiver($serializer, [$encodedEnvelope]);
        $failureTransport = new SerializingFailureTestSenderAndReceiver(new PhpSerializer(), []);

        $calls = [];
        $bus = new MessageBus([
            new AddDefaultStampsMiddleware(),
            // a new serializer per replay, as after a restart: the serializer remembers the types it could not denormalize
            new DecodeFailedMessageMiddleware(new ServiceLocator(['transport' => static fn () => new $serializerClass()])),
            new FailedMessageProcessingMiddleware(),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [static function (DummyMessage $message, string ...$arguments) use (&$calls) { $calls[] = $arguments; }]])),
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(0, 0)])));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        (new Worker(['transport' => $transport], $bus, $dispatcher))->run();

        $this->assertSame([], $calls);
        $this->assertCount(1, $failureTransport->getMessagesWaitingToBeReceived());

        class_alias(HandlerArgumentsProviderDummyMessage::class, $messageClass);
        (new Worker(['failed' => $failureTransport], $bus, $dispatcher))->run();

        $this->assertSame([['default']], $calls);
        $this->assertSame([], $failureTransport->getMessagesWaitingToBeReceived());
    }

    public static function provideMessagesThatFailToDecodeUntilTheirClassIsDeployedAndHaveDefaultStamps(): iterable
    {
        yield 'PHP' => ['App\PhpMessageWithDefaultStamps', PhpSerializer::class];
        yield 'JSON' => ['App\JsonMessageWithDefaultStamps', Serializer::class];
    }

    #[DataProvider('provideExceptionsThrownWhenDecoding')]
    public function testMessageWhoseSerializerThrowsIsSentToTheFailureTransportWithoutRetryAndReplayedOnceItDecodes(\Throwable $exception, bool $sign)
    {
        $encryptingSerializer = new EncryptingFailureTestSerializer(new Serializer());
        $serializer = $sign ? new SigningSerializer($encryptingSerializer, 'signing-key', [DummyMessage::class]) : $encryptingSerializer;
        $failureSerializer = $sign ? new SigningSerializer(new Serializer(), 'signing-key', [DummyMessage::class]) : new Serializer();

        $transport = new SerializingFailureTestSenderAndReceiver($serializer, [$serializer->encode(new Envelope(new DummyMessage('API')))]);
        $failureTransport = new SerializingFailureTestSenderAndReceiver($failureSerializer, []);
        $encryptingSerializer->decodingException = $exception;

        $calls = 0;
        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['transport' => static fn () => $serializer, 'failed' => static fn () => $failureSerializer])),
            new FailedMessageProcessingMiddleware(),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [static function () use (&$calls) { ++$calls; }]])),
        ]);

        $failures = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(3, 0)])));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures) {
            $failures[] = [RedeliveryStamp::getRetryCountFromEnvelope($event->getEnvelope()), $event->getThrowable()::class, $event->getThrowable()->getMessage()];
        });

        for ($i = 0; $i < 10 && $transport->getMessagesWaitingToBeReceived(); ++$i) {
            (new Worker(['transport' => $transport], $bus, $dispatcher))->run();
        }

        $this->assertSame([[0, UnrecoverableMessageHandlingException::class, 'Unknown encryption key.']], $failures);
        $this->assertSame(0, $calls);
        $this->assertSame([], $transport->getMessagesWaitingToBeReceived());
        $this->assertCount(1, $failureTransport->getMessagesWaitingToBeReceived());

        $encryptingSerializer->decodingException = null;
        (new Worker(['failed' => $failureTransport], $bus, $dispatcher))->run();

        $this->assertSame(1, $calls);
        $this->assertSame([], $failureTransport->getMessagesWaitingToBeReceived());
    }

    public static function provideExceptionsThrownWhenDecoding(): iterable
    {
        yield 'decoding failure' => [new MessageDecodingFailedException('Unknown encryption key.'), false];
        yield 'decoding failure, signed' => [new MessageDecodingFailedException('Unknown encryption key.'), true];
        yield 'other exception, signed' => [new \RuntimeException('Unknown encryption key.'), true];
    }

    public function testRetryThroughTransportSkipsTheHandlerWhoseResultCannotBeEncoded()
    {
        $transport = new InMemoryTransport(Serializer::create());

        $calls = ['a' => 0, 'b' => 0];
        $handlerA = static function () use (&$calls) {
            ++$calls['a'];
            $result = new \stdClass();
            $result->self = $result;

            return $result;
        };
        $handlerB = static function () use (&$calls) {
            if (1 === ++$calls['b']) {
                throw new \RuntimeException('Failure from call 1');
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [
            new HandlerDescriptor($handlerA, ['alias' => 'a']),
            new HandlerDescriptor($handlerB, ['alias' => 'b']),
        ]]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $transport->send(new Envelope(new DummyMessage('Hello')));

        (new Worker(['transport' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);

        $this->assertSame(['a' => 1, 'b' => 2], $calls);

        $acknowledged = $transport->getAcknowledged();
        $this->assertCount(2, $acknowledged);
        $this->assertSame([], $transport->getRejected());
        $this->assertSame(['Closure@a', 'Closure@b'], \array_map(static fn (HandledStamp $stamp) => $stamp->getHandlerName(), $acknowledged[1]->all(HandledStamp::class)));
    }

    public function testFailedMessageMovesFromJsonToXmlFailureTransport()
    {
        $this->assertHandledFromTheFailureTransport(new Serializer(null, 'json'), new Serializer(null, 'xml'));
    }

    public function testFailedMessageMovesFromXmlToJsonFailureTransport()
    {
        $this->assertHandledFromTheFailureTransport(new Serializer(null, 'xml'), new Serializer(null, 'json'));
    }

    public function testFailedMessageMovesToAFailureTransportThatUsesTheSameFormat()
    {
        $this->assertHandledFromTheFailureTransport(new Serializer(null, 'json'), new Serializer(null, 'json'));

        $serializer = new Serializer(null, 'xml');
        $this->assertHandledFromTheFailureTransport($serializer, $serializer);
    }

    private function assertHandledFromTheFailureTransport(Serializer $serializer, Serializer $failureSerializer): void
    {
        $transport = new InMemoryTransport($serializer);
        $failureTransport = new InMemoryTransport($failureSerializer);

        $calls = 0;
        $handler = static function () use (&$calls) {
            if (3 > ++$calls) {
                throw new \RuntimeException('Failure from call '.$calls);
            }
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [$handler]]))]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['transport' => static fn () => $transport]), new ServiceLocator(['transport' => static fn () => new MultiplierRetryStrategy(1, 0)])));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['transport' => static fn () => $failureTransport])));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(3));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $transport->send(new Envelope(new DummyMessage('Hello')));

        (new Worker(['transport' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);

        $this->assertSame(2, $calls);
        $this->assertCount(1, $failureTransport->getSent());

        (new Worker(['failure_transport' => $failureTransport], $bus, $dispatcher))->run(['sleep' => 0]);

        $this->assertSame(3, $calls);
        $this->assertSame([], $failureTransport->get());

        $acknowledged = $failureTransport->getAcknowledged();
        $this->assertCount(1, $acknowledged);
        $this->assertEquals(new DummyMessage('Hello'), $acknowledged[0]->getMessage());
        $this->assertSame('transport', $acknowledged[0]->last(SentToFailureTransportStamp::class)->getOriginalReceiverName());
    }
}

class DummyFailureTestSenderAndReceiver implements ReceiverInterface, SenderInterface
{
    private array $messagesWaiting = [];

    public function get(): iterable
    {
        $message = array_shift($this->messagesWaiting);

        if (null === $message) {
            return [];
        }

        return [$message];
    }

    public function ack(Envelope $envelope): void
    {
    }

    public function reject(Envelope $envelope): void
    {
    }

    public function send(Envelope $envelope): Envelope
    {
        $this->messagesWaiting[] = $envelope;

        return $envelope;
    }

    /**
     * @return Envelope[]
     */
    public function getMessagesWaitingToBeReceived(): array
    {
        return $this->messagesWaiting;
    }
}

class SerializingFailureTestSenderAndReceiver implements ReceiverInterface, SenderInterface
{
    public function __construct(
        private SerializerInterface $serializer,
        private array $encodedEnvelopes,
    ) {
    }

    public function get(): iterable
    {
        if (null === $encodedEnvelope = array_shift($this->encodedEnvelopes)) {
            return [];
        }

        try {
            return [$this->serializer->decode($encodedEnvelope)];
        } catch (MessageDecodingFailedException $e) {
            return [MessageDecodingFailedException::wrap($encodedEnvelope, $e->getMessage(), $e->getCode(), $e)];
        }
    }

    public function ack(Envelope $envelope): void
    {
    }

    public function reject(Envelope $envelope): void
    {
    }

    public function send(Envelope $envelope): Envelope
    {
        $this->encodedEnvelopes[] = $this->serializer->encode($envelope);

        return $envelope;
    }

    public function getMessagesWaitingToBeReceived(): array
    {
        return $this->encodedEnvelopes;
    }
}

class DummyTestHandler
{
    private int $timesCalled = 0;

    public function __construct(
        private bool $shouldThrow,
    ) {
    }

    public function __invoke()
    {
        ++$this->timesCalled;

        if ($this->shouldThrow) {
            throw new \Exception('Failure from call '.$this->timesCalled);
        }
    }

    public function getTimesCalled(): int
    {
        return $this->timesCalled;
    }

    public function setShouldThrow(bool $shouldThrow)
    {
        $this->shouldThrow = $shouldThrow;
    }
}

class HandlerArgumentsProviderDummyMessage extends DummyMessage implements DefaultStampsProviderInterface
{
    public function getDefaultStamps(): array
    {
        return [new HandlerArgumentsStamp(['default'])];
    }
}

class EncryptingFailureTestSerializer implements SerializerInterface
{
    public ?\Throwable $decodingException = null;

    public function __construct(
        private SerializerInterface $serializer,
    ) {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if ($this->decodingException) {
            throw $this->decodingException;
        }

        return $this->serializer->decode(['body' => base64_decode($encodedEnvelope['body'])] + $encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        $encodedEnvelope = $this->serializer->encode($envelope);

        // a decoding failure is sent again with its original body, which is encoded already
        if (!$envelope->getMessage() instanceof MessageDecodingFailedException) {
            $encodedEnvelope['body'] = base64_encode($encodedEnvelope['body']);
        }

        return $encodedEnvelope;
    }
}
