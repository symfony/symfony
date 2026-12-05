<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Redis\Transport;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Alexander Schranz <alexander@sulu.io>
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
class RedisReceiver implements KeepaliveReceiverInterface, MessageCountAwareInterface, ListableReceiverInterface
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

        retry:
        if (null === $messages = $this->connection->get($fetchSize)) {
            return [];
        }

        $envelopes = [];
        $shouldRetry = false;

        foreach ($messages as $message) {
            if (null === $message['data']) {
                $shouldRetry = true;

                try {
                    $this->connection->reject($message['id']);
                } catch (TransportException $e) {
                    if ($e->getPrevious()) {
                        throw $e;
                    }
                }

                continue;
            }

            $stamps = [
                new RedisReceivedStamp($message['id']),
                new TransportMessageIdStamp($message['id']),
            ];

            if (!\is_array($redisEnvelope = json_decode(self::getMessageField($message['data']) ?? '', true))) {
                $envelopes[] = MessageDecodingFailedException::wrap($message['data'], 'Could not decode the Redis stream entry: its "message" field should contain a JSON object.')->with(...$stamps);

                continue;
            }

            try {
                if (\array_key_exists('body', $redisEnvelope) && \array_key_exists('headers', $redisEnvelope)) {
                    $envelope = $this->serializer->decode($redisEnvelope = [
                        'body' => \is_string($redisEnvelope['body']) ? $redisEnvelope['body'] : null,
                        'headers' => $redisEnvelope['headers'],
                    ]);
                } else {
                    $envelope = $this->serializer->decode($redisEnvelope);
                }
            } catch (MessageDecodingFailedException $e) {
                $envelopes[] = MessageDecodingFailedException::wrap($redisEnvelope, $e->getMessage(), $e->getCode(), $e)->with(...$stamps);

                continue;
            }

            $envelopes[] = $envelope->withoutAll(TransportMessageIdStamp::class)->with(...$stamps);
        }

        if (!$envelopes && $shouldRetry) {
            goto retry;
        }

        return $envelopes;
    }

    public function ack(Envelope $envelope): void
    {
        $this->connection->ack($this->findRedisReceivedStampId($envelope));
    }

    public function reject(Envelope $envelope): void
    {
        $this->connection->reject($this->findRedisReceivedStampId($envelope));
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->connection->keepalive($this->findRedisReceivedStampId($envelope), $seconds);
    }

    public function getMessageCount(): int
    {
        return $this->connection->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        $messages = $this->connection->findAll($limit);

        foreach ($messages as $message) {
            if (null !== $envelope = $this->createEnvelopeFromData($message['id'], self::getMessageField($message['data'] ?? []))) {
                yield $envelope;
            }
        }
    }

    public function find(mixed $id): ?Envelope
    {
        if (null === $message = $this->connection->find($id)) {
            return null;
        }

        return $this->createEnvelopeFromData($message['id'], self::getMessageField($message['data'] ?? []));
    }

    private function createEnvelopeFromData(string $id, ?string $json): ?Envelope
    {
        if (null === $json) {
            return null;
        }

        if (!\is_array($redisEnvelope = json_decode($json, true))) {
            return null;
        }

        try {
            if (\array_key_exists('body', $redisEnvelope) && \array_key_exists('headers', $redisEnvelope)) {
                $envelope = $this->serializer->decode([
                    'body' => \is_string($redisEnvelope['body']) ? $redisEnvelope['body'] : null,
                    'headers' => $redisEnvelope['headers'],
                ]);
            } else {
                $envelope = $this->serializer->decode($redisEnvelope);
            }
        } catch (MessageDecodingFailedException) {
            return null;
        }

        return $envelope
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(
                new RedisReceivedStamp($id),
                new TransportMessageIdStamp($id)
            );
    }

    private static function getMessageField(array $data): mixed
    {
        $message = $data['message'] ?? null;

        // entries added when the PHP serializer of the Redis extension was the default hold a serialized string
        if (\is_string($message) && str_starts_with($message, 's:') && \is_string($unserialized = @unserialize($message, ['allowed_classes' => false]))) {
            return $unserialized;
        }

        return $message;
    }

    private function findRedisReceivedStampId(Envelope $envelope): string
    {
        return $envelope->last(RedisReceivedStamp::class)?->getId() ?? throw new LogicException('No RedisReceivedStamp found on the Envelope.');
    }
}
