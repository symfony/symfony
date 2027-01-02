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

use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Tests\Fixtures\StrictKeysRedis;
use Symfony\Component\Cache\Traits\RedisProxy;

#[Group('integration')]
class RedisTagAwareAdapterTest extends RedisAdapterTest
{
    use TagAwareTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skippedTests['testTagItemExpiry'] = 'Testing expiration slows down the test suite';
    }

    public function createCachePool(int $defaultLifetime = 0, ?string $testMethod = null): CacheItemPoolInterface
    {
        if ('testClearWithPrefix' === $testMethod && \defined('Redis::SCAN_PREFIX')) {
            self::$redis->setOption(\Redis::OPT_SCAN, \Redis::SCAN_PREFIX);
        }

        $this->assertInstanceOf(RedisProxy::class, self::$redis);
        $adapter = new RedisTagAwareAdapter(self::$redis, str_replace('\\', '.', __CLASS__), $defaultLifetime);

        return $adapter;
    }

    public function testInvalidateItemSavedDuringDeletion()
    {
        $pool = new class(self::$redis, str_replace('\\', '.', __CLASS__), $this->createCachePool()) extends RedisTagAwareAdapter {
            public function __construct($redis, string $namespace, private RedisTagAwareAdapter $pool)
            {
                parent::__construct($redis, $namespace);
            }

            protected function doDeleteTagRelations(array $tagData): bool
            {
                $this->pool->save($this->pool->getItem('product')->set('new')->tag('catalog'));

                return parent::doDeleteTagRelations($tagData);
            }
        };
        $pool->save($pool->getItem('product')->set('old')->tag(['catalog', 'sale']));
        $pool->save($pool->getItem('other')->set('old')->tag('catalog'));

        $this->assertTrue($pool->deleteItems(['product', 'other']));
        $this->assertFalse($pool->hasItem('other'));

        $this->assertTrue($pool->invalidateTags(['catalog']));
        $this->assertFalse($pool->hasItem('product'));
    }

    public function testInvalidateTagsOnlyAccessesDeclaredKeys()
    {
        $redis = RedisAdapter::createConnection('redis://'.getenv('REDIS_HOST'), ['class' => StrictKeysRedis::class]);
        $redis->setOption(\Redis::OPT_PREFIX, 'strict_');
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $pool->clear();

        $item = $pool->getItem('foo');
        $pool->save($item->set('bar')->tag('tag'));

        $this->assertTrue($pool->invalidateTags(['tag']));
        $this->assertFalse($pool->getItem('foo')->isHit());
    }
}
