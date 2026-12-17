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
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Tests\Fixtures\ResettableAdapter;
use Symfony\Component\Cache\Tests\Fixtures\ShutdownAwareAdapter;

#[Group('time-sensitive')]
class ProxyAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testDeferredSaveWithoutCommit' => 'Assumes a shared cache which ArrayAdapter is not.',
        'testSaveWithoutExpire' => 'Assumes a shared cache which ArrayAdapter is not.',
        'testPrune' => 'ProxyAdapter just proxies',
        'testClearWithInvalidPrefix' => 'Inner ArrayAdapter does not validate the prefix.',
        'testInvalidKeyWithoutAssertions' => 'Inner ArrayAdapter checks keys only when assert() is enabled.',
    ];

    public function createCachePool(int $defaultLifetime = 0, ?string $testMethod = null): CacheItemPoolInterface
    {
        if ('testGetMetadata' === $testMethod) {
            return new ProxyAdapter(new FilesystemAdapter(), '', $defaultLifetime);
        }

        return new ProxyAdapter(new ArrayAdapter(), '', $defaultLifetime);
    }

    public function testProxyfiedItem()
    {
        $item = new CacheItem();
        $pool = new ProxyAdapter(new TestingArrayAdapter($item));

        $proxyItem = $pool->getItem('foo');

        $this->assertNotSame($item, $proxyItem);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('OK bar');

        $pool->save($proxyItem->set('bar'));
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwarePoolsOnly()
    {
        $pool = new ProxyAdapter($inner = new ShutdownAwareAdapter());
        $pool->reset();
        $pool->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $pool = new ProxyAdapter($inner = new ResettableAdapter());
        $pool->reset(true);

        $this->assertSame([[]], $inner->resets);
    }
}

class TestingArrayAdapter extends ArrayAdapter
{
    private readonly CacheItemInterface $item;

    public function __construct(CacheItemInterface $item)
    {
        $this->item = $item;
    }

    public function getItem($key): CacheItem
    {
        return $this->item;
    }

    public function save(CacheItemInterface $item): bool
    {
        if ($item === $this->item) {
            throw new \Exception('OK '.$item->get());
        }
    }
}
