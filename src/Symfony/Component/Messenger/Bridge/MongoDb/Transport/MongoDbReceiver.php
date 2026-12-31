<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\MongoDb\Transport;

use MongoDB\Model\BSONDocument;
use Symfony\Component\Messenger\Bridge\MongoDb\Stamp\MongoDbReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Alessandro Lai <alessandro.lai85@gmail.com>
 */
class MongoDbReceiver implements QueueStatsAwareInterface, ListableReceiverInterface, QueueReceiverInterface, KeepaliveReceiverInterface, ReleasableReceiverInterface
{
    public function __construct(
        private Connection $connection,
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * Fetches one message at a time, with a single server request per claimed message.
     *
     * @return iterable<Envelope>
     */
    public function get(int $fetchSize = 1): iterable
    {
        $fetchSize = max(1, $fetchSize);
        while ($fetchSize-- > 0 && null !== $document = $this->connection->get()) {
            yield $this->createEnvelope($document);
        }
    }

    /**
     * Fetches one message at a time from the given queues, with a single server request per claimed message.
     *
     * @param string[] $queueNames
     *
     * @return iterable<Envelope>
     */
    public function getFromQueues(array $queueNames, int $fetchSize = 1): iterable
    {
        $queueNames = array_values($queueNames);
        $fetchSize = max(1, $fetchSize);
        while ($fetchSize-- > 0 && null !== $document = $this->connection->get($queueNames)) {
            yield $this->createEnvelope($document);
        }
    }

    public function ack(Envelope $envelope): void
    {
        $this->connection->ack($this->findReceivedStamp($envelope)->getId());
    }

    public function reject(Envelope $envelope): void
    {
        $this->connection->reject($this->findReceivedStamp($envelope)->getId());
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->connection->keepalive($this->findReceivedStamp($envelope)->getId(), $seconds);
    }

    public function release(Envelope $envelope): void
    {
        $this->connection->release($this->findReceivedStamp($envelope)->getId());
    }

    /**
     * @return iterable<Envelope>
     */
    public function all(?int $limit = null): iterable
    {
        foreach ($this->connection->findAll($limit) as $document) {
            yield $this->createEnvelope($document);
        }
    }

    public function find(mixed $id): ?Envelope
    {
        $document = $this->connection->find((string) $id);

        if (!$document instanceof BSONDocument) {
            return null;
        }

        return $this->createEnvelope($document);
    }

    public function getMessageCount(): int
    {
        return $this->connection->getMessageCount();
    }

    public function getQueueStats(): array
    {
        return $this->connection->getQueueStats();
    }

    private function findReceivedStamp(Envelope $envelope): MongoDbReceivedStamp
    {
        return $envelope->last(MongoDbReceivedStamp::class) ?? throw new LogicException('No MongoDbReceivedStamp found on the Envelope.');
    }

    private function createEnvelope(BSONDocument $document): Envelope
    {
        $documentId = (string) $document['_id'];

        if (($document['headers'] ?? null) instanceof \stdClass) {
            $headers = (array) $document['headers'];
        } else {
            $headers = null;
        }

        $encodedEnvelope = [
            'body' => $document['body'] ?? null,
            'headers' => $headers,
        ];

        try {
            $envelope = $this->serializer->decode($encodedEnvelope);
        } catch (MessageDecodingFailedException $exception) {
            $envelope = MessageDecodingFailedException::wrap($encodedEnvelope, $exception->getMessage(), $exception->getCode(), $exception);
        }

        return $envelope->withoutAll(TransportMessageIdStamp::class)->with(
            new MongoDbReceivedStamp($documentId, $document['queueName'] ?? null),
            new TransportMessageIdStamp($documentId)
        );
    }
}
