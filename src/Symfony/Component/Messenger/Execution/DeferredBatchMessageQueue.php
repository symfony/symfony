<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Execution;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Execution\Message\DeferredBatchMessage;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;

/**
 * @internal
 */
final class DeferredBatchMessageQueue
{
    /** @var array<int, array{object, list<DeferredBatchMessage>}> The batch handlers with their messages, in the order they were added */
    private array $messages = [];

    public function hasPending(): bool
    {
        return (bool) $this->messages;
    }

    public function add(object $batchHandler, string $transportName, Envelope $envelope, bool &$acked, float $queuedAt): void
    {
        $id = spl_object_id($batchHandler);
        $this->messages[$id][0] = $batchHandler;
        $this->messages[$id][1][] = new DeferredBatchMessage($transportName, $envelope, $acked, $queuedAt);
    }

    /**
     * Returns the last message of each batch handler to flush.
     *
     * The other messages stay in the queue when $force is false, since the handler can skip the flush.
     *
     * @return \SplObjectStorage<object, DeferredBatchMessage>
     */
    public function popFlushable(bool|float $force, float $now): \SplObjectStorage
    {
        $flushable = new \SplObjectStorage();

        foreach ($this->messages as $id => [$handler, $messages]) {
            $messages = array_values(array_filter($messages, static fn (DeferredBatchMessage $message) => !$message->acked));

            if ($messages && (\is_bool($force) || $force <= $now - end($messages)->queuedAt)) {
                $flushable[$handler] = array_pop($messages);

                if (false !== $force) {
                    $messages = [];
                }
            }

            if ($messages) {
                $this->messages[$id][1] = $messages;
            } else {
                unset($this->messages[$id]);
            }
        }

        return $flushable;
    }

    /**
     * Combines the acks that the batch handlers of a message sent, once they all did.
     *
     * Returns null while some batch handlers didn't send theirs, or when the message already has its outcome.
     *
     * @param array{Envelope, list<array>}|null $batch The dispatched envelope and the acks received so far, null once the message has its outcome
     */
    public static function combineAcks(?array &$batch, array $acks): ?array
    {
        if (null === $batch) {
            return null;
        }

        [$envelope, $received] = $batch;
        foreach ($acks as [$transportName, $ackEnvelope, $e]) {
            $received[] = [$transportName, $ackEnvelope, $e];
        }

        $pending = [];
        $handledStamps = [];
        foreach ($envelope->all(HandledStamp::class) as $stamp) {
            $handledStamps[$stamp->getHandlerName()] = $stamp;
        }
        foreach ($envelope->all(NoAutoAckStamp::class) as $stamp) {
            $name = $stamp->getHandlerDescriptor()->getName();
            $pending[$name] = true;
            unset($handledStamps[$name]);
        }

        $exceptions = [];
        foreach ($received as [, $ackEnvelope, $e]) {
            if ($e instanceof HandlerFailedException) {
                foreach ($e->getWrappedExceptions() as $name => $exception) {
                    unset($pending[$name]);
                    $exceptions[$name] = $exception;
                }
            } elseif (null !== $e) {
                // an error that isn't tied to a batch handler gives the message its outcome
                $pending = [];
                $exceptions[] = $e;
            } elseif ($stamp = $ackEnvelope->last(HandledStamp::class)) {
                $name = $stamp->getHandlerName();
                unset($pending[$name]);
                $handledStamps[$name] = $stamp;
            }
        }

        if ($pending) {
            $batch = [$envelope, $received];

            return null;
        }

        $batch = null;

        if (1 === \count($received)) {
            return $received[0];
        }

        $envelope = $envelope->withoutAll(NoAutoAckStamp::class)->withoutAll(HandledStamp::class)->with(...array_values($handledStamps));

        return [$received[0][0], $envelope, $exceptions ? new HandlerFailedException($envelope, $exceptions) : null];
    }
}
