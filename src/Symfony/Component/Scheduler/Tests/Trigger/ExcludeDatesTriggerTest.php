<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\Trigger;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Component\Scheduler\Trigger\ExcludeDatesTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

class ExcludeDatesTriggerTest extends TestCase
{
    public function testConsecutiveDatesKeepTheNextMidnight()
    {
        $trigger = new ExcludeDatesTrigger(new PeriodicalTrigger(1), ['2027-01-02', '2027-01-01', '2027-01-01']);
        $this->assertEquals(new \DateTimeImmutable('2027-01-03T00:00:00Z'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-31T23:59:59Z')));
    }

    #[TestWith(['2024-03-31', '2024-03-30T22:00:00Z', '2024-03-31T22:00:00Z'])]
    #[TestWith(['2024-10-27', '2024-10-26T21:00:00Z', '2024-10-27T23:00:00Z'])]
    public function testLocalDateAcrossClockChanges(string $date, string $from, string $expected)
    {
        $trigger = new ExcludeDatesTrigger(new PeriodicalTrigger(3600), [$date], new \DateTimeZone('Europe/Paris'));
        $next = $trigger->getNextRunDate(new \DateTimeImmutable($from));

        $this->assertEquals(new \DateTimeImmutable($expected), $next);
        $this->assertSame('Z', $next->getTimezone()->getName());
    }

    public function testLastHourOfTheExcludedDayIsRepeated()
    {
        $inner = $this->createMock(TriggerInterface::class);
        $inner->expects($this->exactly(2))->method('getNextRunDate')->willReturnCallback(static fn (\DateTimeImmutable $run) => $run->modify('+1 microsecond'));
        $trigger = new ExcludeDatesTrigger($inner, ['2024-04-06'], new \DateTimeZone('America/Santiago'));

        $this->assertEquals(new \DateTimeImmutable('2024-04-07T04:00:00Z'), $trigger->getNextRunDate(new \DateTimeImmutable('2024-04-06T12:00:00Z')));
    }

    public function testDateOrderAndDuplicatesDoNotChangeTheDescription()
    {
        $inner = new PeriodicalTrigger(60);
        $trigger = new ExcludeDatesTrigger($inner, ['2024-03-01', '2024-02-29', '2024-03-01']);

        $this->assertSame((string) $inner.', excluding 2024-02-29, 2024-03-01', (string) $trigger);
    }

    public function testEmptyListKeepsTheInnerTrigger()
    {
        $inner = new PeriodicalTrigger(60);
        $trigger = new ExcludeDatesTrigger($inner, []);
        $run = new \DateTimeImmutable('2024-01-01T12:00:00Z');

        $this->assertSame((string) $inner, (string) $trigger);
        $this->assertEquals($run->modify('+1 minute'), $trigger->getNextRunDate($run));
    }

    public function testInnerTriggerMustAdvance()
    {
        $date = new \DateTimeImmutable('2024-02-29T01:00:00Z');
        $inner = $this->createStub(TriggerInterface::class);
        $inner->method('getNextRunDate')->willReturn($date, $date, null);
        $trigger = new ExcludeDatesTrigger($inner, ['2024-02-29']);

        $this->expectException(LogicException::class);
        $trigger->getNextRunDate(new \DateTimeImmutable('2024-02-28T00:00:00Z'));
    }

    public function testNoRunLeft()
    {
        $inner = $this->createMock(TriggerInterface::class);
        $inner->expects($this->exactly(2))->method('getNextRunDate')->willReturn(new \DateTimeImmutable('2024-02-29T01:00:00Z'), null);
        $trigger = new ExcludeDatesTrigger($inner, ['2024-02-29']);

        $this->assertNull($trigger->getNextRunDate(new \DateTimeImmutable('2024-02-28T00:00:00Z')));
    }

    #[TestWith(['2023-02-29'])]
    #[TestWith(['2024-1-2'])]
    #[TestWith(['tomorrow'])]
    public function testInvalidDate(string $date)
    {
        $this->expectException(InvalidArgumentException::class);
        new ExcludeDatesTrigger(new PeriodicalTrigger(60), [$date]);
    }
}
