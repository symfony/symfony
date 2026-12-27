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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Store\RedisStore;
use Symfony\Component\Lock\Store\StoreFactory;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
#[RequiresPhpExtension('redis')]
#[Group('integration')]
class RedisStoreTest extends AbstractRedisStoreTestCase
{
    use FreshKeyTestTrait;
    use SharedLockStoreTestTrait;

    public static function setUpBeforeClass(): void
    {
        try {
            (new \Redis())->connect(...explode(':', getenv('REDIS_HOST')));
        } catch (\Exception $e) {
            self::markTestSkipped($e->getMessage());
        }
    }

    protected function getRedisConnection(): \Redis
    {
        $redis = new \Redis();
        $redis->connect(...explode(':', getenv('REDIS_HOST')));

        return $redis;
    }

    public function testRefreshDoesNotReviveAnExpiredReader()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);
        $reader = new Key(uniqid(__METHOD__, true));
        $other = new Key((string) $reader);
        $store->saveRead($reader);
        $store->saveRead($other);
        $redis->zAdd((string) $reader, 0, $reader->getState(RedisStore::class));

        try {
            $this->expectException(LockConflictedException::class);
            $store->putOffExpiration($reader, 60);
        } finally {
            $this->assertTrue($store->exists($other));
            $store->delete($reader);
            $store->delete($other);
        }
    }

    public function testInvalidTtl()
    {
        $this->expectException(InvalidTtlException::class);
        new RedisStore($this->getRedisConnection(), -1);
    }

    public function testCloseResetsALazyConnection()
    {
        if (!class_exists(AbstractAdapter::class)) {
            $this->markTestSkipped('The Cache component is required.');
        }

        $store = StoreFactory::createStore('redis://'.getenv('REDIS_HOST'));
        $redis = (new \ReflectionProperty($store, 'redis'))->getValue($store);
        $key = new Key(__METHOD__);
        $store->save($key);
        $this->assertTrue($redis->isLazyObjectInitialized());

        $store->close();
        $this->assertFalse($redis->isLazyObjectInitialized());

        $this->assertTrue($store->exists($key));
        $store->delete($key);
    }

    public function testCloseKeepsAnEagerConnection()
    {
        $redis = $this->getRedisConnection();
        $store = new RedisStore($redis);

        $store->close();

        $this->assertTrue($redis->isConnected());
    }
}
