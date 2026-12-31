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

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;

final class DeduplicateMiddleware implements MiddlewareInterface
{
    public function __construct(private LockFactory $lockFactory)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$stamp = $envelope->last(DeduplicateStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $lock = null;

        if (!$envelope->last(ReceivedStamp::class)) {
            // a Key keeps the token of the lock it acquired, so a stamp that is dispatched again needs a new Key
            $stamp = new DeduplicateStamp((string) $stamp->getKey(), $stamp->getTtl(), $stamp->onlyDeduplicateInQueue());
            $envelope = $envelope->withoutAll(DeduplicateStamp::class)->with($stamp);
            $ttl = $stamp->getTtl();

            // the lock must still be held when the delay of the message ends
            if (null !== $ttl && $delayStamp = $envelope->last(DelayStamp::class)) {
                $ttl += max(0, $delayStamp->getDelay()) / 1000;
            }

            $lock = $this->lockFactory->createLockFromKey($stamp->getKey(), $ttl, false);

            if (!$lock->acquire()) {
                return $envelope;
            }
        } elseif ($stamp->onlyDeduplicateInQueue()) {
            $this->lockFactory->createLockFromKey($stamp->getKey())->release();
        }

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // preserve the original exception
            }

            throw $e;
        }

        if ($lock && $envelope->last(HandledStamp::class) && !$envelope->last(SentStamp::class)) {
            $lock->release();
        } elseif ($envelope->last(ReceivedStamp::class) && !$stamp->onlyDeduplicateInQueue()) {
            $this->lockFactory->createLockFromKey($stamp->getKey())->release();
        }

        return $envelope;
    }
}
