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

    public function testCommitDoesNotFailWhenTagSaveFails()
    {
        $adapter = new FailingTagFilesystemAdapter();

        $item = $adapter->getItem('foo');
        $item->set('bar');
        $item->tag(['tag1']);
        $adapter->saveDeferred($item);

        $this->assertFalse($adapter->commit(), 'Commit should return false when tag save fails');
    }

    public function testInvalidateTagsKeepsItemsSavedAgainWithoutTheTag()
    {
        $pool = $this->createCachePool();

        $pool->save($pool->getItem('foo')->tag(['tag1', 'tag2']));
        $pool->invalidateTags(['tag1']);
        $pool->save($pool->getItem('foo')->tag('tag3'));
        $pool->invalidateTags(['tag2']);

        $this->assertTrue($pool->getItem('foo')->isHit());

        $pool->save($pool->getItem('bar')->tag('tag4')->expiresAfter(1));
        sleep(2);
        $pool->save($pool->getItem('bar'));
        $pool->invalidateTags(['tag4']);

        $this->assertTrue($pool->getItem('bar')->isHit());

        $pool->invalidateTags(['tag3']);

        $this->assertFalse($pool->getItem('foo')->isHit());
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
