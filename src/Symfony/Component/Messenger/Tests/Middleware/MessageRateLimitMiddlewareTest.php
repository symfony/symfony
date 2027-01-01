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

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DeduplicateMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MessageRateLimitMiddleware;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class MessageRateLimitMiddlewareTest extends MiddlewareTestCase
{
    public function testWorkerDefersOnlyMessagesOverTheirOwnLimit()
    {
        $transport = new InMemoryTransport();
        $senders = new Container();
        $senders->set('api', $transport);
        foreach (['a', 'a', 'b'] as $key) {
            $transport->send(new Envelope(new DummyMessage($key), [new DelayStamp(0)]));
        }

        $handled = [];
        $bus = new MessageBus([
            new MessageRateLimitMiddleware($this->createFactory(), static fn (DummyMessage $message) => $message->getMessage(), $senders),
            new HandleMessageMiddleware(new HandlersLocator([DummyMessage::class => [static function (DummyMessage $message) use (&$handled) {
                $handled[] = $message->getMessage();
            }]])),
        ]);

        (new Worker(['api' => $transport], $bus))->run(['stop_when_empty' => true, 'time_limit' => 5]);

        $this->assertSame(['a', 'b'], $handled);
        $this->assertCount(3, $transport->getAcknowledged());
        $this->assertCount(4, $transport->getSent());
        $deferred = $transport->getSent()[3];
        $this->assertSame('a', $deferred->getMessage()->getMessage());
        $this->assertCount(1, $deferred->all(DelayStamp::class));
        $this->assertGreaterThan(0, $deferred->last(DelayStamp::class)->getDelay());
        $this->assertNull($deferred->last(AckStamp::class));
        $this->assertSame(0, $deferred->last(RedeliveryStamp::class)->getRetryCount());
    }

    public function testDeferringPreservesRetryHistoryAndTheDeduplicationLock()
    {
        $senders = new Container();
        $senders->set('api', $transport = new InMemoryTransport());
        $factory = $this->createFactory();
        $factory->create('a')->consume();
        $locks = new LockFactory(new InMemoryStore());
        $stamp = new DeduplicateStamp('a', 7200);
        $lock = $locks->createLockFromKey($stamp->getKey(), 7200, false);
        $this->assertTrue($lock->acquire());

        $bus = new MessageBus([
            new DeduplicateMiddleware($locks),
            new MessageRateLimitMiddleware($factory, static fn () => 'a', $senders),
        ]);
        $retry = new RedeliveryStamp(2);
        $bus->dispatch(new DummyMessage('a'), [new ReceivedStamp('api'), $stamp, $retry]);

        $this->assertSame([$retry], $transport->getSent()[0]->all(RedeliveryStamp::class));
        $this->assertTrue($lock->isAcquired());

        $factory->create('a')->reset();
        $bus->dispatch($transport->getSent()[0]);
        $this->assertFalse($lock->isAcquired());
    }

    public function testDispatchFlushAndUnmatchedMessagesAreIgnored()
    {
        $senders = new Container();
        $senders->set('api', new InMemoryTransport());
        $calls = 0;
        $middleware = new MessageRateLimitMiddleware($this->createFactory(), static function () use (&$calls) {
            ++$calls;

            return null;
        }, $senders);
        $envelope = new Envelope(new \stdClass());
        $middleware->handle($envelope, $this->getStackMock());
        $received = $envelope->with(new ReceivedStamp('api'));
        $middleware->handle($received->with(new FlushBatchHandlersStamp(true)), $this->getStackMock());
        $middleware->handle($envelope->with(new ReceivedStamp('other')), $this->getStackMock());
        $middleware->handle($received, $this->getStackMock());

        $this->assertSame(1, $calls);
    }

    public function testSendFailureIsPropagated()
    {
        $senders = new Container();
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->willThrowException(new TransportException('not sent'));
        $senders->set('api', $sender);
        $factory = $this->createFactory();
        $factory->create('a')->consume();
        $middleware = new MessageRateLimitMiddleware($factory, static fn () => 'a', $senders);

        $this->expectException(TransportException::class);
        $middleware->handle(new Envelope(new \stdClass(), [new ReceivedStamp('api')]), $this->getStackMock(false));
    }

    private function createFactory(): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => 'api', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
    }
}
