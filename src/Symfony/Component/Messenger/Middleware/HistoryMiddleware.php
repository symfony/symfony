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

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\Attribute\ExcludeFromHistory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\History\HistoryStoreInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Records in the history each attempt of a worker to handle a message.
 *
 * The message is kept without the stamps of its delivery, so that it can be dispatched again as a new message.
 * A message is kept only when its encoded form fits in the maximum size, the attempt is recorded either way.
 * The messages whose class has the #[ExcludeFromHistory] attribute are not recorded.
 * Neither are the messages that a batch handler buffers, since the batch handles them later.
 * A failure of the store is logged and never fails the message.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class HistoryMiddleware implements MiddlewareInterface
{
    /**
     * @var array<class-string, bool>
     */
    private array $excluded = [];

    /**
     * @param int $maxSize The maximum size, in bytes, of the encoded messages that are kept
     */
    public function __construct(
        private HistoryStoreInterface $store,
        private SerializerInterface $serializer,
        private int $maxSize = 65536,
        private ?LoggerInterface $logger = null,
        private ?ClockInterface $clock = null,
    ) {
        $this->clock ??= new Clock();
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null === $transportName = $envelope->last(ReceivedStamp::class)?->getTransportName()) {
            return $stack->next()->handle($envelope, $stack);
        }

        // a batch handler buffers the message, and the batch is handled later
        if (null !== $envelope->last(FlushBatchHandlersStamp::class) || $this->isExcluded($envelope->getMessage()::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $handledAt = $this->clock->now();
        $entry = [
            $envelope->getMessage()::class,
            $transportName,
            $handledAt,
            RedeliveryStamp::getRetryCountFromEnvelope($envelope),
            // encoded before the handlers run, as they can change the message
            $this->encode($envelope),
        ];

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            $this->record($entry, $e);

            throw $e;
        }

        if (null === $envelope->last(NoAutoAckStamp::class)) {
            $this->record($entry);
        }

        return $envelope;
    }

    /**
     * @param array{class-string, string, \DateTimeImmutable, int, array{body: string, headers?: array<string, string>}|null} $entry
     */
    private function record(array $entry, ?\Throwable $error = null): void
    {
        [$messageClass, $transportName, $handledAt, $retryCount, $encodedEnvelope] = $entry;
        $now = $this->clock->now();
        $duration = (int) round(((float) $now->format('U.u') - (float) $handledAt->format('U.u')) * 1000);

        if ($error instanceof WrappedExceptionsInterface) {
            $error = array_values($error->getWrappedExceptions())[0] ?? $error;
        }

        try {
            $this->store->add(new HistoryEntry($messageClass, $transportName, $handledAt, max(0, $duration), $retryCount, $error ? $error::class.': '.$error->getMessage() : null, $encodedEnvelope));
        } catch (\Throwable $e) {
            $this->logger?->error('The history could not record message {class}: {error}', ['class' => $messageClass, 'transport' => $transportName, 'error' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * @return array{body: string, headers?: array<string, string>}|null
     */
    private function encode(Envelope $envelope): ?array
    {
        $busNameStamp = $envelope->last(BusNameStamp::class);

        try {
            $encodedEnvelope = $this->serializer->encode(new Envelope($envelope->getMessage(), $busNameStamp ? [$busNameStamp] : []));
        } catch (\Throwable) {
            return null;
        }

        return \strlen($encodedEnvelope['body']) > $this->maxSize ? null : $encodedEnvelope;
    }

    /**
     * @param class-string $messageClass
     */
    private function isExcluded(string $messageClass): bool
    {
        if (isset($this->excluded[$messageClass])) {
            return $this->excluded[$messageClass];
        }

        foreach ([$messageClass] + class_parents($messageClass) + class_implements($messageClass) as $class) {
            if ((new \ReflectionClass($class))->getAttributes(ExcludeFromHistory::class)) {
                return $this->excluded[$messageClass] = true;
            }
        }

        return $this->excluded[$messageClass] = false;
    }
}
