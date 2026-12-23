<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Semaphore\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\Bulkhead;
use Symfony\Component\Semaphore\Exception\BulkheadFullException;
use Symfony\Component\Semaphore\Exception\BulkheadReleaseException;
use Symfony\Component\Semaphore\Exception\InvalidArgumentException;
use Symfony\Component\Semaphore\Exception\RuntimeException;
use Symfony\Component\Semaphore\Exception\SemaphoreStorageException;
use Symfony\Component\Semaphore\PersistingStoreInterface;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

class BulkheadTest extends TestCase
{
    public function testNestedCallsUseSeparateSlots()
    {
        $factory = new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore())));
        $bulkhead = new Bulkhead($factory, 'api', 2);

        $result = $bulkhead->execute(static function () use ($bulkhead) {
            return $bulkhead->execute(static function () use ($bulkhead) {
                try {
                    $bulkhead->execute(static fn () => self::fail('The third operation must not run.'));
                } catch (BulkheadFullException) {
                    return 'full';
                }
            });
        });

        self::assertSame('full', $result);
        self::assertTrue($factory->createSemaphore('api', 2, 2)->acquire());
    }

    public function testReleasesSlotWhenCallbackThrows()
    {
        $factory = new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore())));
        $bulkhead = new Bulkhead($factory, 'api', 1);
        $failure = new \Error('Operation failed.');

        try {
            $bulkhead->execute(static fn () => throw $failure);
            self::fail('The callback error must reach the caller.');
        } catch (\Error $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(42, $bulkhead->execute(static fn () => 42));
    }

    public function testStoreFailureIsNotSaturation()
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->expects($this->once())->method('save')->with($this->anything(), 45.0)->willThrowException($failure = new SemaphoreStorageException('Store unavailable.'));
        $store->expects($this->never())->method('delete');

        try {
            (new Bulkhead(new SemaphoreFactory($store), 'api', 1, 45))->execute(static fn () => self::fail('The operation must not run.'));
            self::fail('The store error must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testReleaseFailureAfterSuccessReportsThatTheOperationCompleted()
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->expects($this->once())->method('delete')->willThrowException($failure = new \Error('Release failed.'));
        $store->expects($this->never())->method('exists');

        try {
            (new Bulkhead(new SemaphoreFactory($store), 'api', 1))->execute(static fn () => 42);
            self::fail('The release error must reach the caller.');
        } catch (BulkheadReleaseException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testCallbackFailureTakesPrecedenceOverReleaseAndLoggingFailures()
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->expects($this->once())->method('delete')->willThrowException($releaseFailure = new \Error('Release failed.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), ['resource' => 'api', 'exception' => $releaseFailure])->willThrowException(new \RuntimeException('Logging failed.'));
        $bulkhead = new Bulkhead(new SemaphoreFactory($store), 'api', 1, 45, $logger);

        $failure = new \LogicException('Operation failed.');
        try {
            $bulkhead->execute(static fn () => throw $failure);
            self::fail('The callback exception must reach the caller.');
        } catch (\LogicException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testReleaseFailureWithoutLoggerIsReportedAsAWarning()
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->expects($this->once())->method('delete')->willThrowException(new \Error('Release failed.'));
        $bulkhead = new Bulkhead(new SemaphoreFactory($store), 'api', 1);

        $warning = '';
        set_error_handler(static function (int $type, string $message) use (&$warning) {
            $warning = $message;
        }, \E_USER_WARNING);

        try {
            $bulkhead->execute(static fn () => throw new \LogicException('Operation failed.'));
            self::fail('The callback exception must reach the caller.');
        } catch (\LogicException $e) {
            self::assertSame('Operation failed.', $e->getMessage());
            self::assertStringContainsString('Release failed.', $warning);
        } finally {
            restore_error_handler();
        }
    }

    public function testRejectsInvalidLimit()
    {
        $this->expectException(InvalidArgumentException::class);
        new Bulkhead(new SemaphoreFactory($this->createStub(PersistingStoreInterface::class)), 'api', 0);
    }

    public function testRejectsInvalidLifetime()
    {
        $this->expectException(InvalidArgumentException::class);
        new Bulkhead(new SemaphoreFactory($this->createStub(PersistingStoreInterface::class)), 'api', 1, 0);
    }
}
