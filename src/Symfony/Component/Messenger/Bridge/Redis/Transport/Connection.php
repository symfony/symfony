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

use Relay\Relay;
use Relay\Sentinel;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * A Redis connection.
 *
 * @author Alexander Schranz <alexander@sulu.io>
 * @author Antoine Bluchet <soyuka@gmail.com>
 * @author Robin Chalas <robin.chalas@gmail.com>
 *
 * @internal
 *
 * @final
 */
class Connection
{
    // bounds what a pipeline buffers and what a connection broken during its round trip leaves unknown
    private const MAX_PIPELINE_COMMANDS = 1000;
    private const MAX_PIPELINE_SIZE = 1048576;
    private const LISTING_BATCH_SIZE = 100;

    private const DEFAULT_OPTIONS = [
        'host' => '127.0.0.1',
        'port' => 6379,
        'stream' => 'messages',
        'group' => 'symfony',
        'consumer' => 'consumer',
        'auto_setup' => true,
        'delete_after_ack' => true,
        'delete_after_reject' => true,
        'stream_max_entries' => 0, // any value higher than 0 defines an approximate maximum number of stream entries
        'dbindex' => 0,
        'redeliver_timeout' => 3600, // Timeout before redeliver messages still in pending state (seconds)
        'claim_interval' => 60000, // Interval by which pending/abandoned messages should be checked
        'lazy' => false,
        'auth' => null,
        'serializer' => 0, // see \Redis::SERIALIZER_NONE: another serializer makes the extension unserialize every field of the entries it reads
        'sentinel' => null, // String, master to look for (optional, default is NULL meaning Sentinel support is disabled)
        'timeout' => 0.0, // Float, value in seconds (optional, default is 0 meaning unlimited)
        'read_timeout' => 0.0, //  Float, value in seconds (optional, default is 0 meaning unlimited)
        'retry_interval' => 0, //  Int, value in milliseconds (optional, default is 0)
        'persistent_id' => null, // String, persistent connection id (optional, default is NULL meaning not persistent)
        'ssl' => null, // see https://php.net/context.ssl
        'cluster' => false, // force use of cluster
    ];

    private const PENDING_PAGE_SIZE = 100;

    private const CLAIM_DELAYED_MESSAGE_SCRIPT = <<<'LUA'
        local message = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'WITHSCORES', 'LIMIT', 0, 1)
        if message[1] then
            redis.call('ZADD', KEYS[1], 'XX', ARGV[2], message[1])
        end
        return message
        LUA;

    // claims a pending message only if the consumer still owns it
    // replicate_commands() allows the write after XPENDING on Redis < 7.0 with "lua-replicate-commands no"
    private const CLAIM_HELD_MESSAGE_SCRIPT = <<<'LUA'
        redis.replicate_commands()
        if redis.call('XPENDING', KEYS[1], ARGV[1], ARGV[3], ARGV[3], 1, ARGV[2])[1] then
            return redis.call('XCLAIM', KEYS[1], ARGV[1], ARGV[2], 0, ARGV[3], unpack(ARGV, 4))
        end
        return {}
        LUA;

    private \Redis|Relay|\RedisCluster|null $redis = null;
    private \Closure $redisInitializer;
    private string $stream;
    private string $queue;
    private string $group;
    private string $consumer;
    private bool $autoSetup;
    private bool $recreateMissingGroup;
    private int $maxEntries;
    private int $redeliverTimeout;
    private float $nextClaim = 0.0;
    private float $claimInterval;
    private bool $deleteAfterAck;
    private bool $deleteAfterReject;
    private ?string $lastPendingMessageId = '0';
    /** @var array<string, true> */
    private array $inflightIds = [];

    public function __construct(#[\SensitiveParameter] array $options, \Redis|Relay|\RedisCluster|null $redis = null)
    {
        if (!\extension_loaded('redis') && !\extension_loaded('relay')) {
            throw new LogicException('Cannot find the "redis" extension nor the "relay" extension.');
        }

        $options += self::DEFAULT_OPTIONS;

        if ($options['serializer']) {
            trigger_deprecation('symfony/redis-messenger', '8.3', 'Setting the "serializer" option of the Redis Messenger transport to another value than 0 (\Redis::SERIALIZER_NONE) is deprecated and will throw in 9.0.');
        }

        // the receiver reads the entries added with \Redis::SERIALIZER_PHP without it
        if (1 === $options['serializer']) {
            $options['serializer'] = 0;
        }

        $host = $options['host'];
        $port = $options['port'];
        $auth = $options['auth'];

        $sentinelAuth = $options['sentinel_auth'] ?? null;
        $sentinelMaster = $options['sentinel'] ?? $options['redis_sentinel'] ?? $options['sentinel_master'] ?? null;

        if (null !== $sentinelMaster && !class_exists(\RedisSentinel::class) && !class_exists(Sentinel::class)) {
            throw new InvalidArgumentException('Redis Sentinel support requires ext-redis>=6.1, or ext-relay.');
        }

        if (null !== $sentinelMaster && ($redis instanceof \RedisCluster || filter_var($options['cluster'], \FILTER_VALIDATE_BOOL))) {
            throw new InvalidArgumentException('Cannot configure Redis Sentinel and Redis Cluster at the same time.');
        }

        foreach ($options['ssl'] ?? [] as $streamOption => $value) {
            if (\in_array($streamOption, ['allow_self_signed', 'capture_peer_cert', 'capture_peer_cert_chain', 'disable_compression', 'SNI_enabled', 'verify_peer', 'verify_peer_name'], true) && \is_string($value)) {
                $options['ssl'][$streamOption] = filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "ssl[%s]" of the Redis Messenger transport must be a boolean.', $streamOption));
            }
        }

        if ((\is_array($host) && null === $sentinelMaster) || $redis instanceof \RedisCluster || filter_var($options['cluster'], \FILTER_VALIDATE_BOOLEAN)) {
            $hosts = \is_string($host) ? [$host.':'.$port] : $host; // Always ensure we have an array
            // phpredis needs a stream context to use TLS for nodes discovered after connecting.
            if (null === $options['ssl'] && \is_string($firstHost = reset($hosts)) && str_starts_with($firstHost, 'tls://')) {
                $options['ssl'] = [];
            }

            $this->redisInitializer = static fn () => self::initializeRedisCluster($redis, $hosts, $auth, $options);
        } else {
            $this->redisInitializer = static function () use ($redis, $sentinelMaster, $host, $port, $options, $auth, $sentinelAuth) {
                if (null !== $sentinelMaster) {
                    $sentinelClass = \extension_loaded('redis') ? \RedisSentinel::class : Sentinel::class;
                    $hostIndex = 0;
                    $hosts = \is_array($host) ? $host : [['scheme' => 'tcp', 'host' => $host, 'port' => $port]];
                    do {
                        $host = $hosts[$hostIndex]['host'];
                        $port = $hosts[$hostIndex]['port'] ?? 0;
                        $tls = 'tls' === $hosts[$hostIndex]['scheme'];
                        $passAuth = null !== $sentinelAuth && (!\extension_loaded('redis') || \defined('Redis::OPT_NULL_MULTIBULK_AS_NULL'));
                        $address = false;

                        if (isset($hosts[$hostIndex]['host']) && $tls) {
                            $host = 'tls://'.$host;
                        }

                        try {
                            if (\extension_loaded('redis')) {
                                $params = [
                                    'host' => $host,
                                    'port' => $port,
                                    'connectTimeout' => $options['timeout'],
                                    'persistent' => $options['persistent_id'],
                                    'retryInterval' => $options['retry_interval'],
                                    'readTimeout' => $options['read_timeout'],
                                ];

                                if ($passAuth) {
                                    $params['auth'] = $sentinelAuth;
                                }

                                if (null !== $options['ssl'] && version_compare(phpversion('redis'), '6.2.0', '>=')) {
                                    $params['ssl'] = $options['ssl'];
                                }

                                $sentinel = @new \RedisSentinel($params);
                            } else {
                                $extra = $passAuth ? [$sentinelAuth] : [];
                                $sentinel = @new $sentinelClass($host, $port, $options['timeout'], $options['persistent_id'], $options['retry_interval'], $options['read_timeout'], ...$extra);
                            }

                            if ($address = @$sentinel->getMasterAddrByName($sentinelMaster)) {
                                $host = (($options['tls'] ?? false) || str_starts_with($host, 'tls://') ? 'tls://' : '').$address[0];
                                $port = $address[1];
                            }
                        } catch (\RedisException|\Relay\Exception $redisException) {
                        }
                    } while (++$hostIndex < \count($hosts) && !$address);

                    if (!$address) {
                        throw new InvalidArgumentException(\sprintf('Failed to retrieve master information from sentinel "%s".', $sentinelMaster), previous: $redisException ?? null);
                    }
                }

                return self::initializeRedis($redis ?? (\extension_loaded('redis') ? new \Redis() : new Relay()), $host, $port, $auth, $options);
            };
        }

        if (!$options['lazy']) {
            $this->redis = ($this->redisInitializer)();
        }

        foreach (['stream', 'group', 'consumer'] as $key) {
            if ('' === $options[$key]) {
                throw new InvalidArgumentException(\sprintf('"%s" should be configured, got an empty string.', $key));
            }
        }

        $this->stream = $options['stream'];
        $this->group = $options['group'];
        $this->consumer = $options['consumer'];
        $this->queue = $this->stream.'__queue';
        $this->autoSetup = $this->recreateMissingGroup = $options['auto_setup'];
        $this->maxEntries = $options['stream_max_entries'];
        $this->deleteAfterAck = $options['delete_after_ack'];
        $this->deleteAfterReject = $options['delete_after_reject'];
        $this->redeliverTimeout = $options['redeliver_timeout'] * 1000;
        $this->claimInterval = $options['claim_interval'] / 1000;
    }

    /**
     * @param string|string[]|null $auth
     */
    private static function initializeRedis(\Redis|Relay $redis, string $host, int $port, #[\SensitiveParameter] string|array|null $auth, #[\SensitiveParameter] array $params): \Redis|Relay
    {
        if ($redis->isConnected()) {
            return $redis;
        }

        $connect = isset($params['persistent_id']) ? 'pconnect' : 'connect';

        @$redis->{$connect}($host, $port, $params['timeout'], $params['persistent_id'], $params['retry_interval'], $params['read_timeout'], ...(\defined('Redis::SCAN_PREFIX') || \extension_loaded('relay')) ? [['stream' => $params['ssl'] ?? null]] : []);

        $error = null;
        set_error_handler(static function ($type, $msg) use (&$error) { $error = $msg; });

        try {
            $isConnected = $redis->isConnected();
        } finally {
            restore_error_handler();
        }

        if (!$isConnected) {
            throw new InvalidArgumentException('Redis connection failed: '.(preg_match('/^Redis::p?connect\(\): (.*)/', $error ?? '', $matches) ? \sprintf(' (%s)', $matches[1]) : ''));
        }

        $redis->setOption($redis instanceof \Redis ? \Redis::OPT_SERIALIZER : Relay::OPT_SERIALIZER, $params['serializer']);

        if (null !== $auth && !$redis->auth($auth)) {
            throw new InvalidArgumentException('Redis connection failed: '.$redis->getLastError());
        }

        if ((isset($params['persistent_id']) || $params['dbindex']) && !$redis->select($params['dbindex'])) {
            throw new InvalidArgumentException('Redis connection failed: '.$redis->getLastError());
        }

        return $redis;
    }

    /**
     * @param string|string[]|null $auth
     */
    private static function initializeRedisCluster(?\RedisCluster $redis, array $hosts, #[\SensitiveParameter] string|array|null $auth, #[\SensitiveParameter] array $params): \RedisCluster
    {
        $redis ??= new \RedisCluster(null, $hosts, $params['timeout'], $params['read_timeout'], (bool) ($params['persistent'] ?? false), $auth, ...\defined('Redis::SCAN_PREFIX') ? [$params['ssl']] : []);
        $redis->setOption(\Redis::OPT_SERIALIZER, $params['serializer']);

        return $redis;
    }

    public static function fromDsn(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array $options = [], \Redis|Relay|\RedisCluster|null $redis = null): self
    {
        if (!str_contains($dsn, ',')) {
            $params = self::parseDsn($dsn, $options);

            if (isset($params['host']) && ('rediss' === $params['scheme'] || 'valkeys' === $params['scheme'])) {
                $params['host'] = 'tls://'.$params['host'];
            }
        } else {
            $allParams = [];
            foreach (explode(',', $dsn) as $partialDsn) {
                $allParams[] = self::parseDsn($partialDsn, $options);
            }

            // Merge all the URLs, the last one overrides the previous ones
            $params = array_merge(...$allParams);
            $tls = 'rediss' === $params['scheme'] || 'valkeys' === $params['scheme'];

            // Regroup all the hosts in an array interpretable by RedisCluster
            $params['host'] = [];
            foreach ($allParams as $hostParams) {
                if (!isset($hostParams['host'])) {
                    throw new InvalidArgumentException('Missing host in DSN, it must be defined when using Redis Cluster.');
                }
                if ($hostParams['scheme'] !== $params['scheme']) {
                    throw new InvalidArgumentException('All the URLs of a Redis Cluster DSN must use the same scheme.');
                }
                if ($tls) {
                    $hostParams['host'] = 'tls://'.$hostParams['host'];
                }

                $params['host'][] = $hostParams['host'].':'.($hostParams['port'] ?? 6379);
            }
        }

        if (isset($options['sentinel']) && isset($options['redis_sentinel']) && $options['sentinel'] !== $options['redis_sentinel']) {
            throw new InvalidArgumentException('Cannot use both "sentinel" and "redis_sentinel" at the same time.');
        }

        if (isset($options['sentinel']) && isset($options['sentinel_master']) && $options['sentinel'] !== $options['sentinel_master']) {
            throw new InvalidArgumentException('Cannot use both "sentinel" and "sentinel_master" at the same time.');
        }

        if (isset($options['redis_sentinel']) && isset($options['sentinel_master']) && $options['redis_sentinel'] !== $options['sentinel_master']) {
            throw new InvalidArgumentException('Cannot use both "redis_sentinel" and "sentinel_master" at the same time.');
        }

        $options['sentinel'] ??= $options['redis_sentinel'] ?? $options['sentinel_master'] ?? null;
        unset($options['redis_sentinel'], $options['sentinel_master']);

        if ($invalidOptions = array_diff(array_keys($options), array_keys(self::DEFAULT_OPTIONS), ['host', 'port'])) {
            throw new LogicException(\sprintf('Invalid option(s) "%s" passed to the Redis Messenger transport.', implode('", "', $invalidOptions)));
        }
        foreach (self::DEFAULT_OPTIONS as $k => $v) {
            $options[$k] = match (\gettype($v)) {
                'integer' => filter_var($options[$k] ?? $v, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Redis Messenger transport must be an integer.', $k)),
                'boolean' => filter_var($options[$k] ?? $v, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Redis Messenger transport must be a boolean.', $k)),
                'double' => filter_var($options[$k] ?? $v, \FILTER_VALIDATE_FLOAT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Redis Messenger transport must be a number.', $k)),
                default => $options[$k] ?? $v,
            };
        }

        $pass = '' !== ($params['pass'] ?? '') ? rawurldecode($params['pass']) : null;
        $user = '' !== ($params['user'] ?? '') ? rawurldecode($params['user']) : null;
        $auth = null !== $pass && null !== $user ? [$user, $pass] : ($pass ?? $user);
        if (null === $options['sentinel']) {
            $options['auth'] ??= $auth;
            $options['sentinel_auth'] = null;
        } else {
            $options['sentinel_auth'] = $options['auth'] ?? null;
            $options['auth'] = $auth ?? $options['auth'];
        }

        if (isset($params['query'])) {
            parse_str($params['query'], $query);

            if (isset($query['host'])) {
                $tls = 'rediss' === $params['scheme'] || 'valkeys' === $params['scheme'];
                $tcpScheme = $tls ? 'tls' : 'tcp';

                if (!\is_array($hosts = $query['host'])) {
                    throw new InvalidArgumentException('Invalid Redis DSN: query parameter "host" must be an array.');
                }
                foreach ($hosts as $host => $parameters) {
                    if (\is_int($host)) {
                        throw new InvalidArgumentException('Invalid Redis DSN: query parameter "host" must list hosts as keys, like "host[hostname:port]".');
                    }
                    if (\is_string($parameters)) {
                        parse_str($parameters, $parameters);
                    }
                    if (false === $i = strrpos($host, ':')) {
                        $hosts[$host] = ['scheme' => $tcpScheme, 'host' => $host, 'port' => 6379] + $parameters;
                    } elseif (str_starts_with($host, '/') && !(int) substr($host, 1 + $i)) {
                        $hosts[$host] = ['scheme' => 'unix', 'host' => substr($host, 0, $i)] + $parameters;
                    } elseif ($i && preg_match('/^\d++$/D', $port = substr($host, 1 + $i)) && $port = (int) $port) {
                        $hosts[$host] = ['scheme' => $tcpScheme, 'host' => substr($host, 0, $i), 'port' => $port] + $parameters;
                    } else {
                        throw new InvalidArgumentException(\sprintf('Invalid Redis DSN: query parameter "host[%s]" must be like "host[hostname:port]" or "host[/path/to/socket:]".', $host));
                    }
                }
                if (\is_string($params['host'] ?? null)) {
                    array_unshift($hosts, ['scheme' => $tcpScheme, 'host' => $tls ? substr($params['host'], \strlen('tls://')) : $params['host'], 'port' => $params['port'] ?? $options['port']]);
                }
                $params['host'] = array_values($hosts);
            }
        }

        if (isset($params['host'])) {
            $options['host'] = $params['host'];
            $options['port'] = $params['port'] ?? $options['port'];

            $pathParts = explode('/', rtrim($params['path'] ?? '', '/'));
            $options['stream'] = $pathParts[1] ?? $options['stream'];
            $options['group'] = $pathParts[2] ?? $options['group'];
            $options['consumer'] = $pathParts[3] ?? $options['consumer'];
        } else {
            $options['host'] = $params['path'] ?? throw new InvalidArgumentException('Invalid Redis DSN: missing host.');
            $options['port'] = 0;
        }

        $options['tls'] = 'rediss' === $params['scheme'] || 'valkeys' === $params['scheme'];

        return new self($options, $redis);
    }

    private static function parseDsn(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] array &$options): array
    {
        $url = $dsn;
        $scheme = match (true) {
            str_starts_with($dsn, 'redis:') => 'redis',
            str_starts_with($dsn, 'rediss:') => 'rediss',
            str_starts_with($dsn, 'valkey:') => 'valkey',
            str_starts_with($dsn, 'valkeys:') => 'valkeys',
            default => throw new InvalidArgumentException('Invalid Redis DSN: it does not start with "redis[s]:" nor "valkey[s]:".'),
        };

        if (preg_match('#^'.$scheme.':///([^:@])+$#', $dsn)) {
            $url = str_replace($scheme.':', 'file:', $dsn);
        }

        $url = preg_replace_callback('#^'.$scheme.':(//)?(?:(?:(?<user>[^:@]*+):)?(?<password>[^@]*+)@)?#', static function ($m) use (&$auth) {
            if (isset($m['password'])) {
                if (!\in_array($m['user'], ['', 'default'], true)) {
                    $auth['user'] = $m['user'];
                }

                $auth['pass'] = $m['password'];
            }

            return 'file:'.($m[1] ?? '');
        }, $url);

        // parse_url() rejects "//" when no host nor path follows
        if (false === $params = parse_url(preg_replace('#^file://\?#', 'file:?', $url))) {
            throw new InvalidArgumentException('The given Redis DSN is invalid.');
        }

        if (null !== $auth) {
            unset($params['user']); // parse_url thinks //0@localhost/ is a username of "0"! doh!
            $params += ($auth ?? []); // But don't worry as $auth array will have user, user/pass or pass as needed
        }

        if (isset($params['query'])) {
            parse_str($params['query'], $dsnOptions);
            $options = array_merge($options, $dsnOptions);
        }
        $params['scheme'] = $scheme;

        return $params;
    }

    private function claimOldPendingMessages(): void
    {
        if (null === $id = $this->findAbandonedMessage()) {
            $this->nextClaim = microtime(true) + $this->claimInterval;

            return;
        }

        $redis = $this->getRedis();

        try {
            $claimed = $redis->xclaim(
                $this->stream,
                $this->group,
                $this->consumer,
                $this->redeliverTimeout,
                [$id],
                ['JUSTID']
            );
            $this->checkPendingResult($claimed, 'XCLAIM');

            $this->lastPendingMessageId = '0';
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    private function findAbandonedMessage(): ?string
    {
        $start = '-';

        do {
            $pendingMessages = $this->getPendingMessages($start);

            foreach ($pendingMessages as [$id, $consumer, $idle]) {
                // Messages that are still being handled must not hide the abandoned ones that come after them
                if ($consumer !== $this->consumer && $idle >= $this->redeliverTimeout) {
                    return $id;
                }
            }

            // Exclusive ranges need Redis 6.2: the next page starts with the last message of this one
            $start = $id ?? $start;
        } while (self::PENDING_PAGE_SIZE === \count($pendingMessages));

        return null;
    }

    private function getPendingMessages(string $start): array
    {
        $redis = $this->getRedis();

        try {
            $messages = $redis->xpending($this->stream, $this->group, $start, '+', self::PENDING_PAGE_SIZE);

            return $this->checkPendingResult($messages, 'XPENDING');
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<array{id: string, data: mixed}>|null
     */
    public function get(int $fetchSize = 1): ?array
    {
        $fetchSize = max(1, $fetchSize);

        if ($this->autoSetup) {
            $this->setup();
        }

        try {
            $this->handleDelayedMessages();
        } catch (TransportException $delayedMessagesFailure) {
        }

        $messages = [];

        try {
            while (\count($messages) < $fetchSize && null !== $message = $this->getPendingMessage()) {
                $messages[] = $message;
            }

            if (\count($messages) < $fetchSize && null === $this->lastPendingMessageId && $this->nextClaim <= microtime(true)) {
                $this->claimOldPendingMessages();

                while (\count($messages) < $fetchSize && null !== $message = $this->getPendingMessage()) {
                    $messages[] = $message;
                }
            }

            if (\count($messages) < $fetchSize) {
                $messages = [...$messages, ...$this->getNewMessages($fetchSize - \count($messages))];
            }
        } catch (TransportException $e) {
            // a failed command may still have delivered messages, and the ones read so far are not returned: read the pending messages again
            foreach ($messages as $message) {
                unset($this->inflightIds[$message['id']]);
            }
            $this->lastPendingMessageId = '0';

            throw $e;
        }

        return $messages ?: (isset($delayedMessagesFailure) ? throw $delayedMessagesFailure : null);
    }

    private function handleDelayedMessages(): void
    {
        $now = microtime();
        $milliseconds = substr($now, 2, 3);
        $seconds = (int) substr($now, 11);
        $now = $seconds.$milliseconds;
        $claimExpiry = ($seconds + intdiv(max($this->redeliverTimeout, 1000), 1000)).$milliseconds;

        $queuedMessageCount = $this->rawCommand('ZCOUNT', 0, $now) ?? 0;

        while ($queuedMessageCount--) {
            if (!$message = $this->rawCommand('EVAL', self::CLAIM_DELAYED_MESSAGE_SCRIPT, $now, $claimExpiry)) {
                break;
            }

            [$queuedMessage, $expiry] = $message;

            $decodedQueuedMessage = json_decode($queuedMessage, true);
            if (!\is_string($decodedQueuedMessage['body'] ?? $queuedMessage) || !\is_array($decodedQueuedMessage['headers'] ?? [])) {
                $decodedQueuedMessage = null;
            }

            try {
                $this->add($decodedQueuedMessage['body'] ?? $queuedMessage, $decodedQueuedMessage['headers'] ?? [], 0);
            } catch (\Throwable $e) {
                try {
                    $this->rawCommand('ZADD', 'XX', $expiry, $queuedMessage);
                } catch (TransportException) {
                }

                throw $e;
            }

            $this->rawCommand('ZREM', $queuedMessage);
        }
    }

    private function getPendingMessage(): ?array
    {
        if (null === $this->lastPendingMessageId) {
            return null;
        }

        while (true) {
            $messages = $this->xReadGroup($this->lastPendingMessageId);

            if (empty($messages[$this->stream])) {
                $this->lastPendingMessageId = null;

                return null;
            }

            /** @var string $key */
            $key = array_key_first($messages[$this->stream]);
            $this->lastPendingMessageId = $key;

            if (isset($this->inflightIds[$key])) {
                continue;
            }

            $this->inflightIds[$key] = true;

            return [
                'id' => $key,
                'data' => $messages[$this->stream][$key],
            ];
        }
    }

    /**
     * @return list<array{id: string, data: mixed}>
     */
    private function getNewMessages(int $count): array
    {
        $messages = $this->xReadGroup('>', $count);
        $result = [];

        foreach ($messages[$this->stream] ?? [] as $key => $message) {
            $this->inflightIds[$key] = true;
            $result[] = [
                'id' => $key,
                'data' => $message,
            ];
        }

        return $result;
    }

    private function xReadGroup(string $messageId, int $count = 1, bool $retry = true): array
    {
        $redis = $this->getRedis();

        try {
            $messages = $redis->xreadgroup(
                $this->group,
                $this->consumer,
                [$this->stream => $messageId],
                $count,
                1
            );
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (!\is_array($messages)) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }

            // the stream or its group is gone, like after a restart of Redis without persistence
            if ($retry && $this->recreateMissingGroup && str_starts_with($error ?? '', 'NOGROUP')) {
                $this->setup();

                return $this->xReadGroup($messageId, $count, false);
            }

            throw new TransportException($error ?? 'Could not read messages from the redis stream.');
        }

        return $messages;
    }

    public function ack(string $id): void
    {
        $redis = $this->getRedis();

        try {
            $acknowledged = $redis->xack($this->stream, $this->group, [$id]);

            // the ack decides the outcome: the entry may already be gone from the stream (e.g. trimmed), deleting it is best effort
            if ($acknowledged && $this->deleteAfterAck) {
                $this->deleteStreamEntry($redis, $id);
            } elseif (!$acknowledged && $this->deleteAfterAck) {
                // entries listed with find() or findAll() were never delivered to the group, deleting them is the only way to ack them
                $acknowledged = $redis->xdel($this->stream, [$id]);
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (!$acknowledged) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? \sprintf('Could not acknowledge redis message "%s".', $id));
        }

        unset($this->inflightIds[$id]);
    }

    public function reject(string $id): void
    {
        $redis = $this->getRedis();

        try {
            $rejected = $redis->xack($this->stream, $this->group, [$id]);

            // same as in ack(): the entry may already be gone from the stream, deleting it is best effort
            if ($rejected && $this->deleteAfterReject) {
                $this->deleteStreamEntry($redis, $id);
            } elseif (!$rejected && $this->deleteAfterReject) {
                $rejected = $redis->xdel($this->stream, [$id]);
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;
            // the message stays pending: read it again with the other pending messages, like after a failed get()
            unset($this->inflightIds[$id]);
            $this->lastPendingMessageId = '0';

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (!$rejected) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? \sprintf('Could not reject redis message "%s".', $id));
        }

        unset($this->inflightIds[$id]);
    }

    /**
     * Makes a pending message eligible for claiming again if this consumer still owns it.
     */
    public function release(string $id): void
    {
        if (!isset($this->inflightIds[$id])) {
            return;
        }

        unset($this->inflightIds[$id]);
        $this->lastPendingMessageId = '0';

        // a message that was delivered at the Unix epoch is older than any redeliver timeout
        $this->claimHeldMessage($id, 'TIME', '0', 'JUSTID');
    }

    private function deleteStreamEntry(\Redis|Relay|\RedisCluster $redis, string $id): void
    {
        try {
            if (false === $redis->xdel($this->stream, [$id])) {
                $redis->clearLastError();
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception) {
            $this->redis = null;
        }
    }

    public function add(string $body, array $headers, int $delayInMs = 0): string
    {
        if ($this->autoSetup) {
            $this->setup();
        }
        $redis = $this->getRedis();
        [$id, $message, $score] = $this->encodeMessage($body, $headers, $delayInMs);

        try {
            if (null !== $id) {
                $added = $this->rawCommand('ZADD', 'NX', $score, $message);
            } else {
                if ($this->maxEntries) {
                    $added = $redis->xadd($this->stream, '*', ['message' => $message], $this->maxEntries, true);
                } else {
                    $added = $redis->xadd($this->stream, '*', ['message' => $message]);
                }

                $id = $added;
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? $e->getMessage(), 0, $e);
        }

        if (!$added) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? 'Could not add a message to the redis stream.');
        }

        return $id;
    }

    /**
     * Adds messages with one round trip per pipeline of commands, or per message on Redis Cluster.
     *
     * @param non-empty-array<array{string, array, int}> $messages The arguments of add() for each message
     *
     * @return array{array<string>, array<TransportException>} The ids of the added messages, and the exceptions that prevented adding the others, by the key of the messages
     */
    public function addBatch(array $messages): array
    {
        if ($this->autoSetup) {
            $this->setup();
        }
        $redis = $this->getRedis();
        // phpredis cannot pipeline commands sent to a cluster
        $maxCommands = $redis instanceof \RedisCluster ? 1 : self::MAX_PIPELINE_COMMANDS;
        $ids = $exceptions = $pipelines = $pipeline = [];
        $pipelineSize = 0;

        foreach ($messages as $key => [$body, $headers, $delayInMs]) {
            try {
                $entry = $this->encodeMessage($body, $headers, $delayInMs);
            } catch (TransportException $e) {
                $exceptions[$key] = $e;

                continue;
            }

            $size = \strlen($entry[1]);

            if ($pipeline && ($maxCommands === \count($pipeline) || self::MAX_PIPELINE_SIZE < $pipelineSize + $size)) {
                $pipelines[] = $pipeline;
                $pipeline = [];
                $pipelineSize = 0;
            }

            $pipeline[$key] = $entry;
            $pipelineSize += $size;
        }

        if ($pipeline) {
            $pipelines[] = $pipeline;
        }

        foreach ($pipelines as $i => $pipeline) {
            try {
                $results = $this->execAddPipeline($redis, $pipeline);
            } catch (TransportException $e) {
                // the next pipelines are likely to fail the same way, like when Redis cannot be reached
                foreach (\array_slice($pipelines, $i) as $unsent) {
                    $exceptions += array_fill_keys(array_keys($unsent), $e);
                }

                break;
            }

            $error = null;

            foreach ($results as $key => $result) {
                if ($result instanceof \Throwable) {
                    $exceptions[$key] = new TransportException($result->getMessage(), 0, $result);
                } elseif ($result) {
                    $ids[$key] = $pipeline[$key][0] ?? $result;
                } else {
                    if (null === $error) {
                        // phpredis keeps the error of the last failed command only
                        $error = $redis->getLastError() ?: 'Could not add a message to the redis stream.';
                        $redis->clearLastError();
                    }

                    $exceptions[$key] = new TransportException($error);
                }
            }
        }

        return [$ids, $exceptions];
    }

    public function setup(): void
    {
        $redis = $this->getRedis();

        try {
            $created = $redis->xgroup('CREATE', $this->stream, $this->group, 0, true);
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if ($error = $redis->getLastError()) {
            $redis->clearLastError();
            if (false === $created && !str_starts_with($error, 'BUSYGROUP ')) {
                throw new TransportException($error);
            }
        }

        if ($this->deleteAfterAck || $this->deleteAfterReject) {
            $groups = $redis->xinfo('GROUPS', $this->stream);
            if (
                // support for Redis extension version 5+
                (\is_array($groups) && 1 < \count($groups))
                // support for Redis extension version 4.x
                || (\is_string($groups) && substr_count($groups, '"name"'))
            ) {
                throw new LogicException(\sprintf('More than one group exists for stream "%s", delete_after_ack and delete_after_reject cannot be enabled as it risks deleting messages before all groups could consume them.', $this->stream));
            }
        }

        $this->autoSetup = false;
    }

    /**
     * @param int|null $seconds the minimum duration the message should be kept alive
     */
    public function keepalive(string $id, ?int $seconds = null): void
    {
        if (null !== $seconds && $this->redeliverTimeout < $seconds * 1000) {
            throw new TransportException(\sprintf('Redis redeliver_timeout (%ds) cannot be smaller than the keepalive interval (%ds).', $this->redeliverTimeout / 1000, $seconds));
        }

        // a late keepalive must not take back a message that another consumer claimed after the redeliver timeout
        $this->claimHeldMessage($id, 'JUSTID');
    }

    public function cleanup(): void
    {
        static $unlink = true;
        $redis = $this->getRedis();

        if ($unlink) {
            try {
                $unlink = false !== $redis->unlink($this->stream, $this->queue);
            } catch (\Throwable) {
                $unlink = false;
            }
        }

        if (!$unlink) {
            $redis->del($this->stream, $this->queue);
        }
    }

    public function getMessageCount(): int
    {
        $redis = $this->getRedis();
        $groups = $redis->xinfo('GROUPS', $this->stream) ?: [];

        $lastDeliveredId = null;
        foreach ($groups as $group) {
            if ($group['name'] !== $this->group) {
                continue;
            }

            // Use "lag" key provided by Redis 7.x. See https://redis.io/commands/xinfo-groups/#consumer-group-lag.
            if (isset($group['lag'])) {
                return $group['lag'];
            }

            if (!isset($group['last-delivered-id'])) {
                return 0;
            }

            $lastDeliveredId = $group['last-delivered-id'];
            break;
        }

        if (null === $lastDeliveredId) {
            return 0;
        }

        // Iterate through the stream. See https://redis.io/commands/xrange/#iterating-a-stream.
        $useExclusiveRangeInterval = version_compare(phpversion('redis'), '6.2.0', '>=');
        $total = 0;
        while (true) {
            if (!$range = $redis->xRange($this->stream, $lastDeliveredId, '+', 100)) {
                return $total;
            }

            $total += \count($range);

            if ($useExclusiveRangeInterval) {
                $lastDeliveredId = preg_replace_callback('#\d+$#', static fn (array $matches) => (int) $matches[0] + 1, array_key_last($range));
            } else {
                $lastDeliveredId = '('.array_key_last($range);
            }
        }
    }

    private function rawCommand(string $command, ...$arguments): mixed
    {
        $redis = $this->getRedis();
        $arguments = 'EVAL' === $command ? [array_shift($arguments), 1, $this->queue, ...$arguments] : [$this->queue, ...$arguments];

        try {
            if ($redis instanceof \RedisCluster) {
                $result = $redis->rawCommand($this->queue, $command, ...$arguments);
            } else {
                $result = $redis->rawCommand($command, ...$arguments);
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (false === $result) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? \sprintf('Could not run "%s" on Redis queue.', $command));
        }

        return $result;
    }

    private function getRedis(): \Redis|Relay|\RedisCluster
    {
        if (!$this->redis) {
            try {
                $this->redis = ($this->redisInitializer)();
            } catch (\RedisException|\RedisClusterException|\Relay\Exception|InvalidArgumentException $e) {
                throw new TransportException($e->getMessage(), 0, $e);
            }
        }

        return $this->redis;
    }

    public function findAll(?int $limit = null): array
    {
        return $this->findRange('-', '+', $limit);
    }

    /**
     * Reads the stream in batches, so that it is not loaded in memory at once.
     *
     * The entries added after the listing started are not listed.
     *
     * @return \Generator<int, array{id: string, data: mixed}>
     */
    public function findAllInBatches(): \Generator
    {
        if (!$last = $this->findRange('+', '-', 1, true)) {
            return;
        }

        $start = '-';

        do {
            $messages = $this->findRange($start, $last[0]['id'], self::LISTING_BATCH_SIZE);

            foreach ($messages as $message) {
                yield $message;
            }

            if ($messages) {
                // XRANGE includes its start, so the next batch starts at the id that follows the last one
                [$time, $sequence] = explode('-', end($messages)['id']);
                $start = $time.'-'.((int) $sequence + 1);
            }
        } while (self::LISTING_BATCH_SIZE === \count($messages));
    }

    public function find(mixed $id): ?array
    {
        if (!\is_string($id)) {
            return null;
        }

        $redis = $this->getRedis();

        try {
            $range = $redis->xRange($this->stream, $id, $id, 1);
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (!$range) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }

            return null;
        }

        $data = current($range);
        $messageId = key($range);

        return [
            'id' => $messageId,
            'data' => $data,
        ];
    }

    public function close(): void
    {
        $this->redis = null;
        $this->lastPendingMessageId = '0';
        $this->inflightIds = [];
    }

    private function claimHeldMessage(string $id, string ...$options): void
    {
        try {
            $redis = $this->getRedis();
            $claimed = $redis->eval(self::CLAIM_HELD_MESSAGE_SCRIPT, [$this->stream, $this->group, $this->consumer, $id, ...$options], 1);
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        // an empty array means that there is nothing left to claim
        if (false === $claimed) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }
            throw new TransportException($error ?? \sprintf('Could not claim redis message "%s".', $id));
        }
    }

    /**
     * @return array{?string, string, ?string} The id of a delayed message, the message, and the score of a delayed message
     */
    private function encodeMessage(string $body, array $headers, int $delayInMs): array
    {
        if ($delayInMs > 0) { // the delay is <= 0 for queued messages
            $id = base64_encode(random_bytes(9));
            $message = json_encode([
                'body' => $body,
                'headers' => $headers,
                // Entry need to be unique in the sorted set else it would only be added once to the delayed messages queue
                'uniqid' => $id,
            ]);

            if (false === $message) {
                throw new TransportException(json_last_error_msg());
            }

            $now = explode(' ', microtime(), 2);
            $now[0] = str_pad($delayInMs + substr($now[0], 2, 3), 3, '0', \STR_PAD_LEFT);
            if (3 < \strlen($now[0])) {
                $now[1] += substr($now[0], 0, -3);
                $now[0] = substr($now[0], -3);

                if (\is_float($now[1])) {
                    throw new TransportException("Message delay is too big: {$delayInMs}ms.");
                }
            }

            return [$id, $message, $now[1].$now[0]];
        }

        $message = json_encode([
            'body' => $body,
            'headers' => $headers,
        ]);

        if (false === $message) {
            throw new TransportException(json_last_error_msg());
        }

        return [null, $message, null];
    }

    /**
     * @param non-empty-array<array{?string, string, ?string}> $pipeline The encoded messages
     *
     * @return array<mixed> The result of the command of each message, by the key of the messages
     *
     * @throws TransportException When the results of the commands are unknown
     */
    private function execAddPipeline(\Redis|Relay|\RedisCluster $redis, array $pipeline): array
    {
        try {
            if ($redis instanceof \RedisCluster) {
                return array_map(fn (array $entry) => $this->sendAddCommand($redis, $entry[1], $entry[2]), $pipeline);
            }

            $redis->pipeline();

            foreach ($pipeline as [, $message, $score]) {
                $this->sendAddCommand($redis, $message, $score);
            }

            $results = $redis->exec();
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            if (!$redis instanceof \RedisCluster && $redis::ATOMIC !== $redis->getMode()) {
                $redis->discard();
            }

            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }

            throw new TransportException($error ?? $e->getMessage(), 0, $e);
        }

        if (!\is_array($results)) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }

            throw new TransportException($error ?? 'Could not add messages to the redis stream.');
        }

        return array_combine(array_keys($pipeline), $results);
    }

    private function sendAddCommand(\Redis|Relay|\RedisCluster $redis, string $message, ?string $score): mixed
    {
        if (null !== $score) {
            return $redis instanceof \RedisCluster ? $redis->rawCommand($this->queue, 'ZADD', $this->queue, 'NX', $score, $message) : $redis->rawCommand('ZADD', $this->queue, 'NX', $score, $message);
        }

        if ($this->maxEntries) {
            return $redis->xadd($this->stream, '*', ['message' => $message], $this->maxEntries, true);
        }

        return $redis->xadd($this->stream, '*', ['message' => $message]);
    }

    private function findRange(string $start, string $end, ?int $count, bool $reverse = false): array
    {
        $redis = $this->getRedis();

        try {
            if (null === $count) {
                $range = $redis->xRange($this->stream, $start, $end);
            } elseif ($reverse) {
                $range = $redis->xRevRange($this->stream, $start, $end, $count);
            } else {
                $range = $redis->xRange($this->stream, $start, $end, $count);
            }
        } catch (\RedisException|\RedisClusterException|\Relay\Exception $e) {
            $this->redis = null;

            throw new TransportException($e->getMessage(), 0, $e);
        }

        if (!$range) {
            if ($error = $redis->getLastError() ?: null) {
                $redis->clearLastError();
            }

            return [];
        }

        $messages = [];
        foreach ($range as $id => $data) {
            $messages[] = [
                'id' => $id,
                'data' => $data,
            ];
        }

        return $messages;
    }

    private function checkPendingResult(mixed $result, string $command): array
    {
        if (\is_array($result)) {
            return $result;
        }

        $redis = $this->getRedis();
        $error = $redis->getLastError();
        $redis->clearLastError();

        if ($this->recreateMissingGroup && str_starts_with($error ?? '', 'NOGROUP')) {
            // the next read creates the group again
            return [];
        }

        throw new TransportException($error ?: \sprintf('Could not run "%s" on the Redis stream.', $command));
    }
}
