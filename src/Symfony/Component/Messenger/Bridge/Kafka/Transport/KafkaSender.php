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
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\BatchSendFailedException;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Sender\BatchSenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @internal
 */
final class KafkaSender implements BatchSenderInterface, CloseableTransportInterface
{
    private ?Producer $producer = null;
    private ?ProducerTopic $topic = null;
    private array $reports = [];

    /**
     * @param array<string, string> $options
     */
    public function __construct(
        private string $topicName,
        #[\SensitiveParameter] private array $options,
        private SerializerInterface $serializer,
    ) {
    }

    public function send(Envelope $envelope): Envelope
    {
        return $this->sendBatch([$envelope])[0];
    }

    public function sendBatch(array $envelopes): array
    {
        $records = [];
        foreach ($envelopes as $key => $envelope) {
            if ($envelope->last(DelayStamp::class)?->getDelay() > 0) {
                throw new LogicException('Kafka does not support delayed messages. Set the retry delay to zero.');
            }

            $stamp = $this->getStamp($envelope);
            $encoded = $this->serializer->encode($envelope);

            $records[$key] = [$stamp->partition ?? \RD_KAFKA_PARTITION_UA, $encoded['body'], $stamp?->key, ($encoded['headers'] ?? []) + ($stamp->headers ?? [])];
        }

        $this->reports = [];
        $errors = [];
        try {
            $this->connect();
            foreach ($records as $key => [$partition, $body, $messageKey, $headers]) {
                try {
                    $this->topic->producev($partition, 0, $body, $messageKey, $headers, 0, (string) $key);
                } catch (\Exception $e) {
                    $errors[$key] = new TransportException($e->getMessage(), 0, $e);
                }
            }

            $result = $this->producer->flush(10000);
        } catch (\Exception $e) {
            $this->close();

            throw new TransportException($e->getMessage(), 0, $e);
        }

        $sent = [];
        foreach ($envelopes as $key => $envelope) {
            $report = $this->reports[$key] ?? null;
            if ($report instanceof TransportMessageIdStamp) {
                $sent[$key] = $envelope->with($report);
            } else {
                $errors[$key] ??= $report ?? new TransportException('Missing Kafka delivery report.');
            }
        }
        if (\RD_KAFKA_RESP_ERR_NO_ERROR !== $result) {
            $this->close();
        }
        $this->reports = [];

        if (!$sent && $errors) {
            throw reset($errors);
        }
        if ($errors) {
            throw new BatchSendFailedException($sent, $errors);
        }

        return $sent;
    }

    public function close(): void
    {
        $this->topic = $this->producer = null;
        $this->reports = [];
    }

    private function getStamp(Envelope $envelope): ?KafkaStamp
    {
        if ($stamp = $envelope->last(KafkaStamp::class)) {
            foreach ($stamp->headers as $name => $value) {
                if (self::isSerializerHeader($name)) {
                    throw new InvalidArgumentException(\sprintf('The Kafka header "%s" is reserved for the serializer.', $name));
                }
            }

            return $stamp;
        }

        if (!$envelope->last(RedeliveryStamp::class) || $this->topicName !== ($received = $envelope->last(KafkaReceivedStamp::class))?->topic) {
            return null;
        }

        // A retry can switch between an inline message and a claim. Let the serializer rebuild its headers.
        $headers = [];
        foreach ($received->headers as $name => $value) {
            if (null === $value || self::isSerializerHeader($name)) {
                continue;
            }

            $headers[$name] = $value;
        }

        return new KafkaStamp($received->key, $received->partition, $headers);
    }

    private static function isSerializerHeader(string $name): bool
    {
        return \in_array($name, ['type', 'Content-Type', 'Body-Sign', 'Sign-Algo', 'Sign-Trust', 'Sign-Headers'], true)
            || str_starts_with($name, 'X-Message-Stamp-')
            || str_starts_with($name, 'X-Symfony-Messenger-Claim-Check');
    }

    private function connect(): void
    {
        if ($this->producer) {
            return;
        }

        $conf = new Conf();
        foreach ($this->options as $name => $value) {
            $conf->set($name, $value);
        }
        // The native producer retains the callback, so it must not capture the sender.
        $reports = &$this->reports;
        $conf->setDrMsgCb(static function (Producer $producer, Message $message) use (&$reports) {
            $reports[$message->opaque] = $message->err
                ? new TransportException($message->errstr(), $message->err)
                : new TransportMessageIdStamp($message->topic_name.':'.$message->partition.':'.$message->offset);
        });
        $this->producer = new Producer($conf);
        $this->topic = $this->producer->newTopic($this->topicName);
    }
}
