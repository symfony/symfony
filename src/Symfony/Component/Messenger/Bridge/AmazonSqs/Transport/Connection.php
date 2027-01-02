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
use AsyncAws\Core\Result;
use AsyncAws\Core\Sts\StsClient;
use AsyncAws\Core\Waiter;
use AsyncAws\Sqs\Enum\MessageSystemAttributeName;
use AsyncAws\Sqs\Enum\QueueAttributeName;
use AsyncAws\Sqs\Result\ReceiveMessageResult;
use AsyncAws\Sqs\SqsClient;
use AsyncAws\Sqs\ValueObject\MessageAttributeValue;
use AsyncAws\Sqs\ValueObject\MessageSystemAttributeValue;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 *
 * @internal
 *
 * @final
 */
class Connection
{
    private const AWS_SQS_FIFO_SUFFIX = '.fifo';
    private const MESSAGE_ATTRIBUTE_NAME = 'X-Symfony-Messenger';
    private const DEFAULT_MESSAGE_GROUP_ID = self::class.'::send';
    private const MAX_BATCH_ENTRIES = 10;
    // the batch payload limit of SQS before it was raised to 1 MiB
    private const MAX_BATCH_SIZE = 262144;
    private const RECEIVE_GRACE_PERIOD = 10;
    private const KEEPALIVE_GRACE_PERIOD = 30;

    private const DEFAULT_OPTIONS = [
        'buffer_size' => 9,
        'wait_time' => 20,
        'poll_timeout' => 0.1,
        'visibility_timeout' => null,
        'delete_on_rejection' => true,
        'retry_delay' => 0,
        'auto_setup' => true,
        'access_key' => null,
        'secret_key' => null,
        'session_token' => null,
        'endpoint' => 'https://sqs.eu-west-1.amazonaws.com',
        'region' => 'eu-west-1',
        'queue_name' => 'messages',
        'queue_attributes' => null,
        'queue_tags' => null,
        'account' => null,
        'ssl' => null,
        'sslmode' => null,
        'debug' => null,
    ];

    private array $configuration;
    private SqsClient $client;
    private ?ReceiveMessageResult $currentResponse = null;
    private float $currentResponseDeadline = 0;
    /** @var list<array{?float, array}> */
    private array $buffer = [];

    public function __construct(
        array $configuration,
        ?SqsClient $client = null,
        private ?string $queueUrl = null,
        private ?StsClient $stsClient = null,
    ) {
        $this->configuration = array_replace_recursive(self::DEFAULT_OPTIONS, $configuration);
        $this->client = $client ?? new SqsClient([]);
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function __destruct()
    {
        try {
            $this->reset();
        } catch (\Throwable) {
            // requeuing in-transit messages on shutdown is best effort and must not throw from a destructor
        }
    }

    /**
     * Creates a connection based on the DSN and options.
     *
     * Available options:
     *
     * * endpoint: absolute URL to the SQS service (Default: https://sqs.eu-west-1.amazonaws.com)
     * * region: name of the AWS region (Default: eu-west-1)
     * * queue_name: name of the queue (Default: messages)
     * * queue_attributes: attributes of the queue, array<QueueAttributeName::*, string>
     * * queue_tags: tags of the queue, array<string, string>
     * * account: identifier of the AWS account
     * * access_key: AWS access key
     * * secret_key: AWS secret key
     * * session_token: AWS session token (required only when using temporary credentials)
     * * buffer_size: number of messages to prefetch (Default: 9, Max: 10)
     * * wait_time: long polling duration in seconds (Default: 20)
     * * poll_timeout: amount of seconds the transport should wait for new message
     * * visibility_timeout: amount of seconds the message won't be visible
     * * delete_on_rejection: Whether to delete message on rejection or allow SQS to handle retries. (Default: true).
     * * retry_delay: amount of seconds the message won't be visible before retry. (Default: 0).
     * * ssl: Whether to use https for a custom endpoint (Default: true)
     * * auto_setup: Whether the queue should be created automatically during send / get (Default: true)
     * * debug: Log all HTTP requests and responses as LoggerInterface::DEBUG (Default: false)
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options = [], ?HttpClientInterface $client = null, ?LoggerInterface $logger = null): self
    {
        if (false === $params = parse_url($dsn)) {
            throw new InvalidArgumentException('The given Amazon SQS DSN is invalid.');
        }

        $query = [];
        if (isset($params['query'])) {
            parse_str($params['query'], $query);
        }

        // check for extra keys in options
        $optionsExtraKeys = array_diff(array_keys($options), array_keys(self::DEFAULT_OPTIONS));
        if ($optionsExtraKeys) {
            throw new InvalidArgumentException(\sprintf('Unknown option found: [%s]. Allowed options are [%s].', implode(', ', $optionsExtraKeys), implode(', ', array_keys(self::DEFAULT_OPTIONS))));
        }

        // check for extra keys in options
        $queryExtraKeys = array_diff(array_keys($query), array_keys(self::DEFAULT_OPTIONS));
        if ($queryExtraKeys) {
            throw new InvalidArgumentException(\sprintf('Unknown option found in DSN: [%s]. Allowed options are [%s].', implode(', ', $queryExtraKeys), implode(', ', array_keys(self::DEFAULT_OPTIONS))));
        }

        $options = $query + $options + self::DEFAULT_OPTIONS;
        $configuration = [
            'buffer_size' => filter_var($options['buffer_size'], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "buffer_size" of the Amazon SQS Messenger transport must be an integer.'),
            'wait_time' => filter_var($options['wait_time'], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "wait_time" of the Amazon SQS Messenger transport must be an integer.'),
            'poll_timeout' => $options['poll_timeout'],
            'visibility_timeout' => null !== $options['visibility_timeout'] ? filter_var($options['visibility_timeout'], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "visibility_timeout" of the Amazon SQS Messenger transport must be an integer.') : null,
            'delete_on_rejection' => filter_var($options['delete_on_rejection'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "delete_on_rejection" of the Amazon SQS Messenger transport must be a boolean.'),
            'retry_delay' => filter_var($options['retry_delay'], \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "retry_delay" of the Amazon SQS Messenger transport must be an integer.'),
            'auto_setup' => filter_var($options['auto_setup'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('Option "auto_setup" of the Amazon SQS Messenger transport must be a boolean.'),
            'queue_name' => (string) $options['queue_name'],
            'queue_attributes' => $options['queue_attributes'],
            'queue_tags' => $options['queue_tags'],
        ];

        $clientConfiguration = [
            'region' => $options['region'],
            'accessKeyId' => rawurldecode($params['user'] ?? '') ?: $options['access_key'] ?? self::DEFAULT_OPTIONS['access_key'],
            'accessKeySecret' => rawurldecode($params['pass'] ?? '') ?: $options['secret_key'] ?? self::DEFAULT_OPTIONS['secret_key'],
        ];
        if (null !== $options['session_token']) {
            $clientConfiguration['sessionToken'] = $options['session_token'];
        }
        if (isset($options['debug'])) {
            $clientConfiguration['debug'] = $options['debug'];
        }
        unset($query['region']);

        $isAwsHost = false;
        if ('default' !== ($params['host'] ?? 'default')) {
            $clientConfiguration['endpoint'] = \sprintf('%s://%s%s', self::isSslEnabled($options, $params['scheme'] ?? 'sqs') ? 'https' : 'http', $params['host'], ($params['port'] ?? null) ? ':'.$params['port'] : '');
            // Every AWS partition that serves SQS under amazonaws: aws, aws-cn and aws-eusc
            if (preg_match(';^sqs\.([^\.]++)\.amazonaws\.(?:com(?:\.cn)?|eu)$;', $params['host'], $matches)) {
                $clientConfiguration['region'] = $matches[1];
                $isAwsHost = true;
            }
        } elseif (self::DEFAULT_OPTIONS['endpoint'] !== $options['endpoint'] ?? self::DEFAULT_OPTIONS['endpoint']) {
            $clientConfiguration['endpoint'] = $options['endpoint'];
        }

        $parsedPath = explode('/', ltrim($params['path'] ?? '/', '/'));
        if ('' !== $queueName = end($parsedPath)) {
            $configuration['queue_name'] = $queueName;
        }
        $configuration['account'] = 2 === \count($parsedPath) ? $parsedPath[0] : $options['account'] ?? self::DEFAULT_OPTIONS['account'];

        // When the DSN looks like a QueueUrl, we can directly inject it in the connection
        // https://sqs.REGION.amazonaws.com/ACCOUNT/QUEUE
        $queueUrl = null;
        if (
            $isAwsHost
            && 'https' === $params['scheme']
            && ($params['path'] ?? '/') === "/{$configuration['account']}/{$configuration['queue_name']}"
        ) {
            $queueUrl = 'https://'.$params['host'].$params['path'];
        }

        return new self($configuration, new SqsClient($clientConfiguration, null, $client, $logger), $queueUrl);
    }

    public function get(int $fetchSize = 1): ?array
    {
        return $this->holdSignals(function () use ($fetchSize) {
            if ($this->configuration['auto_setup']) {
                $this->setup();
            }

            $fetchSize = max(1, $fetchSize);
            $this->dropExpiredMessages();

            if (\count($this->buffer) < $fetchSize) {
                $this->fetchMessages(max($fetchSize, $this->configuration['buffer_size']));
            }

            return $this->getPendingMessages($fetchSize) ?: null;
        });
    }

    /**
     * @return list<array>
     */
    private function getPendingMessages(int $fetchSize): array
    {
        $this->dropExpiredMessages();
        $messages = [];

        while ($fetchSize-- > 0 && $this->buffer) {
            $messages[] = array_shift($this->buffer)[1];
        }

        return $messages;
    }

    private function dropExpiredMessages(): void
    {
        // Another consumer may already have received these messages.
        while ($this->buffer && null !== $this->buffer[0][0] && microtime(true) >= $this->buffer[0][0]) {
            array_shift($this->buffer);
        }
    }

    private function fetchMessages(int $fetchSize): bool
    {
        if (null === $this->currentResponse) {
            $this->currentResponse = $this->client->receiveMessage([
                'QueueUrl' => $this->getQueueUrl(),
                'VisibilityTimeout' => $this->configuration['visibility_timeout'],
                'MaxNumberOfMessages' => min($fetchSize, 10), // SQS limitation
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => $this->configuration['wait_time'],
            ]);
            $this->currentResponseDeadline = microtime(true) + $this->configuration['wait_time'] + self::RECEIVE_GRACE_PERIOD;
        }

        try {
            if (!$this->fetchPendingMessages()) {
                if (microtime(true) >= $this->currentResponseDeadline) {
                    // SQS always answers within "wait_time": the connection was silently lost, and since polling with
                    // a timeout bypasses the idle timeout of the HTTP client, nothing else would ever end this request
                    $response = $this->currentResponse;
                    $this->currentResponse = null;
                    $response->cancel();
                }

                return false;
            }
        } catch (\Throwable $e) {
            // a failed response keeps throwing, discard it so that the next call sends a new request
            $response = $this->currentResponse;
            $this->currentResponse = null;
            $response->cancel();

            throw $e;
        }

        return true;
    }

    private function fetchPendingMessages(): bool
    {
        if (!$this->currentResponse->resolve($this->configuration['poll_timeout'])) {
            return false;
        }

        $expiresAt = 0 < ($timeout = $this->configuration['visibility_timeout']) ? microtime(true) + $timeout : null;

        foreach ($this->currentResponse->getMessages() as $message) {
            $headers = [];
            $attributes = $message->getMessageAttributes();
            if (isset($attributes[self::MESSAGE_ATTRIBUTE_NAME]) && 'String' === $attributes[self::MESSAGE_ATTRIBUTE_NAME]->getDataType()) {
                $headers = json_decode($attributes[self::MESSAGE_ATTRIBUTE_NAME]->getStringValue(), true);
                $headers = \is_array($headers) ? $headers : [];
                unset($attributes[self::MESSAGE_ATTRIBUTE_NAME]);
            }
            foreach ($attributes as $name => $attribute) {
                if ('String' !== $attribute->getDataType()) {
                    continue;
                }

                $headers[$name] = $attribute->getStringValue();
            }

            $this->buffer[] = [$expiresAt, [
                'id' => $message->getReceiptHandle(),
                'body' => $message->getBody(),
                'headers' => $headers,
                'system_attributes' => $message->getAttributes(),
            ]];
        }

        $this->currentResponse = null;

        return true;
    }

    public function setup(): void
    {
        $this->holdSignals(function () {
            // Set to false to disable setup more than once
            $this->configuration['auto_setup'] = false;
            if ($this->client->queueExists([
                'QueueName' => $this->configuration['queue_name'],
                'QueueOwnerAWSAccountId' => $this->configuration['account'],
            ])->isSuccess()) {
                return;
            }

            // the queue can still be created when the DSN names the account we are already calling with
            if (null !== $this->configuration['account']) {
                $callerAccount = ($this->stsClient ??= new StsClient([]))->getCallerIdentity()->getAccount();

                if ($callerAccount !== $this->configuration['account']) {
                    throw new InvalidArgumentException(\sprintf('The Amazon SQS queue "%s" does not exist (or you don\'t have permissions on it), and can\'t be created when another account is provided.', $this->configuration['queue_name']));
                }
            }

            $parameters = [
                'QueueName' => $this->configuration['queue_name'],
                'Attributes' => $this->configuration['queue_attributes'],
                'tags' => $this->configuration['queue_tags'],
            ];

            if (self::isFifoQueue($this->configuration['queue_name'])) {
                $parameters['Attributes'][QueueAttributeName::FIFO_QUEUE] = 'true';
            }

            $this->client->createQueue($parameters);
            $exists = $this->client->queueExists(['QueueName' => $this->configuration['queue_name']]);
            // Blocking call to wait for the queue to be created
            $exists->wait();
            if (!$exists->isSuccess()) {
                throw new TransportException(\sprintf('Failed to create the Amazon SQS queue "%s".', $this->configuration['queue_name']));
            }
            $this->queueUrl = null;
        });
    }

    public function delete(string $id): void
    {
        $this->holdSignals(fn () => $this->client->deleteMessage([
            'QueueUrl' => $this->getQueueUrl(),
            'ReceiptHandle' => $id,
        ]));
    }

    public function deletesOnRejection(): bool
    {
        return $this->configuration['delete_on_rejection'];
    }

    public function reject(string $id): void
    {
        if ($this->configuration['delete_on_rejection']) {
            $this->delete($id);
        } else {
            $this->holdSignals(fn () => $this->client->changeMessageVisibility([
                'QueueUrl' => $this->getQueueUrl(),
                'ReceiptHandle' => $id,
                'VisibilityTimeout' => $this->configuration['retry_delay'],
            ]));
        }
    }

    /**
     * @param int|null $seconds the minimum duration the message should be kept alive
     */
    public function keepalive(string $id, ?int $seconds = null): void
    {
        $visibilityTimeout = $this->configuration['visibility_timeout'];
        if (null !== $visibilityTimeout && null !== $seconds && $visibilityTimeout < $seconds) {
            throw new TransportException(\sprintf('SQS visibility_timeout (%ds) cannot be smaller than the keepalive interval (%ds).', $visibilityTimeout, $seconds));
        }

        if (null === $visibilityTimeout) {
            if (null === $seconds) {
                throw new TransportException('Cannot keep an Amazon SQS message alive without a "visibility_timeout" option on the transport.');
            }

            // the timeout the queue applies on its own is not known here, so a transport that configures
            // none hides the message until the next keepalive, which always arrives a bit late
            $visibilityTimeout = $seconds + self::KEEPALIVE_GRACE_PERIOD;
        }

        $this->holdSignals(function () use ($id, $visibilityTimeout) {
            $this->client->changeMessageVisibility([
                'QueueUrl' => $this->getQueueUrl(),
                'ReceiptHandle' => $id,
                'VisibilityTimeout' => $visibilityTimeout,
            ]);

            $this->limitBufferLifetime($visibilityTimeout);
        });
    }

    /**
     * Makes a received message of a FIFO queue visible again.
     *
     * Standard queues accept the receipt handle of an earlier delivery, so a late release
     * could undo the claim of another worker: their messages are never released.
     */
    public function release(string $id): void
    {
        if (!self::isFifoQueue($this->configuration['queue_name'])) {
            return;
        }

        $this->holdSignals(fn () => $this->client->changeMessageVisibility([
            'QueueUrl' => $this->getQueueUrl(),
            'ReceiptHandle' => $id,
            'VisibilityTimeout' => 0,
        ]));
    }

    /** @return array{count: int, delayed?: int} */
    public function getQueueStats(): array
    {
        $attributes = $this->holdSignals(fn () => $this->client->getQueueAttributes([
            'QueueUrl' => $this->getQueueUrl(),
            'AttributeNames' => [QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES, QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES_DELAYED],
        ])->getAttributes());

        $stats = ['count' => (int) ($attributes[QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES] ?? 0)];
        if (isset($attributes[QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES_DELAYED])) {
            $stats['delayed'] = (int) $attributes[QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES_DELAYED];
        }

        return $stats;
    }

    public function getMessageCount(): int
    {
        $attributes = $this->holdSignals(fn () => $this->client->getQueueAttributes([
            'QueueUrl' => $this->getQueueUrl(),
            'AttributeNames' => [QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES],
        ])->getAttributes());

        return (int) ($attributes[QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES] ?? 0);
    }

    public function send(string $body, array $headers, ?int $delay = null, ?string $messageGroupId = null, ?string $messageDeduplicationId = null, ?string $xrayTraceId = null): void
    {
        if ($this->configuration['auto_setup']) {
            $this->setup();
        }

        $parameters = ['QueueUrl' => $this->getQueueUrl()] + $this->getMessageParameters($body, $headers, $delay, $messageGroupId, $messageDeduplicationId, $xrayTraceId);

        $this->holdSignals(fn () => $this->client->sendMessage($parameters));
    }

    /**
     * Sends messages with as few requests as SQS allows.
     *
     * @param non-empty-array<array{string, array, ?int, ?string, ?string, ?string}> $messages The arguments of send() for each message
     *
     * @return array<TransportException> The exceptions that prevented sending some messages, by the key of the messages
     */
    public function sendBatch(array $messages): array
    {
        if ($this->configuration['auto_setup']) {
            $this->setup();
        }

        $queueUrl = $this->getQueueUrl();
        $batches = [];
        $batch = [];
        $batchSize = 0;

        foreach ($messages as $key => $message) {
            $entry = $this->getMessageParameters(...$message);
            $size = \strlen($entry['MessageBody']);

            foreach ($entry['MessageAttributes'] as $name => $attribute) {
                $size += \strlen($name) + \strlen($attribute->getDataType()) + \strlen($attribute->getStringValue() ?? '');
            }

            if ($batch && (self::MAX_BATCH_ENTRIES === \count($batch) || self::MAX_BATCH_SIZE < $batchSize + $size)) {
                $batches[] = $batch;
                $batch = [];
                $batchSize = 0;
            }

            $batch[$key] = $entry;
            $batchSize += $size;
        }

        $batches[] = $batch;
        $exceptions = [];

        foreach ($batches as $i => $batch) {
            $keys = array_keys($batch);

            try {
                $result = $this->holdSignals(fn () => $this->client->sendMessageBatch([
                    'QueueUrl' => $queueUrl,
                    'Entries' => array_map(static fn (int $id, array $entry) => ['Id' => (string) $id] + $entry, array_keys($keys), array_values($batch)),
                ]));
            } catch (AsyncAwsException $e) {
                // the next requests are likely to fail the same way, like when SQS cannot be reached
                $e = new TransportException($e->getMessage(), 0, $e);

                foreach (\array_slice($batches, $i) as $unsent) {
                    $exceptions += array_fill_keys(array_keys($unsent), $e);
                }

                break;
            }

            foreach ($result->getFailed() as $failure) {
                $exceptions[$keys[$failure->getId()]] = new TransportException($failure->getCode().(null !== $failure->getMessage() ? ': '.$failure->getMessage() : ''));
            }
        }

        return $exceptions;
    }

    public function reset(): void
    {
        $this->holdSignals(function () {
            if (null !== $this->currentResponse) {
                try {
                    // fetch current response in order to requeue in transit messages
                    if (!$this->fetchPendingMessages()) {
                        $this->currentResponse->cancel();
                        $this->currentResponse = null;
                    }
                } catch (\Throwable) {
                    // discard the in-flight response that cannot be reused so the connection stays usable
                    $response = $this->currentResponse;
                    $this->currentResponse = null;
                    $response->cancel();
                }
            }

            foreach ($this->getPendingMessages(\count($this->buffer)) as $message) {
                $this->client->changeMessageVisibility([
                    'QueueUrl' => $this->getQueueUrl(),
                    'ReceiptHandle' => $message['id'],
                    'VisibilityTimeout' => 0,
                ]);
            }
        });
    }

    private function getMessageParameters(string $body, array $headers, ?int $delay = null, ?string $messageGroupId = null, ?string $messageDeduplicationId = null, ?string $xrayTraceId = null): array
    {
        $parameters = [
            'MessageBody' => $body,
            'MessageAttributes' => [],
            'MessageSystemAttributes' => [],
        ];

        if (null !== $delay) {
            // Maximum delay is 15 minutes. See https://docs.aws.amazon.com/AWSSimpleQueueService/latest/SQSDeveloperGuide/sqs-message-timers.html.
            $parameters['DelaySeconds'] = min(900, $delay);
        }

        // SQS allows ten attributes. Reserve one for the packed headers when needed.
        $specialHeaders = [];
        foreach ($headers as $name => $value) {
            $packRemaining = 10 < \count($headers) && 9 === \count($parameters['MessageAttributes']);
            if ($packRemaining || '' === $value || '.' === $name[0] || self::MESSAGE_ATTRIBUTE_NAME === $name || \strlen($name) > 256 || str_ends_with($name, '.') || 0 === stripos($name, 'AWS.') || 0 === stripos($name, 'Amazon.') || preg_match('/([^a-zA-Z0-9_\.-]+|\.\.)/', $name)) {
                $specialHeaders[$name] = $value;

                continue;
            }

            $parameters['MessageAttributes'][$name] = new MessageAttributeValue([
                'DataType' => 'String',
                'StringValue' => $value,
            ]);
        }

        if ($specialHeaders) {
            if (false === $encodedHeaders = json_encode($specialHeaders)) {
                throw new TransportException(json_last_error_msg());
            }

            $parameters['MessageAttributes'][self::MESSAGE_ATTRIBUTE_NAME] = new MessageAttributeValue([
                'DataType' => 'String',
                'StringValue' => $encodedHeaders,
            ]);
        }

        if (null !== $xrayTraceId) {
            $parameters['MessageSystemAttributes'][MessageSystemAttributeName::AWSTRACE_HEADER] = new MessageSystemAttributeValue([
                'DataType' => 'String',
                'StringValue' => $xrayTraceId,
            ]);
        }

        if (self::isFifoQueue($this->configuration['queue_name'])) {
            $parameters['MessageGroupId'] = $messageGroupId ?? self::DEFAULT_MESSAGE_GROUP_ID;
            // a unique id by default: deduplicating on the content is up to the queue (ContentBasedDeduplication) or to an explicit id
            $parameters['MessageDeduplicationId'] = $messageDeduplicationId ?? bin2hex(random_bytes(16));
            unset($parameters['DelaySeconds']);
        } elseif (null !== $messageGroupId) {
            $parameters['MessageGroupId'] = $messageGroupId;
        }

        return $parameters;
    }

    private static function isSslEnabled(array $options, string $scheme): bool
    {
        if (null === $ssl = $options['ssl'] ?? null) {
            // "sslmode=disable" is the legacy spelling of "ssl=false"
            return 'disable' !== ($options['sslmode'] ?? null);
        }

        return filter_var($ssl, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Invalid value for the "ssl" option of the "%s" DSN, expected a boolean.', $scheme));
    }

    private function getQueueUrl(): string
    {
        if (null !== $this->queueUrl) {
            return $this->queueUrl;
        }

        return $this->queueUrl = $this->holdSignals(fn () => $this->client->getQueueUrl([
            'QueueName' => $this->configuration['queue_name'],
            'QueueOwnerAWSAccountId' => $this->configuration['account'],
        ])->getQueueUrl());
    }

    private static function isFifoQueue(string $queueName): bool
    {
        return str_ends_with($queueName, self::AWS_SQS_FIFO_SUFFIX);
    }

    /**
     * Gives the buffered messages a known timeout when the transport doesn't configure any.
     *
     * This timeout isn't renewed, so that other workers can take these messages while this one is busy.
     */
    private function limitBufferLifetime(int $visibilityTimeout): void
    {
        // shorter than the timeout, so that the first keepalive of a message taken at the last moment comes in time
        $newExpiresAt = microtime(true) + self::KEEPALIVE_GRACE_PERIOD;

        $results = [];
        foreach ($this->buffer as $i => [$expiresAt, $message]) {
            if (null === $expiresAt) {
                $results[$i] = $this->client->changeMessageVisibility([
                    'QueueUrl' => $this->getQueueUrl(),
                    'ReceiptHandle' => $message['id'],
                    'VisibilityTimeout' => $visibilityTimeout,
                ]);
            }
        }

        foreach ($results as $i => $result) {
            try {
                $result->resolve();
                $this->buffer[$i][0] = $newExpiresAt;
            } catch (AsyncAwsException) {
                // the message may already be visible to other consumers, so leave it to them
                unset($this->buffer[$i]);
            }
        }

        $this->buffer = array_values($this->buffer);
    }

    /**
     * Runs $command with asynchronous signal dispatching suspended.
     *
     * The keepalive alarm of messenger:consume is raised at any point of the program. When it is
     * dispatched while a request of this connection is in flight, the keepalive reenters the HTTP
     * client, which refuses the call. Holding the signals here and dispatching them once the
     * request is over sends the keepalive a moment later instead. Nesting is free: the inner call
     * finds the signals already held and leaves them to the outer one.
     *
     * async-aws sends the request when its result is resolved or freed, not when the client method
     * returns, so a result that $command does not read is resolved here, while the signals are held.
     *
     * @param-immediately-invoked-callable $command
     */
    private function holdSignals(callable $command): mixed
    {
        $asyncSignals = \function_exists('pcntl_async_signals') && \function_exists('pcntl_signal_dispatch') && pcntl_async_signals(false);

        try {
            $result = $command();

            if ($result instanceof Result || $result instanceof Waiter) {
                $result->resolve();
            }

            return $result;
        } finally {
            if ($asyncSignals) {
                pcntl_async_signals(true);
                pcntl_signal_dispatch();
            }
        }
    }
}
