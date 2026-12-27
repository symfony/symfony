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
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\Psr16Adapter;
use Symfony\Component\Cache\Psr16Cache;

#[Group('time-sensitive')]
class Psr16AdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testPrune' => 'Psr16adapter just proxies',
        'testClearPrefix' => 'SimpleCache cannot clear by prefix',
        'testClearPrefixWithUnderscore' => 'SimpleCache cannot clear by prefix',
    ];

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new Psr16Adapter(new Psr16Cache(new FilesystemAdapter()), '', $defaultLifetime);
    }

    public function testClearingASubNamespaceKeepsTheParentPool()
    {
        $cache = new Psr16Adapter(new Psr16Cache(new ArrayAdapter()));
        $cache->save($cache->getItem('orders')->set(123));

        $this->assertFalse($cache->withSubNamespace('catalog')->clear());
        $this->assertSame(123, $cache->getItem('orders')->get());
        $this->assertTrue($cache->clear());
        $this->assertFalse($cache->hasItem('orders'));
    }

    public function testValidCacheKeyWithNamespace()
    {
        $cache = new Psr16Adapter(new Psr16Cache(new ArrayAdapter()), 'some_namespace', 0);
        $item = $cache->getItem('my_key');
        $item->set('someValue');
        $cache->save($item);

        $this->assertTrue($cache->getItem('my_key')->isHit(), 'Stored item is successfully retrieved.');
    }

    #[TestWith([''])]
    #[TestWith(['app'])]
    public function testSubNamespacesDoNotShareIdsWithOtherKeys(string $namespace)
    {
        $cache = new Psr16Adapter(new Psr16Cache(new ArrayAdapter()), $namespace);
        $sub = $cache->withSubNamespace('a');
        $sub->save($sub->getItem('b_c')->set('foo'));

        $this->assertTrue($sub->getItem('b_c')->isHit());
        $this->assertFalse($cache->getItem('a_b_c')->isHit());
        $this->assertFalse($cache->getItem('.1.a_b_c')->isHit());
        $this->assertFalse($cache->withSubNamespace('a_b')->getItem('c')->isHit());
        $this->assertFalse($sub->withSubNamespace('b')->getItem('c')->isHit());

        $sub->save($sub->getItem('.1.b_c')->set('bar'));

        $this->assertFalse($sub->withSubNamespace('b')->getItem('c')->isHit());
        $this->assertSame('bar', $sub->getItem('.1.b_c')->get());
    }

    public function testKeysWithoutSubNamespaceKeepTheirIds()
    {
        $psr16 = new Psr16Cache(new ArrayAdapter());
        $cache = new Psr16Adapter($psr16, 'app');

        foreach (['a_b', '.a', 'a.1.b'] as $key) {
            $cache->save($cache->getItem($key)->set($key));
            $this->assertSame($key, $psr16->get('app_'.$key));
        }
    }
}
