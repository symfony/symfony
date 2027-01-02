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

    public function testInvalidateItemSavedDuringDeletion()
    {
        $pool = new class extends FilesystemTagAwareAdapter {
            protected function doDeleteTagRelations(array $tagData): bool
            {
                $pool = new self();
                $pool->save($pool->getItem('product')->set('new')->tag('catalog'));

                return parent::doDeleteTagRelations($tagData);
            }
        };
        $pool->save($pool->getItem('product')->set('old')->tag('catalog'));
        $pool->save($pool->getItem('other')->set('old')->tag('catalog'));

        $this->assertTrue($pool->deleteItems(['product', 'other']));
        $this->assertFalse($pool->hasItem('other'));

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
