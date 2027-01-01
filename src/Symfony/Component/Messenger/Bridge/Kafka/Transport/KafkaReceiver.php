<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Kafka\Transport;

use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @internal
 */
final class KafkaReceiver implements ReceiverInterface, CloseableTransportInterface
{
    private ?KafkaConsumer $consumer = null;
    private ?Message $pending = null;
    /** @var \WeakReference<KafkaReceivedStamp>|null */
    private ?\WeakReference $receipt = null;

    /**
     * @param array<string, string> $options
     */
    public function __construct(
        private string $topic,
        private ?string $group,
        #[\SensitiveParameter] private array $options,
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * @param int $fetchSize
     */
    public function get(/* int $fetchSize = 1 */): iterable
    {
        if (null === $this->group) {
            throw new LogicException('Set the Kafka "group_id" option to consume messages.');
        }

        // Keep only one record in flight regardless of the fetch size, as committing an offset also acknowledges earlier records in the partition.
        if (null !== $this->pending) {
            if (null !== $this->receipt?->get()) {
                return [];
            }

            // The worker dropped the delivery without settling it. Rejoin at the committed offset.
            $this->close();
        }

        try {
            if (!$this->consumer) {
                $conf = new Conf();
                // A group without a committed offset must see its first record again after a restart.
                $conf->set('auto.offset.reset', 'earliest');
                foreach ($this->options as $name => $value) {
                    $conf->set($name, $value);
                }
                $conf->set('group.id', $this->group);
                $conf->set('enable.auto.commit', 'false');
                $conf->set('enable.auto.offset.store', 'false');

                // Let librdkafka assign and revoke partitions as members join and leave the group.
                $consumer = new KafkaConsumer($conf);
                $consumer->subscribe([$this->topic]);
                $this->consumer = $consumer;
            }

            $message = $this->consumer->consume(100);
        } catch (\Exception $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (null === $message || \RD_KAFKA_RESP_ERR__TIMED_OUT === $message->err || \RD_KAFKA_RESP_ERR__PARTITION_EOF === $message->err) {
            return [];
        }
        if (\RD_KAFKA_RESP_ERR_NO_ERROR !== $message->err) {
            throw new TransportException($message->errstr(), $message->err);
        }

        $encoded = [
            'body' => $message->payload ?? '',
            'headers' => (array) $message->headers,
            'extra' => ['topic' => $message->topic_name, 'partition' => $message->partition, 'offset' => $message->offset, 'key' => $message->key],
        ];
        try {
            $envelope = $this->serializer->decode($encoded);
        } catch (MessageDecodingFailedException $e) {
            $envelope = MessageDecodingFailedException::wrap($encoded, $e->getMessage(), $e->getCode(), $e);
        } catch (\Throwable $e) {
            $this->close();

            throw $e;
        }

        $this->pending = $message;
        $receipt = new KafkaReceivedStamp($this->topic, $message->partition, $message->offset, $message->key, $encoded['headers']);

        $this->receipt = \WeakReference::create($receipt);
        $id = new TransportMessageIdStamp($this->topic.':'.$message->partition.':'.$message->offset);

        return [$envelope->withoutAll(TransportMessageIdStamp::class)->with($receipt, $id)];
    }

    public function ack(Envelope $envelope): void
    {
        if (null === ($receipt = $this->receipt?->get()) || $receipt !== $envelope->last(KafkaReceivedStamp::class)) {
            throw new LogicException('The envelope does not belong to the current Kafka delivery.');
        }

        try {
            $this->consumer->commit($this->pending);
        } catch (\Exception $e) {
            // Rejoin at the committed offset after a failed commit, including a lost assignment.
            $this->close();

            throw new TransportException($e->getMessage(), 0, $e);
        }

        $this->pending = $this->receipt = null;
    }

    public function reject(Envelope $envelope): void
    {
        $this->ack($envelope);
    }

    public function close(): void
    {
        $consumer = $this->consumer;
        $this->consumer = $this->pending = $this->receipt = null;
        $consumer?->close();
    }
}
