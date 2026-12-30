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

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

class ApcuAdapterTest extends AdapterTestCase
{
    protected array $skippedTests = [
        'testExpiration' => 'Testing expiration slows down the test suite',
        'testHasItemReturnsFalseWhenDeferredItemIsExpired' => 'Testing expiration slows down the test suite',
        'testDefaultLifeTime' => 'Testing expiration slows down the test suite',
    ];

    public function createCachePool(int $defaultLifetime = 0): CacheItemPoolInterface
    {
        if (!\function_exists('apcu_fetch') || !filter_var(\ini_get('apc.enabled'), \FILTER_VALIDATE_BOOL)) {
            $this->markTestSkipped('APCu extension is required.');
        }
        if ('cli' === \PHP_SAPI && !filter_var(\ini_get('apc.enable_cli'), \FILTER_VALIDATE_BOOL)) {
            if ('testWithCliSapi' !== (method_exists($this, 'name') ? $this->name() : $this->getName())) {
                $this->markTestSkipped('apc.enable_cli=1 is required.');
            }
        }
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Fails transiently on Windows.');
        }

        return new ApcuAdapter(str_replace('\\', '.', __CLASS__), $defaultLifetime);
    }

    public function testUnserializable()
    {
        $pool = $this->createCachePool();

        $item = $pool->getItem('foo');
        $item->set(static function () {});

        $this->assertFalse($pool->save($item));

        $item = $pool->getItem('foo');
        $this->assertFalse($item->isHit());
    }

    public function testVersionChangeKeepsSiblingNamespace()
    {
        $namespace = str_replace('\\', '.', static::class).'.orders';
        $sibling = new ApcuAdapter($namespace.'_archive');
        $this->assertTrue($sibling->save($sibling->getItem('item')->set('saved')));

        new ApcuAdapter($namespace, 0, 'release');

        $this->assertSame('saved', $sibling->getItem('item')->get());
    }

    public function testVersionRollbackClearsNewerEntries()
    {
        $namespace = str_replace('\\', '.', static::class).'.rollback';
        new ApcuAdapter($namespace, 0, 'v1');
        $pool = new ApcuAdapter($namespace, 0, 'v2');
        $this->assertTrue($pool->save($pool->getItem('item')->set('v2 data')));

        $this->assertTrue((new ApcuAdapter($namespace, 0, 'v2'))->hasItem('item'));
        $this->assertFalse((new ApcuAdapter($namespace, 0, 'v1'))->hasItem('item'));
    }

    public function testVersionsUsedAtTheSameTimeDoNotShareTheirEntries()
    {
        $namespace = str_replace('\\', '.', static::class).'.shared';
        new ApcuAdapter($namespace, 0, 'v1');
        new ApcuAdapter($namespace, 0, 'v2');

        foreach (['v1', 'v2'] as $version) {
            $pool = new ApcuAdapter($namespace, 0, $version);
            $this->assertFalse($pool->getItem('item')->isHit());
            $this->assertTrue($pool->save($pool->getItem('item')->set($version)));
        }

        foreach (['v1', 'v2'] as $version) {
            $this->assertSame($version, (new ApcuAdapter($namespace, 0, $version))->getItem('item')->get());
        }
    }

    public function testVersion()
    {
        $namespace = str_replace('\\', '.', static::class);

        $pool1 = new ApcuAdapter($namespace, 0, 'p1');

        $item = $pool1->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertTrue($pool1->save($item->set('bar')));

        $item = $pool1->getItem('foo');
        $this->assertTrue($item->isHit());
        $this->assertSame('bar', $item->get());

        $pool2 = new ApcuAdapter($namespace, 0, 'p2');

        $item = $pool2->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());

        $item = $pool1->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());
    }

    public function testNamespace()
    {
        $namespace = str_replace('\\', '.', static::class);

        $pool1 = new ApcuAdapter($namespace.'_1', 0, 'p1');

        $item = $pool1->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertTrue($pool1->save($item->set('bar')));

        $item = $pool1->getItem('foo');
        $this->assertTrue($item->isHit());
        $this->assertSame('bar', $item->get());

        $pool2 = new ApcuAdapter($namespace.'_2', 0, 'p1');

        $item = $pool2->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertNull($item->get());

        $item = $pool1->getItem('foo');
        $this->assertTrue($item->isHit());
        $this->assertSame('bar', $item->get());
    }

    public function testWithCliSapi()
    {
        try {
            // disable PHPUnit error handler to mimic a production environment
            $isCalled = false;
            set_error_handler(static function () use (&$isCalled) {
                $isCalled = true;
            });
            $pool = new ApcuAdapter(str_replace('\\', '.', __CLASS__));
            $pool->setLogger(new NullLogger());

            $item = $pool->getItem('foo');
            $item->isHit();
            $pool->save($item->set('bar'));
            $this->assertFalse($isCalled);
        } finally {
            restore_error_handler();
        }
    }

    public function testCacheItemValueRunsThroughMarshaller()
    {
        $namespace = str_replace('\\', '.', static::class);

        $marshaller = $this->createMock(MarshallerInterface::class);
        $marshaller->expects($this->once())
            ->method('marshall')
            ->with([$namespace.':p1:foo' => 'bar'])
            ->willReturn([$namespace.':p1:foo' => 'bar_serialized']);

        $marshaller->expects($this->once())
            ->method('unmarshall')
            ->with('bar_serialized', $namespace.':p1:foo')
            ->willReturn('bar');

        $pool = new ApcuAdapter($namespace, 0, 'p1', $marshaller);

        $item = $pool->getItem('foo');
        $this->assertFalse($item->isHit());
        $this->assertTrue($pool->save($item->set('bar')));

        $item = $pool->getItem('foo');
        $this->assertTrue($item->isHit());
        $this->assertSame('bar', $item->get());
    }
}
