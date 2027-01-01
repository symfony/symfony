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

use Doctrine\DBAL\Exception as DBALException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\BatchSenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;

/**
 * @author Vincent Touzet <vincent.touzet@gmail.com>
 */
class DoctrineSender implements BatchSenderInterface
{
    private SerializerInterface $serializer;

    public function __construct(
        private Connection $connection,
        ?SerializerInterface $serializer = null,
    ) {
        $this->serializer = $serializer ?? new PhpSerializer();
    }

    public function send(Envelope $envelope): Envelope
    {
        try {
            $id = $this->connection->send(...$this->encode($envelope));
        } catch (DBALException $exception) {
            throw new TransportException($exception->getMessage(), 0, $exception);
        }

        return null === $id ? $envelope : $envelope->with(new TransportMessageIdStamp($id));
    }

    public function sendBatch(array $envelopes): array
    {
        $messages = [];

        foreach ($envelopes as $key => $envelope) {
            $messages[$key] = $this->encode($envelope);
        }

        try {
            $ids = $this->connection->sendBatch($messages);
        } catch (DBALException $exception) {
            throw new TransportException($exception->getMessage(), 0, $exception);
        }

        foreach ($ids as $key => $id) {
            $envelopes[$key] = $envelopes[$key]->with(new TransportMessageIdStamp($id));
        }

        return $envelopes;
    }

    /**
     * @return array{string, array, int, 3?: string}
     */
    private function encode(Envelope $envelope): array
    {
        $encoded = $this->serializer->encode($envelope);
        $message = [$encoded['body'], $encoded['headers'] ?? [], $envelope->last(DelayStamp::class)?->getDelay() ?? 0];

        // A retry can be sent before the worker removes the original row.
        if (($this->connection->getConfiguration()['deduplicate'] ?? false) && !$envelope->last(RedeliveryStamp::class)) {
            $target = $envelope->last(OutboxStamp::class)?->getTransportName();
            $stamp = $envelope->last(DoctrineDeduplicationStamp::class);
            $message[] = $stamp ? serialize([$target, $stamp->key]) : serialize([$target, $envelope->getMessage()::class, $this->getDeduplicationBody($envelope, $encoded['body'])]);
        }

        return $message;
    }

    private function getDeduplicationBody(Envelope $envelope, string $body): string
    {
        // Calling a custom encoder again can have side effects, e.g. storing another claim check.
        if (PhpSerializer::class !== $this->serializer::class && !($this->serializer instanceof SigningSerializer && $this->serializer->usesPhpSerializer())) {
            return $body;
        }

        $withoutIds = $envelope;
        foreach ([TransportMessageIdStamp::class, MessageIdStamp::class, CorrelationStamp::class, CausationStamp::class] as $class) {
            if ($envelope->last($class)) {
                $withoutIds = $withoutIds->withoutAll($class);
            }
        }

        return $withoutIds === $envelope ? $body : $this->serializer->encode($withoutIds)['body'];
    }
}
