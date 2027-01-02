<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Adapter;

use Predis\Connection\Aggregate\ClusterInterface;
use Predis\Connection\Aggregate\PredisCluster;
use Predis\Connection\Aggregate\ReplicationInterface;
use Predis\Connection\Cluster\PredisCluster as Predis2PredisCluster;
use Predis\Connection\Replication\ReplicationInterface as Predis2ReplicationInterface;
use Predis\Response\ErrorInterface;
use Predis\Response\Status;
use Relay\Relay;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Exception\LogicException;
use Symfony\Component\Cache\Marshaller\DeflateMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\Cache\Marshaller\TagAwareMarshaller;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\Traits\RedisTrait;

/**
 * Stores tag id <> cache id relationship as a Redis Set.
 *
 * Set (tag relation info) is stored without expiry (non-volatile), while cache always gets an expiry (volatile) even
 * if not set by caller. Thus if you configure redis with the right eviction policy you can be safe this tag <> cache
 * relationship survives eviction (cache cleanup when Redis runs out of memory).
 *
 * Redis server 2.8+ with any `volatile-*` eviction policy, OR `noeviction` if you're sure memory will NEVER fill up
 *
 * Design limitations:
 *  - Max 4 billion cache keys per cache tag as limited by Redis Set datatype.
 *    E.g. If you use a "all" items tag for expiry instead of clear(), that limits you to 4 billion cache items also.
 *  - Tag Sets keep references to expired or evicted items until prune() garbage-collects them.
 *
 * @see https://redis.io/topics/lru-cache#eviction-policies Documentation for Redis eviction policies.
 * @see https://redis.io/topics/data-types#sets Documentation for Redis Set datatype.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 * @author André Rømcke <andre.romcke+symfony@gmail.com>
 */
class RedisTagAwareAdapter extends AbstractTagAwareAdapter implements PruneableInterface
{
    use RedisTrait;

    /**
     * On cache items without a lifetime set, we set it to 100 days. This is to make sure cache items are
     * preferred to be evicted over tag Sets, if eviction policy is configured according to requirements.
     */
    private const DEFAULT_CACHE_TTL = 8640000;

    private const PENDING_SUFFIX = "}\1pending";

    /**
     * detected eviction policy used on Redis server.
     */
    private string $redisEvictionPolicy;

    public function __construct(
        \Redis|Relay|\Relay\Cluster|\RedisArray|\RedisCluster|\Predis\ClientInterface $redis,
        private string $namespace = '',
        int $defaultLifetime = 0,
        ?MarshallerInterface $marshaller = null,
    ) {
        if ($redis instanceof \Predis\ClientInterface && $redis->getConnection() instanceof ClusterInterface && !$redis->getConnection() instanceof PredisCluster) {
            throw new InvalidArgumentException(\sprintf('Unsupported Predis cluster connection: only "%s" is, "%s" given.', PredisCluster::class, get_debug_type($redis->getConnection())));
        }

        $isRelay = $redis instanceof Relay || $redis instanceof \Relay\Cluster;
        if ($isRelay || \defined('Redis::OPT_COMPRESSION') && \in_array($redis::class, [\Redis::class, \RedisArray::class, \RedisCluster::class], true)) {
            $compression = $redis->getOption($isRelay ? Relay::OPT_COMPRESSION : \Redis::OPT_COMPRESSION);

            foreach (\is_array($compression) ? $compression : [$compression] as $c) {
                if ($isRelay ? Relay::COMPRESSION_NONE : \Redis::COMPRESSION_NONE !== $c) {
                    throw new InvalidArgumentException(\sprintf('redis compression must be disabled when using "%s", use "%s" instead.', static::class, DeflateMarshaller::class));
                }
            }
        }

        $this->init($redis, $namespace, $defaultLifetime, new TagAwareMarshaller($marshaller));
    }

    /**
     * Removes references to expired or evicted items from all the tag Sets of the pool,
     * deletes the Sets that reference no existing item anymore, and finishes interrupted invalidations.
     */
    public function prune(): bool
    {
        $prefix = '';
        $prefixLen = 0;
        if ($this->redis instanceof \Predis\ClientInterface) {
            $prefix = $this->redis->getOptions()->prefix ? $this->redis->getOptions()->prefix->getPrefix() : '';
            $prefixLen = \strlen($prefix);
        }

        $ok = true;
        $rootNamespace = '' === $this->namespace ? '' : $this->namespace.static::NS_SEPARATOR;

        if ($this->redis instanceof \Relay\Cluster) {
            $prefix = Relay::SCAN_PREFIX & $this->redis->getOption(Relay::OPT_SCAN) ? '' : $this->redis->getOption(Relay::OPT_PREFIX);
            $prefixLen = \strlen($this->redis->getOption(Relay::OPT_PREFIX) ?? '');
            $pattern = $prefix.'*'.$rootNamespace.'*'.static::TAGS_PREFIX.'*';

            foreach ($this->redis->_masters() as $ipAndPort) {
                $cursor = null;
                do {
                    $keys = $this->redis->scan($cursor, $ipAndPort, $pattern, 1000);
                    if (isset($keys[1]) && \is_array($keys[1])) {
                        $cursor = $keys[0];
                        $keys = $keys[1];
                    }
                    foreach ($keys ?: [] as $key) {
                        if ($prefixLen) {
                            $key = substr($key, $prefixLen);
                        }
                        $ok = $this->pruneTagSet($key) && $ok;
                    }
                } while ($cursor);
            }

            return $ok;
        }

        $hosts = $this->getHosts();
        $host = reset($hosts);
        if ($host instanceof \Predis\Client) {
            $connection = $host->getConnection();

            if ($connection instanceof ReplicationInterface) {
                $hosts = [$host->getClientFor('master')];
            } elseif ($connection instanceof Predis2ReplicationInterface) {
                $connection->switchToMaster();
                $hosts = [$host];
            }
        }

        foreach ($hosts as $host) {
            if ($host instanceof Relay) {
                $prefix = Relay::SCAN_PREFIX & $host->getOption(Relay::OPT_SCAN) ? '' : $host->getOption(Relay::OPT_PREFIX);
                $prefixLen = \strlen($host->getOption(Relay::OPT_PREFIX) ?? '');
            } elseif (!$host instanceof \Predis\ClientInterface) {
                $prefix = \defined('Redis::SCAN_PREFIX') && (\Redis::SCAN_PREFIX & $host->getOption(\Redis::OPT_SCAN)) ? '' : $host->getOption(\Redis::OPT_PREFIX);
                $prefixLen = \strlen($host->getOption(\Redis::OPT_PREFIX) ?? '');
            }
            $pattern = $prefix.'*'.$rootNamespace.'*'.static::TAGS_PREFIX.'*';

            $cursor = null;
            do {
                $keys = $host instanceof \Predis\ClientInterface ? $host->scan($cursor ?? 0, ['MATCH' => $pattern, 'COUNT' => 1000]) : $host->scan($cursor, $pattern, 1000);
                if (isset($keys[1]) && \is_array($keys[1])) {
                    $cursor = $keys[0];
                    $keys = $keys[1];
                }
                foreach ($keys ?: [] as $key) {
                    if ($prefixLen) {
                        $key = substr($key, $prefixLen);
                    }
                    $ok = $this->pruneTagSet($key) && $ok;
                }
            } while ($cursor);
        }

        return $ok;
    }

    protected function doSave(array $values, int $lifetime, array $addTagData = [], array $delTagData = []): array
    {
        $eviction = $this->getRedisEvictionPolicy();
        if ('noeviction' !== $eviction && !str_starts_with($eviction, 'volatile-')) {
            throw new LogicException(\sprintf('Redis maxmemory-policy setting "%s" is *not* supported by RedisTagAwareAdapter, use "noeviction" or "volatile-*" eviction policies.', $eviction));
        }

        // serialize values
        if (!$serialized = $this->marshaller->marshall($values, $failed)) {
            return $failed;
        }

        // While pipeline isn't supported on RedisCluster, other setups will at least benefit from doing this in one op
        $results = $this->pipeline(static function () use ($serialized, $lifetime, $addTagData, $delTagData, $failed) {
            // Store cache items, force a ttl if none is set, as there is no MSETEX we need to set each one
            foreach ($serialized as $id => $value) {
                yield 'setEx' => [
                    $id,
                    0 >= $lifetime ? self::DEFAULT_CACHE_TTL : $lifetime,
                    $value,
                ];
            }

            // Add and Remove Tags
            foreach ($addTagData as $tagId => $ids) {
                if (!$failed || $ids = array_diff($ids, $failed)) {
                    yield 'sAdd' => array_merge([$tagId], $ids);
                }
            }

            foreach ($delTagData as $tagId => $ids) {
                if (!$failed || $ids = array_diff($ids, $failed)) {
                    yield 'sRem' => array_merge([$tagId], $ids);
                }
            }
        });

        foreach ($results as $id => $result) {
            // Skip results of SADD/SREM operations, they'll be 1 or 0 depending on if set value already existed or not
            if (is_numeric($result)) {
                continue;
            }
            // setEx results
            if (true !== $result && (!$result instanceof Status || Status::get('OK') !== $result)) {
                $failed[] = $id;
            }
        }

        return $failed;
    }

    protected function doDeleteYieldTags(array $ids): iterable
    {
        $lua = <<<'EOLUA'
                        local v = redis.call('GET', KEYS[1])
                        local e = redis.pcall('UNLINK', KEYS[1])

                        if type(e) ~= 'number' then
                            redis.call('DEL', KEYS[1])
                        end

                        if not v or v:len() <= 13 or v:byte(1) ~= 0x9D or v:byte(6) ~= 0 or v:byte(10) ~= 0x5F then
                            return ''
                        end

                        return v:sub(14, 13 + v:byte(13) + v:byte(12) * 256 + v:byte(11) * 65536)
            EOLUA;

        $results = $this->pipeline(function () use ($ids, $lua) {
            foreach ($ids as $id) {
                yield 'eval' => $this->redis instanceof \Predis\ClientInterface ? [$lua, 1, $id] : [$lua, [$id], 1];
            }
        });

        $failed = false;
        foreach ($results as $id => $result) {
            if (false === $result || $result instanceof \RedisException || $result instanceof \Relay\Exception || $result instanceof ErrorInterface) {
                $failed = true;

                continue;
            }

            try {
                yield $id => !\is_string($result) || '' === $result ? [] : $this->marshaller->unmarshall($result, $id);
            } catch (\Exception) {
                yield $id => [];
            }
        }

        if ($failed) {
            // Make deleteItems() retry deleting the items one by one
            throw new CacheException('Failed to delete some keys.');
        }
    }

    protected function doDeleteTagRelations(array $tagData): bool
    {
        $results = $this->pipeline(static function () use ($tagData) {
            foreach ($tagData as $tagId => $idList) {
                array_unshift($idList, $tagId);
                yield 'sRem' => $idList;
            }
        });
        foreach ($results as $result) {
            // no-op
        }

        return true;
    }

    protected function doInvalidate(array $tagIds): bool
    {
        // The tag Sets are renamed first, so that the items saved from now on are linked to new Sets.
        // The items of the renamed Sets are then deleted in batches, because a long script blocks all the clients of the server.
        // Another Set lists the renamed ones until they are empty, so that interrupted invalidations can be finished later.

        $lua = <<<'EOLUA'
                        if 1 == redis.call('EXISTS', KEYS[1]) then
                            redis.call('RENAME', KEYS[1], KEYS[3])
                            redis.call('SADD', KEYS[2], ARGV[3])
                        end

                        if 100 < redis.call('SCARD', KEYS[3]) then
                            return {{}, redis.call('SMEMBERS', KEYS[2])}
                        end
            EOLUA;

        $sets = [];
        foreach ($tagIds as $id) {
            $sets[$id] = [bin2hex(random_bytes(8))];
        }

        $success = true;
        $results = $this->deleteTaggedItems($sets, $lua);
        foreach ($sets as $id => [$set]) {
            $success = $this->finishInvalidation($id, $results[$id] ?? null, $set) && $success;
        }

        return $success;
    }

    private function getRedisEvictionPolicy(): string
    {
        if (isset($this->redisEvictionPolicy)) {
            return $this->redisEvictionPolicy;
        }

        $hosts = $this->getHosts();
        $host = reset($hosts);
        if ($host instanceof \Predis\Client) {
            $connection = $host->getConnection();

            // Predis supports info command only on the master in replication environments
            if ($connection instanceof ReplicationInterface) {
                $hosts = [$host->getClientFor('master')];
            } elseif ($connection instanceof Predis2ReplicationInterface) {
                $connection->switchToMaster();
                $hosts = [$host];
            }
        }

        foreach ($hosts as $host) {
            $info = $host->info('Memory');
            $info = \is_array($info) ? ($info['Memory'] ?? $info) : [];

            if (isset($info['maxmemory_policy'])) {
                return $this->redisEvictionPolicy = $info['maxmemory_policy'];
            }

            // ElastiCache Serverless doesn't report its maxmemory-policy, which is always volatile-lru
            $info = $host->info();
            if (!\is_array($info)) {
                continue;
            }

            $server = $info['Server'] ?? $info;
            $replication = $info['Replication'] ?? $info;
            if ('cluster' === ($server['redis_mode'] ?? null) && '0' === (string) ($server['run_id'] ?? '')
                && ('Amazon ElastiCache' === ($server['os'] ?? null) || preg_match('~^ip=[a-z0-9.-]+\.serverless\.[a-z0-9-]+\.cache\.amazonaws\.com(?:\.cn)?(?:,|$)~iD', $replication['slave0'] ?? ''))
            ) {
                return $this->redisEvictionPolicy = 'volatile-lru';
            }
        }

        return $this->redisEvictionPolicy = '';
    }

    private function pruneTagSet(string $setId): bool
    {
        $rootNamespace = '' === $this->namespace ? '' : $this->namespace.static::NS_SEPARATOR;

        if (str_starts_with($setId, '{')) {
            $prefix = '{'.$this->getRedisPrefix();
            if (!str_starts_with($setId, $prefix.$rootNamespace) || !str_ends_with($setId, self::PENDING_SUFFIX)) {
                return true;
            }

            $id = substr($setId, \strlen($prefix), -\strlen(self::PENDING_SUFFIX));

            return $this->finishInvalidation($id, $this->deleteTaggedItems([$id => ['']])[$id] ?? null);
        }

        if (!str_starts_with($setId, $rootNamespace)) {
            return true;
        }

        // Skipping keys that are not Sets tells apart unrelated keys that happen to match the scanned pattern
        // The script returns 0 for them, not false, because pipeline() turns false into the last error of the connection, even an old one

        $lua = <<<'EOLUA'
                        if 'set' ~= redis.call('TYPE', KEYS[1]).ok then
                            return 0
                        end

                        return redis.call('SSCAN', KEYS[1], ARGV[1], 'COUNT', 1000)
            EOLUA;

        $cursor = '0';
        do {
            $results = $this->pipeline(function () use ($lua, $setId, $cursor) {
                yield 'eval' => $this->redis instanceof \Predis\ClientInterface ? [$lua, 1, $setId, $cursor] : [$lua, [$setId, $cursor], 1];
            });

            $ids = null;
            foreach ($results as $result) {
                if ($result instanceof \RedisException || $result instanceof \Relay\Exception || $result instanceof ErrorInterface) {
                    CacheItem::log($this->logger, 'Failed to prune tag set "{key}": '.$result->getMessage(), ['key' => $setId, 'exception' => $result]);

                    return false;
                }
                if (\is_array($result)) {
                    [$cursor, $ids] = $result;
                }
            }

            if (null === $ids) {
                return true;
            }

            $dead = [];
            if ($ids) {
                foreach ($this->pipeline(static function () use ($ids) {
                    foreach ($ids as $id) {
                        yield 'exists' => [$id];
                    }
                }) as $id => $exists) {
                    if (!$exists) {
                        $dead[] = $id;
                    }
                }
            }

            if ($dead) {
                foreach ($this->pipeline(static function () use ($setId, $dead) {
                    yield 'sRem' => array_merge([$setId], $dead);
                }) as $result) {
                }

                // Items saved while pruning might have been removed from the Set right after their reference
                // was added to it; checking them again and restoring their reference makes no save be lost
                $revived = [];
                foreach ($this->pipeline(static function () use ($dead) {
                    foreach ($dead as $id) {
                        yield 'exists' => [$id];
                    }
                }) as $id => $exists) {
                    if ($exists) {
                        $revived[] = $id;
                    }
                }

                if ($revived) {
                    foreach ($this->pipeline(static function () use ($setId, $revived) {
                        yield 'sAdd' => array_merge([$setId], $revived);
                    }) as $result) {
                    }
                }
            }
        } while ('0' !== $cursor);

        return true;
    }

    /**
     * Deletes the items of all the renamed Sets of a tag, starting with the given one.
     */
    private function finishInvalidation(string $id, mixed $result, string $set = ''): bool
    {
        $sets = null;
        while (\is_array($result)) {
            [$ids, $pending] = $result;
            // Sets that are renamed from now on belong to other invalidations
            $sets = array_intersect($sets ?? $pending, $pending);

            if (!$sets) {
                return true;
            }
            if (!\in_array($set, $sets, true)) {
                $set = reset($sets);
            }

            $keys = $ids;
            if ($ids && $this->hasSerializer()) {
                foreach ($ids as $i => $v) {
                    $keys[$i] = $this->redis->_unserialize($v);
                }
            }

            $result = $this->doDelete($keys) ? $this->deleteTaggedItems([$id => [$set, ...$ids]])[$id] ?? null : null;
        }

        $e = $result instanceof \Exception || $result instanceof ErrorInterface ? $result : null;
        CacheItem::log($this->logger, 'Failed to invalidate key "{key}"'.($e ? ': '.$e->getMessage() : '.'), ['key' => substr($id, \strlen($this->namespace)), 'exception' => $e]);

        return false;
    }

    /**
     * Deletes a batch of items for each tag.
     *
     * The replies contain the ids that the client must delete, and the names of the renamed Sets that are not empty yet.
     *
     * @param array<string, list<string>> $sets The name of a renamed Set for each tag, followed by the ids that the client deleted
     */
    private function deleteTaggedItems(array $sets, string $lua = ''): array
    {
        $lua = "redis.replicate_commands()\n\n".$lua."\n\n".<<<'EOLUA'
                        if 3 < #ARGV then
                            redis.call('SREM', KEYS[3], unpack(ARGV, 4))
                        end

                        local ids = {}
                        if '1' == ARGV[2] then
                            for _, id in ipairs(redis.call('SPOP', KEYS[3], 1000)) do
                                if not pcall(redis.call, 'DEL', ARGV[1]..id) then
                                    table.insert(ids, id)
                                end
                            end
                            if 0 < #ids then
                                redis.call('SADD', KEYS[3], unpack(ids))
                            end
                        else
                            ids = redis.call('SRANDMEMBER', KEYS[3], 1000)
                        end

                        if 0 == redis.call('EXISTS', KEYS[3]) then
                            redis.call('SREM', KEYS[2], ARGV[3])
                        end

                        return {ids, redis.call('SMEMBERS', KEYS[2])}
            EOLUA;

        // The script can't delete the items that are on other nodes, and doesn't know their keys when phpredis serializes the ids.
        // With Relay, the client deletes the linked items itself. When the script
        // deletes them, Relay can keep serving them from memory for a short time.
        $connection = $this->redis instanceof \Predis\ClientInterface ? $this->redis->getConnection() : $this->redis;
        $isLocal = !$connection instanceof Relay && !$connection instanceof \Relay\Cluster && !$connection instanceof \RedisArray && !$connection instanceof PredisCluster && !$connection instanceof Predis2PredisCluster && !$this->hasSerializer();
        $prefix = $this->getRedisPrefix();

        return iterator_to_array($this->pipeline(function () use ($sets, $lua, $prefix, $isLocal) {
            foreach ($sets as $id => $args) {
                // All keys are declared so that servers enforcing KEYS (e.g. Dragonfly) accept the script; same hash slot as $id
                $hashTag = '{'.$prefix.$id;
                $args = [$id, $hashTag.self::PENDING_SUFFIX, $hashTag.'}'.$args[0], $prefix, $isLocal ? '1' : '0', ...$args];
                yield 'eval' => $this->redis instanceof \Predis\ClientInterface ? [$lua, 3, ...$args] : [$lua, $args, 3];
            }
        }));
    }

    private function getRedisPrefix(): string
    {
        if ($this->redis instanceof \Predis\ClientInterface) {
            return $this->redis->getOptions()->prefix ? $this->redis->getOptions()->prefix->getPrefix() : '';
        }

        $prefix = $this->redis->getOption($this->redis instanceof Relay || $this->redis instanceof \Relay\Cluster ? Relay::OPT_PREFIX : \Redis::OPT_PREFIX);

        return (\is_array($prefix) ? current($prefix) : $prefix) ?? '';
    }

    private function hasSerializer(): bool
    {
        return !$this->redis instanceof \Predis\ClientInterface && array_filter((array) $this->redis->getOption($this->redis instanceof Relay || $this->redis instanceof \Relay\Cluster ? Relay::OPT_SERIALIZER : \Redis::OPT_SERIALIZER));
    }
}
