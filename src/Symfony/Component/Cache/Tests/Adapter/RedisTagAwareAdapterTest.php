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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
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

    public function testInvalidateTagsWithSerializer()
    {
        $redis = $this->createHookedRedis();
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $keys = $this->saveTaggedItems($pool, 'serializer', 3);

        $this->assertTrue($pool->invalidateTags(['serializer']));
        $this->assertSame([], $this->getHits($pool, $keys));
    }

    public function testScriptsDeleteItemsInBatches()
    {
        $redis = $this->createHookedRedis();
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $keys = $this->saveTaggedItems($pool, 'batches', 2001);

        $observer = $this->createCachePool();
        $counts = [];
        $redis->afterExec = function ($replies) use ($observer, $keys, &$counts) {
            $counts[] = \count($this->getHits($observer, $keys));

            return $replies;
        };

        $this->assertTrue($pool->invalidateTags(['batches']));
        $this->assertSame([2001, 1001, 1, 0], $counts);
    }

    public function testSmallTagsAreInvalidatedWithOnePipeline()
    {
        $redis = $this->createHookedRedis();
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $keys = [...$this->saveTaggedItems($pool, 'small1', 100), ...$this->saveTaggedItems($pool, 'small2', 100)];

        $count = 0;
        $redis->afterExec = static function ($replies) use (&$count) {
            ++$count;

            return $replies;
        };

        $this->assertTrue($pool->invalidateTags(['small1', 'small2']));
        $this->assertSame(1, $count);
        $this->assertSame([], $this->getHits($pool, $keys));
    }

    #[DataProvider('provideInterruptions')]
    public function testInterruptedInvalidationsAreFinishedLater(string $method, \Closure $afterExec)
    {
        $redis = $this->createHookedRedis();
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $pool->setLogger(new NullLogger());
        $keys = $this->saveTaggedItems($pool, 'interrupted', 101);

        $redis->afterExec = $afterExec;
        $this->assertFalse($pool->invalidateTags(['interrupted']));
        $this->assertSame($keys, $this->getHits($this->createCachePool(), $keys));

        $redis->afterExec = null;
        $this->assertTrue('prune' === $method ? $pool->prune() : $pool->invalidateTags(['interrupted']));
        $this->assertSame([], $this->getHits($pool, $keys));
    }

    public static function provideInterruptions(): iterable
    {
        foreach (['invalidateTags', 'prune'] as $method) {
            yield $method.' after an exception' => [$method, static fn () => throw new \RedisException('Connection lost')];
            yield $method.' after a failed pipeline' => [$method, static fn () => false];
            yield $method.' after an unexpected reply' => [$method, static fn () => [null]];
        }
    }

    private function createHookedRedis(): \Redis
    {
        $redis = new class extends \Redis {
            public ?\Closure $afterExec = null;

            public function exec(): \Redis|array|false
            {
                $replies = parent::exec();

                return $this->afterExec ? ($this->afterExec)($replies) : $replies;
            }
        };
        $redis->connect(...explode(':', getenv('REDIS_HOST')));

        return $redis;
    }
}
