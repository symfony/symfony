<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Contracts\Tests\Cache;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheTrait;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
class CacheTraitTest extends TestCase
{
    public function testSave()
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('set')
            ->willReturn($item);
        $item->method('isHit')
            ->willReturn(false);

        $item->expects($this->once())
            ->method('set')
            ->with('computed data');

        $cache = $this->getMockBuilder(TestPool::class)
            ->onlyMethods(['getItem', 'save'])
            ->getMock();
        $cache->expects($this->once())
            ->method('getItem')
            ->with('key')
            ->willReturn($item);
        $cache->expects($this->once())
            ->method('save');

        $callback = static fn (CacheItemInterface $item): string => 'computed data';

        $cache->get('key', $callback);
    }

    public function testNoCallbackCallOnHit()
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')
            ->willReturn(true);

        $item->expects($this->never())
            ->method('set');

        $cache = $this->getMockBuilder(TestPool::class)
            ->onlyMethods(['getItem', 'save'])
            ->getMock();

        $cache->expects($this->once())
            ->method('getItem')
            ->with('key')
            ->willReturn($item);
        $cache->expects($this->never())
            ->method('save');

        $callback = function (CacheItemInterface $item) {
            $this->fail('This code should never be reached');
        };

        $cache->get('key', $callback);
    }

    public function testRecomputeOnBetaInf()
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('set')
            ->willReturn($item);
        $item->method('isHit')
            // We want to recompute even if it is a hit
            ->willReturn(true);

        $item->expects($this->once())
            ->method('set')
            ->with('computed data');

        $cache = $this->getMockBuilder(TestPool::class)
            ->onlyMethods(['getItem', 'save'])
            ->getMock();

        $cache->expects($this->once())
            ->method('getItem')
            ->with('key')
            ->willReturn($item);
        $cache->expects($this->once())
            ->method('save');

        $callback = static fn (CacheItemInterface $item): string => 'computed data';

        $cache->get('key', $callback, \INF);
    }

    public function testRecomputeWhenElectedForEarlyExpiration()
    {
        $item = $this->createMock(ItemInterface::class);
        $item->method('isHit')
            ->willReturn(true);
        $item->method('getMetadata')
            ->willReturn([ItemInterface::METADATA_EXPIRY => microtime(true) + 1000, ItemInterface::METADATA_CTIME => 50]);
        $item->method('set')
            ->willReturn($item);

        $item->expects($this->once())
            ->method('expiresAt')
            ->with(null);
        $item->expects($this->once())
            ->method('set')
            ->with('computed data');

        $cache = $this->getMockBuilder(TestPool::class)
            ->onlyMethods(['getItem', 'save'])
            ->getMock();

        $cache->expects($this->exactly(2))
            ->method('getItem')
            ->with('key')
            ->willReturn($item);
        $cache->expects($this->once())
            ->method('save');

        $cache->get('key', function () {
            $this->fail('This code should never be reached');
        }, 0.0);
        $cache->get('key', static fn (): string => 'computed data', \PHP_FLOAT_MAX);
    }

    public function testMetadataReportsFailedSaves()
    {
        $item = $this->createStub(CacheItemInterface::class);
        $item->method('set')
            ->willReturn($item);
        $item->method('isHit')
            ->willReturn(false);

        $cache = $this->getMockBuilder(TestPool::class)
            ->onlyMethods(['getItem', 'save'])
            ->getMock();
        $cache->expects($this->exactly(2))
            ->method('getItem')
            ->willReturn($item);
        $cache->expects($this->exactly(2))
            ->method('save')
            ->willReturn(false, true);

        $cache->get('key', static fn (): string => 'computed data', null, $metadata);
        $this->assertTrue($metadata[ItemInterface::METADATA_SAVE_FAILED]);

        $cache->get('key', static fn (): string => 'computed data', null, $metadata);
        $this->assertArrayNotHasKey(ItemInterface::METADATA_SAVE_FAILED, $metadata);
    }

    public function testExceptionOnNegativeBeta()
    {
        $cache = new TestPool();

        $callback = static fn (CacheItemInterface $item): string => 'computed data';

        $this->expectException(\InvalidArgumentException::class);
        $cache->get('key', $callback, -2);
    }
}

class TestPool implements CacheItemPoolInterface
{
    use CacheTrait;

    public function hasItem($key): bool
    {
    }

    public function deleteItem($key): bool
    {
    }

    public function deleteItems(array $keys = []): bool
    {
    }

    public function getItem($key): CacheItemInterface
    {
    }

    public function getItems(array $key = []): iterable
    {
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
    }

    public function save(CacheItemInterface $item): bool
    {
    }

    public function commit(): bool
    {
    }

    public function clear(): bool
    {
    }
}
