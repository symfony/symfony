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
        $dispatcher->addListener(RemoteEventConsumedEvent::class, static function (RemoteEventConsumedEvent $event) use (&$consumed): void {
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
        $dispatcher->addListener(RemoteEventUnhandledEvent::class, static function (RemoteEventUnhandledEvent $event) use (&$unhandled): void {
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
}
