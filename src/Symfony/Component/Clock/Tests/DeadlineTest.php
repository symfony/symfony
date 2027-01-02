<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Clock\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Deadline;
use Symfony\Component\Clock\Exception\DeadlineExceededException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class DeadlineTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testUsesTheGlobalClockByDefault()
    {
        $clock = self::mockTime();
        $deadline = Deadline::after(15);
        $clock->sleep(10);

        self::assertSame(5.0, $deadline->remaining());
    }

    public function testSequentialOperationsShareTheSameBudget()
    {
        $clock = new MockClock();
        $deadline = Deadline::after(30, $clock);
        $budgets = [];

        foreach ([10, 10, 20, 10] as $limit) {
            $step = $deadline->withTimeout($limit);
            $budgets[] = $step->remaining();
            $clock->sleep($step->remaining());
        }

        self::assertSame([10.0, 10.0, 10.0, 0.0], $budgets);
        self::assertTrue($deadline->isExpired());
    }

    public function testChildrenCanOnlyShortenTheirOwnBudget()
    {
        $clock = new MockClock();
        $parent = Deadline::after(30, $clock);
        $clock->sleep(25);
        $first = $parent->withTimeout(2);
        $second = $parent->withTimeout(10);

        $clock->sleep(1);
        self::assertSame(1.0, $first->withTimeout(10)->remaining());
        self::assertSame(4.0, $second->remaining());
        self::assertSame(4.0, $parent->remaining());

        $clock->sleep(2);
        self::assertSame(0.0, $first->remaining());
        self::assertTrue($first->withTimeout(5)->isExpired());
        self::assertFalse($second->isExpired());
    }

    public function testExpiresAtTheExactMicrosecond()
    {
        $clock = new MockClock('2026-01-01 12:00:00.999999 UTC');
        $deadline = Deadline::after(0.000002, $clock);
        $clock->sleep(0.000001);
        self::assertSame(0.000001, $deadline->remaining());
        $deadline->throwIfExpired();

        $clock->sleep(0.000001);
        self::assertSame(0.0, $deadline->remaining());
        $this->expectException(DeadlineExceededException::class);
        $deadline->throwIfExpired();
    }

    public function testFractionalSecondsAcrossTheDaylightSavingTransition()
    {
        $clock = new MockClock('2026-03-29 01:59:59.500000 Europe/Paris');
        $deadline = Deadline::after(1.000001, $clock);
        self::assertSame(1.000001, $deadline->remaining());
        self::assertSame(1.000001, Deadline::after(1.0000019, $clock)->remaining());

        $clock->sleep(1);
        self::assertSame(0.000001, $deadline->remaining());
    }

    public function testZeroAndSubMicrosecondBudgetsExpireImmediately()
    {
        self::assertTrue(Deadline::after(0)->isExpired());
        self::assertTrue(Deadline::after(0.0000009, new MockClock())->isExpired());
    }

    #[DataProvider('provideInvalidDurations')]
    public function testRejectsInvalidDurations(float $seconds)
    {
        $this->expectException(\InvalidArgumentException::class);
        Deadline::after($seconds, new MockClock());
    }

    public static function provideInvalidDurations(): iterable
    {
        yield [-0.1];
        yield [\INF];
        yield [-\INF];
        yield [\NAN];
        yield [\PHP_FLOAT_MAX];
    }

    public function testCannotSerializeLocalDeadline()
    {
        $this->expectException(\LogicException::class);
        serialize(Deadline::after(5));
    }
}
