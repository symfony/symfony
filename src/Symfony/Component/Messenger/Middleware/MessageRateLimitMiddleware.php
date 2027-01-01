<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Middleware;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Defers received messages that exceed their limit without pausing the worker.
 *
 * Register before the handlers, with senders that support delayed delivery.
 */
final class MessageRateLimitMiddleware implements MiddlewareInterface
{
    /**
     * @param \Closure(object): ?string $keyResolver Returns the limiter key for a message, or null to skip it
     * @param ContainerInterface        $senders     Locator of delayed senders keyed by receiver name
     */
    public function __construct(
        private readonly RateLimiterFactoryInterface $limiterFactory,
        private readonly \Closure $keyResolver,
        private readonly ContainerInterface $senders,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$received = $envelope->last(ReceivedStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $name = $received->getTransportName();
        if ($envelope->last(FlushBatchHandlersStamp::class) || !$this->senders->has($name) || null === $key = ($this->keyResolver)($envelope->getMessage())) {
            return $stack->next()->handle($envelope, $stack);
        }

        $limit = $this->limiterFactory->create($key)->consume();
        if ($limit->isAccepted()) {
            return $stack->next()->handle($envelope, $stack);
        }

        $delay = DelayStamp::delayUntil($limit->getRetryAfter());
        /** @var SenderInterface $sender */
        $sender = $this->senders->get($name);
        $deferred = $envelope
            ->withoutAll(AckStamp::class)
            ->withoutAll(ConsumedByWorkerStamp::class)
            ->withoutAll(ReceivedStamp::class)
            ->withoutAll(TransportMessageIdStamp::class)
            ->withoutAll(DelayStamp::class)
            ->with($received, $delay->getDelay() > 0 ? $delay : new DelayStamp(1))
        ;

        // Senders use this stamp to route back to the original queue, even on the first deferral.
        if (!$deferred->last(RedeliveryStamp::class)) {
            $deferred = $deferred->with(new RedeliveryStamp(0));
        }

        $sender->send($deferred);

        // The worker must acknowledge the original delivery, not the delayed copy.
        return $envelope->with(new SentStamp($sender::class, $name));
    }
}
