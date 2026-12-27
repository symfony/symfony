<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\CacheClearer;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpKernel\CacheClearer\Psr6CacheClearer;

class Psr6CacheClearerTest extends TestCase
{
    public function testClearPoolsInjectedInConstructor()
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool
            ->expects($this->once())
            ->method('clear')
            ->willReturn(true);

        (new Psr6CacheClearer(['pool' => $pool]))->clear('');
    }

    public function testClearReportsFailureAfterTryingTheRemainingPools()
    {
        $failed = $this->createStub(CacheItemPoolInterface::class);
        $failed->method('clear')->willReturn(false);
        $next = $this->createMock(CacheItemPoolInterface::class);
        $next->expects($this->once())->method('clear')->willReturn(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('products');

        (new Psr6CacheClearer(['products' => $failed, 'orders' => $next]))->clear('');
    }

    public function testClearPool()
    {
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool
            ->expects($this->once())
            ->method('clear')
            ->willReturn(true)
        ;

        $this->assertTrue((new Psr6CacheClearer(['pool' => $pool]))->clearPool('pool'));
    }

    public function testClearPoolThrowsExceptionOnUnreferencedPool()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache pool not found: "unknown"');
        (new Psr6CacheClearer())->clearPool('unknown');
    }
}
