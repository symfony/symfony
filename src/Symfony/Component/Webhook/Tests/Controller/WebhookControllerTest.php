<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Controller\WebhookController;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Messenger\WebhookDeliveryStamp;

class WebhookControllerTest extends TestCase
{
    public function testRoutingBusReceivesEveryEventInsteadOfTheDefaultBus()
    {
        $request = new Request();
        $events = [new RemoteEvent('first', '1', []), new RemoteEvent('second', '2', [])];
        $parser = $this->createMock(RequestParserInterface::class);
        $parser->expects($this->once())->method('parse')->with($request, 'secret')->willReturn($events);
        $parser->method('createSuccessfulResponse')->willReturn(new Response('', 202));
        $defaultBus = $this->createMock(MessageBusInterface::class);
        $defaultBus->expects($this->never())->method('dispatch');
        $routingBus = new class implements MessageBusInterface {
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return new Envelope($this->messages[] = $message, $stamps);
            }
        };
        $controller = new WebhookController(['priority' => ['parser' => $parser, 'secret' => 'secret', 'bus' => $routingBus]], $defaultBus);

        $this->assertSame(202, $controller->handle('priority', $request)->getStatusCode());
        $this->assertCount(2, $routingBus->messages);
        foreach ($events as $i => $event) {
            $this->assertSame('priority', $routingBus->messages[$i]->getType());
            $this->assertSame($event, $routingBus->messages[$i]->getEvent());
        }
    }

    public function testNoParserAvailable()
    {
        $controller = new WebhookController([], new MessageBus());

        $response = $controller->handle('foo', new Request());

        $this->assertSame(404, $response->getStatusCode());
    }

    #[DataProvider('rejectedParseProvider')]
    public function testParserRejectsPayload($return)
    {
        $secret = '1234';
        $request = new Request();
        $parser = $this->createMock(RequestParserInterface::class);
        $parser
            ->expects($this->once())
            ->method('parse')
            ->with($request, $secret)
            ->willReturn($return);
        $parser
            ->expects($this->once())
            ->method('createRejectedResponse')
            ->with('Unable to parse the webhook payload.', $request)
            ->willReturn(new Response('Unable to parse the webhook payload.', 406));

        $controller = new WebhookController(
            ['foo' => ['parser' => $parser, 'secret' => $secret]],
            new MessageBus()
        );

        $response = $controller->handle('foo', $request);

        $this->assertSame(406, $response->getStatusCode());
        $this->assertSame('Unable to parse the webhook payload.', $response->getContent());
    }

    public static function rejectedParseProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty array' => [[]];
    }

    public function testParserAcceptsPayloadAndReturnsSingleEvent()
    {
        $secret = '1234';
        $request = new Request();
        $event = new RemoteEvent('name', 'id', ['payload']);
        $parser = $this->createMock(RequestParserInterface::class);
        $parser
            ->expects($this->once())
            ->method('parse')
            ->with($request, $secret)
            ->willReturn($event);
        $parser
            ->expects($this->once())
            ->method('createSuccessfulResponse')
            ->with($request)
            ->willReturn(new Response('', 202));
        $bus = new class implements MessageBusInterface {
            public ?object $message = null;

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return new Envelope($this->message = $message, $stamps);
            }
        };

        $controller = new WebhookController(
            ['foo' => ['parser' => $parser, 'secret' => $secret]],
            $bus,
        );

        $response = $controller->handle('foo', $request);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertInstanceOf(ConsumeRemoteEventMessage::class, $bus->message);
        $this->assertSame('foo', $bus->message->getType());
        $this->assertEquals($event, $bus->message->getEvent());
    }

    public function testParserAcceptsPayloadAndReturnsMultipleEvents()
    {
        $secret = '1234';
        $request = new Request();
        $event1 = new RemoteEvent('name1', 'id1', ['payload1']);
        $event2 = new RemoteEvent('name2', 'id2', ['payload2']);
        $parser = $this->createMock(RequestParserInterface::class);
        $parser
            ->expects($this->once())
            ->method('parse')
            ->with($request, $secret)
            ->willReturn([$event1, $event2]);
        $parser
            ->expects($this->once())
            ->method('createSuccessfulResponse')
            ->with($request)
            ->willReturn(new Response('', 202));
        $bus = new class implements MessageBusInterface {
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return new Envelope($this->messages[] = $message, $stamps);
            }
        };

        $controller = new WebhookController(
            ['foo' => ['parser' => $parser, 'secret' => $secret]],
            $bus,
        );

        $response = $controller->handle('foo', $request);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertCount(2, $bus->messages);
        $this->assertInstanceOf(ConsumeRemoteEventMessage::class, $bus->messages[0]);
        $this->assertSame('foo', $bus->messages[0]->getType());
        $this->assertEquals($event1, $bus->messages[0]->getEvent());
        $this->assertInstanceOf(ConsumeRemoteEventMessage::class, $bus->messages[1]);
        $this->assertSame('foo', $bus->messages[1]->getType());
        $this->assertEquals($event2, $bus->messages[1]->getEvent());
    }

    public function testReceivedEventWithoutRemoteEventIsDispatchedWhenParserReturnsNoEvent()
    {
        $request = new Request();
        $parser = $this->createStub(RequestParserInterface::class);
        $parser->method('parse')->willReturn(null);
        $parser->method('createRejectedResponse')->willReturn(new Response('', 406));

        $dispatcher = new EventDispatcher();
        $received = [];
        $dispatcher->addListener(WebhookReceivedEvent::class, static function (WebhookReceivedEvent $event) use (&$received) {
            $received[] = $event;
        });
        $dispatcher->addListener(WebhookRejectedEvent::class, fn () => $this->fail('No rejected event expected.'));

        $controller = new WebhookController(['foo' => ['parser' => $parser, 'secret' => '1234']], new MessageBus(), $dispatcher);

        $this->assertSame(406, $controller->handle('foo', $request)->getStatusCode());
        $this->assertCount(1, $received);
        $this->assertSame('foo', $received[0]->getType());
        $this->assertSame($request, $received[0]->getRequest());
        $this->assertSame([], $received[0]->getRemoteEvents());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $received[0]->getDeliveryId());
    }

    public function testRejectedEventIsDispatchedWhenParserThrows()
    {
        $request = new Request();
        $exception = new RejectWebhookException(401, 'Invalid signature.');
        $parser = $this->createStub(RequestParserInterface::class);
        $parser->method('parse')->willThrowException($exception);

        $dispatcher = new EventDispatcher();
        $rejected = [];
        $dispatcher->addListener(WebhookRejectedEvent::class, static function (WebhookRejectedEvent $event) use (&$rejected) {
            $rejected[] = $event;
        });

        $controller = new WebhookController(['foo' => ['parser' => $parser, 'secret' => '1234']], new MessageBus(), $dispatcher);

        try {
            $controller->handle('foo', $request);
            $this->fail('The exception thrown by the parser must be rethrown.');
        } catch (RejectWebhookException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertCount(1, $rejected);
        $this->assertSame('foo', $rejected[0]->getType());
        $this->assertSame($request, $rejected[0]->getRequest());
        $this->assertSame($exception, $rejected[0]->getException());
    }

    public function testReceivedEventIsDispatchedAndMessagesAreStamped()
    {
        $request = new Request();
        $event1 = new RemoteEvent('name1', 'id1', ['payload1']);
        $event2 = new RemoteEvent('name2', 'id2', ['payload2']);
        $parser = $this->createStub(RequestParserInterface::class);
        $parser->method('parse')->willReturn(['a' => $event1, 'b' => $event2]);
        $parser->method('createSuccessfulResponse')->willReturn(new Response('', 202));
        $bus = new class implements MessageBusInterface {
            /** @var list<Envelope> */
            public array $envelopes = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->envelopes[] = new Envelope($message, $stamps);
            }
        };

        $dispatcher = new EventDispatcher();
        $received = [];
        $dispatcher->addListener(WebhookReceivedEvent::class, static function (WebhookReceivedEvent $event) use (&$received) {
            $received[] = $event;
        });
        $dispatcher->addListener(WebhookRejectedEvent::class, fn () => $this->fail('No rejected event expected.'));

        $controller = new WebhookController(['foo' => ['parser' => $parser, 'secret' => '1234']], $bus, $dispatcher);

        $this->assertSame(202, $controller->handle('foo', $request)->getStatusCode());

        $this->assertCount(1, $received);
        $this->assertSame('foo', $received[0]->getType());
        $this->assertSame($request, $received[0]->getRequest());
        $this->assertSame([$event1, $event2], $received[0]->getRemoteEvents());

        $this->assertCount(2, $bus->envelopes);
        foreach ($bus->envelopes as $envelope) {
            $stamp = $envelope->last(WebhookDeliveryStamp::class);
            $this->assertInstanceOf(WebhookDeliveryStamp::class, $stamp);
            $this->assertSame('foo', $stamp->getType());
            $this->assertSame($received[0]->getDeliveryId(), $stamp->getDeliveryId());
        }
    }

    public function testReceivedEventIsDispatchedBeforeTheBus()
    {
        $parser = $this->createStub(RequestParserInterface::class);
        $parser->method('parse')->willReturn(new RemoteEvent('name', 'id', []));
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('The consumer failed.');
            }
        };

        $dispatcher = new EventDispatcher();
        $received = [];
        $dispatcher->addListener(WebhookReceivedEvent::class, static function (WebhookReceivedEvent $event) use (&$received) {
            $received[] = $event;
        });

        $controller = new WebhookController(['foo' => ['parser' => $parser, 'secret' => '1234']], $bus, $dispatcher);

        try {
            $controller->handle('foo', new Request());
            $this->fail('The exception thrown by the bus must not be caught.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The consumer failed.', $e->getMessage());
        }

        $this->assertCount(1, $received);
    }

    public function testEachDeliveryGetsItsOwnId()
    {
        $parser = $this->createStub(RequestParserInterface::class);
        $parser->method('parse')->willReturn(new RemoteEvent('name', 'id', []));
        $parser->method('createSuccessfulResponse')->willReturn(new Response('', 202));

        $dispatcher = new EventDispatcher();
        $ids = [];
        $dispatcher->addListener(WebhookReceivedEvent::class, static function (WebhookReceivedEvent $event) use (&$ids) {
            $ids[] = $event->getDeliveryId();
        });

        $controller = new WebhookController(['foo' => ['parser' => $parser, 'secret' => '1234']], new MessageBus(), $dispatcher);
        $controller->handle('foo', new Request());
        $controller->handle('foo', new Request());

        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);
    }
}
