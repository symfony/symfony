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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Filesystem\Filesystem;

#[Group('time-sensitive')]
class PhpArrayAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testGet' => 'PhpArrayAdapter is read-only.',
        'testDontSaveWhenAskedNotTo' => 'PhpArrayAdapter is read-only.',
        'testRecursiveGet' => 'PhpArrayAdapter is read-only.',
        'testBasicUsage' => 'PhpArrayAdapter is read-only.',
        'testBasicUsageWithLongKey' => 'PhpArrayAdapter is read-only.',
        'testClear' => 'PhpArrayAdapter is read-only.',
        'testClearWithDeferredItems' => 'PhpArrayAdapter is read-only.',
        'testDeleteItem' => 'PhpArrayAdapter is read-only.',
        'testSaveExpired' => 'PhpArrayAdapter is read-only.',
        'testSaveWithoutExpire' => 'PhpArrayAdapter is read-only.',
        'testDeferredSave' => 'PhpArrayAdapter is read-only.',
        'testDeferredSaveWithoutCommit' => 'PhpArrayAdapter is read-only.',
        'testDeleteItems' => 'PhpArrayAdapter is read-only.',
        'testDeleteDeferredItem' => 'PhpArrayAdapter is read-only.',
        'testCommit' => 'PhpArrayAdapter is read-only.',
        'testSaveDeferredWhenChangingValues' => 'PhpArrayAdapter is read-only.',
        'testSaveDeferredOverwrite' => 'PhpArrayAdapter is read-only.',
        'testIsHitDeferred' => 'PhpArrayAdapter is read-only.',
        'testErrorsDontInvalidate' => 'PhpArrayAdapter is read-only.',
        'testGetReportsFailedSaves' => 'PhpArrayAdapter is read-only.',

        'testExpiresAt' => 'PhpArrayAdapter does not support expiration.',
        'testExpiresAtWithNull' => 'PhpArrayAdapter does not support expiration.',
        'testExpiresAfterWithNull' => 'PhpArrayAdapter does not support expiration.',
        'testDeferredExpired' => 'PhpArrayAdapter does not support expiration.',
        'testExpiration' => 'PhpArrayAdapter does not support expiration.',

        'testGetItemInvalidKeys' => 'PhpArrayAdapter does not throw exceptions on invalid key.',
        'testGetItemsInvalidKeys' => 'PhpArrayAdapter does not throw exceptions on invalid key.',
        'testHasItemInvalidKeys' => 'PhpArrayAdapter does not throw exceptions on invalid key.',
        'testDeleteItemInvalidKeys' => 'PhpArrayAdapter does not throw exceptions on invalid key.',
        'testDeleteItemsInvalidKeys' => 'PhpArrayAdapter does not throw exceptions on invalid key.',

        'testDefaultLifeTime' => 'PhpArrayAdapter does not allow configuring a default lifetime.',
        'testPrune' => 'PhpArrayAdapter just proxies',
        'testClearWithInvalidPrefix' => 'PhpArrayAdapter does not validate the prefix.',
        'testInvalidKeyWithoutAssertions' => 'PhpArrayAdapter does not throw exceptions on invalid key.',

        'testNamespaces' => 'PhpArrayAdapter does not support namespaces.',
    ];

    protected static string $file;

    public static function setUpBeforeClass(): void
    {
        self::$file = sys_get_temp_dir().'/symfony-cache/php-array-adapter-test.php';
    }

    protected function tearDown(): void
    {
        $this->createCachePool()->clear();

        if (file_exists(sys_get_temp_dir().'/symfony-cache')) {
            (new Filesystem())->remove(sys_get_temp_dir().'/symfony-cache');
        }
    }

    public function createCachePool(int $defaultLifetime = 0, ?string $testMethod = null): CacheItemPoolInterface
    {
        if ('testGetMetadata' === $testMethod || 'testClearPrefix' === $testMethod || 'testClearPrefixWithUnderscore' === $testMethod) {
            return new PhpArrayAdapter(self::$file, new FilesystemAdapter());
        }

        return new PhpArrayAdapterWrapper(self::$file, new NullAdapter());
    }

    public function testDeleteItemsValidatesEveryKeyBeforeMutation()
    {
        $this->markTestSkipped('PhpArrayAdapter does not throw exceptions on invalid key.');
    }

    public function testStore()
    {
        $arrayWithRefs = [];
        $arrayWithRefs[0] = 123;
        $arrayWithRefs[1] = &$arrayWithRefs[0];

        $object = (object) [
            'foo' => 'bar',
            'foo2' => 'bar2',
        ];

        $expected = [
            'null' => null,
            'serializedString' => serialize($object),
            'arrayWithRefs' => $arrayWithRefs,
            'object' => $object,
            'arrayWithObject' => ['bar' => $object],
        ];

        $adapter = $this->createCachePool();
        $adapter->warmUp($expected);

        foreach ($expected as $key => $value) {
            $this->assertSame(serialize($value), serialize($adapter->getItem($key)->get()), 'Warm up should create a PHP file that OPCache can load in memory');
        }
    }

    public function testStoredFile()
    {
        $data = [
            'integer' => 42,
            'float' => 42.42,
            'boolean' => true,
            'array_simple' => ['foo', 'bar'],
            'array_associative' => ['foo' => 'bar', 'foo2' => 'bar2'],
        ];
        $expected = [
            [
                'integer' => 0,
                'float' => 1,
                'boolean' => 2,
                'array_simple' => 3,
                'array_associative' => 4,
            ],
            [
                0 => 42,
                1 => 42.42,
                2 => true,
                3 => ['foo', 'bar'],
                4 => ['foo' => 'bar', 'foo2' => 'bar2'],
            ],
        ];

        $adapter = $this->createCachePool();
        $adapter->warmUp($data);

        $values = eval(substr(file_get_contents(self::$file), 6));

        $this->assertSame($expected, $values, 'Warm up should create a PHP file that OPCache can load in memory');
    }

    public function testWarmUpDoesNotLoadTheFile()
    {
        $dir = sys_get_temp_dir().'/symfony-cache';
        (new Filesystem())->mkdir($dir);
        $file = realpath($dir).'/not-loaded.php';

        $adapter = new PhpArrayAdapter($file, new NullAdapter());
        $adapter->warmUp(['foo' => 'bar']);

        $this->assertNotContains($file, get_included_files());
        $this->assertSame('bar', $adapter->getItem('foo')->get());

        $adapter->warmUp(['foo' => 'baz']);

        $this->assertSame('baz', $adapter->getItem('foo')->get());
    }

    public function testDeleteItemsOnUninitializedAdapter()
    {
        // A stored (read-only) key must be handled the same way whether the
        // adapter has been initialized yet or not, and identically to deleteItem().
        (new PhpArrayAdapter(self::$file, new NullAdapter()))->warmUp(['foo' => 'stored-value']);

        $fallback = new ArrayAdapter();
        $fallback->save($fallback->getItem('foo')->set('fallback-value'));

        // Fresh, not-yet-initialized instance; deleteItems() is the first call.
        $adapter = new PhpArrayAdapter(self::$file, $fallback);

        $this->assertFalse($adapter->deleteItems(['foo']), 'A stored key cannot be deleted.');
        $this->assertTrue($fallback->hasItem('foo'), 'A stored key must not be deleted from the fallback pool.');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFailedWarmUpPreservesThePreviousCache()
    {
        $adapter = new PhpArrayAdapter(self::$file, new NullAdapter());
        $adapter->warmUp(['foo' => 'old']);
        $previous = file_get_contents(self::$file);

        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, \POSIX_RLIMIT_INFINITY)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        try {
            $adapter->warmUp(['foo' => str_repeat('a', 131072)]);
            $this->fail('The incomplete write should have failed.');
        } catch (CacheException) {
            $this->assertSame($previous, file_get_contents(self::$file));
            $this->assertSame([self::$file], glob(\dirname(self::$file).'/*'));
        } finally {
            posix_setrlimit(\POSIX_RLIMIT_FSIZE, \POSIX_RLIMIT_INFINITY, \POSIX_RLIMIT_INFINITY);
        }
    }

    public function testWarmUpWhenTheDirectoryIsCreatedConcurrently()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Creating symlinks requires extra privileges on Windows.');
        }

        $dir = sys_get_temp_dir().'/symfony-cache';
        (new Filesystem())->mkdir($dir);
        symlink($dir.'/target', $dir.'/link');

        // mkdir() fails with "File exists" on the dangling link, and the error handler then creates its target, as a concurrent process would
        set_error_handler(static fn () => mkdir($dir.'/target'));

        try {
            $adapter = new PhpArrayAdapter($dir.'/link/cache.php', new NullAdapter());
            $adapter->warmUp(['foo' => 'bar']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('bar', $adapter->getItem('foo')->get());
    }
}

class PhpArrayAdapterWrapper extends PhpArrayAdapter
{
    protected array $data = [];

    public function save(CacheItemInterface $item): bool
    {
        (\Closure::bind(function () use ($item) {
            $key = $item->getKey();
            $this->keys[$key] = $id = \count($this->values);
            $this->data[$key] = $this->values[$id] = $item->get();
            $this->warmUp($this->data);
            [$this->keys, $this->values] = eval(substr(file_get_contents($this->file), 6));
        }, $this, PhpArrayAdapter::class))();

        return true;
    }
}
