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
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Alexander Schranz <alexander@sulu.io>
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
class RedisReceiver implements KeepaliveReceiverInterface, MessageCountAwareInterface, ListableReceiverInterface, ReleasableReceiverInterface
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
        $rejectFailure = null;

        foreach ($messages as $message) {
            if (null === $message['data']) {
                $shouldRetry = true;

                try {
                    $this->connection->reject($message['id']);
                } catch (TransportException $e) {
                    // the other messages of the batch are in flight already: fail only when none can be returned
                    if ($e->getPrevious()) {
                        $rejectFailure ??= $e;
                    }
                }

                continue;
            }

            $stamps = [
                new RedisReceivedStamp($message['id']),
                new TransportMessageIdStamp($message['id']),
            ];

            // no serializer checks an entry that is not an envelope, so its failure keeps only the fields that are strings:
            // a failure transport would read "headers" that the Redis extension turned into an array as the type and stamps of a message
            $entry = array_filter($message['data'], 'is_string');

            try {
                if (null === $redisEnvelope = $this->decodeRedisEnvelope($message['data'])) {
                    $envelopes[] = MessageDecodingFailedException::wrap($entry, 'Could not decode the Redis stream entry: it should have either a "message" field that contains a JSON object or a "body" field.')->with(...$stamps);

                    continue;
                }

                if (\array_key_exists('body', $redisEnvelope) && \array_key_exists('headers', $redisEnvelope)) {
                    $envelope = $this->serializer->decode($redisEnvelope = [
                        'body' => \is_string($redisEnvelope['body']) ? $redisEnvelope['body'] : null,
                        'headers' => $redisEnvelope['headers'],
                    ]);
                } else {
                    $envelope = $this->serializer->decode($redisEnvelope);
                }
            } catch (\JsonException $e) {
                $envelopes[] = MessageDecodingFailedException::wrap($entry, 'Could not decode the Redis stream entry: '.$e->getMessage(), $e->getCode(), $e)->with(...$stamps);

                continue;
            } catch (MessageDecodingFailedException $e) {
                $envelopes[] = MessageDecodingFailedException::wrap($redisEnvelope, $e->getMessage(), $e->getCode(), $e)->with(...$stamps);

                continue;
            }

            $envelopes[] = $envelope->withoutAll(TransportMessageIdStamp::class)->with(...$stamps);
        }

        if (!$envelopes && $rejectFailure) {
            throw $rejectFailure;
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

    public function release(Envelope $envelope): void
    {
        $this->connection->release($this->findRedisReceivedStampId($envelope));
    }

    public function getMessageCount(): int
    {
        return $this->connection->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        $messages = null === $limit ? $this->connection->findAllInBatches() : $this->connection->findAll($limit);

        foreach ($messages as $message) {
            if (null !== $envelope = $this->createEnvelopeFromData($message['id'], $message['data'] ?? null)) {
                yield $envelope;
            }
        }
    }

    public function find(mixed $id): ?Envelope
    {
        if (null === $message = $this->connection->find($id)) {
            return null;
        }

        return $this->createEnvelopeFromData($message['id'], $message['data'] ?? null);
    }

    private function createEnvelopeFromData(string $id, ?array $data): ?Envelope
    {
        if (null === $data) {
            return null;
        }

        try {
            if (null === $redisEnvelope = $this->decodeRedisEnvelope($data)) {
                return null;
            }

            if (\array_key_exists('body', $redisEnvelope) && \array_key_exists('headers', $redisEnvelope)) {
                $envelope = $this->serializer->decode([
                    'body' => \is_string($redisEnvelope['body']) ? $redisEnvelope['body'] : null,
                    'headers' => $redisEnvelope['headers'],
                ]);
            } else {
                $envelope = $this->serializer->decode($redisEnvelope);
            }
        } catch (\JsonException|MessageDecodingFailedException) {
            return null;
        }

        return $envelope
            ->withoutAll(TransportMessageIdStamp::class)
            ->with(
                new RedisReceivedStamp($id),
                new TransportMessageIdStamp($id)
            );
    }

    private function decodeRedisEnvelope(array $data): ?array
    {
        if (isset($data['message'])) {
            $redisEnvelope = $data['message'];

            // entries added when the PHP serializer of the Redis extension was the default hold a serialized string
            if (\is_string($redisEnvelope) && str_starts_with($redisEnvelope, 's:') && \is_string($unserialized = @unserialize($redisEnvelope, ['allowed_classes' => false]))) {
                $redisEnvelope = $unserialized;
            }

            $redisEnvelope = \is_string($redisEnvelope) ? json_decode($redisEnvelope, true, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING) : null;

            return \is_array($redisEnvelope) ? $redisEnvelope : null;
        }

        if (!isset($data['body']) || (isset($data['headers']) && !\is_string($data['headers']))) {
            return null;
        }

        $headers = isset($data['headers']) ? json_decode($data['headers'], true, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING) : [];

        return [
            'body' => $data['body'],
            'headers' => \is_array($headers) ? $headers : [],
        ];
    }

    private function findRedisReceivedStampId(Envelope $envelope): string
    {
        return $envelope->last(RedisReceivedStamp::class)?->getId() ?? throw new LogicException('No RedisReceivedStamp found on the Envelope.');
    }
}
