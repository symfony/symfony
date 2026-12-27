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
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;

#[Group('time-sensitive')]
class FilesystemAdapterTest extends AdapterTestCase
{
    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new FilesystemAdapter('', $defaultLifetime);
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir().'/symfony-cache');
    }

    public function testClearPrefixKeepsUnrelatedDeferredUpdates()
    {
        $cache = $this->createCachePool();
        $cache->save($cache->getItem('orders')->set('old'));
        $cache->saveDeferred($cache->getItem('orders')->set('new'));
        $cache->saveDeferred($cache->getItem('products')->set('discard'));

        $this->assertTrue($cache->clear('prod'));
        $this->assertTrue($cache->commit());
        $this->assertSame('new', $cache->getItem('orders')->get());
        $this->assertFalse($cache->hasItem('products'));
    }

    public function testFailedRemovalOfExpiredItemFailsCommit()
    {
        $pool = new class extends FilesystemAdapter {
            protected function doDelete(array $ids): bool
            {
                return false;
            }
        };
        $pool->save($pool->getItem('expired')->set('old'));
        $pool->saveDeferred($pool->getItem('expired')->expiresAfter(-1));

        $this->assertFalse($pool->commit());
        $this->assertTrue($pool->hasItem('expired'));
    }

    public function testVersionedClearKeepsParentAndSiblingEntries()
    {
        $root = new FilesystemAdapter('versioned');
        $root->enableVersioning();
        $root->save($root->getItem('item')->set('root'));
        $child = $root->withSubNamespace('child');
        $child->save($child->getItem('item')->set('child'));
        $sibling = $root->withSubNamespace('sibling');
        $sibling->save($sibling->getItem('item')->set('sibling'));

        $this->assertTrue($child->clear());
        $this->assertFalse($root->withSubNamespace('child')->hasItem('item'));
        $root->reset();
        $this->assertSame('root', $root->getItem('item')->get());
        $this->assertSame('sibling', $root->withSubNamespace('sibling')->getItem('item')->get());
    }

    public function testVersionedClearByPrefixAfterReset()
    {
        $pool = new FilesystemAdapter('versioned-prefix');
        $pool->enableVersioning();
        $pool->save($pool->getItem('orders')->set('keep'));
        $pool->save($pool->getItem('products')->set('discard'));
        $pool->reset();

        $this->assertTrue($pool->clear('prod'));
        $this->assertFalse($pool->hasItem('products'));
        $this->assertSame('keep', $pool->getItem('orders')->get());
    }

    public function testDeleteItemsWhenUnlinkFails()
    {
        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('foo'));
        $cache->save($cache->getItem('bar')->set('bar'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));

        // Windows doesn't delete read-only files, other systems don't delete files in read-only directories
        chmod($file, 0o444);
        chmod(\dirname($file), 0o555);

        try {
            $this->assertFalse($cache->deleteItems(['foo', 'bar']));
            $this->assertTrue($cache->hasItem('foo'));
            $this->assertFalse($cache->hasItem('bar'));
        } finally {
            chmod(\dirname($file), 0o777);
            chmod($file, 0o666);
        }
    }

    public function testDeleteItemsWhenFileIsNotReadable()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Files cannot be made unreadable on Windows.');
        }

        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('foo'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));
        chmod($file, 0o000);

        $this->assertTrue($cache->deleteItems(['foo']));
        $this->assertFalse($cache->hasItem('foo'));
    }

    protected function isPruned(CacheItemPoolInterface $cache, string $name): bool
    {
        $getFileMethod = (new \ReflectionObject($cache))->getMethod('getFile');

        return !file_exists($getFileMethod->invoke($cache, $name));
    }
}
