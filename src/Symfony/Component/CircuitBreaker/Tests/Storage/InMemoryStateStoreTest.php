<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CircuitBreaker\CircuitBreaker;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\CircuitBreaker\Storage\InMemoryStateStore;
use Symfony\Component\Clock\MockClock;

class InMemoryStateStoreTest extends TestCase
{
    public function testCloneCannotCompleteAnOriginalPermit()
    {
        $store = new InMemoryStateStore(1);
        $permit = $store->acquire();
        $clone = clone $store;
        $clone->complete($permit, Outcome::Failure);
        $store->complete($permit, Outcome::Failure);

        $this->assertRejected($store);
        $this->assertSame('ok', (new CircuitBreaker($clone))->execute(static fn () => 'ok'));
    }

    public function testCloneDoesNotWaitForAnOriginalProbe()
    {
        $store = new InMemoryStateStore(1, 10, 5, $clock = new MockClock());
        $store->complete($store->acquire(), Outcome::Failure);
        $clock->sleep(10);
        $probe = $store->acquire();
        $clone = clone $store;

        $clone->complete($clone->acquire(), Outcome::Success);
        $this->assertRejected($store);
        $store->complete($probe, Outcome::Success);
    }

    public function testCountsConsecutiveFailuresInCompletionOrder()
    {
        $store = new InMemoryStateStore(2);
        $first = $store->acquire();
        $second = $store->acquire();
        $store->complete($second, Outcome::Failure);
        $store->complete($first, Outcome::Success);
        $store->complete($second, Outcome::Failure);
        $store->complete((new InMemoryStateStore())->acquire(), Outcome::Failure);
        $store->complete($store->acquire(), Outcome::Failure);
        $store->complete($store->acquire(), Outcome::Ignored);
        $store->complete($store->acquire(), Outcome::Failure);

        $this->assertRejected($store);
    }

    public function testOnlyOneProbeIsAdmittedAndOldOperationsCannotCloseTheCircuit()
    {
        $store = new InMemoryStateStore(1, 10, 5, $clock = new MockClock());
        $late = $store->acquire();
        $store->complete($store->acquire(), Outcome::Failure);
        $store->complete($late, Outcome::Success);
        $clock->sleep(9);
        $this->assertRejected($store);
        $clock->sleep(1);
        $probe = $store->acquire();
        $this->assertRejected($store);
        $store->complete($probe, Outcome::Failure);
        $clock->sleep(9);
        $this->assertRejected($store);
        $clock->sleep(1);
        $store->complete($store->acquire(), Outcome::Ignored);
        $store->complete($store->acquire(), Outcome::Success);

        $this->assertSame('ok', (new CircuitBreaker($store))->execute(static fn () => 'ok'));
    }

    public function testExpiredProbeCannotAffectItsReplacement()
    {
        $store = new InMemoryStateStore(1, 10, 5, $clock = new MockClock());
        $store->complete($store->acquire(), Outcome::Failure);
        $clock->sleep(10);
        $expired = $store->acquire();
        $clock->sleep(5);
        $store->complete($expired, Outcome::Failure);
        $abandoned = $store->acquire();
        $clock->sleep(5);
        $probe = $store->acquire();
        $store->complete($abandoned, Outcome::Success);
        $this->assertRejected($store);
        $store->complete($probe, Outcome::Success);
        $store->complete($probe, Outcome::Failure);

        $this->assertSame(1, (new CircuitBreaker($store))->execute(static fn () => 1));
    }

    public function testSynchronousFailuresOpenTheSharedCircuit()
    {
        $store = new InMemoryStateStore(1);
        $exception = new \RuntimeException('Unavailable');
        try {
            (new CircuitBreaker($store))->execute(static fn () => throw $exception);
        } catch (\RuntimeException $e) {
        }
        $this->assertSame($exception, $e);

        $this->assertRejected($store);
        $this->assertSame(1, (new CircuitBreaker(new InMemoryStateStore()))->execute(static fn () => 1));
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptions(int $threshold, int $timeout, int $lease)
    {
        $this->expectException(\InvalidArgumentException::class);
        new InMemoryStateStore($threshold, $timeout, $lease);
    }

    public static function invalidOptions(): iterable
    {
        yield [0, 1, 1];
        yield [1, -1, 1];
        yield [1, 1, 0];
    }

    private function assertRejected(InMemoryStateStore $store): void
    {
        try {
            $store->acquire();
            $this->fail('The circuit should reject this call.');
        } catch (CircuitOpenException) {
            $this->addToAssertionCount(1);
        }
    }
}
