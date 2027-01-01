<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Adapter;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Cache\CacheItemPoolInterface;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Marshaller\SigningMarshaller;

abstract class AbstractRedisAdapterTestCase extends AdapterTestCase
{
    protected array $skippedTests = [
        'testExpiration' => 'Testing expiration slows down the test suite',
        'testHasItemReturnsFalseWhenDeferredItemIsExpired' => 'Testing expiration slows down the test suite',
        'testDefaultLifeTime' => 'Testing expiration slows down the test suite',
    ];

    protected static \Redis|Relay|RelayCluster|\RedisArray|\RedisCluster|\Predis\ClientInterface $redis;

    public function createCachePool(int $defaultLifetime = 0, ?string $testMethod = null): CacheItemPoolInterface
    {
        return new RedisAdapter(self::$redis, str_replace('\\', '.', __CLASS__), $defaultLifetime);
    }

    public static function setUpBeforeClass(): void
    {
        if (!\extension_loaded('redis')) {
            self::markTestSkipped('Extension redis required.');
        }
        try {
            (new \Redis())->connect(...explode(':', getenv('REDIS_HOST')));
        } catch (\Exception $e) {
            self::markTestSkipped(getenv('REDIS_HOST').': '.$e->getMessage());
        }
    }

    #[RunInSeparateProcess]
    public function testClearWithPrefix()
    {
        $cache = $this->createCachePool(0, __FUNCTION__);

        $cache->save($cache->getItem('foo')->set('bar'));
        $this->assertTrue($cache->hasItem('foo'));

        $cache->clear();
        $this->assertFalse($cache->hasItem('foo'));
    }

    public function testSignedValuesAreRead()
    {
        $cache = new RedisAdapter(self::$redis, str_replace('\\', '.', __CLASS__), 0, new SigningMarshaller(str_repeat('k', 32)));
        $cache->save($cache->getItem('foo')->set('bar'));

        $this->assertSame('bar', $cache->getItem('foo')->get());
    }

    public function testDeleteItemsWhenKeyHoldsAnotherType()
    {
        $cache = $this->createCachePool();

        if (!$cache instanceof RedisAdapter && !$cache instanceof RedisTagAwareAdapter) {
            $this->markTestSkipped('The Redis key of the item is not known.');
        }

        $cache->save($cache->getItem('foo')->set('foo'));
        self::$redis->sAdd((new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'bar'), 'bar');

        $cache->deleteItems(['foo', 'bar']);

        $this->assertFalse($cache->hasItem('foo'));
        $this->assertFalse($cache->hasItem('bar'));
    }
}
