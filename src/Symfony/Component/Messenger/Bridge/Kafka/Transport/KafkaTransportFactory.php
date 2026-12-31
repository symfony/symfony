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

use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/**
 * @implements TransportFactoryInterface<KafkaTransport>
 */
final class KafkaTransportFactory implements TransportFactoryInterface
{
    /**
     * @param array<string, array{int, int}> $retryStrategies Maximum retries and initial delay per consumer using the built-in strategy
     */
    public function __construct(
        private array $retryStrategies = [],
    ) {
    }

    public function createTransport(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options, SerializerInterface $serializer): KafkaTransport
    {
        if (!preg_match('#^kafka://([^/@?\#\s,]+(?:,[^/@?\#\s,]+)*)/([a-zA-Z0-9._-]{1,249})$#D', $dsn, $matches) || \in_array($matches[2], ['.', '..'], true)) {
            throw new InvalidArgumentException('A Kafka DSN must contain one or more brokers followed by a topic, e.g. "kafka://localhost:9092/orders".');
        }

        if ($unknown = array_diff(array_keys($options), ['transport_name', 'group_id', 'kafka_options', 'producer', 'consumer'])) {
            throw new InvalidArgumentException(\sprintf('Unknown Kafka transport option "%s".', reset($unknown)));
        }

        foreach (['kafka_options', 'producer', 'consumer'] as $name) {
            $options[$name] ??= [];
            if (!\is_array($options[$name])) {
                throw new InvalidArgumentException(\sprintf('The Kafka "%s" option must be an array.', $name));
            }
            foreach ($options[$name] as $key => $value) {
                if (!\is_string($key) || !\is_scalar($value)) {
                    throw new InvalidArgumentException(\sprintf('The Kafka "%s" option must map property names to scalar values.', $name));
                }
                if (\in_array($key, ['bootstrap.servers', 'metadata.broker.list', 'group.id', 'enable.auto.commit', 'auto.commit.enable', 'enable.auto.offset.store', 'delivery.report.only.error', 'transactional.id'], true)) {
                    throw new InvalidArgumentException(\sprintf('The Kafka transport manages the "%s" property.', $key));
                }
                $topicKey = str_starts_with($key, 'topic.') ? substr($key, 6) : $key;
                if (\in_array($topicKey, ['acks', 'request.required.acks'], true) && !\in_array((string) $value, ['all', '-1', '1'], true)) {
                    throw new InvalidArgumentException('The Kafka transport requires delivery acknowledgements.');
                }
                $options[$name][$key] = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        $group = $options['group_id'] ?? null;
        if (null !== $group && (!\is_string($group) || '' === trim($group))) {
            throw new InvalidArgumentException('The Kafka "group_id" option must be a non-empty string.');
        }

        $name = $options['transport_name'] ?? null;
        if (null !== $group && null !== $name && isset($this->retryStrategies[$name])) {
            [$maxRetries, $delay] = $this->retryStrategies[$name];
            if (0 < $maxRetries && 0 < $delay) {
                throw new InvalidArgumentException(\sprintf('The Kafka transport "%s" does not support delayed retries. Set "retry_strategy.delay" or "retry_strategy.max_retries" to 0.', $name));
            }
        }

        $common = ['bootstrap.servers' => $matches[1]] + $options['kafka_options'];

        $sender = new KafkaSender($matches[2], $options['producer'] + $common, $serializer);
        $receiver = new KafkaReceiver($matches[2], $group, $options['consumer'] + $common, $serializer);

        return new KafkaTransport($sender, $receiver);
    }

    public function supports(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, 'kafka://');
    }
}
