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
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Marshaller\SigningMarshaller;
use Symfony\Component\Cache\Tests\Fixtures\FailingTagFilesystemAdapter;

#[Group('time-sensitive')]
class FilesystemTagAwareAdapterTest extends FilesystemAdapterTest
{
    use TagAwareTestTrait;

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        return new FilesystemTagAwareAdapter('', $defaultLifetime);
    }

    public function testFailedInvalidationCanBeRetried()
    {
        $pool = new class extends FilesystemTagAwareAdapter {
            public bool $fail = true;

            protected function doUnlink(string $file): bool
            {
                return !$this->fail && parent::doUnlink($file);
            }
        };
        $this->assertTrue($pool->save($pool->getItem('product')->set('old')->tag('catalog')));
        $this->assertFalse($pool->invalidateTags(['catalog']));
        $this->assertTrue($pool->hasItem('product'));

        $pool->fail = false;
        $this->assertTrue($pool->invalidateTags(['catalog']));
        $this->assertFalse($pool->hasItem('product'));
    }

    public function testFailedRemovalOfExpiredItemFailsCommitTagAware()
    {
        $pool = new class extends FilesystemTagAwareAdapter {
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

    public function testSignedItemsLoseTheirTagLinksWhenDeleted()
    {
        $directory = sys_get_temp_dir().'/symfony-cache/'.__FUNCTION__;
        $cache = new FilesystemTagAwareAdapter('', 0, $directory, new SigningMarshaller(str_repeat('k', 32)));
        $links = static fn () => array_filter(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS))), static fn (\SplFileInfo $f) => $f->isLink());

        $cache->save($cache->getItem('foo')->set('foo')->tag(['tag']));
        $this->assertSame('foo', $cache->getItem('foo')->get());
        $this->assertCount(1, $links());

        $this->assertTrue($cache->deleteItem('foo'));
        $this->assertCount(0, $links());
    }

    public function testCommitDoesNotFailWhenTagSaveFails()
    {
        $adapter = new FailingTagFilesystemAdapter();

        $item = $adapter->getItem('foo');
        $item->set('bar');
        $item->tag(['tag1']);
        $adapter->saveDeferred($item);

        $this->assertFalse($adapter->commit(), 'Commit should return false when tag save fails');
    }

    public function testFailedPoolClearKeepsTagInvalidationWorking()
    {
        $pool = new class extends FilesystemTagAwareAdapter {
            public bool $fail = true;

            protected function doUnlink(string $file): bool
            {
                return !$this->fail && parent::doUnlink($file);
            }
        };
        $this->assertTrue($pool->save($pool->getItem('order')->set('old')->tag('orders')));
        $this->assertFalse($pool->clear());
        $pool->fail = false;

        $this->assertTrue($pool->invalidateTags(['orders']));
        $this->assertFalse($pool->hasItem('order'));
    }

    public function testDeleteItemsWhenFetchingTagsFails()
    {
        $pool = new class extends FilesystemTagAwareAdapter {
            protected function doDeleteYieldTags(array $ids): iterable
            {
                throw new \RuntimeException('Fetching tags failed.');
            }
        };
        $pool->save($pool->getItem('foo')->set('bar'));

        $this->assertTrue($pool->deleteItem('foo'));
        $this->assertFalse($pool->hasItem('foo'));
    }
}
