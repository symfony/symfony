<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmazonSqs\Transport;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentForRetryStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\BatchSenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class AmazonSqsTransport implements TransportInterface, BatchSenderInterface, KeepaliveReceiverInterface, ReleasableReceiverInterface, SetupableTransportInterface, CloseableTransportInterface, QueueStatsAwareInterface, ResetInterface
{
    private SerializerInterface $serializer;

    public function __construct(
        private Connection $connection,
        ?SerializerInterface $serializer = null,
        private (ReceiverInterface&MessageCountAwareInterface)|null $receiver = null,
        private ?SenderInterface $sender = null,
        private bool $handleRetries = true,
        private ?LoggerInterface $logger = null,
    ) {
        $this->serializer = $serializer ?? new PhpSerializer();
    }

    /**
     * @param int $fetchSize
     */
    public function get(/* int $fetchSize = 1 */): iterable
    {
        $fetchSize = \func_num_args() > 0 ? func_get_arg(0) : 1;

        return $this->getReceiver()->get($fetchSize);
    }

    public function ack(Envelope $envelope): void
    {
        if (!$this->handleRetries && $envelope->last(SentForRetryStamp::class)?->isSent) {
            $this->getReceiver()->reject($envelope);

            return;
        }

        $this->getReceiver()->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->getReceiver()->reject($envelope);
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $receiver = $this->getReceiver();
        if ($receiver instanceof KeepaliveReceiverInterface) {
            $receiver->keepalive($envelope, $seconds);
        }
    }

    public function release(Envelope $envelope): void
    {
        $receiver = $this->getReceiver();
        if ($receiver instanceof ReleasableReceiverInterface) {
            $receiver->release($envelope);
        }
    }

    public function getQueueStats(): array
    {
        $receiver = $this->getReceiver();

        return $receiver instanceof QueueStatsAwareInterface ? $receiver->getQueueStats() : ['count' => $receiver->getMessageCount()];
    }

    public function getMessageCount(): int
    {
        return $this->getReceiver()->getMessageCount();
    }

    public function send(Envelope $envelope): Envelope
    {
        if (!$this->handleRetries && $this->isRedelivered($envelope)) {
            return $envelope;
        }

        return $this->getSender()->send($envelope);
    }

    public function sendBatch(array $envelopes): array
    {
        $sender = $this->getSender();

        if ($sender instanceof BatchSenderInterface && ($this->handleRetries || !array_filter($envelopes, $this->isRedelivered(...)))) {
            return $sender->sendBatch($envelopes);
        }

        $sent = [];

        foreach ($envelopes as $key => $envelope) {
            try {
                $sent[$key] = $this->send($envelope);
            } catch (\Throwable $e) {
                throw new BatchSendFailedException($sent, array_fill_keys(array_keys(array_diff_key($envelopes, $sent)), $e));
            }
        }

        return $sent;
    }

    public function setup(): void
    {
        try {
            $this->connection->setup();
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function reset(): void
    {
        try {
            $this->connection->reset();
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function close(): void
    {
        $this->reset();
    }

    private function getReceiver(): MessageCountAwareInterface&ReceiverInterface
    {
        return $this->receiver ??= new AmazonSqsReceiver($this->connection, $this->serializer);
    }

    private function getSender(): SenderInterface
    {
        return $this->sender ??= new AmazonSqsSender($this->connection, $this->serializer, $this->logger);
    }

    private function isRedelivered(Envelope $envelope): bool
    {
        return 0 < RedeliveryStamp::getRetryCountFromEnvelope($envelope);
    }
}
