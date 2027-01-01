<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Transport;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\BatchAcknowledgingReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\BatchKeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\BatchSenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * @author Vincent Touzet <vincent.touzet@gmail.com>
 */
class DoctrineTransport implements TransportInterface, BatchSenderInterface, SetupableTransportInterface, QueueStatsAwareInterface, ListableReceiverInterface, BatchKeepaliveReceiverInterface, ReleasableReceiverInterface, BatchAcknowledgingReceiverInterface
{
    private DoctrineReceiver $receiver;
    private DoctrineSender $sender;

    public function __construct(
        private Connection $connection,
        private SerializerInterface $serializer,
    ) {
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
        $this->getReceiver()->ack($envelope);
    }

    public function ackBatch(array $envelopes): void
    {
        if (self::class !== static::class && self::class !== (new \ReflectionMethod($this, 'ack'))->class) {
            foreach ($envelopes as $envelope) {
                $this->ack($envelope);
            }

            return;
        }

        $this->getReceiver()->ackBatch($envelopes);
    }

    public function reject(Envelope $envelope): void
    {
        $this->getReceiver()->reject($envelope);
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->getReceiver()->keepalive($envelope, $seconds);
    }

    public function keepaliveBatch(array $envelopes, ?int $seconds = null): void
    {
        if (self::class !== static::class && self::class !== (new \ReflectionMethod($this, 'keepalive'))->class) {
            $failure = null;
            foreach ($envelopes as $envelope) {
                try {
                    $this->keepalive($envelope, $seconds);
                } catch (\Throwable $e) {
                    $failure ??= $e;
                }
            }

            if ($failure) {
                throw $failure;
            }

            return;
        }

        $this->getReceiver()->keepaliveBatch($envelopes, $seconds);
    }

    public function release(Envelope $envelope): void
    {
        $this->getReceiver()->release($envelope);
    }

    public function getQueueStats(): array
    {
        return $this->getReceiver()->getQueueStats();
    }

    public function getMessageCount(): int
    {
        return $this->getReceiver()->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        return $this->getReceiver()->all($limit);
    }

    public function find(mixed $id): ?Envelope
    {
        return $this->getReceiver()->find($id);
    }

    public function send(Envelope $envelope): Envelope
    {
        return $this->getSender()->send($envelope);
    }

    public function sendBatch(array $envelopes): array
    {
        return $this->getSender()->sendBatch($envelopes);
    }

    public function setup(): void
    {
        $this->connection->setup();
    }

    /**
     * Adds the Table to the Schema if this transport uses this connection.
     */
    public function configureSchema(Schema $schema, DbalConnection $forConnection, \Closure $isSameDatabase): Schema
    {
        return $this->connection->configureSchema($schema, $forConnection, $isSameDatabase);
    }

    /**
     * Adds extra SQL if the given table was created by the Connection.
     *
     * @return string[]
     *
     * @deprecated since Symfony 8.1, to be removed in 9.0
     */
    public function getExtraSetupSqlForTable(Table $createdTable): array
    {
        trigger_deprecation('symfony/messenger', '8.1', 'The "%s()" method is deprecated and will be removed in 9.0.', __METHOD__);

        return [];
    }

    private function getReceiver(): DoctrineReceiver
    {
        return $this->receiver ??= new DoctrineReceiver($this->connection, $this->serializer);
    }

    private function getSender(): DoctrineSender
    {
        return $this->sender ??= new DoctrineSender($this->connection, $this->serializer);
    }
}
