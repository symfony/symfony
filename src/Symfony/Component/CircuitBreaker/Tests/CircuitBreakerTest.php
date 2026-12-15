<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\CircuitBreaker\CircuitBreaker;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\FailureClassifierInterface;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\CircuitBreaker\Permit;
use Symfony\Component\CircuitBreaker\Storage\StateStoreInterface;

class CircuitBreakerTest extends TestCase
{
    public function testReturnsTheOperationResult(): void
    {
        $store = $this->createMock(StateStoreInterface::class);
        $store->method('acquire')->willReturn($permit = new Permit());
        $store->expects($this->once())->method('complete')->with($this->identicalTo($permit), Outcome::Success);

        $this->assertSame(42, (new CircuitBreaker($store))->execute(static fn () => 42));
    }

    public function testIgnoredExceptionIsRethrown(): void
    {
        $store = $this->createMock(StateStoreInterface::class);
        $store->method('acquire')->willReturn($permit = new Permit());
        $store->expects($this->once())->method('complete')->with($this->identicalTo($permit), Outcome::Ignored);
        $exception = new \DomainException();
        $classifier = $this->createMock(FailureClassifierInterface::class);
        $classifier->expects($this->once())->method('isFailure')->with($this->identicalTo($exception))->willReturn(false);

        try {
            (new CircuitBreaker($store, $classifier))->execute(static fn () => throw $exception);
        } catch (\DomainException $e) {
        }
        $this->assertSame($exception, $e);
    }

    public function testRejectionDoesNotRunOrCompleteTheOperation(): void
    {
        $store = $this->createMock(StateStoreInterface::class);
        $store->method('acquire')->willThrowException(new CircuitOpenException());
        $store->expects($this->never())->method('complete');

        $this->expectException(CircuitOpenException::class);
        (new CircuitBreaker($store))->execute(static fn () => self::fail('Unexpected call.'));
    }
}
