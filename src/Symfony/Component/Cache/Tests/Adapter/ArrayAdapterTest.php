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
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Tests\Fixtures\TestEnum;
use Symfony\Component\Clock\MockClock;

#[Group('time-sensitive')]
class ArrayAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testGetMetadata' => 'ArrayAdapter does not keep metadata.',
        'testDeferredSaveWithoutCommit' => 'Assumes a shared cache which ArrayAdapter is not.',
        'testSaveWithoutExpire' => 'Assumes a shared cache which ArrayAdapter is not.',
        'testClearWithInvalidPrefix' => 'ArrayAdapter does not validate the prefix.',
        'testInvalidKeyWithoutAssertions' => 'ArrayAdapter checks keys only when assert() is enabled.',
    ];

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new ArrayAdapter($defaultLifetime);
    }

    public function testDeleteItemsValidatesEveryKeyBeforeDeleting()
    {
        $cache = $this->createCachePool();
        $item = $cache->getItem('key1');
        $cache->save($item->set('value'));

        try {
            $cache->deleteItems(['key1', 'invalid{key']);
            $this->fail(InvalidArgumentException::class.' expected.');
        } catch (InvalidArgumentException) {
        }

        $this->assertTrue($cache->hasItem('key1'));
    }

    public function testGetValuesHitAndMiss()
    {
        /** @var ArrayAdapter $cache */
        $cache = $this->createCachePool();

        // Hit
        $item = $cache->getItem('foo');
        $item->set('::4711');
        $cache->save($item);

        $fooItem = $cache->getItem('foo');
        $this->assertTrue($fooItem->isHit());
        $this->assertEquals('::4711', $fooItem->get());

        // Miss (should be present as NULL in $values)
        $cache->getItem('bar');

        // Fail (should be missing from $values)
        $item = $cache->getItem('buz');
        $cache->save($item->set(static function () {}));

        $values = $cache->getValues();

        $this->assertCount(2, $values);
        $this->assertArrayHasKey('foo', $values);
        $this->assertSame(serialize('::4711'), $values['foo']);
        $this->assertArrayHasKey('bar', $values);
        $this->assertNull($values['bar']);
    }

    public function testClearKeepsLiveSubNamespaces()
    {
        $cache = new ArrayAdapter();
        $child = $cache->withSubNamespace('parent')->withSubNamespace('child');
        $child->save($child->getItem('before'));

        $cache->clear();

        $this->assertFalse($child->hasItem('before'));
        $child->save($child->getItem('after'));
        unset($child);
        $this->assertTrue($cache->withSubNamespace('parent')->withSubNamespace('child')->hasItem('after'));
    }

    public function testClearReleasesUnusedSubNamespaces()
    {
        $cache = new ArrayAdapter();
        $child = \WeakReference::create($cache->withSubNamespace('parent')->withSubNamespace('child'));

        $cache->clear();

        $this->assertNull($child->get());
    }

    public function testMaxLifetime()
    {
        $cache = new ArrayAdapter(0, false, 1);

        $item = $cache->getItem('foo');
        $item->expiresAfter(2);
        $cache->save($item->set(123));

        $this->assertTrue($cache->hasItem('foo'));
        sleep(1);
        $this->assertFalse($cache->hasItem('foo'));
    }

    public function testExpiredItemDoesNotEvictOlderLiveItem()
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(0, true, 0, 2, $clock);
        $cache->save($cache->getItem('live'));
        $cache->save($cache->getItem('short')->expiresAfter(1));
        $clock->sleep(2);
        $cache->save($cache->getItem('new'));

        $this->assertTrue($cache->hasItem('live'));
        $this->assertFalse($cache->hasItem('short'));
        $this->assertTrue($cache->hasItem('new'));
    }

    public function testExpiredLeastRecentlyUsedItemsAreVacuumedBeforeThePoolIsFull()
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(0, true, 0, 3, $clock);
        $cache->save($cache->getItem('short')->expiresAfter(1));
        $cache->save($cache->getItem('live'));
        $clock->sleep(2);
        $cache->save($cache->getItem('new'));

        $this->assertSame(['live', 'new'], array_keys($cache->getValues()));
    }

    public function testMaxItems()
    {
        $cache = new ArrayAdapter(0, false, 0, 2);

        $cache->save($cache->getItem('foo'));
        $cache->save($cache->getItem('bar'));
        $cache->save($cache->getItem('buz'));

        $this->assertFalse($cache->hasItem('foo'));
        $this->assertTrue($cache->hasItem('bar'));
        $this->assertTrue($cache->hasItem('buz'));

        $cache->save($cache->getItem('foo'));

        $this->assertFalse($cache->hasItem('bar'));
        $this->assertTrue($cache->hasItem('buz'));
        $this->assertTrue($cache->hasItem('foo'));
    }

    public function testValueThatFailsToUnserializeStaysAMiss()
    {
        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set(new NotUnserializable()));

        $this->assertFalse($cache->getItem('foo')->isHit());
        $this->assertFalse($cache->getItem('foo')->isHit());
        $this->assertFalse(iterator_to_array($cache->getItems(['foo']))['foo']->isHit());
        $this->assertFalse($cache->hasItem('foo'));
        $this->assertSame('computed', $cache->get('foo', static fn () => 'computed'));
    }

    public function testEnum()
    {
        $cache = new ArrayAdapter();
        $item = $cache->getItem('foo');
        $item->set(TestEnum::Foo);
        $cache->save($item);

        $this->assertSame(TestEnum::Foo, $cache->getItem('foo')->get());
    }

    public function testClockAware()
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(10, false, 0, 0, $clock);

        $cache->save($cache->getItem('foo'));
        $this->assertTrue($cache->hasItem('foo'));

        $clock->modify('+11 seconds');

        $this->assertFalse($cache->hasItem('foo'));
    }

    #[TestWith(['2000-01-01 00:00:00'])]
    #[TestWith(['2037-01-01 00:00:00'])]
    public function testExpiresAfterFollowsTheClock(string $now)
    {
        $clock = new MockClock($now);
        $cache = new ArrayAdapter(0, false, 0, 0, $clock);

        $cache->save($cache->getItem('foo')->expiresAfter(10));
        $cache->save(iterator_to_array($cache->getItems(['bar']))['bar']->expiresAfter(new \DateInterval('PT10S')));

        $this->assertTrue($cache->hasItem('foo'));
        $this->assertTrue($cache->hasItem('bar'));

        $clock->sleep(11);

        $this->assertFalse($cache->hasItem('foo'));
        $this->assertFalse($cache->hasItem('bar'));
    }
}
