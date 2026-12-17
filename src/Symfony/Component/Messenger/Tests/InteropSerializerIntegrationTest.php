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

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnIdleListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\AddBusNameStampMiddleware;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Worker;

class InteropSerializerIntegrationTest extends TestCase
{
    private array $attempts = [];

    public function testAppConsumesAMessageSentByAnotherAppThroughABusItDoesNotHave()
    {
        $transport = new InMemoryTransport(new InteropSerializer(Serializer::create()));

        $this->sendFromAppA($transport, $message = new DummyMessage('Hello'));
        $this->consumeInAppB($transport);

        $this->assertEquals([$message], $this->attempts);
        $this->assertCount(1, $transport->getAcknowledged());
    }

    public function testWithoutInteropSerializerTheBusOfTheSenderBreaksTheConsumer()
    {
        $transport = new InMemoryTransport(Serializer::create());

        $this->sendFromAppA($transport, new DummyMessage('Hello'));
        $this->consumeInAppB($transport);

        $this->assertSame([], $this->attempts);
        $this->assertCount(1, $transport->getRejected());
    }

    public function testConsumerRetriesAreCountedAndStop()
    {
        $transport = new InMemoryTransport(new InteropSerializer(Serializer::create()));

        $this->sendFromAppA($transport, new DummyMessage('Hello'));
        $this->consumeInAppB($transport, failing: true);

        $this->assertCount(3, $this->attempts, 'The message is handled once, then retried twice.');
        $this->assertCount(3, $transport->getSent(), 'The message is sent by app A, then twice by app B for retries.');
    }

    public function testFailureTransportKeepsTheRetriesAndTheOriginalTransportOfFailedMessages()
    {
        $transport = new InMemoryTransport(new InteropSerializer(Serializer::create()));
        $failureTransport = new InMemoryTransport(new InteropSerializer(Serializer::create()));

        $this->sendFromAppA($transport, $message = new DummyMessage('Hello'));

        $failing = true;
        $bus = new MessageBus([
            new FailedMessageProcessingMiddleware(),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [new HandlerDescriptor(function (DummyMessage $message) use (&$failing) {
                $this->attempts[] = $message;

                if ($failing) {
                    throw new \RuntimeException('Handling failed.');
                }
            }, ['from_transport' => 'orders'])]])),
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());
        $dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(['orders' => static fn (): InMemoryTransport => $transport, 'failed' => static fn (): InMemoryTransport => $failureTransport]),
            new ServiceLocator(['orders' => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(1, 0, 1, 0, 0), 'failed' => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(1, 0, 1, 0, 0)]),
        ));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['orders' => static fn (): InMemoryTransport => $failureTransport])));

        (new Worker(['orders' => $transport], $bus, $dispatcher))->run();

        $this->assertCount(2, $this->attempts, 'The message is handled once, then retried once.');
        $this->assertCount(1, $failed = $failureTransport->all());

        $failed = current($failed);
        $this->assertSame('orders', $failed->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        $this->assertSame('Handling failed.', $failed->last(ErrorDetailsStamp::class)?->getExceptionMessage());
        $this->assertSame(0, RedeliveryStamp::getRetryCountFromEnvelope($failed));

        // messenger:failed:retry consumes the failure transport one message at a time
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        (new Worker(['failed' => $failureTransport], $bus, $dispatcher))->run();

        $this->assertCount(3, $this->attempts);
        $this->assertCount(1, $failed = $failureTransport->all());
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope(current($failed)));

        $failing = false;
        (new Worker(['failed' => $failureTransport], $bus, $dispatcher))->run();

        $this->assertEquals([$message, $message, $message, $message], $this->attempts, 'The handler of the original transport runs for the messages of the failure transport.');
        $this->assertSame([], $failureTransport->all());
    }

    public function testTheOriginalTransportOfAFailureIsTrustedOnlyFromAFailureTransport()
    {
        $serializer = new InteropSerializer(Serializer::create());
        $internalSerializer = $this->createMock(SerializerInterface::class);
        $internalSerializer->expects($this->never())->method('decode');

        $bus = new MessageBus([
            new DecodeFailedMessageMiddleware(new ServiceLocator(['orders' => static fn (): InteropSerializer => $serializer, 'internal' => static fn () => $internalSerializer]), ['failed']),
            new FailedMessageProcessingMiddleware(['failed']),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [
                new HandlerDescriptor(function () { $this->attempts[] = 'orders'; }, ['from_transport' => 'orders']),
                new HandlerDescriptor(function () { $this->attempts[] = 'internal'; }, ['from_transport' => 'internal']),
            ]])),
        ]);

        // the sender of a message can write the headers of a retry from a failure transport
        $encoded = $serializer->encode(new Envelope(new DummyMessage('Hello')));
        $encoded['headers']['X-Message-Stamp-'.RedeliveryStamp::class] = json_encode([['retryCount' => 0]]);
        $encoded['headers']['X-Message-Stamp-'.SentToFailureTransportStamp::class] = json_encode([['originalReceiverName' => 'internal']]);

        $bus->dispatch($serializer->decode($encoded)->with(new ReceivedStamp('orders')));

        $this->assertSame(['orders'], $this->attempts);

        $this->expectException(MessageDecodingFailedException::class);
        $bus->dispatch($serializer->decode(['body' => 'not JSON'] + $encoded)->with(new ReceivedStamp('orders')));
    }

    public function testAppConsumesAMessageRelayedByTheOutboxOfAnotherApp()
    {
        $transport = new InMemoryTransport(new InteropSerializer(Serializer::create()));
        $outbox = new InMemoryTransport();
        $ordersSender = new OutboxSender($transport, $outbox, 'orders', 'outbox');

        $this->sendFromAppA($ordersSender, $message = new DummyMessage('Hello'));

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());
        (new Worker(['outbox' => $outbox], $this->createBusOfAppA($ordersSender), $dispatcher))->run();

        $this->consumeInAppB($transport);

        $this->assertEquals([$message], $this->attempts);
        $this->assertCount(1, $transport->getAcknowledged());
    }

    public function testTheConsumerKeepsTheIdentityOfTheMessage()
    {
        $transport = new InMemoryTransport(new InteropSerializer(Serializer::create()));

        $sent = (new MessageBus([
            new FlowContextMiddleware(true),
            new SendMessageMiddleware(new SendersLocator([DummyMessage::class => ['orders']], new ServiceLocator(['orders' => static fn (): InMemoryTransport => $transport]))),
        ]))->dispatch(new DummyMessage('Hello'));

        $handled = [];
        $bus = new MessageBus([
            new FlowContextMiddleware(true),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [static function (DummyMessage $message, Envelope $envelope) use (&$handled) {
                $handled[] = $envelope;
            }]])),
        ]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());
        (new Worker(['orders' => $transport], $bus, $dispatcher))->run();

        $this->assertCount(1, $handled);
        $this->assertSame($sent->last(MessageIdStamp::class)->getId(), $handled[0]->last(MessageIdStamp::class)?->getId());
        $this->assertSame($sent->last(CorrelationStamp::class)->getId(), $handled[0]->last(CorrelationStamp::class)?->getId());
    }

    private function sendFromAppA(SenderInterface $sender, object $message): void
    {
        $this->createBusOfAppA($sender)->dispatch($message);
    }

    private function createBusOfAppA(SenderInterface $sender): MessageBus
    {
        return new MessageBus([
            new AddBusNameStampMiddleware('app_a.bus'),
            new SendMessageMiddleware(new SendersLocator([DummyMessage::class => ['orders']], new ServiceLocator(['orders' => static fn (): SenderInterface => $sender]))),
        ]);
    }

    private function consumeInAppB(InMemoryTransport $transport, bool $failing = false): void
    {
        $bus = new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [function (DummyMessage $message) use ($failing) {
                $this->attempts[] = $message;

                if ($failing) {
                    throw new \RuntimeException('Handling failed.');
                }
            }]])),
        ]);

        $dispatcher = new EventDispatcher();
        // stops the worker if retries are never counted
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(10));
        $dispatcher->addSubscriber(new StopWorkerOnIdleListener());
        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(['orders' => static fn (): InMemoryTransport => $transport]),
            new ServiceLocator(['orders' => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(2, 0, 1, 0, 0)]),
        ));

        (new Worker(['orders' => $transport], new RoutableMessageBus(new ServiceLocator(['app_b.bus' => static fn (): MessageBus => $bus]), $bus), $dispatcher))->run();
    }
}
