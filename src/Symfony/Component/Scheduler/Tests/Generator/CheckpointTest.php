<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\Generator;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Lock;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\NoLock;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Exception\RuntimeException;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class CheckpointTest extends TestCase
{
    public function testWithoutLockAndWithoutState()
    {
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');
        $later = $now->modify('1 hour');
        $checkpoint = new Checkpoint('dummy');

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertSame($now, $checkpoint->time());
        $this->assertSame(-1, $checkpoint->index());

        $checkpoint->save($later, 7);

        $this->assertSame($later, $checkpoint->time());
        $this->assertSame(7, $checkpoint->index());

        $checkpoint->release($later, null);
    }

    public function testWithStateInitStateOnFirstAcquiring()
    {
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertEquals(-1, $checkpoint->index());
        $this->assertEquals([$now, -1, $now, $now, $now], $cache->get('cache', static fn (): array => []));
    }

    public function testWithStateLoadStateOnAcquiring()
    {
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $cache->get('cache', static fn (): array => [$now, 0], \INF);

        $this->assertTrue($checkpoint->acquire($startedAt = $now->modify('1 min')));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertEquals(0, $checkpoint->index());
        $this->assertEquals([$now, 0, $startedAt, $now, $startedAt], $cache->get('cache', static fn (): array => []));
    }

    public function testWithLockInitStateOnFirstAcquiring()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertEquals($now, $checkpoint->from());
        $this->assertEquals(-1, $checkpoint->index());
        $this->assertTrue($lock->isAcquired());
    }

    public function testWithLockLoadStateOnAcquiring()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->save($now, 0);

        $this->assertTrue($checkpoint->acquire($now->modify('1 min')));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertEquals($now, $checkpoint->from());
        $this->assertEquals(0, $checkpoint->index());
        $this->assertTrue($lock->isAcquired());
    }

    public function testWithLockCannotAcquireIfAlreadyAcquired()
    {
        $concurrentLock = new Lock(new Key('locked'), $store = new InMemoryStore(), autoRelease: false);
        $concurrentLock->acquire();
        $this->assertTrue($concurrentLock->isAcquired());

        $lock = new Lock(new Key('locked'), $store, autoRelease: false);
        $checkpoint = new Checkpoint('locked', $lock);
        $this->assertFalse($checkpoint->acquire(new \DateTimeImmutable()));
    }

    public function testWithCacheSave()
    {
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');
        $checkpoint->acquire($startedAt = $now->modify('-1 hour'));
        $checkpoint->save($now, 3);

        $this->assertSame($now, $checkpoint->time());
        $this->assertSame(3, $checkpoint->index());
        $this->assertSame($startedAt, $checkpoint->from());
        $this->assertEquals([$now, 3, $startedAt, $now, $startedAt], $cache->get('cache', static fn (): array => []));
    }

    public function testWithLockSave()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($startTime = $now->modify('-1 hour'));
        $checkpoint->save($now, 3);

        $this->assertSame($now, $checkpoint->time());
        $this->assertSame(3, $checkpoint->index());
        $this->assertSame($startTime, $checkpoint->from());
    }

    public function testWithLockAndCacheSave()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock, $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($startTime = $now->modify('-1 hour'));
        $checkpoint->save($now, 3);

        $this->assertSame($now, $checkpoint->time());
        $this->assertSame(3, $checkpoint->index());
        $this->assertEquals([$now, 3, $startTime, $now, $startTime], $cache->get('dummy', static fn (): array => []));
    }

    public function testWithCacheFullCycle()
    {
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $cache->get('cache', static fn (): array => [$now->modify('-1 min'), 3], \INF);

        $acquired = $checkpoint->acquire($now);
        $lastTime = $checkpoint->time();
        $lastIndex = $checkpoint->index();
        $checkpoint->save($now, 0);
        $checkpoint->release($now, null);

        $this->assertTrue($acquired);
        $this->assertEquals($now->modify('-1 min'), $lastTime);
        $this->assertSame(3, $lastIndex);
        $this->assertEquals($now, $checkpoint->time());
        $this->assertSame(0, $checkpoint->index());
        $this->assertEquals([$now, 0, $now, $now, $now], $cache->get('cache', static fn (): array => []));
    }

    public function testWithLockResetStateAfterLockedAcquiring()
    {
        $concurrentLock = new Lock(new Key('locked'), $store = new InMemoryStore(), autoRelease: false);
        $concurrentLock->acquire();
        $this->assertTrue($concurrentLock->isAcquired());

        $lock = new Lock(new Key('locked'), $store, autoRelease: false);
        $checkpoint = new Checkpoint('locked', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->save($now->modify('-2 min'), 0);
        $checkpoint->acquire($now->modify('-1 min'));

        $concurrentLock->release();

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertEquals(-1, $checkpoint->index());
        $this->assertTrue($lock->isAcquired());
        $this->assertFalse($concurrentLock->isAcquired());
    }

    public function testWithLockResetStateAfterLockedAcquiringCache()
    {
        $concurrentLock = new Lock(new Key('locked'), $store = new InMemoryStore(), autoRelease: false);
        $concurrentLock->acquire();
        $this->assertTrue($concurrentLock->isAcquired());

        $lock = new Lock(new Key('locked'), $store, autoRelease: false);
        $checkpoint = new Checkpoint('locked', $lock, $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->save($savedTime = $now->modify('-2 min'), $savedIndex = 0);
        $checkpoint->acquire($now->modify('-1 min'));

        $two = new Checkpoint('locked', $lock, $cache);

        $concurrentLock->release();

        $this->assertTrue($two->acquire($now));
        $this->assertEquals($savedTime, $two->time());
        $this->assertEquals($savedIndex, $two->index());
        $this->assertTrue($lock->isAcquired());
        $this->assertFalse($concurrentLock->isAcquired());
    }

    public function testWithCacheThrowsWhenStateCannotBeSaved()
    {
        $cache = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        };
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to save the "cache" scheduler checkpoint');

        $checkpoint->acquire(new \DateTimeImmutable('2020-02-20 20:20:20Z'));
    }

    public function testWithCacheInterfaceThrowsWhenStateCannotBeSaved()
    {
        $cache = new class implements CacheInterface {
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                $save = true;
                $metadata = [ItemInterface::METADATA_SAVE_FAILED => true];

                return $callback((new ArrayAdapter())->getItem($key), $save);
            }

            public function delete(string $key): bool
            {
                return true;
            }
        };
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to save the "cache" scheduler checkpoint');

        $checkpoint->acquire(new \DateTimeImmutable('2020-02-20 20:20:20Z'));
    }

    public function testWithCacheKeepStateWhenCacheIsCleared()
    {
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($startTime = $now->modify('-1 hour'));
        $checkpoint->save($savedTime = $now->modify('-1 min'), 3);
        $cache->clear();

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertEquals($savedTime, $checkpoint->time());
        $this->assertSame(3, $checkpoint->index());
        $this->assertEquals($startTime, $checkpoint->from());
        $this->assertEquals([$savedTime, 3, $startTime, $savedTime, $startTime], $cache->get('cache', static fn (): array => []));
    }

    public function testWithLockAndCacheResetStateWhenCacheIsClearedAfterLockedAcquiring()
    {
        $concurrentLock = new Lock(new Key('locked'), $store = new InMemoryStore(), autoRelease: false);
        $concurrentLock->acquire();

        $lock = new Lock(new Key('locked'), $store, autoRelease: false);
        $checkpoint = new Checkpoint('locked', $lock, $cache = new ArrayAdapter());
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->save($now->modify('-2 min'), 0);
        $this->assertFalse($checkpoint->acquire($now->modify('-1 min')));

        $concurrentLock->release();
        $cache->clear();

        $this->assertTrue($checkpoint->acquire($now));
        $this->assertEquals($now, $checkpoint->time());
        $this->assertSame(-1, $checkpoint->index());

        $checkpoint->save($savedTime = $now->modify('+1 min'), 0);
        $cache->clear();

        $this->assertTrue($checkpoint->acquire($now->modify('+2 min')));
        $this->assertEquals($savedTime, $checkpoint->time());
        $this->assertSame(0, $checkpoint->index());
    }

    public function testWithLockKeepLock()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-1 min'));
        $checkpoint->release($now, $now->modify('1 min'));

        $this->assertTrue($lock->isAcquired());
    }

    public function testWithLockReleaseLock()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-1 min'));
        $checkpoint->release($now, null);

        $this->assertFalse($lock->isAcquired());
    }

    public function testWithLockRefreshLock()
    {
        $lock = $this->createMock(LockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('getRemainingLifetime')->willReturn(120.0);
        $lock->expects($this->once())->method('refresh')->with(120.0 + 60.0);
        $lock->expects($this->never())->method('release');

        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-10 sec'));
        $checkpoint->release($now, $now->modify('60 sec'));
    }

    public function testWithLockNoRefreshWhenLockExpired()
    {
        $lock = $this->createMock(LockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('getRemainingLifetime')->willReturn(-190.0);
        $lock->expects($this->never())->method('refresh');
        $lock->expects($this->never())->method('release');

        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-10 min'));
        $checkpoint->release($now, $now->modify('60 sec'));
    }

    public function testWithLockNoRefreshWhenLockExpiredBeforeADistantRun()
    {
        $lock = $this->createMock(LockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('getRemainingLifetime')->willReturn(-1.0);
        $lock->expects($this->never())->method('refresh');
        $lock->expects($this->never())->method('release');

        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-10 min'));
        $checkpoint->release($now, $now->modify('1 hour'));
    }

    public function testWithLockNoRefreshWhenComputedTtlIsBelowOneSecond()
    {
        $lock = $this->createMock(LockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('getRemainingLifetime')->willReturn(0.4);
        $lock->expects($this->never())->method('refresh');
        $lock->expects($this->never())->method('release');

        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now->modify('-10 sec'));
        $checkpoint->release($now, $now->modify('500 ms'));
    }

    public function testWithLockFullCycle()
    {
        $lock = new Lock(new Key('lock'), new InMemoryStore());
        $checkpoint = new Checkpoint('dummy', $lock);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->save($now->modify('-1 min'), 3);

        $acquired = $checkpoint->acquire($now);
        $lastTime = $checkpoint->time();
        $lastIndex = $checkpoint->index();
        $checkpoint->save($now, 0);
        $checkpoint->release($now, null);

        $this->assertTrue($acquired);
        $this->assertEquals($now->modify('-1 min'), $lastTime);
        $this->assertSame(3, $lastIndex);
        $this->assertEquals($now, $checkpoint->time());
        $this->assertSame(0, $checkpoint->index());
        $this->assertFalse($lock->isAcquired());
    }

    public function testCheckpointOverridesPoolDefaultLifetime()
    {
        $cache = new ArrayAdapter(1);
        $checkpoint = new Checkpoint('cache', new NoLock(), $cache);
        $now = new \DateTimeImmutable('2020-02-20 20:20:20Z');

        $checkpoint->acquire($now);
        $checkpoint->save($now, 5);

        $expiry = $cache->getItem('cache')->getMetadata()[ItemInterface::METADATA_EXPIRY] ?? null;
        $this->assertGreaterThan(time() + 365 * 86400, $expiry);
    }

    public function testWithCacheKeepTimesThatHappenTwiceWhenClocksGoBack()
    {
        // 01:30 EST in New York and 02:30 CEST in Paris: these wall-clock times happen twice on those days
        foreach (['America/New_York' => '2026-11-01 06:30:00', 'Europe/Paris' => '2026-10-25 00:30:00'] as $timezone => $utcTime) {
            $time = (new \DateTimeImmutable($utcTime, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($timezone));
            $cache = new ArrayAdapter();
            (new Checkpoint('cache', new NoLock(), $cache))->acquire($time);

            $checkpoint = new Checkpoint('cache', new NoLock(), $cache);
            $this->assertTrue($checkpoint->acquire($time));
            $this->assertSame($time->format('Y-m-d H:i:s T e'), $checkpoint->time()->format('Y-m-d H:i:s T e'));
            $this->assertSame($time->format('Y-m-d H:i:s T e'), $checkpoint->from()->format('Y-m-d H:i:s T e'));
        }
    }

    public function testWithCacheStateIsCompatibleWithOlderVersions()
    {
        $cache = new ArrayAdapter();
        $time = new \DateTimeImmutable('2026-06-01 09:30:00', new \DateTimeZone('America/New_York'));
        $from = new \DateTimeImmutable('2026-05-01 10:00:00', new \DateTimeZone('Europe/Paris'));
        $cache->get('cache', static fn (): array => [$time, 3, $from], \INF);

        $checkpoint = new Checkpoint('cache', new NoLock(), $cache);
        $this->assertTrue($checkpoint->acquire(new \DateTimeImmutable('2026-06-01 13:31:00Z')));
        $this->assertSame('2026-06-01 09:30:00 America/New_York', $checkpoint->time()->format('Y-m-d H:i:s e'));
        $this->assertSame(3, $checkpoint->index());
        $this->assertSame('2026-05-01 10:00:00 Europe/Paris', $checkpoint->from()->format('Y-m-d H:i:s e'));

        // older versions read only the first three elements
        $checkpoint->save(new \DateTimeImmutable('2026-06-01 10:30:00', new \DateTimeZone('America/New_York')), 0);
        [$savedTime, $savedIndex, $savedFrom] = $cache->get('cache', static fn (): array => []);
        $this->assertSame('2026-06-01 10:30:00 America/New_York', $savedTime->format('Y-m-d H:i:s e'));
        $this->assertSame(0, $savedIndex);
        $this->assertSame('2026-05-01 10:00:00 Europe/Paris', $savedFrom->format('Y-m-d H:i:s e'));
    }
}
