<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Semaphore\Tests\Store;

use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\Semaphore\Exception\SemaphoreAcquiringException;
use Symfony\Component\Semaphore\Key;
use Symfony\Component\Semaphore\PersistingStoreInterface;
use Symfony\Component\Semaphore\Store\RedisStore;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
abstract class AbstractRedisStoreTestCase extends AbstractStoreTestCase
{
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
            $key = new Key(uniqid(__METHOD__, true), 1);

            $store->save($key, 10);
            $this->assertTrue($store->exists($key));

            $store->delete($key);
            $this->assertFalse($store->exists($key));
        } finally {
            $execute($this->getRedisConnection(), 'ACL', 'DELUSER', $user);
        }
    }

    public function testSaveTwicePutsOffExpiration()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);
        $key = new Key(uniqid(__METHOD__, true), 1);

        $store->save($key, 10);
        $store->save($key, 100);

        $this->assertGreaterThan(microtime(true) + 90, (float) $redis->zScore(\sprintf('{%s}:time', $key), $key->getState(RedisStore::class)));
        $this->assertGreaterThan(100, $redis->ttl(\sprintf('{%s}:weight', $key)));

        $store->delete($key);
    }

    public function testWeightsExpireAfterARefusedAcquisition()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);
        $resource = uniqid(__METHOD__, true);
        $key = new Key($resource, 1);

        $store->save($key, 10);

        try {
            $store->save(new Key($resource, 1), 10);
            $this->fail('The store shouldn\'t save the second key');
        } catch (SemaphoreAcquiringException) {
        }

        $this->assertGreaterThan(10, $redis->ttl(\sprintf('{%s}:weight', $resource)));

        $store->delete($key);
    }

    public function testExpirationIsNotTruncatedToTheSecond()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);
        $key = new Key(uniqid(__METHOD__, true), 1);

        // floats are sent to Redis with 14 significant digits
        $before = microtime(true) - 0.001;
        $store->save($key, 10);
        $this->assertGreaterThanOrEqual($before + 10, (float) $redis->zScore(\sprintf('{%s}:time', $key), $key->getState(RedisStore::class)));

        $before = microtime(true) - 0.001;
        $store->putOffExpiration($key, 20);
        $this->assertGreaterThanOrEqual($before + 20, (float) $redis->zScore(\sprintf('{%s}:time', $key), $key->getState(RedisStore::class)));

        $store->delete($key);
    }

    public function testExpiredPermitDoesNotExistBeforeCleanup()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);
        $key = new Key(uniqid(__METHOD__, true), 1);

        $store->save($key, 30);
        $this->assertTrue($store->exists($key));

        $store->putOffExpiration($key, 0.01);
        usleep(20000);
        $this->assertFalse($store->exists($key));

        $store->delete($key);
    }
}
