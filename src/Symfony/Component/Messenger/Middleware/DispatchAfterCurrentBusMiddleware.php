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

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Sender\OutboxSender;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * Allow to configure messages to be handled after the current bus is finished.
 *
 * I.e, messages dispatched from a handler with a DispatchAfterCurrentBus stamp
 * will actually be handled once the current message being dispatched is fully
 * handled.
 *
 * For instance, using this middleware before the DoctrineTransactionMiddleware
 * means sub-dispatched messages with a DispatchAfterCurrentBus stamp would be
 * handled after the Doctrine transaction has been committed.
 *
 * While an inbox records the current message, a message sent only to outboxes is dispatched at once.
 * The outbox forwards it after the transaction is committed.
 * Any other message is refused.
 * The inbox commits its record before such a message is dispatched.
 * When that dispatch fails, a retry skips the handlers and the message is lost.
 *
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
class DispatchAfterCurrentBusMiddleware implements MiddlewareInterface
{
    private ?QueuedEnvelope $head = null;
    private ?QueuedEnvelope $tail = null;

    /**
     * @var bool this property is used to signal if we are inside a the first/root call to
     *           MessageBusInterface::dispatch() or if dispatch has been called inside a message handler
     */
    private bool $isRootDispatchCallRunning = false;

    /**
     * The name of the transport whose inbox records the message of the root dispatch.
     */
    private ?string $inboxTransportName = null;
    private ?SendersLocatorInterface $sendersLocator = null;
    private ?InboxMiddleware $inboxMiddleware = null;

    public function __construct(?SendersLocatorInterface $sendersLocator = null, ?InboxMiddleware $inboxMiddleware = null)
    {
        $this->sendersLocator = $sendersLocator;
        $this->inboxMiddleware = $inboxMiddleware;
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null !== $envelope->last(DispatchAfterCurrentBusStamp::class)) {
            if ($this->isRootDispatchCallRunning) {
                if (null === $this->inboxTransportName) {
                    $queued = new QueuedEnvelope($envelope, $stack);
                    if (null === $this->tail) {
                        $this->head = $queued;
                    } else {
                        $this->tail->next = $queued;
                    }
                    $this->tail = $queued;

                    return $envelope;
                }

                if (!$this->isSentToOutboxesOnly($envelope)) {
                    throw new LogicException(\sprintf('Cannot dispatch message "%s" after the current message. The inbox of the "%s" transport records the current message in a database transaction. A message dispatched after that transaction would be lost if its dispatch failed. Send that message to a transport that has an outbox. Or dispatch the message without "%s", to handle it in the same transaction.', $envelope->getMessage()::class, $this->inboxTransportName, DispatchAfterCurrentBusStamp::class));
                }
            }

            $envelope = $envelope->withoutAll(DispatchAfterCurrentBusStamp::class);
        }

        if ($this->isRootDispatchCallRunning) {
            /*
             * A call to MessageBusInterface::dispatch() was made from inside the main bus handling,
             * but the message does not have the stamp. So, process it like normal.
             */
            $tail = $this->tail;
            try {
                return $stack->next()->handle($envelope, $stack);
            } catch (\Throwable $e) {
                // drop the messages queued by the failed dispatch, they were likely dependent on it
                $hasDroppedMessages = $tail !== $this->tail;
                $this->truncate($tail);

                throw $hasDroppedMessages ? self::withoutNewHandledStamps($e, $envelope) : $e;
            }
        }

        // First time we get here, mark as inside a "root dispatch" call:
        $this->isRootDispatchCallRunning = true;
        $this->inboxTransportName = $this->inboxMiddleware?->getConsumer($envelope);
        try {
            // Execute the whole middleware stack & message handling for main dispatch:
            $returnedEnvelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            /*
             * Whenever an exception occurs while handling a message that has
             * queued other messages, we drop the queued ones.
             * This is intentional since the queued commands were likely dependent
             * on the preceding command.
             */
            $hasDroppedMessages = null !== $this->head;
            $this->truncate(null);
            $this->isRootDispatchCallRunning = false;
            $this->inboxTransportName = null;

            throw $hasDroppedMessages ? self::withoutNewHandledStamps($e, $envelope) : $e;
        }

        $this->inboxTransportName = null;

        // "Root dispatch" call is finished, dispatch stored messages.
        $exceptions = [];
        while (null !== $queueItem = $this->head) {
            if (null === $this->head = $queueItem->next) {
                $this->tail = null;
            }
            $queueItem->next = null;
            $tail = $this->tail;
            try {
                // Execute the stored messages
                $queueItem->getStack()->next()->handle($queueItem->getEnvelope(), $queueItem->getStack());
            } catch (\Throwable $exception) {
                // Gather all exceptions
                $exceptions[] = $exception;
                // Restore queue to previous state
                $this->truncate($tail);
            }
        }

        $this->isRootDispatchCallRunning = false;
        if ($exceptions) {
            throw new DelayedMessageHandlingException($exceptions, $returnedEnvelope);
        }

        return $returnedEnvelope;
    }

    private function truncate(?QueuedEnvelope $tail): void
    {
        if (null === $tail) {
            $discarded = $this->head;
            $this->head = null;
        } else {
            $discarded = $tail->next;
            $tail->next = null;
        }
        $this->tail = $tail;

        // Unlink a long chain iteratively to avoid recursive destruction on failure.
        while (null !== $discarded) {
            $next = $discarded->next;
            $discarded->next = null;
            $discarded = $next;
        }
    }

    /**
     * A retry must run again the handlers that queued the dropped messages, but not the ones that succeeded in earlier attempts.
     */
    private static function withoutNewHandledStamps(\Throwable $e, Envelope $envelope): \Throwable
    {
        return $e instanceof HandlerFailedException ? new HandlerFailedException($e->getEnvelope()->withoutAll(HandledStamp::class)->with(...$envelope->all(HandledStamp::class)), $e->getWrappedExceptions()) : $e;
    }

    private function isSentToOutboxesOnly(Envelope $envelope): bool
    {
        $hasSenders = false;

        foreach ($this->sendersLocator?->getSenders($envelope) ?? [] as $sender) {
            if (!$sender instanceof OutboxSender) {
                return false;
            }

            $hasSenders = true;
        }

        return $hasSenders;
    }
}

/**
 * @internal
 */
final class QueuedEnvelope
{
    public ?self $next = null;
    private Envelope $envelope;

    public function __construct(
        Envelope $envelope,
        private StackInterface $stack,
    ) {
        $this->envelope = $envelope->withoutAll(DispatchAfterCurrentBusStamp::class);
    }

    public function getEnvelope(): Envelope
    {
        return $this->envelope;
    }

    public function getStack(): StackInterface
    {
        return $this->stack;
    }
}
