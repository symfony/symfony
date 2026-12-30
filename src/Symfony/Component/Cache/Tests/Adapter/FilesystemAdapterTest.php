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
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\SigningMarshaller;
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

    public function testSignatures()
    {
        $directory = sys_get_temp_dir().'/symfony-cache/'.__FUNCTION__;
        $cache = new FilesystemAdapter('', 0, $directory, new DefaultMarshaller(false));
        $this->assertTrue($cache->save($cache->getItem('foo')->set('unsigned')));

        $cache = new FilesystemAdapter('', 0, $directory, new SigningMarshaller(str_repeat('k', 32)));
        $this->assertFalse($cache->getItem('foo')->isHit());
        $this->assertTrue($cache->save($cache->getItem('foo')->set('signed')));
        $this->assertSame('signed', $cache->getItem('foo')->get());

        $cache = new FilesystemAdapter('', 0, $directory, new SigningMarshaller(str_repeat('x', 32)));
        $this->assertFalse($cache->getItem('foo')->isHit());
    }

    public function testSignaturesAreBoundToTheKey()
    {
        $directory = sys_get_temp_dir().'/symfony-cache/'.__FUNCTION__;
        $cache = new FilesystemAdapter('', 0, $directory, new SigningMarshaller(str_repeat('k', 32)));
        $files = static fn () => iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)));

        $cache->save($cache->getItem('foo')->set('foo'));
        $fooFile = array_key_first($files());
        $cache->save($cache->getItem('bar')->set('bar'));
        $barFile = array_key_first(array_diff_key($files(), [$fooFile => true]));

        // keep the header of "bar", which contains its key, and copy the signed value of "foo"
        [$expiresAt, $id] = explode("\n", file_get_contents($barFile), 3);
        file_put_contents($barFile, $expiresAt."\n".$id."\n".explode("\n", file_get_contents($fooFile), 3)[2]);

        $this->assertFalse($cache->getItem('bar')->isHit());
        $this->assertSame('foo', $cache->getItem('foo')->get());
    }

    public function testConstructorCreatesTheDirectory()
    {
        $directory = sys_get_temp_dir().'/symfony-cache/'.__FUNCTION__;
        (new Filesystem())->remove($directory);

        new FilesystemAdapter('ns', 0, $directory);

        $this->assertDirectoryExists($directory.'/ns');
    }

    public function testSaveWhenTheDirectoryWasRemoved()
    {
        $directory = sys_get_temp_dir().'/symfony-cache/'.__FUNCTION__;
        $cache = new FilesystemAdapter('ns', 0, $directory);
        (new Filesystem())->remove($directory);

        $this->assertTrue($cache->save($cache->getItem('foo')->set('bar')));
        $this->assertSame('bar', (new FilesystemAdapter('ns', 0, $directory))->getItem('foo')->get());
    }

    #[Group('not-root')]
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

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testFailedWriteRemovesPartialFile()
    {
        $pool = new FilesystemAdapter('failed-write');
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $this->assertFalse($pool->save($pool->getItem('report')->set(str_repeat('x', 131072))));
        $this->assertSame([], array_filter(glob(sys_get_temp_dir().'/symfony-cache/failed-write/*'), 'is_file'));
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
}
