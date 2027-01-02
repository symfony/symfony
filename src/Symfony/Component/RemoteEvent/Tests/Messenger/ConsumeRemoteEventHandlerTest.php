<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Tests\Messenger;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Exception\LogicException;
use Symfony\Component\RemoteEvent\Exception\UnhandledRemoteEventException;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventHandler;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\RemoteEvent\Tests\Fixtures\TestConsumer;

class ConsumeRemoteEventHandlerTest extends TestCase
{
    public function testConsumedEventIsDispatched()
    {
        $remoteEvent = new RemoteEvent('issues', 'id', []);
        $consumer = new class implements ConsumerInterface {
            public ?RemoteEvent $consumed = null;

            public function consume(RemoteEvent $event): void
            {
                $this->consumed = $event;
            }
        };

        $dispatcher = new EventDispatcher();
        $consumed = [];
        $dispatcher->addListener(RemoteEventConsumedEvent::class, static function (RemoteEventConsumedEvent $event) use (&$consumed) {
            $consumed[] = $event;
        });
        $dispatcher->addListener(RemoteEventUnhandledEvent::class, fn () => $this->fail('No unhandled event expected.'));

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator(['github' => static fn () => $consumer]), $dispatcher);
        $handler(new ConsumeRemoteEventMessage('github', $remoteEvent));

        $this->assertSame($remoteEvent, $consumer->consumed);
        $this->assertCount(1, $consumed);
        $this->assertSame('github', $consumed[0]->getType());
        $this->assertSame($remoteEvent, $consumed[0]->getEvent());
    }

    public function testUnhandledEventIsDispatchedAndExceptionIsNotRethrown()
    {
        $remoteEvent = new RemoteEvent('star', 'id', []);
        $consumer = new class implements ConsumerInterface {
            public function consume(RemoteEvent $event): void
            {
                throw new UnhandledRemoteEventException($event);
            }
        };

        $dispatcher = new EventDispatcher();
        $unhandled = [];
        $dispatcher->addListener(RemoteEventUnhandledEvent::class, static function (RemoteEventUnhandledEvent $event) use (&$unhandled) {
            $unhandled[] = $event;
        });
        $dispatcher->addListener(RemoteEventConsumedEvent::class, fn () => $this->fail('No consumed event expected.'));

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator(['github' => static fn () => $consumer]), $dispatcher);
        $handler(new ConsumeRemoteEventMessage('github', $remoteEvent));

        $this->assertCount(1, $unhandled);
        $this->assertSame('github', $unhandled[0]->getType());
        $this->assertSame($remoteEvent, $unhandled[0]->getEvent());
        $this->assertSame($remoteEvent, $unhandled[0]->getException()->getEvent());
        $this->assertSame('The remote event "star" was not handled.', $unhandled[0]->getException()->getMessage());
    }

    public function testUnhandledExceptionIsNotRethrownWithoutDispatcher()
    {
        $consumer = new class implements ConsumerInterface {
            public function consume(RemoteEvent $event): void
            {
                throw new UnhandledRemoteEventException($event, 'Not interested in stars.');
            }
        };

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator(['github' => static fn () => $consumer]));
        $handler(new ConsumeRemoteEventMessage('github', new RemoteEvent('star', 'id', [])));

        $this->addToAssertionCount(1);
    }

    public function testOtherExceptionsAreRethrown()
    {
        $exception = new \RuntimeException('Boom.');
        $consumer = new class($exception) implements ConsumerInterface {
            public function __construct(private \Throwable $exception)
            {
            }

            public function consume(RemoteEvent $event): void
            {
                throw $this->exception;
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(RemoteEventConsumedEvent::class, fn () => $this->fail('No consumed event expected.'));
        $dispatcher->addListener(RemoteEventUnhandledEvent::class, fn () => $this->fail('No unhandled event expected.'));

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator(['github' => static fn () => $consumer]), $dispatcher);

        $this->expectExceptionObject($exception);

        $handler(new ConsumeRemoteEventMessage('github', new RemoteEvent('issues', 'id', [])));
    }

    public function testMissingConsumer()
    {
        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unable to find a consumer for message of type "github".');

        $handler(new ConsumeRemoteEventMessage('github', new RemoteEvent('issues', 'id', [])));
    }

    public function testTraversableConsumerIsNotIterated()
    {
        $consumer = new class extends TestConsumer implements \IteratorAggregate {
            public function getIterator(): \Traversable
            {
                throw new \BadMethodCallException('Consumer implementing Traversable should not be iterated.');
            }
        };

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([
            'test' => static fn () => $consumer,
        ]));

        $event = new RemoteEvent('name', 'id', ['payload']);
        $handler(new ConsumeRemoteEventMessage('test', $event));

        $this->assertSame([$event], $consumer->events);
    }

    public function testMultipleConsumers()
    {
        $order = [];
        $consumer1 = new class($order) implements ConsumerInterface {
            public function __construct(private array &$order)
            {
            }

            public function consume(RemoteEvent $event): void
            {
                $this->order[] = 'first:'.$event->getId();
            }
        };
        $consumer2 = new class($order) implements ConsumerInterface {
            public function __construct(private array &$order)
            {
            }

            public function consume(RemoteEvent $event): void
            {
                $this->order[] = 'second:'.$event->getId();
            }
        };

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([
            'test' => static fn () => [$consumer1, $consumer2],
        ]));

        $handler(new ConsumeRemoteEventMessage('test', new RemoteEvent('name', '42', [])));

        $this->assertSame(['first:42', 'second:42'], $order);
    }

    public function testEmptyConsumersIterableThrows()
    {
        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([
            'empty' => static fn () => [],
        ]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unable to find a consumer for message of type "empty".');

        $handler(new ConsumeRemoteEventMessage('empty', new RemoteEvent('name', 'id', [])));
    }

    public function testInvalidConsumerInIterableThrows()
    {
        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([
            'invalid' => static fn () => [new TestConsumer(), new \stdClass()],
        ]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The consumer "stdClass" for message of type "invalid" must implement "Symfony\Component\RemoteEvent\Consumer\ConsumerInterface".');

        $handler(new ConsumeRemoteEventMessage('invalid', new RemoteEvent('name', 'id', [])));
    }

    public function testAConsumerThatDoesNotHandleTheEventDoesNotStopTheNextOnes()
    {
        $unhandling = new class implements ConsumerInterface {
            public function consume(RemoteEvent $event): void
            {
                throw new UnhandledRemoteEventException($event);
            }
        };
        $consumer = new TestConsumer();

        $dispatcher = new EventDispatcher();
        $dispatched = [];
        foreach ([RemoteEventConsumedEvent::class, RemoteEventUnhandledEvent::class] as $class) {
            $dispatcher->addListener($class, static function (object $event) use (&$dispatched) {
                $dispatched[] = $event::class;
            });
        }

        $handler = new ConsumeRemoteEventHandler(new ServiceLocator(['test' => static fn () => [$unhandling, $consumer]]), $dispatcher);
        $handler(new ConsumeRemoteEventMessage('test', $event = new RemoteEvent('name', 'id', [])));

        $this->assertSame([$event], $consumer->events);
        $this->assertSame([RemoteEventUnhandledEvent::class, RemoteEventConsumedEvent::class], $dispatched);
    }
}
