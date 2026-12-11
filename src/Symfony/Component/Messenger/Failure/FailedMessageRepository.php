<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Failure;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Stamp\UnverifiedDecodingFailureStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Reads and removes the messages pending in the failure transports.
 *
 * This is what the "messenger:failed:*" commands are built on, so that listing,
 * inspecting, removing and redispatching a failed message can also be done from
 * outside the console.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class FailedMessageRepository
{
    public function __construct(
        /**
         * @var ServiceProviderInterface<ReceiverInterface>
         */
        private ServiceProviderInterface $failureTransports,
        private ?string $globalFailureTransportName = null,
        private ?PhpSerializer $phpSerializer = null,
        private ?MessageBusInterface $messageBus = null,
    ) {
    }

    public static function getMessageId(Envelope $envelope): mixed
    {
        return $envelope->last(TransportMessageIdStamp::class)?->getId();
    }

    /**
     * Strips the stamps that must not survive a redispatch.
     */
    public static function prepareForRedispatch(Envelope $envelope): Envelope
    {
        // DecodeFailedMessageMiddleware needs these non-sendable stamps to keep the stamps of an unverified decoding failure away from a signed message,
        // and a signing transport needs the second one: without its ReceivedStamp, the message would look dispatched in this process
        $envelope = $envelope
            ->withoutStampsOfType(NonSendableStampInterface::class)
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(...$envelope->all(UnverifiedDecodingFailureStamp::class))
            ->with($envelope->last(TrustStamp::class) ?? TrustStamp::untrusted());

        // DecodeFailedMessageMiddleware needs it to find the serializer of a decoding failure, and removes it once decoded
        return $envelope->getMessage() instanceof MessageDecodingFailedException ? $envelope : $envelope->withoutAll(SentToFailureTransportStamp::class);
    }

    /**
     * @return list<string>
     */
    public function getTransportNames(): array
    {
        return array_keys($this->failureTransports->getProvidedServices());
    }

    public function getGlobalTransportName(): ?string
    {
        return $this->globalFailureTransportName;
    }

    public function supportsListing(?string $transport = null): bool
    {
        return $this->getReceiver($transport) instanceof ListableReceiverInterface;
    }

    /**
     * @return int|null The number of pending messages, or null when the transport cannot count them
     */
    public function count(?string $transport = null): ?int
    {
        $receiver = $this->getReceiver($transport);

        return $receiver instanceof MessageCountAwareInterface ? $receiver->getMessageCount() : null;
    }

    public function find(mixed $id, ?string $transport = null): ?Envelope
    {
        $receiver = $this->getListableReceiver($transport);

        $this->phpSerializer?->acceptPhpIncompleteClass();
        try {
            return $receiver->find($id);
        } finally {
            $this->phpSerializer?->rejectPhpIncompleteClass();
        }
    }

    /**
     * The limit bounds the number of messages that match the filter, and the offset skips that many of them.
     *
     * @return iterable<Envelope>
     */
    public function all(?string $transport = null, ?FailedMessageFilter $filter = null, ?int $limit = null, int $offset = 0): iterable
    {
        // resolve the receiver now so that an unusable transport is reported by
        // this call rather than by the first iteration of the returned generator
        $receiver = $this->getListableReceiver($transport);

        return $this->iterate($receiver, $filter, $limit, max(0, $offset));
    }

    public function remove(Envelope $envelope, ?string $transport = null): void
    {
        $this->getReceiver($transport)->reject($envelope);
    }

    /**
     * Dispatches the message again and drops it from the failure transport.
     */
    public function redispatch(Envelope $envelope, ?string $transport = null): void
    {
        if (!$this->messageBus) {
            throw new LogicException('Cannot redispatch a failed message without a message bus.');
        }

        $this->messageBus->dispatch(self::prepareForRedispatch($envelope));

        // ack rather than reject: the failure transport is done with this message
        $this->getReceiver($transport)->ack($envelope);
    }

    public function getReceiver(?string $transport = null): ReceiverInterface
    {
        if (null === $transport ??= $this->globalFailureTransportName) {
            throw new InvalidArgumentException(\sprintf('No default failure transport is defined. Available transports are: "%s".', implode('", "', $this->getTransportNames())));
        }

        if (!$this->failureTransports->has($transport)) {
            throw new InvalidArgumentException(\sprintf('The "%s" failure transport was not found. Available transports are: "%s".', $transport, implode('", "', $this->getTransportNames())));
        }

        return $this->failureTransports->get($transport);
    }

    private function getListableReceiver(?string $transport): ListableReceiverInterface
    {
        if (!($receiver = $this->getReceiver($transport)) instanceof ListableReceiverInterface) {
            throw new InvalidArgumentException(\sprintf('The "%s" failure transport does not support listing messages.', $transport ?? $this->globalFailureTransportName));
        }

        return $receiver;
    }

    /**
     * @return \Generator<Envelope>
     */
    private function iterate(ListableReceiverInterface $receiver, ?FailedMessageFilter $filter, ?int $limit, int $offset): \Generator
    {
        $this->phpSerializer?->acceptPhpIncompleteClass();
        try {
            if (!$filter || $filter->isEmpty()) {
                // a receiver always lists from its first message, so the offset is skipped here and added to the limit the receiver is given
                foreach ($receiver->all(null === $limit ? null : $limit + $offset) as $envelope) {
                    if (0 < $offset--) {
                        continue;
                    }

                    yield $envelope;
                }

                return;
            }

            if (null !== $limit && 1 > $limit) {
                return;
            }

            $count = 0;
            foreach ($receiver->all() as $envelope) {
                if ($filter->matches($envelope)) {
                    if (0 < $offset--) {
                        continue;
                    }

                    yield $envelope;

                    if (null !== $limit && ++$count >= $limit) {
                        return;
                    }
                }
            }
        } finally {
            $this->phpSerializer?->rejectPhpIncompleteClass();
        }
    }
}
