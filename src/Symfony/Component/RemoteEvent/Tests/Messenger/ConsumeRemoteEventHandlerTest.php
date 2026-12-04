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
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Exception\LogicException;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventHandler;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\RemoteEvent\Tests\Fixtures\TestConsumer;

class ConsumeRemoteEventHandlerTest extends TestCase
{
    public function testSingleConsumer()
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

    public function testUnknownConsumerThrows()
    {
        $handler = new ConsumeRemoteEventHandler(new ServiceLocator([]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unable to find a consumer for message of type "unknown".');

        $handler(new ConsumeRemoteEventMessage('unknown', new RemoteEvent('name', 'id', [])));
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
}
