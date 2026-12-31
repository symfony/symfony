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

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DeduplicateMiddleware;
use Symfony\Component\Messenger\Middleware\ExpirationMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\ExpirationStamp;
use Symfony\Component\Messenger\Stamp\ExpiredStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class ExpirationMiddlewareTest extends MiddlewareTestCase
{
    public function testMessageWithoutExpirationIsHandled()
    {
        $envelope = new Envelope(new DummyMessage('Hello'));

        $middleware = new ExpirationMiddleware(new MockClock('2026-10-20 12:00:00'));

        $this->assertSame($envelope, $middleware->handle($envelope, $this->getStackMock()));
    }

    public function testMessageIsHandledUntilItsDeadline()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $envelope = new Envelope(new DummyMessage('Hello'), [new ExpirationStamp($clock->now()->modify('+1 second'))]);

        $middleware = new ExpirationMiddleware($clock);

        $this->assertSame($envelope, $middleware->handle($envelope, $this->getStackMock()));
    }

    public function testExpiredMessageIsDiscarded()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $envelope = new Envelope(new DummyMessage('Hello'), [new ExpirationStamp($clock->now()->modify('-1 second'))]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Discarding message {class} expired on {expiration}',
                $this->callback(static fn (array $context) => DummyMessage::class === $context['class'] && str_starts_with($context['expiration'], '2026-10-20T11:59:59')),
            );

        $middleware = new ExpirationMiddleware($clock, $logger);

        $this->assertNotNull($middleware->handle($envelope, $this->getStackMock(false))->last(ExpiredStamp::class));
    }

    public function testMessageExpiringAtTheCurrentTimeIsDiscarded()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $envelope = new Envelope(new DummyMessage('Hello'), [new ExpirationStamp($clock->now())]);

        $middleware = new ExpirationMiddleware($clock);

        $this->assertNotNull($middleware->handle($envelope, $this->getStackMock(false))->last(ExpiredStamp::class));
    }

    public function testDiscardingAnExpiredMessageOnReceiptReleasesItsDeduplicationLock()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $transport = new InMemoryTransport();
        $bus = $this->createDeduplicatingBus($clock, $transport);

        $bus->dispatch(new DummyMessage('first'), [new DeduplicateStamp('order-42'), new ExpirationStamp($clock->now()->modify('+10 seconds'))]);
        $bus->dispatch(new DummyMessage('duplicate'), [new DeduplicateStamp('order-42')]);
        $this->assertCount(1, $transport->getSent());

        // the deadline passes while the message waits in the transport
        $clock->sleep(20);
        $bus->dispatch($transport->getSent()[0]->with(new ReceivedStamp('async')));

        // the lock of the discarded message must not swallow the next one of the same key
        $bus->dispatch(new DummyMessage('second'), [new DeduplicateStamp('order-42')]);
        $this->assertCount(2, $transport->getSent());
    }

    public function testDiscardingAnExpiredMessageOnDispatchReleasesItsDeduplicationLock()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $transport = new InMemoryTransport();
        $bus = $this->createDeduplicatingBus($clock, $transport);

        $bus->dispatch(new DummyMessage('expired'), [new DeduplicateStamp('order-42'), new ExpirationStamp($clock->now()->modify('-1 minute'))]);
        $this->assertCount(0, $transport->getSent());

        $bus->dispatch(new DummyMessage('fresh'), [new DeduplicateStamp('order-42'), new ExpirationStamp($clock->now()->modify('+1 day'))]);
        $this->assertCount(1, $transport->getSent());
    }

    public function testDiscardedEnvelopeDispatchedAgainWithALaterDeadlineIsDeduplicated()
    {
        $clock = new MockClock('2026-10-20 12:00:00');
        $transport = new InMemoryTransport();
        $bus = $this->createDeduplicatingBus($clock, $transport);

        $discarded = $bus->dispatch(new DummyMessage('Hello'), [new DeduplicateStamp('order-42'), new ExpirationStamp($clock->now()->modify('-1 minute'))]);
        $bus->dispatch($discarded, [new ExpirationStamp($clock->now()->modify('+1 day'))]);
        $bus->dispatch(new DummyMessage('duplicate'), [new DeduplicateStamp('order-42')]);

        $this->assertCount(1, $transport->getSent());
    }

    public function testTheDeadlineSurvivesSerialization()
    {
        $stamp = new ExpirationStamp($expiresAt = new \DateTimeImmutable('2026-10-20 11:59:59.123456', new \DateTimeZone('UTC')));

        $this->assertSame((float) $expiresAt->format('U.u'), unserialize(serialize($stamp))->getTimestamp());
    }

    #[DataProvider('transportSerializers')]
    public function testTheDeadlineKeepsItsMicrosecondsThroughTheTransport(SerializerInterface $serializer)
    {
        $expiresAt = new \DateTimeImmutable('2026-10-20 12:59:59.123456', new \DateTimeZone('+01:00'));
        $envelope = new Envelope(new DummyMessage('Hello'), [new ExpirationStamp($expiresAt)]);

        $stamp = $serializer->decode($serializer->encode($envelope))->last(ExpirationStamp::class);

        $this->assertSame((float) $expiresAt->format('U.u'), $stamp->getTimestamp());
    }

    public static function transportSerializers(): iterable
    {
        yield 'php' => [new PhpSerializer()];
        yield 'symfony' => [Serializer::create()];
    }

    private function createDeduplicatingBus(MockClock $clock, InMemoryTransport $transport): MessageBus
    {
        return new MessageBus([
            new DeduplicateMiddleware(new LockFactory(new InMemoryStore())),
            new ExpirationMiddleware($clock),
            new SendMessageMiddleware(new SendersLocator([DummyMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $transport]))),
        ]);
    }
}
