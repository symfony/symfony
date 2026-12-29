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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class AmazonSqsReceiver implements KeepaliveReceiverInterface, QueueStatsAwareInterface, ReleasableReceiverInterface
{
    private SerializerInterface $serializer;

    public function __construct(
        private Connection $connection,
        ?SerializerInterface $serializer = null,
    ) {
        $this->serializer = $serializer ?? new PhpSerializer();
    }

    /**
     * @param int $fetchSize
     */
    public function get(/* int $fetchSize = 1 */): iterable
    {
        $fetchSize = \func_num_args() > 0 ? max(1, func_get_arg(0)) : 1;

        try {
            if (!$sqsEnvelopes = $this->connection->get($fetchSize)) {
                return;
            }
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        foreach ($sqsEnvelopes as $sqsEnvelope) {
            $stamps = [
                new AmazonSqsReceivedStamp($sqsEnvelope['id'], $sqsEnvelope['system_attributes'] ?? []),
                new TransportMessageIdStamp($sqsEnvelope['id']),
            ];

            try {
                yield $this->serializer->decode($sqsEnvelope = [
                    'body' => $sqsEnvelope['body'],
                    'headers' => $sqsEnvelope['headers'],
                ])->withoutAll(TransportMessageIdStamp::class)->with(...$stamps);
            } catch (MessageDecodingFailedException $e) {
                yield MessageDecodingFailedException::wrap($sqsEnvelope, $e->getMessage(), $e->getCode(), $e)->with(...$stamps);
            }
        }
    }

    public function ack(Envelope $envelope): void
    {
        try {
            $this->connection->delete($this->findSqsReceivedStampId($envelope));
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function reject(Envelope $envelope): void
    {
        try {
            $this->connection->reject($this->findSqsReceivedStampId($envelope));
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        try {
            $this->connection->keepalive($this->findSqsReceivedStampId($envelope), $seconds);
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function release(Envelope $envelope): void
    {
        try {
            $this->connection->release($this->findSqsReceivedStampId($envelope));
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function getQueueStats(): array
    {
        try {
            return $this->connection->getQueueStats();
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    public function getMessageCount(): int
    {
        try {
            return $this->connection->getMessageCount();
        } catch (AsyncAwsException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    private function findSqsReceivedStampId(Envelope $envelope): string
    {
        return $envelope->last(AmazonSqsReceivedStamp::class)?->getId() ?? throw new LogicException('No AmazonSqsReceivedStamp found on the Envelope.');
    }
}
