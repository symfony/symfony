<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\DirectoryResource;

class DirectoryResourceTest extends TestCase
{
    protected string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'sf_config_'.hash('xxh32', __FILE__);
        if (!file_exists($this->directory)) {
            mkdir($this->directory);
        }
        touch($this->directory.'/tmp.xml');
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        $this->removeDirectory($this->directory);
    }

    protected function removeDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $path) {
            if (preg_match('#[/\\\\]\.\.?$#', $path->__toString())) {
                continue;
            }
            if ($path->isDir()) {
                rmdir($path->__toString());
            } else {
                unlink($path->__toString());
            }
        }
        rmdir($directory);
    }

    public function testGetResource()
    {
        $resource = new DirectoryResource($this->directory);
        $this->assertSame(realpath($this->directory), $resource->getResource(), '->getResource() returns the path to the resource');
    }

    public function testGetPattern()
    {
        $resource = new DirectoryResource($this->directory, 'bar');
        $this->assertEquals('bar', $resource->getPattern());
    }

    public function testResourceDoesNotExist()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/The directory ".*" does not exist./');
        new DirectoryResource('/____foo/foobar'.random_int(1, 999999));
    }

    public function testIsFresh()
    {
        $resource = new DirectoryResource($this->directory);
        $this->assertTrue($resource->isFresh(time() + 10), '->isFresh() returns true if the resource has not changed');
        $this->assertFalse($resource->isFresh(time() - 86400), '->isFresh() returns false if the resource has been updated');
    }

    public function testIsFreshForDeletedResources()
    {
        $resource = new DirectoryResource($this->directory);
        $this->removeDirectory($this->directory);

        $this->assertFalse($resource->isFresh(time()), '->isFresh() returns false if the resource does not exist');
    }

    public function testIsFreshUpdateFile()
    {
        $resource = new DirectoryResource($this->directory);
        touch($this->directory.'/tmp.xml', time() + 20);
        $this->assertFalse($resource->isFresh(time() + 10), '->isFresh() returns false if an existing file is modified');
    }

    public function testIsFreshUpdateFileInSameSecond()
    {
        $resource = new DirectoryResource($this->directory);
        file_put_contents($this->directory.'/tmp.xml', 'changed');
        touch($this->directory.'/tmp.xml', $time = time() + 20);
        $this->assertFalse($resource->isFresh($time), '->isFresh() returns false if an existing file is modified in the same second');
        $this->assertTrue($resource->isFresh($time + 1), '->isFresh() returns true if no file is modified since the previous second');
    }

    public function testIsFreshModifyDirectoryInSameSecond()
    {
        $resource = new DirectoryResource($this->directory);
        touch($this->directory.'/new.xml');
        touch($this->directory, $time = time() + 20);
        // touch() clears the stat cache only as of PHP 8.4.5
        clearstatcache();
        $this->assertFalse($resource->isFresh($time), '->isFresh() returns false if the directory is modified in the same second');
        $this->assertTrue($resource->isFresh($time + 1), '->isFresh() returns true if the directory is not modified since the previous second');
    }

    public function testIsFreshComparesContentWhenModifiedInSameSecondAsLoaded()
    {
        file_put_contents($this->directory.'/tmp.xml', 'v1');
        touch($this->directory.'/tmp.xml', $time = time() + 20);
        clearstatcache();
        $resource = unserialize(serialize(new DirectoryResource($this->directory)));

        $this->assertTrue($resource->isFresh($time), '->isFresh() returns true if no file has changed since the resource was loaded');

        file_put_contents($this->directory.'/tmp.xml', 'v2');
        touch($this->directory.'/tmp.xml', $time);
        clearstatcache();

        $this->assertFalse($resource->isFresh($time), '->isFresh() returns false if a file has changed in the same second');
    }

    public function testIsFreshComparesEntriesWhenModifiedInSameSecondAsLoaded()
    {
        touch($this->directory.'/new.xml');
        touch($this->directory, $time = time() + 20);
        clearstatcache();
        $resource = unserialize(serialize(new DirectoryResource($this->directory)));

        $this->assertTrue($resource->isFresh($time), '->isFresh() returns true if no entry has been added or removed since the resource was loaded');

        unlink($this->directory.'/new.xml');
        touch($this->directory, $time);
        clearstatcache();

        $this->assertFalse($resource->isFresh($time), '->isFresh() returns false if an entry has been removed in the same second');
    }

    public function testIsFreshNewFile()
    {
        $resource = new DirectoryResource($this->directory);
        touch($this->directory.'/new.xml', time() + 20);
        $this->assertFalse($resource->isFresh(time() + 10), '->isFresh() returns false if a new file is added');
    }

    public function testIsFreshNewFileWithDifferentPattern()
    {
        $resource = new DirectoryResource($this->directory, '/.xml$/');
        touch($this->directory.'/new.yaml', time() + 20);
        $this->assertTrue($resource->isFresh(time() + 10), '->isFresh() returns true if a new file with a non-matching pattern is added');
    }

    public function testIsFreshDeleteFile()
    {
        $resource = new DirectoryResource($this->directory);
        $time = time();
        usleep(1500000);
        unlink($this->directory.'/tmp.xml');
        $this->assertFalse($resource->isFresh($time), '->isFresh() returns false if an existing file is removed');
    }

    public function testIsFreshDeleteDirectory()
    {
        $resource = new DirectoryResource($this->directory);
        $this->removeDirectory($this->directory);
        $this->assertFalse($resource->isFresh(time()), '->isFresh() returns false if the whole resource is removed');
    }

    public function testIsFreshIgnoresTheParentDirectory()
    {
        $subdirectory = $this->directory.'/subdirectory';
        mkdir($subdirectory);
        touch($subdirectory.'/file.xml');
        touch($this->directory, time() + 20);

        $resource = new DirectoryResource($subdirectory);
        $this->assertTrue($resource->isFresh(time() + 10), '->isFresh() returns true if only the parent directory is modified');
    }

    public function testIsFreshCreateFileInSubdirectory()
    {
        $subdirectory = $this->directory.'/subdirectory';
        mkdir($subdirectory);

        $resource = new DirectoryResource($this->directory);
        $this->assertTrue($resource->isFresh(time() + 10), '->isFresh() returns true if an unmodified subdirectory exists');

        touch($subdirectory.'/newfile.xml', time() + 20);
        $this->assertFalse($resource->isFresh(time() + 10), '->isFresh() returns false if a new file in a subdirectory is added');
    }

    public function testIsFreshModifySubdirectory()
    {
        $resource = new DirectoryResource($this->directory);

        $subdirectory = $this->directory.'/subdirectory';
        mkdir($subdirectory);
        touch($subdirectory, time() + 20);

        $this->assertFalse($resource->isFresh(time() + 10), '->isFresh() returns false if a subdirectory is modified (e.g. a file gets deleted)');
    }

    public function testIsFreshWithUnreadableSubdirectory()
    {
        mkdir($subdirectory = $this->directory.'/subdirectory');
        $resource = new DirectoryResource($this->directory);
        chmod($subdirectory, 0);

        try {
            if (is_readable($subdirectory)) {
                $this->markTestSkipped('This process can read directories without the read permission.');
            }

            $this->assertTrue($resource->isFresh(time() + 10));

            touch($subdirectory, time() + 20);
            $this->assertFalse($resource->isFresh(time() + 10));
        } finally {
            chmod($subdirectory, 0o755);
        }
    }

    public function testFilterRegexListNoMatch()
    {
        $resource = new DirectoryResource($this->directory, '/\.(foo|xml)$/');

        touch($this->directory.'/new.bar', time() + 20);
        $this->assertTrue($resource->isFresh(time() + 10), '->isFresh() returns true if a new file not matching the filter regex is created');
    }

    public function testFilterRegexListMatch()
    {
        $resource = new DirectoryResource($this->directory, '/\.(foo|xml)$/');

        touch($this->directory.'/new.xml', time() + 20);
        $this->assertFalse($resource->isFresh(time() + 10), '->isFresh() returns false if an new file matching the filter regex is created ');
    }

    public function testSerializeUnserialize()
    {
        $resource = new DirectoryResource($this->directory, '/\.(foo|xml)$/');

        $resource = unserialize(serialize($resource));

        $this->assertSame(realpath($this->directory), $resource->getResource());
        $this->assertSame('/\.(foo|xml)$/', $resource->getPattern());
    }

    public function testSerializedFormDoesNotDependOnModificationTimeWhenSourceDateEpochIsSet()
    {
        $_SERVER['SOURCE_DATE_EPOCH'] = '1700000000';

        try {
            $serialized = serialize(new DirectoryResource($this->directory));
            touch($this->directory.'/tmp.xml', time() - 10);
            clearstatcache();

            $this->assertSame($serialized, serialize(new DirectoryResource($this->directory)));
        } finally {
            unset($_SERVER['SOURCE_DATE_EPOCH']);
        }
    }

    public function testUnreadableSubdirectoryDoesNotPreventLoading()
    {
        mkdir($subdirectory = $this->directory.'/subdirectory');
        chmod($subdirectory, 0);

        try {
            if (is_readable($subdirectory)) {
                $this->markTestSkipped('This process can read directories without the read permission.');
            }

            $this->assertSame(realpath($this->directory), (new DirectoryResource($this->directory))->getResource());
        } finally {
            chmod($subdirectory, 0o755);
        }
    }

    public function testResourcesWithDifferentPatternsAreDifferent()
    {
        $resourceA = new DirectoryResource($this->directory, '/.xml$/');
        $resourceB = new DirectoryResource($this->directory, '/.yaml$/');

        $this->assertCount(2, array_unique([$resourceA, $resourceB]));
    }
}
