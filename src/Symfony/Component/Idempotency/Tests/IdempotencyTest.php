<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\OperationInProgressException;
use Symfony\Component\Idempotency\Exception\OutcomePersistenceException;
use Symfony\Component\Idempotency\Exception\StalePermitException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;
use Symfony\Component\Idempotency\FailureDisposition;
use Symfony\Component\Idempotency\Idempotency;
use Symfony\Component\Idempotency\IdempotencyKey;
use Symfony\Component\Idempotency\Storage\InMemoryStorage;
use Symfony\Component\Idempotency\Storage\StorageInterface;

class IdempotencyTest extends TestCase
{
    protected function createStorage(): StorageInterface
    {
        return new InMemoryStorage();
    }

    #[DataProvider('results')]
    public function testReplayDoesNotRunTheOperationAgain(mixed $result)
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $this->assertSame($result, $guard->execute($key, static fn () => $result));
        $this->assertSame($result, $guard->execute($key, static fn () => self::fail()));
        $this->assertSame(2, $guard->execute(new IdempotencyKey('other', 'order'), static fn () => 2));
    }

    public static function results(): iterable
    {
        yield [null];
        yield [false];
        yield [['id' => 42, 'items' => ['ok', 1.0]]];
    }

    public function testConcurrentClaimIsRejected()
    {
        $storage = $this->createStorage();
        $key = new IdempotencyKey('tenant', 'order');
        (new Idempotency($storage))->begin($key);
        $this->expectException(OperationInProgressException::class);
        (new Idempotency($storage))->execute($key, static fn () => self::fail());
    }

    public function testChangedFingerprintConflictsEvenAfterSafeFailure()
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $guard->fail($guard->begin($key), FailureDisposition::SafeToRetry);
        $this->expectException(IdempotencyConflictException::class);
        $guard->begin($key, 'different');
    }

    public function testRetryInvalidatesTheFirstPermit()
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $guard->fail($first = $guard->begin($key), FailureDisposition::SafeToRetry);
        $this->assertSame(42, $guard->execute($key, static fn () => 42));
        $this->expectException(StalePermitException::class);
        $guard->complete($first, 43);
    }

    public function testResultTtlStartsAtCompletion()
    {
        $guard = new Idempotency($this->createStorage(), 20, 10, $clock = new MockClock());
        $key = new IdempotencyKey('tenant', 'order');
        $permit = $guard->begin($key);
        $clock->sleep(15);
        $guard->complete($permit, 1);
        $clock->sleep(9);
        $this->assertSame(1, $guard->execute($key, static fn () => 2));
        $clock->sleep(1);
        $this->assertSame(2, $guard->execute($key, static fn () => 2, 'new'));
    }

    public function testAnExceptionDoesNotAuthorizeAnotherAttempt()
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $failure = new \RuntimeException('Lost reply');
        try {
            $guard->execute($key, static fn () => throw $failure);
        } catch (\RuntimeException $e) {
            $this->assertSame($failure, $e);
        }
        $this->expectException(UnknownOutcomeException::class);
        $guard->execute($key, static fn () => self::fail());
    }

    public function testEncodingFailureDoesNotReleaseClaim()
    {
        $guard = new Idempotency($this->createStorage(), 10, clock: $clock = new MockClock());
        $key = new IdempotencyKey('tenant', 'order');
        try {
            $guard->execute($key, static fn () => new \stdClass());
            $this->fail();
        } catch (OutcomePersistenceException $e) {
            $this->assertInstanceOf(\UnexpectedValueException::class, $e->getPrevious());
        }
        $clock->sleep(11);
        $this->expectException(UnknownOutcomeException::class);
        $guard->begin($key);
    }

    public function testReconciliationFencesTheOriginalWorkerAndLateDecisions()
    {
        $guard = new Idempotency($this->createStorage(), 10, clock: $clock = new MockClock());
        $key = new IdempotencyKey('tenant', 'order');
        $worker = $guard->begin($key);
        $clock->sleep(10);
        $version = $this->unknownVersion($guard, $key);
        $clock->sleep(90000);
        $this->assertSame($version, $this->unknownVersion($guard, $key));
        $guard->confirmResult($key, $version, null);
        try {
            $guard->complete($worker, 'late');
            $this->fail();
        } catch (StalePermitException) {
        }

        $this->assertNull($guard->execute($key, static fn () => self::fail()));
        $this->expectException(StalePermitException::class);
        $guard->allowRetry($key, $version);
    }

    public function testDecisionForEarlierAttemptCannotResolveAnotherUnknownOutcome()
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $guard->fail($guard->begin($key));
        $version = $this->unknownVersion($guard, $key);
        $guard->allowRetry($key, $version);
        $guard->fail($guard->begin($key));

        $this->expectException(StalePermitException::class);
        $guard->confirmResult($key, $version, 42);
    }

    public function testDifferentFingerprintConflictsBeforeReconciliation()
    {
        $guard = new Idempotency($this->createStorage());
        $key = new IdempotencyKey('tenant', 'order');
        $guard->fail($guard->begin($key, 'v1'));
        $this->expectException(IdempotencyConflictException::class);
        $guard->begin($key, 'v2');
    }

    private function unknownVersion(Idempotency $guard, IdempotencyKey $key): string
    {
        try {
            $guard->execute($key, static fn () => self::fail());
        } catch (UnknownOutcomeException $e) {
            return $e->version;
        }

        $this->fail('The previous attempt should require reconciliation.');
    }
}
