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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Filesystem\Filesystem;

#[Group('time-sensitive')]
class PhpFilesAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testDefaultLifeTime' => 'PhpFilesAdapter does not allow configuring a default lifetime.',
    ];

    public function createCachePool(): CacheItemPoolInterface
    {
        return new PhpFilesAdapter('sf-cache');
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir().'/symfony-cache');
    }

    public function testHitWhenOpcacheDoesNotHoldTheFile()
    {
        if (!PhpFilesAdapter::isSupported()) {
            $this->markTestSkipped('OPcache is not enabled.');
        }

        $pool = $this->createCachePool();
        $file = (new \ReflectionMethod($pool, 'getFile'))->invoke($pool, 'foo');

        $pool->save($pool->getItem('foo')->set('bar'));
        opcache_invalidate($file, true);
        $this->assertFalse(opcache_is_script_cached($file));
        $this->assertTrue($this->createCachePool()->hasItem('foo'));

        $pool->save($pool->getItem('foo')->set('baz'));
        opcache_invalidate($file, true);
        $this->assertFalse(opcache_is_script_cached($file));
        $this->assertSame('baz', $this->createCachePool()->getItem('foo')->get());
    }

    public function testKeysWithTheSameXxh128HashDoNotShareTheirFile()
    {
        $prefix = str_repeat('-', 64 - \strlen(PhpFilesAdapter::class));
        $key1 = $prefix."\x7c\x01\x81\x2c\1\0\0\0".str_repeat('-', 56)."\xde\xd4\x6d\xe9\2\0\0\0".str_repeat('-', 184);
        $key2 = $prefix."\x7c\x01\x81\x2c\2\0\0\0".str_repeat('-', 56)."\xde\xd4\x6d\xe9\1\0\0\0".str_repeat('-', 184);
        $this->assertSame(hash('xxh128', PhpFilesAdapter::class.$key1), hash('xxh128', PhpFilesAdapter::class.$key2));

        $cache = new PhpFilesAdapter();
        $cache->save($cache->getItem($key1)->set('value 1'));

        $this->assertFalse($cache->getItem($key2)->isHit());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSaveDoesNotChangeAFileThatIsBeingRead()
    {
        require __DIR__.'/../Fixtures/usleep.php';

        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('old'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));
        $old = file_get_contents($file);
        $reader = fopen($file, 'r');
        $read = null;
        $GLOBALS['cacheUsleep'] = static function () use ($reader, &$read) {
            $read ??= stream_get_contents($reader);
            \is_resource($reader) && fclose($reader);
        };

        $this->assertTrue($cache->save($cache->getItem('foo')->set('new')));
        $GLOBALS['cacheUsleep']();

        $this->assertSame($old, $read);
        $this->assertSame('new', $cache->getItem('foo')->get());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSaveDoesNotWaitWhenTheFileIsNotWritable()
    {
        require __DIR__.'/../Fixtures/usleep.php';

        $waited = false;
        $GLOBALS['cacheUsleep'] = static function () use (&$waited) { $waited = true; };

        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('old'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));
        chmod($file, 0o444);

        try {
            $cache->save($cache->getItem('foo')->set('new'));
        } finally {
            chmod($file, 0o666);
        }

        $this->assertFalse($waited);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSaveWhenTheFileIsDeletedWhileItIsBeingRead()
    {
        require __DIR__.'/../Fixtures/usleep.php';

        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('old'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));
        $reader = fopen($file, 'r');
        unlink($file);
        $GLOBALS['cacheUsleep'] = static fn () => \is_resource($reader) && fclose($reader);

        $this->assertTrue($cache->save($cache->getItem('foo')->set('new')));
        $this->assertSame('new', $cache->getItem('foo')->get());
    }

    public function testSaveKeepsTheCurrentTimeOfTheFileOnWindows()
    {
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test is for Windows only.');
        }

        $cache = $this->createCachePool();
        $cache->save($cache->getItem('foo')->set('bar'));

        $file = (new \ReflectionMethod($cache, 'getFile'))->invoke($cache, (new \ReflectionMethod($cache, 'getId'))->invoke($cache, 'foo'));

        $this->assertGreaterThan(time() - 5, filemtime($file));
    }

    protected function isPruned(CacheItemPoolInterface $cache, string $name): bool
    {
        $getFileMethod = (new \ReflectionObject($cache))->getMethod('getFile');

        return !file_exists($getFileMethod->invoke($cache, $name));
    }
}
