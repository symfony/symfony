<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\BlockingSharedLockStoreInterface;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Lock;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockStoreInterface;
use Symfony\Component\Lock\Store\ExpiringStoreTrait;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class LockTest extends TestCase
{
    public function testAcquireNoBlocking()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('save');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquire(false));
    }

    public function testAcquireNoBlockingWithPersistingStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('save');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquire(false));
    }

    public function testAcquireBlockingWithPersistingStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('save');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquire(true));
    }

    public function testAcquireBlockingRetryWithPersistingStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createStub(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->method('save')
            ->willReturnCallback(static function () {
                if (1 === random_int(0, 1)) {
                    return;
                }
                throw new LockConflictedException('boom');
            });
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquire(true));
    }

    public function testAcquireReturnsFalse()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('save')
            ->willThrowException(new LockConflictedException());
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertFalse($lock->acquire(false));
    }

    public function testAcquireReturnsFalseStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('save')
            ->willThrowException(new LockConflictedException());
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertFalse($lock->acquire(false));
    }

    public function testAcquireBlockingWithBlockingStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(BlockingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->never())
            ->method('save');
        $store
            ->expects($this->once())
            ->method('waitAndSave');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquire(true));
    }

    public function testAcquireSetsTtl()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('save');
        $store
            ->expects($this->once())
            ->method('putOffExpiration')
            ->with($key, 10);
        $store
            ->method('exists')
            ->willReturn(true, false);

        $lock->acquire();
    }

    public function testRefresh()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('putOffExpiration')
            ->with($key, 10);
        $store
            ->method('exists')
            ->willReturn(true, false);

        $lock->refresh();
    }

    public function testRefreshCustom()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('putOffExpiration')
            ->with($key, 20);
        $store
            ->method('exists')
            ->willReturn(true, false);

        $lock->refresh(20);
    }

    public function testIsAquired()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->exactly(2))
            ->method('exists')
            ->with($key)
            ->willReturn(true, false);

        $this->assertTrue($lock->isAcquired());
    }

    public function testRelease()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key);

        $store
            ->expects($this->once())
            ->method('exists')
            ->with($key)
            ->willReturn(false);

        $lock->release();
    }

    public function testReleaseStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key);

        $store
            ->expects($this->once())
            ->method('exists')
            ->with($key)
            ->willReturn(false);

        $lock->release();
    }

    public function testReleaseOnDestruction()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(BlockingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->method('exists')
            ->willReturn(true, false);

        $store
            ->expects($this->once())
            ->method('delete')
        ;

        $lock->acquire(false);
        unset($lock);
    }

    public function testNoAutoReleaseWhenNotConfigured()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(BlockingStoreInterface::class);
        $lock = new Lock($key, $store, 10, false);

        $store
            ->method('exists')
            ->willReturn(true, false);

        $store
            ->expects($this->never())
            ->method('delete')
        ;

        $lock->acquire(false);
        unset($lock);
    }

    public function testReleaseOnDestructionAfterFailedPromotion()
    {
        $store = new InMemoryStore();
        $resource = __METHOD__;
        $lock = new Lock(new Key($resource), $store);
        $other = new Lock(new Key($resource), $store);

        $this->assertTrue($lock->acquireRead());
        $this->assertTrue($other->acquireRead());
        $this->assertFalse($lock->acquire());

        unset($lock);

        $this->assertTrue($other->acquire());
    }

    public function testReleaseOnDestructionAfterFailedDemotion()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(SharedLockStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->method('saveRead')
            ->willThrowException(new LockConflictedException());
        $store
            ->method('exists')
            ->willReturn(true, false);
        $store
            ->expects($this->once())
            ->method('delete');

        $this->assertTrue($lock->acquire());
        $this->assertFalse($lock->acquireRead());

        unset($lock);
    }

    #[TestWith(['acquire', 'acquireRead'])]
    #[TestWith(['acquireRead', 'acquire'])]
    #[Group('time-sensitive')]
    public function testFailedAcquireKeepsTheLifetimeOfTheLockThatIsHeld(string $first, string $second)
    {
        $store = new class implements SharedLockStoreInterface {
            public bool $conflict = false;

            public function save(Key $key): void
            {
                $key->reduceLifetime(300);

                if ($this->conflict) {
                    throw new LockConflictedException();
                }
            }

            public function saveRead(Key $key): void
            {
                $this->save($key);
            }

            public function delete(Key $key): void
            {
            }

            public function exists(Key $key): bool
            {
                return !$key->isExpired();
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $key->reduceLifetime($ttl);
            }
        };
        $lock = new Lock(new Key(__METHOD__), $store, 10, false);

        $this->assertTrue($lock->$first());
        sleep(4);
        $store->conflict = true;
        $this->assertFalse($lock->$second());

        $this->assertEqualsWithDelta(6, $lock->getRemainingLifetime(), 0.1);
        sleep(7);
        $this->assertTrue($lock->isExpired());
    }

    public function testReleaseThrowsExceptionWhenDeletionFail()
    {
        $this->expectException(LockReleasingException::class);
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key)
            ->willThrowException(new \RuntimeException('Boom'));

        $store
            ->expects($this->never())
            ->method('exists')
            ->with($key)
            ->willReturn(true);

        $lock->release();
    }

    public function testReleaseThrowsExceptionWhenExistsFail()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key);

        $previous = new \RuntimeException('Connection lost');
        $store
            ->expects($this->once())
            ->method('exists')
            ->with($key)
            ->willThrowException($previous);

        try {
            $lock->release();
            $this->fail('A LockReleasingException should have been thrown.');
        } catch (LockReleasingException $e) {
            $this->assertSame($previous, $e->getPrevious());
        }
    }

    public function testReleaseThrowsExceptionIfNotWellDeleted()
    {
        $this->expectException(LockReleasingException::class);
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key);

        $store
            ->expects($this->once())
            ->method('exists')
            ->with($key)
            ->willReturn(true);

        $lock->release();
    }

    public function testReleaseThrowsAndLog()
    {
        $this->expectException(LockReleasingException::class);
        $key = new Key(__METHOD__);
        $store = $this->createMock(PersistingStoreInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $lock = new Lock($key, $store, 10, true);
        $lock->setLogger($logger);

        $logger->expects($this->atLeastOnce())
            ->method('notice')
            ->with('Failed to release the "{resource}" lock.', ['resource' => $key]);

        $store
            ->expects($this->once())
            ->method('delete')
            ->with($key);

        $store
            ->expects($this->once())
            ->method('exists')
            ->with($key)
            ->willReturn(true);

        $lock->release();
    }

    public function testSuccessReleaseLog()
    {
        $key = new Key((string) random_int(100, 1000));
        $store = new InMemoryStore();
        $logger = new class extends AbstractLogger {
            private array $logs = [];

            public function log($level, $message, array $context = []): void
            {
                $this->logs[] = [
                    $level,
                    (string) $message,
                    $context,
                ];
            }

            public function logs(): array
            {
                return $this->logs;
            }
        };
        $lock = new Lock($key, $store, 10, true);
        $lock->setLogger($logger);
        $lock->release();

        $this->assertSame([['debug', 'Successfully released the "{resource}" lock.', ['resource' => $key]]], $logger->logs());
    }

    #[DataProvider('provideExpiredDates')]
    public function testExpiration($ttls, $expected)
    {
        $key = new Key(__METHOD__);
        $store = $this->createStub(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        foreach ($ttls as $ttl) {
            if (null === $ttl) {
                $key->resetLifetime();
            } else {
                $key->reduceLifetime($ttl);
            }
        }
        $this->assertSame($expected, $lock->isExpired());
    }

    #[DataProvider('provideExpiredDates')]
    public function testExpirationStoreInterface($ttls, $expected)
    {
        $key = new Key(__METHOD__);
        $store = $this->createStub(PersistingStoreInterface::class);
        $lock = new Lock($key, $store, 10);

        foreach ($ttls as $ttl) {
            if (null === $ttl) {
                $key->resetLifetime();
            } else {
                $key->reduceLifetime($ttl);
            }
        }
        $this->assertSame($expected, $lock->isExpired());
    }

    public static function provideExpiredDates()
    {
        yield [[-0.1], true];
        yield [[0.1, -0.1], true];
        yield [[-0.1, 0.1], true];

        yield [[], false];
        yield [[0.1], false];
        yield [[-0.1, null], false];
    }

    public function testAcquireReadNoBlockingWithSharedLockStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(SharedLockStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('saveRead');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquireRead(false));
    }

    #[Group('time-sensitive')]
    public function testAcquireReadTwiceWithExpiration()
    {
        $key = new Key(__METHOD__);
        $store = new class implements PersistingStoreInterface {
            use ExpiringStoreTrait;
            private array $keys = [];
            private int $initialTtl = 30;

            public function save(Key $key): void
            {
                $key->reduceLifetime($this->initialTtl);
                $this->keys[spl_object_id($key)] = $key;
                $this->checkNotExpired($key);
            }

            public function delete(Key $key): void
            {
                unset($this->keys[spl_object_id($key)]);
            }

            public function exists(Key $key): bool
            {
                return isset($this->keys[spl_object_id($key)]);
            }

            public function putOffExpiration(Key $key, $ttl): void
            {
                $key->reduceLifetime($ttl);
                $this->checkNotExpired($key);
            }
        };
        $ttl = 1;
        $lock = new Lock($key, $store, $ttl);

        $this->assertTrue($lock->acquireRead());
        $lock->release();
        sleep($ttl + 1);
        $this->assertTrue($lock->acquireRead());
        $lock->release();
    }

    #[Group('time-sensitive')]
    public function testAcquireTwiceWithExpiration()
    {
        $key = new Key(__METHOD__);
        $store = new class implements PersistingStoreInterface {
            use ExpiringStoreTrait;
            private array $keys = [];
            private int $initialTtl = 30;

            public function save(Key $key): void
            {
                $key->reduceLifetime($this->initialTtl);
                $this->keys[spl_object_id($key)] = $key;
                $this->checkNotExpired($key);
            }

            public function delete(Key $key): void
            {
                unset($this->keys[spl_object_id($key)]);
            }

            public function exists(Key $key): bool
            {
                return isset($this->keys[spl_object_id($key)]);
            }

            public function putOffExpiration(Key $key, $ttl): void
            {
                $key->reduceLifetime($ttl);
                $this->checkNotExpired($key);
            }
        };
        $ttl = 1;
        $lock = new Lock($key, $store, $ttl);

        $this->assertTrue($lock->acquire());
        $lock->release();
        sleep($ttl + 1);
        $this->assertTrue($lock->acquire());
        $lock->release();
    }

    public function testAcquireReadBlockingWithBlockingSharedLockStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(BlockingSharedLockStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('waitAndSaveRead');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquireRead(true));
    }

    public function testAcquireReadBlockingWithSharedLockStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createStub(SharedLockStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->method('saveRead')
            ->willReturnCallback(static function () {
                if (1 === random_int(0, 1)) {
                    return;
                }
                throw new LockConflictedException('boom');
            });
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquireRead(true));
    }

    public function testAcquireReadBlockingWithBlockingLockStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createMock(BlockingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->expects($this->once())
            ->method('waitAndSave');
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquireRead(true));
    }

    public function testAcquireReadBlockingWithPersistingStoreInterface()
    {
        $key = new Key(__METHOD__);
        $store = $this->createStub(PersistingStoreInterface::class);
        $lock = new Lock($key, $store);

        $store
            ->method('save')
            ->willReturnCallback(static function () {
                if (1 === random_int(0, 1)) {
                    return;
                }
                throw new LockConflictedException('boom');
            });
        $store
            ->method('exists')
            ->willReturn(true, false);

        $this->assertTrue($lock->acquireRead(true));
    }

    public function testAcquireBlockingResetsLifetimeOnRetry()
    {
        $key = new Key(__METHOD__);
        $store = new class implements PersistingStoreInterface {
            use ExpiringStoreTrait;
            private array $keys = [];
            private int $attempts = 0;

            public function save(Key $key): void
            {
                $key->reduceLifetime(0.15);
                if (++$this->attempts < 3) {
                    throw new LockConflictedException();
                }
                $this->keys[spl_object_id($key)] = $key;
                $this->checkNotExpired($key);
            }

            public function delete(Key $key): void
            {
                unset($this->keys[spl_object_id($key)]);
            }

            public function exists(Key $key): bool
            {
                return isset($this->keys[spl_object_id($key)]);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $key->reduceLifetime($ttl);
                $this->checkNotExpired($key);
            }
        };
        $lock = new Lock($key, $store, 0.15);

        $this->assertTrue($lock->acquire(true));
        $this->assertFalse($lock->isExpired());
        $lock->release();
    }

    public function testAcquireReadBlockingResetsLifetimeOnRetry()
    {
        $key = new Key(__METHOD__);
        $store = new class implements SharedLockStoreInterface {
            use ExpiringStoreTrait;
            private array $keys = [];
            private int $attempts = 0;

            public function save(Key $key): void
            {
                $this->saveRead($key);
            }

            public function saveRead(Key $key): void
            {
                $key->reduceLifetime(0.15);
                if (++$this->attempts < 3) {
                    throw new LockConflictedException();
                }
                $this->keys[spl_object_id($key)] = $key;
                $this->checkNotExpired($key);
            }

            public function delete(Key $key): void
            {
                unset($this->keys[spl_object_id($key)]);
            }

            public function exists(Key $key): bool
            {
                return isset($this->keys[spl_object_id($key)]);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $key->reduceLifetime($ttl);
                $this->checkNotExpired($key);
            }
        };
        $lock = new Lock($key, $store, 0.15);

        $this->assertTrue($lock->acquireRead(true));
        $this->assertFalse($lock->isExpired());
        $lock->release();
    }
}
