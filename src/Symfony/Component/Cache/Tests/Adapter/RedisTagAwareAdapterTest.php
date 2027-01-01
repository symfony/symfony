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
use Symfony\Component\Cache\Marshaller\SigningMarshaller;
use Symfony\Component\Cache\Tests\Fixtures\StrictKeysRedis;
use Symfony\Component\Cache\Traits\RedisProxy;

#[Group('integration')]
class RedisTagAwareAdapterTest extends RedisAdapterTest
{
    use RedisTagAwarePruneTestTrait;
    use TagAwareTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skippedTests['testTagItemExpiry'] = 'Testing expiration slows down the test suite';
        $this->skippedTests['testPrune'] = 'Redis expires items by itself, prune() only garbage-collects tag Sets';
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

    public function testDeletedSignedItemIsNotInvalidatedByItsFormerTags()
    {
        $pool = new RedisTagAwareAdapter(self::$redis, str_replace('\\', '.', __CLASS__), 0, new SigningMarshaller(str_repeat('k', 32)));
        $pool->save($pool->getItem('signed_item')->set('foo')->tag('former_tag'));
        $pool->deleteItem('signed_item');

        $pool->save($pool->getItem('signed_item')->set('bar'));
        $pool->invalidateTags(['former_tag']);

        $this->assertSame('bar', $pool->getItem('signed_item')->get());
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
