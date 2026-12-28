<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests\Store;

use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\RedisStore;
use Symfony\Component\Lock\Test\AbstractStoreTestCase;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
abstract class AbstractRedisStoreTestCase extends AbstractStoreTestCase
{
    use ExpiringStoreTestTrait;

    protected function getClockDelay(): int
    {
        return 250000;
    }

    abstract protected function getRedisConnection(): \Redis|Relay|RelayCluster|\RedisArray|\RedisCluster|\Predis\ClientInterface;

    public function getStore(): PersistingStoreInterface
    {
        return new RedisStore($this->getRedisConnection());
    }

    public function testStoreWorksWhenTheScriptCommandIsNotAvailable()
    {
        $redis = $this->getRedisConnection();

        if ($redis instanceof \RedisCluster || $redis instanceof RelayCluster) {
            $this->markTestSkipped('ACL users are defined on each node of a cluster.');
        }

        $execute = static function (object $redis, string ...$command): void {
            $redis = $redis instanceof \RedisArray ? $redis->_instance($redis->_hosts()[0]) : $redis;
            $redis instanceof \Predis\ClientInterface ? $redis->executeRaw($command) : $redis->rawCommand(...$command);
        };
        $user = uniqid('symfony_no_script_');
        $execute($redis, 'ACL', 'SETUSER', $user, 'on', '>secret', '~*', '+@all', '-script');

        try {
            $execute($redis, 'SCRIPT', 'FLUSH');
            $execute($redis, 'AUTH', $user, 'secret');
            $store = new RedisStore($redis);
            $key = new Key(uniqid(__METHOD__, true));

            $store->save($key);
            $this->assertTrue($store->exists($key));

            $store->delete($key);
            $this->assertFalse($store->exists($key));
        } finally {
            $execute($this->getRedisConnection(), 'ACL', 'DELUSER', $user);
        }
    }

    public function testBackwardCompatibility()
    {
        $key1 = new Key(static::class.__METHOD__);
        $key2 = new Key(static::class.__METHOD__);

        $oldStore = new Symfony51Store($this->getRedisConnection());
        $newStore = $this->getStore();

        $oldStore->save($key1);
        $this->assertTrue($oldStore->exists($key1));

        $this->expectException(LockConflictedException::class);
        try {
            $newStore->save($key2);
        } finally {
            $this->getRedisConnection()->del((string) $key1);
        }
    }

    public function testSaveReportsErrorReplies()
    {
        $resource = uniqid(__METHOD__, true);
        $redis = $this->getRedisConnection();
        $redis->hset($resource, 'field', 'value');

        try {
            $this->expectException(LockStorageException::class);
            $this->expectExceptionMessage('WRONGTYPE');
            $this->getStore()->save(new Key($resource));
        } finally {
            $redis->del($resource);
        }
    }

    public function testExistsReportsErrorReplies()
    {
        $resource = uniqid(__METHOD__, true);
        $redis = $this->getRedisConnection();
        $redis->hset($resource, 'field', 'value');
        $key = new Key($resource);
        $key->setState(RedisStore::class, 'token');

        try {
            $this->expectException(LockStorageException::class);
            $this->expectExceptionMessage('WRONGTYPE');
            $this->getStore()->exists($key);
        } finally {
            $redis->del($resource);
        }
    }

    public function testWriteMemberIsNotOwnedByTheKeyThatNamesIt()
    {
        $store = $this->getStore();

        $resource = uniqid(__METHOD__, true);
        $key1 = new Key($resource);
        $store->save($key1);

        $key2 = new Key($resource);
        $key2->setState(RedisStore::class, '__write__');

        $this->assertFalse($store->exists($key2));
    }

    public function testWriteMemberDoesNotGrantASecondWriteLock()
    {
        $store = $this->getStore();

        $resource = uniqid(__METHOD__, true);
        $key1 = new Key($resource);
        $store->save($key1);

        $key2 = new Key($resource);
        $key2->setState(RedisStore::class, '__write__');

        $this->expectException(LockConflictedException::class);
        $store->save($key2);
    }

    public function testWriteMemberCannotBeDeletedByAnotherKey()
    {
        $store = $this->getStore();

        $resource = uniqid(__METHOD__, true);
        $key1 = new Key($resource);
        $store->save($key1);

        $key2 = new Key($resource);
        $key2->setState(RedisStore::class, '__write__');
        $store->delete($key2);

        $this->assertTrue($store->exists($key1));

        $this->expectException(LockConflictedException::class);
        $store->saveRead(new Key($resource));
    }
}

class Symfony51Store
{
    private \Redis|Relay|RelayCluster|\RedisCluster|\RedisArray|\Predis\ClientInterface $redis;

    public function __construct($redis)
    {
        $this->redis = $redis;
    }

    public function save(Key $key)
    {
        $script = '
            if redis.call("GET", KEYS[1]) == ARGV[1] then
                return redis.call("PEXPIRE", KEYS[1], ARGV[2])
            elseif redis.call("SET", KEYS[1], ARGV[1], "NX", "PX", ARGV[2]) then
                return 1
            else
                return 0
            end
        ';
        if (!$this->evaluate($script, (string) $key, [$this->getUniqueToken($key), (int) ceil(5 * 1000)])) {
            throw new LockConflictedException();
        }
    }

    public function exists(Key $key)
    {
        return $this->redis->get((string) $key) === $this->getUniqueToken($key);
    }

    private function evaluate(string $script, string $resource, array $args)
    {
        if ($this->redis instanceof \Redis || $this->redis instanceof Relay || $this->redis instanceof RelayCluster || $this->redis instanceof \RedisCluster) {
            return $this->redis->eval($script, array_merge([$resource], $args), 1);
        }

        if ($this->redis instanceof \RedisArray) {
            return $this->redis->_instance($this->redis->_target($resource))->eval($script, array_merge([$resource], $args), 1);
        }

        if ($this->redis instanceof \Predis\ClientInterface) {
            return $this->redis->eval(...array_merge([$script, 1, $resource], $args));
        }

        throw new InvalidArgumentException(\sprintf('"%s()" expects being initialized with a Redis, Relay, RedisArray, RedisCluster or Predis\ClientInterface, "%s" given.', __METHOD__, get_debug_type($this->redis)));
    }

    private function getUniqueToken(Key $key): string
    {
        if (!$key->hasState(__CLASS__)) {
            $token = base64_encode(random_bytes(32));
            $key->setState(__CLASS__, $token);
        }

        return $key->getState(__CLASS__);
    }
}
