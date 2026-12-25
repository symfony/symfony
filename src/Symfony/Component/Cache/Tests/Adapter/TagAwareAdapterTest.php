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
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Cache\Tests\Fixtures\PrunableAdapter;
use Symfony\Component\Cache\Tests\Fixtures\ResettableAdapter;
use Symfony\Component\Cache\Tests\Fixtures\ShutdownAwareAdapter;
use Symfony\Component\Filesystem\Filesystem;

#[Group('time-sensitive')]
class TagAwareAdapterTest extends AdapterTestCase
{
    use TagAwareTestTrait;

    public function createCachePool($defaultLifetime = 0): CacheItemPoolInterface
    {
        return new TagAwareAdapter(new FilesystemAdapter('', $defaultLifetime));
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir().'/symfony-cache');
    }

    public function testPrune()
    {
        $cache = new TagAwareAdapter($this->getPruneableMock());
        $this->assertTrue($cache->prune());

        $cache = new TagAwareAdapter($this->createStub(AdapterInterface::class));
        $this->assertFalse($cache->prune());

        $cache = new TagAwareAdapter($this->getFailingPruneableMock());
        $this->assertFalse($cache->prune());
    }

    public function testKnownTagVersionsTtl()
    {
        $itemsPool = new FilesystemAdapter('', 10);
        $tagsPool = new ArrayAdapter();

        $pool = new TagAwareAdapter($itemsPool, $tagsPool, 10);

        $item = $pool->getItem('foo');
        $item->tag(['baz']);
        $item->expiresAfter(100);

        $tag = $tagsPool->getItem('baz'.TagAwareAdapter::TAGS_PREFIX);
        $tagsPool->save($tag->set(10));

        $pool->save($item);
        $this->assertTrue($pool->getItem('foo')->isHit());

        $tagsPool->deleteItem('baz'.TagAwareAdapter::TAGS_PREFIX); // tag invalidation

        $this->assertTrue($pool->getItem('foo')->isHit()); // known tag version is used

        sleep(10);

        $this->assertTrue($pool->getItem('foo')->isHit()); // known tag version is still used

        sleep(1);

        $this->assertFalse($pool->getItem('foo')->isHit()); // known tag version has expired
    }

    public function testOnlyExpiredTagVersionsAreRemovedWhenFetchingNewVersions()
    {
        $pool = new TagAwareAdapter(new ArrayAdapter(), null, 10);
        $versions = new \ReflectionProperty($pool, 'knownTagVersions');

        $pool->save($pool->getItem('first')->tag('a'));
        sleep(5);
        $pool->save($pool->getItem('second')->tag('b'));
        sleep(6);
        $pool->save($pool->getItem('third')->tag('c'));

        $this->assertSame(['b', 'c'], array_keys($versions->getValue($pool)));

        sleep(11);
        $pool->save($pool->getItem('fourth')->tag('d'));

        $this->assertSame(['d'], array_keys($versions->getValue($pool)));
        $this->assertTrue($pool->getItem('first')->isHit());
    }

    public function testGetItemsWithNumericStringKeys()
    {
        $adapter = new TagAwareAdapter(new ArrayAdapter());

        $item = $adapter->getItem('123');
        $item->set('foo-val');
        $adapter->save($item);

        $keys = [];
        foreach ($adapter->getItems(['123', '456']) as $key => $item) {
            $keys[] = $key;
            $this->assertSame($key, $item->getKey());
        }

        $this->assertSame(['123', '456'], $keys);
    }

    public function testDeferredItemsOnlyKeepTheirOwnTags()
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $tagsByKey = ['foo' => ['shared', 'tag-foo'], 'bar' => ['shared', 'tag-bar', '123'], 'baz' => []];

        foreach ($tagsByKey as $key => $tags) {
            $pool->saveDeferred($pool->getItem($key)->set($key)->tag($tags));
        }
        $this->assertTrue($pool->commit());

        foreach ($pool->getItems(['foo', 'bar', 'baz']) as $key => $item) {
            $this->assertSame($key, $item->get());
            $this->assertEquals($tagsByKey[$key], array_keys($item->getMetadata()[CacheItem::METADATA_TAGS]));
        }

        $pool->invalidateTags(['tag-foo']);
        $this->assertFalse($pool->hasItem('foo'));
        $this->assertTrue($pool->hasItem('bar'));

        $pool->invalidateTags(['shared']);
        $this->assertFalse($pool->hasItem('bar'));
        $this->assertTrue($pool->hasItem('baz'));
    }

    public function testInvalidateTagsWithArrayAdapter()
    {
        $adapter = new TagAwareAdapter(new ArrayAdapter());

        $item = $adapter->getItem('foo');

        $this->assertFalse($item->isHit());

        $item->tag('bar');
        $item->expiresAfter(100);
        $adapter->save($item);

        $this->assertTrue($adapter->getItem('foo')->isHit());

        $adapter->invalidateTags(['bar']);

        $this->assertFalse($adapter->getItem('foo')->isHit());
    }

    private function getPruneableMock(): PruneableInterface&MockObject
    {
        $pruneable = $this->createMock(PrunableAdapter::class);

        $pruneable
            ->expects($this->atLeastOnce())
            ->method('prune')
            ->willReturn(true);

        return $pruneable;
    }

    private function getFailingPruneableMock(): PruneableInterface&MockObject
    {
        $pruneable = $this->createMock(PrunableAdapter::class);

        $pruneable
            ->expects($this->atLeastOnce())
            ->method('prune')
            ->willReturn(false);

        return $pruneable;
    }

    public function testKeysCannotOverwriteTagVersions()
    {
        $pool = new TagAwareAdapter($inner = new ArrayAdapter(), null, 0);
        $pool->save($pool->getItem('foo')->set('Foo')->tag('bar'));
        $version = $inner->getItem('bar'.TagAwareAdapter::TAGS_PREFIX)->get();

        try {
            $pool->save($pool->getItem('bar'.TagAwareAdapter::TAGS_PREFIX)->set('other'));
        } catch (InvalidArgumentException $e) {
        }
        $this->assertTrue($pool->getItem('foo')->isHit());

        $pool->invalidateTags(['bar']);

        try {
            $pool->save($pool->getItem('bar'.TagAwareAdapter::TAGS_PREFIX)->set($version));
        } catch (InvalidArgumentException $e) {
        }
        $this->assertFalse($pool->getItem('foo')->isHit());
    }

    #[DoesNotPerformAssertions]
    public function testToleranceForStringsAsTagVersionsCase1()
    {
        $pool = $this->createCachePool();
        $adapter = new FilesystemAdapter();

        $itemKey = 'foo';
        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set("\x00abc\xff"));
        $item = $pool->getItem($itemKey);
        $pool->save($item->tag('bar'));
        $pool->hasItem($itemKey);
        $pool->getItem($itemKey);
    }

    #[DoesNotPerformAssertions]
    public function testToleranceForStringsAsTagVersionsCase2()
    {
        $pool = $this->createCachePool();
        $adapter = new FilesystemAdapter();

        $itemKey = 'foo';
        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set("\x00abc\xff"));
        $item = $pool->getItem($itemKey);
        $pool->save($item->tag('bar'));
        sleep(100);
        $pool->getItem($itemKey);
        $pool->hasItem($itemKey);
    }

    #[DoesNotPerformAssertions]
    public function testToleranceForStringsAsTagVersionsCase3()
    {
        $pool = $this->createCachePool();
        $adapter = new FilesystemAdapter();

        $itemKey = 'foo';
        $adapter->deleteItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $item = $pool->getItem($itemKey);
        $pool->save($item->tag('bar'));
        $pool->getItem($itemKey);

        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set("\x00abc\xff"));

        $pool->hasItem($itemKey);
        $pool->getItem($itemKey);
        sleep(100);
        $pool->getItem($itemKey);
        $pool->hasItem($itemKey);
    }

    #[DoesNotPerformAssertions]
    public function testToleranceForStringsAsTagVersionsCase4()
    {
        $pool = $this->createCachePool();
        $adapter = new FilesystemAdapter();

        $itemKey = 'foo';
        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set('abcABC'));

        $item = $pool->getItem($itemKey);
        $pool->save($item->tag('bar'));

        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set('001122'));

        $pool->invalidateTags(['bar']);
        $pool->getItem($itemKey);
    }

    #[DoesNotPerformAssertions]
    public function testToleranceForStringsAsTagVersionsCase5()
    {
        $pool = $this->createCachePool();
        $pool2 = $this->createCachePool();
        $adapter = new FilesystemAdapter();

        $itemKey1 = 'foo';
        $item = $pool->getItem($itemKey1);
        $pool->save($item->tag('bar'));

        $tag = $adapter->getItem('bar'.TagAwareAdapter::TAGS_PREFIX);
        $adapter->save($tag->set('abcABC'));

        $itemKey2 = 'baz';
        $item = $pool2->getItem($itemKey2);
        $pool2->save($item->tag('bar'));
        foreach ($pool->getItems([$itemKey1, $itemKey2]) as $item) {
            // run generator
        }
    }

    public function testDeleteItemDiscardsTheDeferredItem()
    {
        $pool = $this->createCachePool();

        $item = $pool->getItem('foo')->set('bar')->tag('baz');
        $pool->saveDeferred($item);
        $pool->saveDeferred($pool->getItem('other')->set('value'));

        $this->assertTrue($pool->deleteItem('foo'));
        $this->assertFalse($pool->hasItem('foo'));
        $this->assertTrue($pool->commit());
        $this->assertFalse($pool->hasItem('foo'));
        $this->assertFalse($pool->getItem('foo')->isHit());
        $this->assertSame('value', $pool->getItem('other')->get());
    }

    public function testDeleteItemsDiscardsTheDeferredItems()
    {
        $pool = $this->createCachePool();

        $pool->saveDeferred($pool->getItem('a')->set(1));
        $pool->saveDeferred($pool->getItem('b')->set(2));
        $pool->saveDeferred($pool->getItem('c')->set(3));

        $this->assertTrue($pool->deleteItems(['a', 'b']));
        $this->assertTrue($pool->commit());
        $this->assertFalse($pool->hasItem('a'));
        $this->assertFalse($pool->hasItem('b'));
        $this->assertTrue($pool->hasItem('c'));
    }

    #[DataProvider('provideInvalidKeys')]
    public function testDeleteItemsKeepsTheDeferredItemsWhenAKeyIsInvalid(string $invalidKey)
    {
        $pool = $this->createCachePool();

        $pool->saveDeferred($pool->getItem('foo')->set('bar'));

        try {
            $pool->deleteItems(['foo', $invalidKey]);
            $this->fail(InvalidArgumentException::class.' expected.');
        } catch (InvalidArgumentException) {
        }

        $this->assertTrue($pool->hasItem('foo'));
        $this->assertTrue($pool->commit());
        $this->assertSame('bar', $pool->getItem('foo')->get());
    }

    public static function provideInvalidKeys(): iterable
    {
        yield 'invalid for the pool' => ['invalid{key'];
        yield 'reserved for tags' => ["\0tags\0reserved"];
    }

    public function testResetClearsInternalStateEvenOnCommitFailure()
    {
        $pool = new class extends ArrayAdapter {
            public function commit(): bool
            {
                return false;
            }
        };

        $adapter = new TagAwareAdapter($pool);
        $item = $adapter->getItem('foo');
        $item->set('bar');
        $adapter->saveDeferred($item);

        // Simulate some known tag versions
        $propertyTags = new \ReflectionProperty($adapter, 'knownTagVersions');
        $propertyTags->setValue($adapter, ['tag1' => 1]);

        $adapter->reset();

        $propertyDeferred = new \ReflectionProperty($adapter, 'deferred');
        $this->assertEmpty($propertyDeferred->getValue($adapter), 'The deferred items must be cleared even if commit fails.');
        $this->assertEmpty($propertyTags->getValue($adapter), 'The known tag versions must be cleared even if commit fails.');
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwarePoolsOnly()
    {
        $pool = new TagAwareAdapter($items = new ShutdownAwareAdapter(), $tags = new ResettableAdapter());
        $pool->reset();
        $pool->reset(true);

        $this->assertSame([false, true], $items->resets);
        $this->assertSame([[], []], $tags->resets);
    }
}
