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
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\Config\Resource\SelfCheckingResourceInterface;

class SelfCheckingResourceCheckerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        (new \ReflectionProperty(SelfCheckingResourceChecker::class, 'cache'))->setValue(null, []);
        $this->dir = sys_get_temp_dir().'/sf_self_checking_'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        touch($this->dir.'/a.txt');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(SelfCheckingResourceChecker::class, 'cache'))->setValue(null, []);
        array_map('unlink', glob($this->dir.'/*'));
        rmdir($this->dir);
    }

    public function testResultsForOldTimestampsAreEvicted()
    {
        $checker = new SelfCheckingResourceChecker();
        $resource = new class implements SelfCheckingResourceInterface {
            public int $checks = 0;

            public function __toString(): string
            {
                return 'stub';
            }

            public function isFresh(int $timestamp): bool
            {
                ++$this->checks;

                return true;
            }
        };

        // each cache rebuild checks the same resources against a new timestamp
        for ($timestamp = 1; $timestamp <= 100; ++$timestamp) {
            $this->assertTrue($checker->isFresh($resource, $timestamp));
        }
        $this->assertSame(100, $resource->checks);

        $cache = (new \ReflectionProperty(SelfCheckingResourceChecker::class, 'cache'))->getValue();
        $this->assertLessThanOrEqual(8, \count($cache));

        // the most recent timestamps are still cached, so coexisting caches keep hitting
        $checker->isFresh($resource, 100);
        $checker->isFresh($resource, 99);
        $this->assertSame(100, $resource->checks);

        // an evicted timestamp is simply checked again
        $checker->isFresh($resource, 1);
        $this->assertSame(101, $resource->checks);
    }

    public function testGlobResourceIsCheckedOnceForCachesWrittenAtDifferentTimes()
    {
        $checker = new SelfCheckingResourceChecker();
        $resource = serialize(new GlobResource($this->dir, '/*.txt', false));

        $this->assertTrue($checker->isFresh(unserialize($resource), 1));

        touch($this->dir.'/b.txt');

        // the same glob dumped in another cache is not scanned again
        $this->assertTrue($checker->isFresh(unserialize($resource), 2));
    }

    public function testGlobResourcesDumpedWithDifferentHashesAreCheckedSeparately()
    {
        $checker = new SelfCheckingResourceChecker();
        $staleResource = serialize(new GlobResource($this->dir, '/*.txt', false));

        touch($this->dir.'/b.txt');
        $freshResource = serialize(new GlobResource($this->dir, '/*.txt', false));

        $this->assertTrue($checker->isFresh(unserialize($freshResource), 1));
        $this->assertFalse($checker->isFresh(unserialize($staleResource), 2));
    }

    public function testStaleGlobResourceIsCheckedAgainOnceItsCacheIsWrittenAgain()
    {
        $checker = new SelfCheckingResourceChecker();
        $resource = serialize(new GlobResource($this->dir, '/*.txt', false));

        touch($this->dir.'/b.txt');
        $this->assertFalse($checker->isFresh(unserialize($resource), 1));

        unlink($this->dir.'/b.txt');
        $this->assertTrue($checker->isFresh(unserialize($resource), 2));
    }

    public function testGlobResourceIsCheckedAgainForACacheWrittenAfterItsLastCheck()
    {
        $checker = new SelfCheckingResourceChecker();
        $resource = serialize(new GlobResource($this->dir, '/*.txt', false));

        $this->assertTrue($checker->isFresh(unserialize($resource), 1));

        touch($this->dir.'/b.txt');

        $this->assertFalse($checker->isFresh(unserialize($resource), time() + 10));
    }
}
