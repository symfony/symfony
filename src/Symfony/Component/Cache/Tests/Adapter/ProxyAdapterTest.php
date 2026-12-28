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
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Tests\Fixtures\ExternalAdapter;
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

    #[TestWith([60, null, 60])]
    #[TestWith([60, 10, 10])]
    #[TestWith([0, null, 30])]
    public function testGetAppliesDefaultLifetime(int $defaultLifetime, ?int $lifetime, int $expected)
    {
        $cache = new ProxyAdapter(new ArrayAdapter(30), '', $defaultLifetime);
        $cache->get('foo', static function (CacheItem $item) use ($lifetime) {
            $item->expiresAfter($lifetime);

            return 'bar';
        });

        sleep($expected - 1);
        $this->assertTrue($cache->hasItem('foo'));

        sleep(2);
        $this->assertFalse($cache->hasItem('foo'));
    }

    public function testSavingAnItemInAnotherNamespaceDoesNotOverwriteTheSource()
    {
        $cache = new ProxyAdapter(new ExternalAdapter());
        $source = $cache->withSubNamespace('source');
        $target = $cache->withSubNamespace('target');
        $source->save($source->getItem('price')->set(10));

        $this->assertTrue($target->save($source->getItem('price')->set(20)));
        $this->assertSame(10, $source->getItem('price')->get());
        $this->assertSame(20, $target->getItem('price')->get());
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

    #[TestWith([''])]
    #[TestWith(['app'])]
    public function testSubNamespacesOfExternalPoolDoNotShareIdsWithOtherKeys(string $namespace)
    {
        $cache = new ProxyAdapter(new ExternalAdapter(), $namespace);
        $sub = $cache->withSubNamespace('a');
        $sub->save($sub->getItem('b_c')->set('foo'));

        $this->assertTrue($sub->getItem('b_c')->isHit());
        $this->assertFalse($cache->getItem('ab_c')->isHit());
        $this->assertFalse($cache->getItem('.1.a_b_c')->isHit());
        $this->assertFalse($cache->withSubNamespace('ab')->getItem('_c')->isHit());
        $this->assertFalse($sub->withSubNamespace('b')->getItem('_c')->isHit());
    }

    #[DataProvider('provideExternalPools')]
    public function testKeysOfExternalPoolThatLookLikeSubNamespaces(CacheItemPoolInterface $pool)
    {
        $cache = new ProxyAdapter($pool);
        $cache->save((new ArrayAdapter())->getItem('.1.a_b')->set('foo'));

        $this->assertFalse($cache->withSubNamespace('a')->getItem('b')->isHit());
        $this->assertSame('foo', $cache->getItem('.1.a_b')->get());
        $this->assertSame(['.1.a_b' => 'foo'], \array_map(static fn ($item) => $item->get(), iterator_to_array($cache->getItems(['.1.a_b']))));
        $this->assertTrue($cache->deleteItems(['.1.a_b']));
        $this->assertFalse($cache->hasItem('.1.a_b'));
    }

    public static function provideExternalPools(): iterable
    {
        yield [new ExternalAdapter()];
        yield [new PhpArrayAdapter(sys_get_temp_dir().'/symfony-cache-missing-file.php', new ArrayAdapter())];
    }

    public function testKeysOfExternalPoolWithoutSubNamespaceKeepTheirIds()
    {
        $pool = new ExternalAdapter();
        $cache = new ProxyAdapter($pool, 'app');

        foreach (['a_b', '.a', 'a.1.b'] as $key) {
            $cache->save($cache->getItem($key)->set($key));
            $this->assertSame($key, $pool->getItem('app'.$key)->get());
        }
    }
}

class TestingArrayAdapter extends ArrayAdapter
{
    private CacheItemInterface $item;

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
