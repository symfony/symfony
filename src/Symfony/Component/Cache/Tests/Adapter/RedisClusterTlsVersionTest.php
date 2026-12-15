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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Tests\Fixtures\RedisClusterSpy;

#[RequiresPhpExtension('redis')]
class RedisClusterTlsVersionTest extends TestCase
{
    public function testOldExtensionCannotUseTlsForClusterNodes()
    {
        if (version_compare(phpversion('redis'), '5.3.2', '>=')) {
            $this->markTestSkipped('This test requires phpredis before 5.3.2.');
        }

        $options = ['class' => RedisClusterSpy::class, 'lazy' => false];
        $this->assertInstanceOf(RedisClusterSpy::class, RedisAdapter::createConnection('redis:?host[h1:7000]&redis_cluster=1', $options));

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('TLS connections to Redis Cluster require the "redis" extension v5.3.2 or higher.');

        RedisAdapter::createConnection('rediss:?host[h1:7000]&redis_cluster=1', $options);
    }
}
