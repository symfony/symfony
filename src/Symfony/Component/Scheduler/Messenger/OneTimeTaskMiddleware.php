<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Messenger;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

/**
 * Skips the handlers of the received messages whose one-time task is recorded as done.
 *
 * The record of the task is read before the handlers run, and it is written once they return.
 * A message that is redelivered while its task is running is handled again: tasks must cope with that.
 * Claiming the task instead would leave it claimed forever when a worker crashes, and the task would never run.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OneTimeTaskMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly OneTimeTaskStoreInterface $store,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null === $envelope->last(ReceivedStamp::class) || null === $id = $envelope->last(OneTimeTaskStamp::class)?->id) {
            return $stack->next()->handle($envelope, $stack);
        }

        if (OneTimeTaskState::Done === $this->store->get($id)?->state) {
            $this->logger?->info('Skipping message {class}, one-time task "{id}" is done already', ['class' => $envelope->getMessage()::class, 'id' => $id]);

            return $envelope;
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
