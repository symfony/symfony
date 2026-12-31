<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Amqp\Transport;

use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * An AMQP connection.
 *
 * @author Samuel Roze <samuel.roze@gmail.com>
 *
 * @final
 */
class Connection
{
    private const ARGUMENTS_AS_INTEGER = [
        'x-delay',
        'x-expires',
        'x-max-length',
        'x-max-length-bytes',
        'x-max-priority',
        'x-message-ttl',
        'x-delivery-limit',
    ];

    private const NACK_MESSAGE = 'Message publication failed due to a negative acknowledgment (nack) from the broker.';

    /**
     * @see https://github.com/php-amqp/php-amqp/blob/master/amqp_connection_resource.h
     */
    private const AVAILABLE_OPTIONS = [
        'host',
        'port',
        'vhost',
        'user',
        'login',
        'password',
        'queues',
        'exchange',
        'delay',
        'auto_setup',
        'prefetch_count',
        'retry',
        'persistent',
        'frame_max',
        'channel_max',
        'heartbeat',
        'read_timeout',
        'write_timeout',
        'confirm_timeout',
        'connect_timeout',
        'rpc_timeout',
        'cacert',
        'cert',
        'key',
        'verify',
        'sasl_method',
        'connection_name',
    ];

    private const AVAILABLE_QUEUE_OPTIONS = [
        'binding_keys',
        'binding_arguments',
        'bindings',
        'flags',
        'arguments',
    ];

    private const AVAILABLE_EXCHANGE_OPTIONS = [
        'name',
        'type',
        'default_publish_routing_key',
        'flags',
        'arguments',
        'bindings',
    ];

    private const AVAILABLE_BINDING_OPTIONS = [
        'binding_keys',
        'binding_arguments',
    ];

    private AmqpFactory $amqpFactory;
    private mixed $autoSetupExchange;
    private mixed $autoSetupDelayExchange;
    private \AMQPChannel $amqpChannel;
    private \AMQPChannel $amqpPublishChannel;
    private \AMQPExchange $amqpExchange;

    /**
     * @var \AMQPQueue[]
     */
    private array $amqpQueues = [];

    private \AMQPExchange $amqpDelayExchange;
    private int $lastActivityTime = 0;
    private int $lastPublishTime = 0;
    private int $inFlightMessages = 0;
    private int $publishSeqNo = 0;
    private int $prefetchCount = 0;
    private int $appliedPrefetchCount = 0;

    /**
     * @var array<string, true>
     */
    private array $consumers = [];

    public function __construct(
        #[\SensitiveParameter] private array $connectionOptions,
        private array $exchangeOptions,
        private array $queuesOptions,
        ?AmqpFactory $amqpFactory = null,
    ) {
        if (!\extension_loaded('amqp')) {
            throw new LogicException(\sprintf('You cannot use the "%s" as the "amqp" extension is not installed.', __CLASS__));
        }

        if (0 > (float) ($connectionOptions['confirm_timeout'] ?? 0)) {
            throw new InvalidArgumentException('Option "confirm_timeout" of the AMQP Messenger transport must be greater than or equal to zero.');
        }

        if (isset($connectionOptions['user'])) {
            $connectionOptions['login'] ??= $connectionOptions['user'];
            unset($connectionOptions['user']);
        }

        $this->connectionOptions = array_replace_recursive([
            'delay' => [
                'exchange_name' => 'delays',
                'queue_name_pattern' => 'delay_%exchange_name%_%routing_key%_%delay%',
            ],
        ], $connectionOptions);
        $this->autoSetupExchange = $this->autoSetupDelayExchange = $connectionOptions['auto_setup'] ?? true;
        $this->amqpFactory = $amqpFactory ?? new AmqpFactory();

        if (0 < $this->prefetchCount = max(0, (int) ($this->connectionOptions['prefetch_count'] ?? 0))) {
            // a consumer that never returns cannot be stopped, so an unlimited read timeout is not an option here
            $this->connectionOptions['read_timeout'] = (float) ($this->connectionOptions['read_timeout'] ?? 0) ?: 1.0;
        }
    }

    /**
     * Creates a connection based on the DSN and options.
     *
     * Available options:
     *
     *   * host: Hostname of the AMQP service
     *   * port: Port of the AMQP service
     *   * vhost: Virtual Host to use with the AMQP service
     *   * user|login: Username to use to connect the AMQP service
     *   * password: Password to use to connect to the AMQP service
     *   * read_timeout: Timeout in for income activity. Note: 0 or greater seconds. May be fractional.
     *   * write_timeout: Timeout in for outcome activity. Note: 0 or greater seconds. May be fractional.
     *   * connect_timeout: Connection timeout. Note: 0 or greater seconds. May be fractional.
     *   * rpc_timeout: Timeout in seconds for each synchronous AMQP operation, such as declaring a queue or closing a channel.
     *     Defaults to the amqp.rpc_timeout INI setting. Zero means no timeout. Positive values may be fractional.
     *   * confirm_timeout: Timeout in seconds for publisher confirmations. Omit to skip confirmations or use 0 to wait indefinitely.
     *     Positive values may be fractional.
     *   * prefetch_count: Number of messages the broker may push per queue ahead of the acknowledgments (Default: 0).
     *     Any value greater than zero makes the transport consume messages instead of fetching them one by one, which
     *     is faster but lets the broker decide in which order the queues are served. The value should be greater than
     *     the fetch size the worker uses, and it is also how many messages a stopping worker leaves to be redelivered.
     *     Consuming needs a bounded "read_timeout", which then defaults to 1 second.
     *   * queues[name]: An array of queues, keyed by the name
     *     * binding_keys: The binding keys (if any) to bind to this queue
     *     * binding_arguments: Arguments to be used while binding the queue.
     *     * flags: Queue flags (Default: AMQP_DURABLE)
     *     * arguments: Extra arguments
     *     * bindings[name]: An array of the additional exchanges to bind this queue to, keyed by the name.
     *       * binding_keys: The binding/routing keys to be used for the binding
     *       * binding_arguments: Additional binding arguments
     *   * queues: Set to false (or "queues=false" in the DSN query) to skip binding the default "messages" queue when no queues are defined
     *   * exchange:
     *     * name: Name of the exchange. An empty string (name: '') can be used to use the default exchange
     *     * type: Type of exchange (Default: fanout)
     *     * default_publish_routing_key: Routing key to use when publishing, if none is specified on the message
     *     * flags: Exchange flags (Default: AMQP_DURABLE)
     *     * arguments: Extra arguments
     *     * bindings[name]: An array of the source exchanges to bind this exchange to, keyed by the name. Binding direction: source exchange -> this exchange
     *       * binding_keys: The binding/routing keys to be used for the binding
     *       * binding_arguments: Additional binding arguments
     *   * delay:
     *     * queue_name_pattern: Pattern to use to create the queues (Default: "delay_%exchange_name%_%routing_key%_%delay%")
     *     * exchange_name: Name of the exchange to be used for the delayed/retried messages (Default: "delays").
     *       Set it to "" to publish them through the default exchange, which routes them to their delay queue by name without binding it
     *     * arguments: array of extra delay queue arguments (for example:  ['x-queue-type' => 'classic', 'x-message-deduplication' => true,])
     *     * granularity: Delays are rounded up to a multiple of this many milliseconds before being used as the
     *       queue name and the "x-message-ttl" of the delay queue. Since one distinct delay means one delay queue,
     *       this bounds how many queues randomized delays can create, at the cost of releasing a message slightly
     *       later than asked. Use a value that is small compared to your delays. By default, delays are rounded up
     *       to two significant digits (e.g. 5234 becomes 5300 and 52345 becomes 53000), which bounds the number of
     *       queues whatever the magnitude of the delay is and never delays a message by more than 10%.
     *       Set it to 1 to publish delays as they are. (Default: 10 ** (floor(log10(delay)) - 1))
     *     * daily_delay_queues: When true, the current date is appended to the delay queue names
     *       (e.g. "delay_messages__5000_delay_2025-04-28") and their "x-expires" argument is increased by 24 hours
     *       (24 * 60 * 60 * 1000 ms), so RabbitMQ deletes them automatically once the day is over. This is useful for
     *       quorum queues, which do not allow redeclaring a queue to renew its lease. (Default: false)
     *   * auto_setup: Enable or not the auto-setup of queues and exchanges (Default: true)
     *
     *   * Connection tuning options (see http://www.rabbitmq.com/amqp-0-9-1-reference.html#connection.tune for details):
     *     * channel_max: Specifies highest channel number that the server permits. 0 means standard extension limit
     *       (see PHP_AMQP_MAX_CHANNELS constant)
     *     * frame_max: The largest frame size that the server proposes for the connection, including frame header
     *       and end-byte. 0 means standard extension limit (depends on librabbimq default frame size limit)
     *     * heartbeat: The delay, in seconds, of the connection heartbeat that the server wants.
     *       0 means the server does not want a heartbeat. Note, librabbitmq has limited heartbeat support,
     *       which means heartbeats checked only during blocking calls.
     *
     *   TLS support (see https://www.rabbitmq.com/ssl.html for details):
     *     * cacert: Path to the CA cert file in PEM format.
     *     * cert: Path to the client certificate in PEM format.
     *     * key: Path to the client key in PEM format.
     *     * verify: Enable or disable peer verification. If peer verification is enabled then the common name in the
     *       server certificate must match the server name. Peer verification is enabled by default.
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options = [], ?AmqpFactory $amqpFactory = null): self
    {
        if (false === $params = parse_url($dsn)) {
            // this is a valid URI that parse_url cannot handle when you want to pass all parameters as options
            if (!\in_array($dsn, ['amqp://', 'amqps://'], true)) {
                throw new InvalidArgumentException('The given AMQP DSN is invalid.');
            }

            $params = [];
        }

        $useAmqps = str_starts_with($dsn, 'amqps://');
        $pathParts = isset($params['path']) ? explode('/', trim($params['path'], '/')) : [];
        $exchangeName = $pathParts[1] ?? 'messages';
        parse_str($params['query'] ?? '', $parsedQuery);
        $port = $useAmqps ? 5671 : 5672;

        $hosts = [];
        if (\is_array($parsedQuery['host'] ?? null)) {
            $hosts = $parsedQuery['host'];
            unset($parsedQuery['host']);
        }

        $amqpOptions = array_replace_recursive([
            'host' => $params['host'] ?? 'localhost',
            'port' => $params['port'] ?? $port,
            'vhost' => isset($pathParts[0]) ? rawurldecode($pathParts[0]) : '/',
            'exchange' => [
                'name' => $exchangeName,
            ],
        ], $options, $parsedQuery);

        self::validateOptions($amqpOptions);

        if ($hosts) {
            foreach ($hosts as $host => $value) {
                if (\is_int($host)) {
                    throw new InvalidArgumentException('Invalid AMQP DSN: query parameter "host" must list hosts as keys, like "host[hostname:port]".');
                }
                if ('' !== $value) {
                    throw new InvalidArgumentException(\sprintf('Invalid AMQP DSN: query parameter "host[%s]" does not take a value.', $host));
                }
                if (false === $i = strrpos($host, ':')) {
                    $hosts[$host] = ['host' => $host, 'port' => $amqpOptions['port']];
                } else {
                    $hosts[$host] = ['host' => substr($host, 0, $i), 'port' => filter_var(substr($host, 1 + $i), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: throw new InvalidArgumentException(\sprintf('Invalid AMQP DSN: the port of query parameter "host[%s]" must be an integer between 1 and 65535.', $host))];
                }
            }
            array_unshift($hosts, ['host' => $amqpOptions['host'], 'port' => $amqpOptions['port']]);
            $amqpOptions['host'] = array_values($hosts);
        }

        if (isset($params['user'])) {
            $amqpOptions['login'] = rawurldecode($params['user']);
        }

        if (isset($params['pass'])) {
            $amqpOptions['password'] = rawurldecode($params['pass']);
        }

        if (!\is_array($queuesOptions = $amqpOptions['queues'] ?? true)) {
            $queuesOptions = (filter_var($queuesOptions, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "queues" of the AMQP Messenger transport must be an array or a boolean.')) ? [$exchangeName => []] : [];
        } else {
            $queuesOptions = $amqpOptions['queues'];
        }

        $exchangeOptions = $amqpOptions['exchange'];
        unset($amqpOptions['queues'], $amqpOptions['exchange']);

        foreach (['heartbeat', 'prefetch_count', 'sasl_method'] as $k) {
            if ('' !== ($amqpOptions[$k] ?? '')) {
                $amqpOptions[$k] = filter_var($amqpOptions[$k], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the AMQP Messenger transport must be an integer.', $k));
            }
        }

        foreach (['read_timeout', 'write_timeout', 'connect_timeout', 'rpc_timeout', 'confirm_timeout'] as $k) {
            if ('' !== ($amqpOptions[$k] ?? '')) {
                $amqpOptions[$k] = filter_var($amqpOptions[$k], \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the AMQP Messenger transport must be a number.', $k));
            }
        }

        if (isset($amqpOptions['auto_setup'])) {
            $amqpOptions['auto_setup'] = filter_var($amqpOptions['auto_setup'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "auto_setup" of the AMQP Messenger transport must be a boolean.');
        }

        if (isset($amqpOptions['persistent'])) {
            $amqpOptions['persistent'] = filter_var($amqpOptions['persistent'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "persistent" of the AMQP Messenger transport must be a boolean.');
        }

        if (isset($amqpOptions['delay']['daily_delay_queues'])) {
            $amqpOptions['delay']['daily_delay_queues'] = filter_var($amqpOptions['delay']['daily_delay_queues'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "delay.daily_delay_queues" of the AMQP Messenger transport must be a boolean.');
        }

        if (isset($amqpOptions['delay']['granularity'])) {
            if (false === $granularity = filter_var($amqpOptions['delay']['granularity'], \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new InvalidArgumentException(\sprintf('The "delay.granularity" option of the AMQP Messenger transport must be a positive integer, "%s" given.', $amqpOptions['delay']['granularity']));
            }

            $amqpOptions['delay']['granularity'] = $granularity;
        }

        $queuesOptions = \array_map(static function ($queueOptions) {
            if (!\is_array($queueOptions)) {
                $queueOptions = [];
            }
            if (\is_array($queueOptions['arguments'] ?? false)) {
                $queueOptions['arguments'] = self::normalizeQueueArguments($queueOptions['arguments']);
            }

            return $queueOptions;
        }, $queuesOptions);

        if (!$useAmqps) {
            unset($amqpOptions['cacert'], $amqpOptions['cert'], $amqpOptions['key'], $amqpOptions['verify']);
        }

        if ($useAmqps && !self::hasCaCertConfigured($amqpOptions)) {
            throw new InvalidArgumentException('No CA certificate has been provided. Set "amqp.cacert" in your php.ini or pass the "cacert" parameter in the DSN to use SSL. Alternatively, you can use amqp:// to use without SSL.');
        }

        // ext-amqp casts "verify" to an integer, which turns null and strings like "true" into false
        if (null === ($amqpOptions['verify'] ?? null)) {
            unset($amqpOptions['verify']);
        } else {
            $amqpOptions['verify'] = filter_var($amqpOptions['verify'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "verify" of the AMQP Messenger transport must be a boolean.');
        }

        return new self($amqpOptions, $exchangeOptions, $queuesOptions, $amqpFactory);
    }

    private static function validateOptions(#[\SensitiveParameter] array $options): void
    {
        if ($invalidOptions = array_diff(array_keys($options), self::AVAILABLE_OPTIONS)) {
            throw new LogicException(\sprintf('Invalid option(s) "%s" passed to the AMQP Messenger transport.', implode('", "', $invalidOptions)));
        }

        if (\is_array($options['queues'] ?? false)) {
            foreach ($options['queues'] as $queue) {
                if (!\is_array($queue)) {
                    continue;
                }

                if ($invalidQueueOptions = array_diff(array_keys($queue), self::AVAILABLE_QUEUE_OPTIONS)) {
                    throw new LogicException(\sprintf('Invalid queue option(s) "%s" passed to the AMQP Messenger transport.', implode('", "', $invalidQueueOptions)));
                }

                foreach (\is_array($queue['bindings'] ?? null) ? $queue['bindings'] : [] as $binding) {
                    if (\is_array($binding) && $invalidBindingOptions = array_diff(array_keys($binding), self::AVAILABLE_BINDING_OPTIONS)) {
                        throw new LogicException(\sprintf('Invalid binding option(s) "%s" passed to the AMQP Messenger transport.', implode('", "', $invalidBindingOptions)));
                    }
                }
            }
        }

        if (\is_array($options['exchange'] ?? false)
            && ($invalidExchangeOptions = array_diff(array_keys($options['exchange']), self::AVAILABLE_EXCHANGE_OPTIONS))) {
            throw new LogicException(\sprintf('Invalid exchange option(s) "%s" passed to the AMQP Messenger transport.', implode('", "', $invalidExchangeOptions)));
        }
    }

    private static function normalizeQueueArguments(array $arguments): array
    {
        foreach (self::ARGUMENTS_AS_INTEGER as $key) {
            if (!\array_key_exists($key, $arguments)) {
                continue;
            }

            if (!is_numeric($arguments[$key])) {
                throw new InvalidArgumentException(\sprintf('Integer expected for queue argument "%s", "%s" given.', $key, get_debug_type($arguments[$key])));
            }

            $arguments[$key] = (int) $arguments[$key];
        }

        return $arguments;
    }

    private static function hasCaCertConfigured(array $amqpOptions): bool
    {
        return !\in_array($amqpOptions['cacert'] ?? null, [null, false, ''], true) || '' !== \ini_get('amqp.cacert');
    }

    /**
     * @throws \AMQPException
     */
    public function publish(string $body, array $headers = [], int $delayInMs = 0, ?AmqpStamp $amqpStamp = null): void
    {
        $this->clearWhenDisconnected();

        if ($this->autoSetupExchange) {
            $this->setupExchangeAndQueues(); // also setup normal exchange for delayed messages so delay queue can DLX messages to it
        }

        $this->withConnectionExceptionRetry(function () use ($body, $headers, $delayInMs, $amqpStamp) {
            $this->publishMessage($body, $headers, $delayInMs, $amqpStamp);

            if ('' !== ($this->connectionOptions['confirm_timeout'] ?? '')) {
                $seqNo = $this->publishSeqNo;
                $channel = $this->publishChannel();
                // the confirm of a message published before this one, which timed out, keeps the wait going
                $channel->setConfirmCallback(
                    static fn (int $confirmedSeqNo): bool => $confirmedSeqNo < $seqNo,
                    static fn (int $confirmedSeqNo): bool => $confirmedSeqNo < $seqNo ?: throw new TransportException(self::NACK_MESSAGE),
                );
                $channel->waitForConfirm((float) $this->connectionOptions['confirm_timeout']);
            }
        });
    }

    /**
     * Publishes messages, waiting for the confirms of all of them at once when the "confirm_timeout" option is set.
     *
     * @param non-empty-array<array{string, array, int, ?AmqpStamp}> $messages The arguments of publish() for each message
     *
     * @return array<TransportException> The exceptions that prevented publishing some messages, by the key of the messages
     *
     * @throws \AMQPException When none of the messages could be published
     *
     * @internal
     */
    public function publishBatch(array $messages): array
    {
        $this->clearWhenDisconnected();

        if ($this->autoSetupExchange) {
            $this->setupExchangeAndQueues();
        }

        $confirmTimeout = $this->connectionOptions['confirm_timeout'] ?? '';
        $exceptions = [];

        try {
            // a message leaves $messages once published, or once confirmed when confirms are enabled, so that a retry publishes only the others
            $this->withConnectionExceptionRetry(function () use (&$messages, &$exceptions, $confirmTimeout) {
                $pending = [];

                foreach ($messages as $key => [$body, $headers, $delayInMs, $amqpStamp]) {
                    $this->publishMessage($body, $headers, $delayInMs, $amqpStamp);

                    if ('' === $confirmTimeout) {
                        unset($messages[$key]);
                    } else {
                        $pending[$this->publishSeqNo] = $key;
                    }
                }

                if ($pending) {
                    $this->waitForConfirms($pending, $messages, $exceptions, (float) $confirmTimeout);
                }
            });
        } catch (\AMQPException $e) {
            $e = new TransportException($e->getMessage(), 0, $e);
            $exceptions += array_fill_keys(array_keys($messages), $e);
        }

        return $exceptions;
    }

    /**
     * Returns an approximate count of the messages in defined queues.
     */
    public function countMessagesInQueues(): int
    {
        return array_sum(\array_map(fn ($queueName) => $this->queue($queueName)->declareQueue(), $this->getQueueNames()));
    }

    /**
     * @throws \AMQPException
     */
    private function publishWithDelay(string $body, array $headers, int $delay, ?AmqpStamp $amqpStamp = null): void
    {
        $routingKey = $this->getRoutingKeyForMessage($amqpStamp);
        $isRetryAttempt = $amqpStamp && $amqpStamp->isRetryAttempt();

        // the delay is part of the queue name and of its "x-message-ttl", so each distinct value needs its
        // own queue; rounding up keeps randomized delays spread over a bounded number of queues. The default
        // keeps two significant digits, which bounds that number whatever the magnitude of the delay is.
        $granularity = $this->connectionOptions['delay']['granularity'] ?? 10 ** max(0, (int) log10($delay) - 1);

        if (1 < $granularity) {
            $delay = (int) (ceil($delay / $granularity) * $granularity);
        }

        $delayQueueName = $this->getRoutingKeyForDelay($delay, $routingKey, $isRetryAttempt);
        $this->setupDelay($delay, $routingKey, $isRetryAttempt, $delayQueueName);

        // an expiration shorter than the delay would release the message early, and the delay queue removes the expiration when it releases the message
        if (isset($amqpStamp?->getAttributes()['expiration'])) {
            $amqpStamp = new AmqpStamp($amqpStamp->getRoutingKey(), $amqpStamp->getFlags(), array_diff_key($amqpStamp->getAttributes(), ['expiration' => true]));
        }

        $this->publishOnExchange(
            $this->getDelayExchange(),
            $body,
            $delayQueueName,
            $headers,
            $amqpStamp
        );
    }

    private function publishOnExchange(\AMQPExchange $exchange, string $body, ?string $routingKey = null, array $headers = [], ?AmqpStamp $amqpStamp = null): void
    {
        $attributes = $amqpStamp ? $amqpStamp->getAttributes() : [];
        $attributes['headers'] = array_merge($attributes['headers'] ?? [], $headers);
        $attributes['delivery_mode'] ??= 2;
        $attributes['timestamp'] ??= time();

        $this->lastActivityTime = $this->lastPublishTime = time();

        $exchange->publish(
            $body,
            $routingKey,
            $amqpStamp ? $amqpStamp->getFlags() : \AMQP_NOPARAM,
            $attributes
        );

        ++$this->publishSeqNo;
    }

    private function setupDelay(int $delay, ?string $routingKey, bool $isRetryAttempt, string $delayQueueName): void
    {
        if ($this->autoSetupDelayExchange) {
            $this->setupDelayExchange();
        }

        $queue = $this->createDelayQueue($delay, $routingKey, $isRetryAttempt, $delayQueueName);
        $queue->declareQueue(); // the delay queue always need to be declared because the name is dynamic and cannot be declared in advance

        // the default exchange routes to every queue by its name, which is the routing key of delayed messages
        if ('' !== $this->connectionOptions['delay']['exchange_name']) {
            $queue->bind($this->connectionOptions['delay']['exchange_name'], $delayQueueName);
        }
    }

    private function getDelayExchange(): \AMQPExchange
    {
        if (!isset($this->amqpDelayExchange)) {
            $this->amqpDelayExchange = $this->amqpFactory->createExchange($this->publishChannel());
            $this->amqpDelayExchange->setName($this->connectionOptions['delay']['exchange_name']);
            $this->amqpDelayExchange->setType(\AMQP_EX_TYPE_DIRECT);
            $this->amqpDelayExchange->setFlags(\AMQP_DURABLE);
        }

        return $this->amqpDelayExchange;
    }

    /**
     * Creates a delay queue that will delay for a certain amount of time.
     *
     * This works by setting message TTL for the delay and pointing
     * the dead letter exchange to the original exchange. The result
     * is that after the TTL, the message is sent to the dead-letter-exchange,
     * which is the original exchange, resulting on it being put back into
     * the original queue.
     */
    private function createDelayQueue(int $delay, ?string $routingKey, bool $isRetryAttempt, string $delayQueueName): \AMQPQueue
    {
        $queue = $this->amqpFactory->createQueue($this->publishChannel());
        $queue->setName($delayQueueName);
        $queue->setFlags(\AMQP_DURABLE);
        $queueExpirationBase = ($this->connectionOptions['delay']['daily_delay_queues'] ?? false) ? 24 * 60 * 60 * 1000 : 0;
        $queue->setArguments(array_merge([
            'x-message-ttl' => $delay,
            // delete the delay queue 10 seconds after the message expires
            // publishing another message redeclares the queue which renews the lease;
            // quorum queues cannot be redeclared, so daily_delay_queues=true adds 24 hours (24 * 60 * 60 * 1000 ms)
            // to the lease and uses a per-day queue name instead, letting RabbitMQ clean up old queues by itself
            'x-expires' => $queueExpirationBase + $delay + 10000,
            // message should be broadcast to all consumers during delay, but to only one queue during retry
            // empty name is default direct exchange
            'x-dead-letter-exchange' => $isRetryAttempt ? '' : $this->exchangeOptions['name'],
            // after being released from to DLX, make sure the original routing key will be used
            // we must use an empty string instead of null for the argument to be picked up
            'x-dead-letter-routing-key' => $routingKey ?? '',
        ], $this->connectionOptions['delay']['arguments'] ?? []));

        return $queue;
    }

    private function getRoutingKeyForDelay(int $delay, ?string $finalRoutingKey, bool $isRetryAttempt): string
    {
        $action = $isRetryAttempt ? '_retry' : '_delay';
        $date = ($this->connectionOptions['delay']['daily_delay_queues'] ?? false) ? '_'.date('Y-m-d') : '';

        return str_replace(
            ['%delay%', '%exchange_name%', '%routing_key%'],
            [$delay, $this->exchangeOptions['name'], $finalRoutingKey ?? ''],
            $this->connectionOptions['delay']['queue_name_pattern']
        ).$action.$date;
    }

    /**
     * Gets a message from the specified queue.
     *
     * @throws \AMQPException
     */
    public function get(string $queueName): ?\AMQPEnvelope
    {
        $this->clearWhenDisconnected();

        if ($this->autoSetupExchange) {
            $this->setupExchangeAndQueues();
        }

        $queue = $this->queue($queueName);

        if ($message = $this->holdSignals(static fn () => $queue->get())) {
            ++$this->inFlightMessages;

            return $message;
        }

        return null;
    }

    /**
     * Fetches up to $fetchSize messages from the given queues, using a long lived consumer.
     *
     * Unlike get(), which asks the broker for one message at a time, this registers a consumer per
     * queue and lets the broker push messages as they come. On an idle queue, the call returns once
     * the connection read timeout expires.
     *
     * @return list<array{string, \AMQPEnvelope}> the queue name each message was consumed from
     *
     * @throws \AMQPException
     */
    public function consume(array $queueNames, int $fetchSize): array
    {
        if (!$this->prefetchCount) {
            throw new LogicException('Consuming requires the "prefetch_count" option to be set on the transport.');
        }

        $this->clearWhenDisconnected();

        if ($this->autoSetupExchange) {
            $this->setupExchangeAndQueues();
        }

        $prefetchCount = max($this->prefetchCount, $fetchSize);

        if ($prefetchCount !== $this->appliedPrefetchCount) {
            $this->channel()->setPrefetchCount($this->appliedPrefetchCount = $prefetchCount);
        }

        if (!$this->consumers) {
            // exchanges created before consuming use the consume channel, and publishing may now need a connection of its own
            unset($this->amqpExchange, $this->amqpDelayExchange);
        }

        $anyQueue = null;

        foreach ($queueNames as $queueName) {
            $anyQueue = $this->queue($queueName);

            if (!isset($this->consumers[$queueName])) {
                $anyQueue->consume(null, \AMQP_NOPARAM);
                $this->consumers[$queueName] = true;
            }
        }

        if (!$anyQueue) {
            return [];
        }

        $messages = [];
        $limit = 1;
        $callback = function (\AMQPEnvelope $envelope, \AMQPQueue $queue) use (&$messages, &$limit): bool {
            $messages[] = [$queue->getName(), $envelope];
            ++$this->inFlightMessages;

            return \count($messages) < $limit;
        };

        $this->holdSignals(function () use ($anyQueue, $callback, $fetchSize, &$messages, &$limit) {
            // any queue of the channel reads every consumer of the connection, the extension routes
            // each message back to the queue its consumer tag belongs to
            $this->waitForMessages($anyQueue, $callback);

            if ($messages && 1 < $limit = $fetchSize) {
                // the rest of the batch is whatever the broker already pushed: filling it must not
                // hold the messages at hand for as long as the read timeout
                $amqpConnection = $anyQueue->getConnection();
                $readTimeout = $amqpConnection->getReadTimeout();
                $amqpConnection->setReadTimeout(0.001);

                try {
                    $this->waitForMessages($anyQueue, $callback);
                } finally {
                    $amqpConnection->setReadTimeout($readTimeout);
                }
            }
        });

        return $messages;
    }

    /**
     * Runs $fetch with asynchronous signal dispatching suspended.
     *
     * Signals raised while the extension waits for the broker are dropped by the engine when the
     * wait ends by throwing, which is what a read timeout does: the handler never runs and a later
     * pcntl_signal_dispatch() finds nothing. That silently disarms the keepalive alarm, which is
     * rescheduled by its own handler, and leaves workers unstoppable. Holding the signals here and
     * dispatching them once the extension is done costs nothing on engines that no longer drop them.
     */
    private function holdSignals(callable $fetch): mixed
    {
        $asyncSignals = \function_exists('pcntl_async_signals') && \function_exists('pcntl_signal_dispatch') && pcntl_async_signals(false);

        try {
            return $fetch();
        } finally {
            $this->lastActivityTime = time();

            if ($asyncSignals) {
                pcntl_async_signals(true);
                pcntl_signal_dispatch();
            }
        }
    }

    public function getPrefetchCount(): int
    {
        return $this->prefetchCount;
    }

    private function waitForMessages(\AMQPQueue $queue, callable $callback): void
    {
        try {
            $queue->consume($callback, \AMQP_JUST_CONSUME);
        } catch (\AMQPQueueException $e) {
            // the extension reports the read timeout as an error, it is the normal end of a wait
            if (!str_contains($e->getMessage(), 'Consumer timeout exceed')) {
                throw $e;
            }
        }
    }

    public function ack(\AMQPEnvelope $message, string $queueName): bool
    {
        try {
            return $this->queue($queueName)->ack($message->getDeliveryTag()) ?? true;
        } finally {
            $this->lastActivityTime = time();
            $this->inFlightMessages = max(0, $this->inFlightMessages - 1);
        }
    }

    public function nack(\AMQPEnvelope $message, string $queueName, int $flags = \AMQP_NOPARAM): bool
    {
        try {
            return $this->queue($queueName)->nack($message->getDeliveryTag(), $flags) ?? true;
        } finally {
            $this->lastActivityTime = time();
            $this->inFlightMessages = max(0, $this->inFlightMessages - 1);
        }
    }

    public function keepalive(): void
    {
        // qos() with the current limits changes nothing on the channel, it is sent for the traffic it generates
        $this->channel()->qos(0, $this->appliedPrefetchCount);
        $this->lastActivityTime = time();
    }

    public function setup(): void
    {
        $this->setupExchangeAndQueues();
        $this->setupDelayExchange();
    }

    private function setupExchangeAndQueues(): void
    {
        $exchange = $this->exchange();
        if ('' !== $this->exchangeOptions['name']) {
            $exchange->declareExchange();
        }

        foreach ($this->exchangeOptions['bindings'] ?? [] as $exchangeName => $exchangeConfig) {
            if (!\is_array($exchangeConfig['binding_keys'] ?? false) || !$exchangeConfig['binding_keys']) {
                throw new InvalidArgumentException(\sprintf('The "binding_keys" option must be set to a non-empty array for exchange "%s".', $exchangeName));
            }
            foreach ($exchangeConfig['binding_keys'] as $bindingKey) {
                $this->exchange()->bind($exchangeName, $bindingKey, $exchangeConfig['binding_arguments'] ?? []);
            }
        }

        foreach ($this->queuesOptions as $queueName => $queueConfig) {
            $this->queue($queueName)->declareQueue();
            if ('' !== $this->exchangeOptions['name']) {
                foreach ($queueConfig['binding_keys'] ?? [null] as $bindingKey) {
                    $this->queue($queueName)->bind($this->exchangeOptions['name'], $bindingKey, $queueConfig['binding_arguments'] ?? []);
                }
            }

            if ($queueConfig['bindings'] ?? false) {
                foreach ($queueConfig['bindings'] as $exchangeName => $queueBinding) {
                    foreach ($queueBinding['binding_keys'] ?? [null] as $bindingKey) {
                        $this->queue($queueName)->bind($exchangeName, $bindingKey, $queueBinding['binding_arguments'] ?? []);
                    }
                }
            }
        }
        $this->autoSetupExchange = false;
    }

    private function setupDelayExchange(): void
    {
        if ('' !== $this->connectionOptions['delay']['exchange_name']) {
            $this->getDelayExchange()->declareExchange();
        }
        $this->autoSetupDelayExchange = false;
    }

    /**
     * @return string[]
     */
    public function getQueueNames(): array
    {
        return array_keys($this->queuesOptions);
    }

    public function channel(): \AMQPChannel
    {
        if (!isset($this->amqpChannel)) {
            $this->amqpChannel = $this->connect(filter_var($this->connectionOptions['persistent'] ?? false, \FILTER_VALIDATE_BOOL));
            $this->enableConfirms($this->amqpChannel);
            $this->lastActivityTime = time();
        } elseif (0 < ($this->connectionOptions['heartbeat'] ?? 0) && time() > $this->lastActivityTime + 2 * $this->connectionOptions['heartbeat'] && 0 === $this->inFlightMessages) {
            $disconnectMethod = filter_var($this->connectionOptions['persistent'] ?? false, \FILTER_VALIDATE_BOOL) ? 'pdisconnect' : 'disconnect';
            $this->amqpChannel->getConnection()->{$disconnectMethod}();
        }

        return $this->amqpChannel;
    }

    public function queue(string $queueName): \AMQPQueue
    {
        if (!isset($this->amqpQueues[$queueName])) {
            $queueConfig = $this->queuesOptions[$queueName] ?? [];

            $amqpQueue = $this->amqpFactory->createQueue($this->channel());
            $amqpQueue->setName($queueName);
            $amqpQueue->setFlags($queueConfig['flags'] ?? \AMQP_DURABLE);

            if (isset($queueConfig['arguments'])) {
                $amqpQueue->setArguments($queueConfig['arguments']);
            }

            $this->amqpQueues[$queueName] = $amqpQueue;
        }

        return $this->amqpQueues[$queueName];
    }

    public function exchange(): \AMQPExchange
    {
        if (!isset($this->amqpExchange)) {
            $this->amqpExchange = $this->amqpFactory->createExchange($this->publishChannel());
            $this->amqpExchange->setName($this->exchangeOptions['name']);
            $defaultExchangeType = '' !== $this->exchangeOptions['name'] ? \AMQP_EX_TYPE_FANOUT : \AMQP_EX_TYPE_DIRECT;
            $this->amqpExchange->setType($this->exchangeOptions['type'] ?? $defaultExchangeType);
            if ('' !== $this->exchangeOptions['name']) {
                $this->amqpExchange->setFlags($this->exchangeOptions['flags'] ?? \AMQP_DURABLE);

                if (isset($this->exchangeOptions['arguments'])) {
                    $this->amqpExchange->setArguments($this->exchangeOptions['arguments']);
                }
            }
        }

        return $this->amqpExchange;
    }

    private function clearWhenDisconnected(): void
    {
        if (!$this->channel()->isConnected()) {
            $this->clear();
        } elseif (isset($this->amqpPublishChannel) && !$this->publishChannel()->isConnected()) {
            $this->clearPublishChannel();
        }
    }

    public function close(): void
    {
        if (isset($this->amqpPublishChannel)) {
            $this->amqpPublishChannel->getConnection()->disconnect();
        }

        if (isset($this->amqpChannel)) {
            $amqpConnection = $this->amqpChannel->getConnection();

            // clearing returns a persistent connection to the pool, unless it consumed: its channel and queues then reference each other, and it buffers prefetched messages that its next consumer would get
            if (!$amqpConnection->isPersistent()) {
                $amqpConnection->disconnect();
            } elseif ($this->consumers) {
                $amqpConnection->pdisconnect();
            }
        }

        $this->clear();
    }

    public function clear(): void
    {
        unset($this->amqpChannel, $this->amqpPublishChannel, $this->amqpExchange, $this->amqpDelayExchange);
        $this->amqpQueues = [];
        $this->consumers = [];
        $this->appliedPrefetchCount = 0;
        $this->inFlightMessages = 0;
    }

    private function getDefaultPublishRoutingKey(): ?string
    {
        return $this->exchangeOptions['default_publish_routing_key'] ?? null;
    }

    public function purgeQueues(): void
    {
        foreach ($this->getQueueNames() as $queueName) {
            $this->queue($queueName)->purge();
        }
    }

    private function getRoutingKeyForMessage(?AmqpStamp $amqpStamp): ?string
    {
        return $amqpStamp?->getRoutingKey() ?? $this->getDefaultPublishRoutingKey();
    }

    /**
     * @param-immediately-invoked-callable $callable
     */
    private function withConnectionExceptionRetry(callable $callable): void
    {
        $maxRetries = 3;
        $retries = 0;

        retry:
        try {
            $callable();
        } catch (\AMQPConnectionException $e) {
            if (++$retries <= $maxRetries) {
                isset($this->amqpPublishChannel) ? $this->clearPublishChannel() : $this->clear();

                goto retry;
            }

            throw $e;
        }
    }

    private function publishMessage(string $body, array $headers, int $delayInMs, ?AmqpStamp $amqpStamp): void
    {
        if (0 < $delayInMs) {
            $this->publishWithDelay($body, $headers, $delayInMs, $amqpStamp);

            return;
        }

        $this->publishOnExchange(
            $amqpStamp?->isRetryAttempt() ? $this->getDefaultExchange() : $this->exchange(),
            $body,
            $this->getRoutingKeyForMessage($amqpStamp),
            $headers,
            $amqpStamp
        );
    }

    /**
     * @param non-empty-array<int, array-key> $pending The keys of the messages waiting for a confirm, by their sequence number on the channel
     */
    private function waitForConfirms(array $pending, array &$messages, array &$exceptions, float $timeout): void
    {
        // the broker confirms messages by their sequence number on the channel, possibly out of order, and a confirm with the "multiple" flag settles all the messages up to that number
        $confirm = static function (int $seqNo, bool $multiple, ?TransportException $exception = null) use (&$pending, &$messages, &$exceptions): bool {
            foreach ($pending as $n => $key) {
                if ($n > $seqNo) {
                    break;
                }

                if ($n === $seqNo || $multiple) {
                    unset($pending[$n], $messages[$key]);

                    if ($exception) {
                        $exceptions[$key] = $exception;
                    }
                }
            }

            return (bool) $pending;
        };

        $channel = $this->publishChannel();
        $channel->setConfirmCallback(
            static fn (int $seqNo, bool $multiple): bool => $confirm($seqNo, $multiple),
            static fn (int $seqNo, bool $multiple): bool => $confirm($seqNo, $multiple, new TransportException(self::NACK_MESSAGE)),
        );

        // a basic.return from the broker also ends the wait
        while ($pending) {
            $channel->waitForConfirm($timeout);
        }
    }

    /**
     * The default exchange routes a message to the queue named by its routing key, which is how retries are sent back only to their original queue.
     */
    private function getDefaultExchange(): \AMQPExchange
    {
        $exchange = $this->amqpFactory->createExchange($this->publishChannel());
        $exchange->setName('');

        return $exchange;
    }

    /**
     * Returns the channel messages are published on.
     *
     * When the connection consumes, the broker pushes deliveries as soon as a prefetch slot is free.
     * The extension fails when it reads a delivery while it waits for a publisher confirm, even on another channel of the same connection.
     * So a consuming connection waits for confirms on a connection of its own.
     * That connection is never persistent: only long running workers consume.
     */
    private function publishChannel(): \AMQPChannel
    {
        if (!$this->consumers || '' === ($this->connectionOptions['confirm_timeout'] ?? '')) {
            return $this->channel();
        }

        if (!isset($this->amqpPublishChannel)) {
            $this->enableConfirms($this->amqpPublishChannel = $this->connect(false));
            $this->lastPublishTime = time();
        } elseif (0 < ($this->connectionOptions['heartbeat'] ?? 0) && time() > $this->lastPublishTime + 2 * $this->connectionOptions['heartbeat']) {
            $this->amqpPublishChannel->getConnection()->disconnect();
        }

        return $this->amqpPublishChannel;
    }

    private function connect(bool $persistent): \AMQPChannel
    {
        $hostIndex = 0;
        $hosts = \is_array($this->connectionOptions['host'] ?? null) ? $this->connectionOptions['host'] : [[]];
        do {
            $connection = $this->amqpFactory->createConnection($hosts[$hostIndex] + $this->connectionOptions);

            try {
                $persistent ? $connection->pconnect() : $connection->connect();
            } catch (\AMQPConnectionException $amqpException) {
                $connection = null;
            }
        } while (++$hostIndex < \count($hosts) && !$connection);

        if (!$connection) {
            throw new \AMQPException('Could not connect to the AMQP server. Please verify the provided DSN.', 0, $amqpException);
        }

        return $this->amqpFactory->createChannel($connection);
    }

    private function enableConfirms(\AMQPChannel $channel): void
    {
        if ('' === ($this->connectionOptions['confirm_timeout'] ?? '')) {
            return;
        }

        $channel->confirmSelect();
        $this->publishSeqNo = 0;
        $channel->setConfirmCallback(
            static fn (): bool => false,
            static fn () => throw new TransportException(self::NACK_MESSAGE),
        );
    }

    /**
     * Forgets the publish channel only, so that the messages in flight on a consuming connection stay acknowledgeable.
     */
    private function clearPublishChannel(): void
    {
        unset($this->amqpPublishChannel, $this->amqpExchange, $this->amqpDelayExchange);
    }
}
