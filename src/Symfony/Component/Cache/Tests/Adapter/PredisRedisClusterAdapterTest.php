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
use Symfony\Component\Cache\Adapter\RedisAdapter;

#[Group('integration')]
class PredisRedisClusterAdapterTest extends AbstractRedisAdapterTestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!$hosts = getenv('REDIS_CLUSTER_HOSTS')) {
            self::markTestSkipped('REDIS_CLUSTER_HOSTS env var is not defined.');
        }

        self::$redis = RedisAdapter::createConnection('redis:?host['.str_replace(' ', ']&host[', $hosts).']', ['class' => \Predis\Client::class, 'redis_cluster' => true, 'prefix' => 'prefix_']);
    }

    public function testBulkReadsFollowRedirections()
    {
        $host = explode(' ', getenv('REDIS_CLUSTER_HOSTS'))[0];
        $createCache = static fn () => new RedisAdapter(RedisAdapter::createConnection('redis:?host['.$host.']', ['class' => \Predis\Client::class, 'redis_cluster' => true, 'prefix' => 'prefix_']), 'redirections');
        $values = [];
        for ($i = 0; $i < 32; ++$i) {
            $values['key_'.$i] = "value\0\xFF\r\n".$i;
        }

        $cache = $createCache();
        foreach ($values as $key => $value) {
            $cache->saveDeferred($cache->getItem($key)->set($value)->expiresAfter(60));
        }
        $this->assertTrue($cache->commit());

        foreach ($createCache()->getItems(array_keys($values)) as $key => $item) {
            $this->assertSame($values[$key], $item->get());
        }
        $this->assertTrue($cache->clear());
    }
}
