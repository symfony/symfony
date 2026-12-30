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
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;

#[Group('integration')]
class PredisTagAwareAdapterTest extends PredisAdapterTest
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
        $this->assertInstanceOf(\Predis\Client::class, self::$redis);
        $adapter = new RedisTagAwareAdapter(self::$redis, str_replace('\\', '.', __CLASS__), $defaultLifetime);

        return $adapter;
    }

    public function testInvalidateTagsWithSeveralNodes()
    {
        [$host, $port] = explode(':', getenv('REDIS_HOST')) + [1 => 6379];
        if (!\in_array($host, ['localhost', '127.0.0.1'], true)) {
            $this->markTestSkipped('A local Redis server is required.');
        }

        $redis = new \Predis\Client(['tcp://localhost:'.$port.'?database=1', 'tcp://127.0.0.1:'.$port.'?database=2'], ['cluster' => 'predis']);
        $pool = new RedisTagAwareAdapter($redis, str_replace('\\', '.', __CLASS__));
        $keys = $this->saveTaggedItems($pool, 'nodes', 20);

        $this->assertTrue($pool->invalidateTags(['nodes']));
        $this->assertSame([], $this->getHits($pool, $keys));
    }
}
