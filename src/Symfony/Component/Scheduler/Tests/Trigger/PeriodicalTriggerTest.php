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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

class PeriodicalTriggerTest extends TestCase
{
    #[DataProvider('provideForConstructor')]
    public function testConstructor(PeriodicalTrigger $trigger, bool $optimizable = true)
    {
        $run = new \DateTimeImmutable('2922-02-22 12:34:00+00:00');

        $this->assertSame('2922-02-23 13:34:00+01:00', $trigger->getNextRunDate($run)->format('Y-m-d H:i:sP'));

        // test that we are using the fast algorithm for short period of time
        $p = new \ReflectionProperty($trigger, 'intervalInSeconds');
        $this->assertSame($optimizable, 0.0 !== $p->getValue($trigger));
    }

    public function testIsoIntervalWithDaysOrMonthsFollowsTheCalendar()
    {
        $from = new \DateTimeImmutable('2026-03-28 09:00:00', new \DateTimeZone('Europe/Paris'));
        $this->assertSame('2026-03-29 09:00:00+02:00', (new PeriodicalTrigger('P1D', $from))->getNextRunDate($from)->format('Y-m-d H:i:sP'));

        $from = new \DateTimeImmutable('2026-02-01 09:00:00', new \DateTimeZone('Europe/Paris'));
        $this->assertSame('2026-03-01 09:00:00+01:00', (new PeriodicalTrigger('P1M', $from))->getNextRunDate($from)->format('Y-m-d H:i:sP'));
    }

    #[DataProvider('provideCalendarIntervals')]
    public function testCalendarIntervalKeepsTheWallClockTimeAfterANonexistentTime(string|\DateInterval $interval)
    {
        $from = new \DateTimeImmutable('2026-03-27 02:30:00', new \DateTimeZone('Europe/Paris'));
        $trigger = new PeriodicalTrigger($interval, $from);

        $runs = [];
        $run = $from;
        for ($i = 0; $i < 5; ++$i) {
            $runs[] = ($run = $trigger->getNextRunDate($run))->format('Y-m-d H:i:sP');
        }

        // 2026-03-29 02:30 does not exist in Europe/Paris: that run is moved to 03:30, the next ones are not
        $this->assertSame([
            '2026-03-28 02:30:00+01:00',
            '2026-03-29 03:30:00+02:00',
            '2026-03-30 02:30:00+02:00',
            '2026-03-31 02:30:00+02:00',
            '2026-04-01 02:30:00+02:00',
        ], $runs);
    }

    public static function provideCalendarIntervals(): iterable
    {
        yield ['P1D'];
        yield ['1 day'];
        yield [new \DateInterval('P1D')];
    }

    #[DataProvider('provideCalendarIntervalsAcrossClockChanges')]
    public function testCalendarIntervalAcrossClockChanges(string $interval, string $from, ?string $until, array $expected)
    {
        $timezone = new \DateTimeZone('Europe/Paris');
        $from = new \DateTimeImmutable($from, $timezone);
        $trigger = new PeriodicalTrigger($interval, $from, null === $until ? new \DateTimeImmutable('3000-01-01') : new \DateTimeImmutable($until, $timezone));

        $runs = [];
        $run = $from;
        for ($i = 0; $i < \count($expected); ++$i) {
            $runs[] = ($run = $trigger->getNextRunDate($run))?->format('Y-m-d H:i:sP');
            if (null === $run) {
                break;
            }
        }

        $this->assertSame($expected, $runs);
    }

    public static function provideCalendarIntervalsAcrossClockChanges(): iterable
    {
        yield 'week, nonexistent time' => ['P1W', '2026-03-22 02:30:00', null, [
            '2026-03-29 03:30:00+02:00',
            '2026-04-05 02:30:00+02:00',
            '2026-04-12 02:30:00+02:00',
        ]];

        yield 'months, nonexistent time' => ['P3M', '2025-12-29 02:30:00', null, [
            '2026-03-29 03:30:00+02:00',
            '2026-06-29 02:30:00+02:00',
            '2026-09-29 02:30:00+02:00',
        ]];

        yield 'day, repeated time keeps the first occurrence' => ['P1D', '2026-10-24 02:30:00', null, [
            '2026-10-25 02:30:00+02:00',
            '2026-10-26 02:30:00+01:00',
        ]];

        yield 'week, repeated time keeps the first occurrence' => ['P1W', '2026-10-18 02:30:00', null, [
            '2026-10-25 02:30:00+02:00',
            '2026-11-01 02:30:00+01:00',
        ]];

        yield 'until before the moved run' => ['P1D', '2026-03-27 02:30:00', '2026-03-29 03:00:00', [
            '2026-03-28 02:30:00+01:00',
            null,
        ]];

        yield 'until inside the repeated hour, after the first occurrence' => ['P1D', '2026-10-24 02:30:00', '2026-10-25 02:15:00+01:00', [
            '2026-10-25 02:30:00+02:00',
            null,
        ]];

        yield 'until after the moved run' => ['P1D', '2026-03-27 02:30:00', '2026-03-29 03:31:00', [
            '2026-03-28 02:30:00+01:00',
            '2026-03-29 03:30:00+02:00',
            null,
        ]];
    }

    public function testCalendarIntervalPreservesMicrosecondsDuringARepeatedHour()
    {
        $from = new \DateTimeImmutable('2026-10-24 02:30:00.123456', new \DateTimeZone('Europe/Paris'));
        $until = new \DateTimeImmutable('2026-10-25 01:00:00 UTC');
        $trigger = new PeriodicalTrigger('P1D', $from, $until);

        $this->assertSame('2026-10-25 02:30:00.123456+02:00', $trigger->getNextRunDate($from)?->format('Y-m-d H:i:s.uP'));
    }

    public function testCalendarIntervalWhenAWholeLocalDayDoesNotExist()
    {
        // Pacific/Apia skipped 2011-12-30: the runs of 12-30 and 12-31 are the same instant
        $from = new \DateTimeImmutable('2011-12-29 10:00:00', new \DateTimeZone('Pacific/Apia'));
        $trigger = new PeriodicalTrigger('P1D', $from);

        $this->assertSame('2011-12-31 10:00:00+14:00', $trigger->getNextRunDate($from)->format('Y-m-d H:i:sP'));
        $this->assertSame('2011-12-31 10:00:00+14:00', $trigger->getNextRunDate($from->modify('+23 hours'))->format('Y-m-d H:i:sP'));
        $this->assertSame('2012-01-01 10:00:00+14:00', $trigger->getNextRunDate(new \DateTimeImmutable('2011-12-31 10:00:00+14:00'))->format('Y-m-d H:i:sP'));
        $this->assertSame('2026-01-02 10:00:00+13:00', (new PeriodicalTrigger('P1D', new \DateTimeImmutable('2011-01-01 10:00:00', new \DateTimeZone('Pacific/Apia'))))->getNextRunDate(new \DateTimeImmutable('2026-01-01 10:00:00', new \DateTimeZone('Pacific/Apia')))->format('Y-m-d H:i:sP'));
    }

    public function testNoRunWhenTheEndDateIsNotAfterTheStartDate()
    {
        $from = new \DateTimeImmutable('2026-03-27 02:30:00', new \DateTimeZone('Europe/Paris'));
        $run = $from->modify('-3 days');

        $this->assertNull((new PeriodicalTrigger('P1D', $from, $from))->getNextRunDate($run));
        $this->assertNull((new PeriodicalTrigger('P1D', $from, $from->modify('-1 day')))->getNextRunDate($run));
    }

    public function testMultiUnitIntervalDoesNotDriftAcrossDstChange()
    {
        $from = new \DateTimeImmutable('2026-10-25 00:00:00', new \DateTimeZone('Europe/Paris'));
        $trigger = new PeriodicalTrigger('1 hour 30 minutes', $from);

        $run = $trigger->getNextRunDate($from);
        $this->assertSame('2026-10-25 01:30:00+02:00', $run->format('Y-m-d H:i:sP'));

        $run = $trigger->getNextRunDate($run);
        $this->assertSame('2026-10-25 02:00:00+01:00', $run->format('Y-m-d H:i:sP'));
    }

    public static function provideForConstructor(): iterable
    {
        $from = new \DateTimeImmutable($now = '2022-02-22 13:34:00+01:00');
        $until = new \DateTimeImmutable($farFuture = '3000-01-01');

        yield [new PeriodicalTrigger(86400, $from, $until)];
        yield [new PeriodicalTrigger('86400', $from, $until)];
        yield [new PeriodicalTrigger('1 day', $from, $until), false];
        yield [new PeriodicalTrigger('24 hours', $from, $until)];
        yield [new PeriodicalTrigger('1440 minutes', $from, $until)];
        yield [new PeriodicalTrigger('86400 seconds', $from, $until)];
        yield [new PeriodicalTrigger('1day', $from, $until), false];
        yield [new PeriodicalTrigger('24hours', $from, $until)];
        yield [new PeriodicalTrigger('1440minutes', $from, $until)];
        yield [new PeriodicalTrigger('86400seconds', $from, $until)];
        yield [new PeriodicalTrigger('23 hours 59 minutes 60 seconds', $from, $until)];
        yield [new PeriodicalTrigger('P1D', $from, $until), false];
        yield [new PeriodicalTrigger('PT24H', $from, $until)];
        yield [new PeriodicalTrigger('PT1440M', $from, $until)];
        yield [new PeriodicalTrigger('PT86400S', $from, $until)];
        yield [new PeriodicalTrigger(new \DateInterval('P1D'), $now, $farFuture), false];
        yield [new PeriodicalTrigger(new \DateInterval('P1D'), $now), false];
    }

    #[DataProvider('getInvalidIntervals')]
    public function testInvalidInterval($interval, $expectedExceptionMessage)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);

        new PeriodicalTrigger($interval, $now = new \DateTimeImmutable(), $now->modify('1 day'));
    }

    public static function getInvalidIntervals(): iterable
    {
        yield ['wrong', 'Unknown or bad format (wrong) at position 0 (w): The timezone could not be found in the database'];
        yield ['3600.5', 'Unknown or bad format (3600.5) at position 5 (5): Unexpected character'];
        yield ['-3600', 'Unknown or bad format (-3600) at position 3 (0): Unexpected character'];
        yield [-3600, 'The "$interval" argument must be greater than zero.'];
        yield ['0', 'The "$interval" argument must be greater than zero.'];
        yield [0, 'The "$interval" argument must be greater than zero.'];
        yield [\NAN, 'The "$interval" argument must be greater than zero.'];
        yield [\INF, 'The "$interval" argument must be greater than zero.'];
        yield ['PT0S', 'The "$interval" argument must be greater than zero.'];
        yield ['P0D', 'The "$interval" argument must be greater than zero.'];
        yield ['0 seconds', 'The "$interval" argument must be greater than zero.'];
        yield [new \DateInterval('PT0S'), 'The "$interval" argument must be greater than zero.'];
    }

    #[DataProvider('provideForToString')]
    public function testToString(string $expected, PeriodicalTrigger $trigger)
    {
        $this->assertSame($expected, (string) $trigger);
    }

    public static function provideForToString()
    {
        $from = new \DateTimeImmutable('2022-02-22 13:34:00+00:00');
        $until = new \DateTimeImmutable('3000-01-01');

        yield ['every 20 seconds', new PeriodicalTrigger(20, $from, $until)];
        yield ['every 20 seconds', new PeriodicalTrigger('20', $from, $until)];
        yield ['every 2 seconds (PT2S)', new PeriodicalTrigger('PT2S', $from, $until)];
        yield ['every P1D', new PeriodicalTrigger('P1D', $from, $until)];
        yield ['every 20 seconds', new PeriodicalTrigger('20 seconds', $from, $until)];
        yield ['every 4 minutes 20 seconds', new PeriodicalTrigger('4 minutes 20 seconds', $from, $until)];
        yield ['every 2 hours', new PeriodicalTrigger('2 hours', $from, $until)];
        yield ['every 2 seconds', new PeriodicalTrigger(new \DateInterval('PT2S'), $from, $until)];
        yield ['DateInterval', new PeriodicalTrigger(new \DateInterval('P1D'), $from, $until)];
        yield ['last day of next month', new PeriodicalTrigger(\DateInterval::createFromDateString('last day of next month'), $from, $until)];
    }

    #[DataProvider('providerGetNextRunDates')]
    public function testGetNextRunDates(\DateTimeImmutable $from, TriggerInterface $trigger, array $expected, int $count)
    {
        $this->assertEquals($expected, $this->getNextRunDates($from, $trigger, $count));
    }

    public static function providerGetNextRunDates(): iterable
    {
        yield [
            new \DateTimeImmutable('2023-03-19 13:45'),
            self::createTrigger('next tuesday'),
            [
                new \DateTimeImmutable('2023-03-21 13:45:00'),
                new \DateTimeImmutable('2023-03-28 13:45:00'),
                new \DateTimeImmutable('2023-04-04 13:45:00'),
                new \DateTimeImmutable('2023-04-11 13:45:00'),
                new \DateTimeImmutable('2023-04-18 13:45:00'),
                new \DateTimeImmutable('2023-04-25 13:45:00'),
                new \DateTimeImmutable('2023-05-02 13:45:00'),
                new \DateTimeImmutable('2023-05-09 13:45:00'),
                new \DateTimeImmutable('2023-05-16 13:45:00'),
                new \DateTimeImmutable('2023-05-23 13:45:00'),
                new \DateTimeImmutable('2023-05-30 13:45:00'),
                new \DateTimeImmutable('2023-06-06 13:45:00'),
                new \DateTimeImmutable('2023-06-13 13:45:00'),
            ],
            20,
        ];

        yield [
            new \DateTimeImmutable('2023-03-19 13:45'),
            self::createTrigger('last day of next month'),
            [
                new \DateTimeImmutable('2023-04-30 13:45:00'),
                new \DateTimeImmutable('2023-05-31 13:45:00'),
            ],
            20,
        ];

        yield [
            new \DateTimeImmutable('2023-03-19 13:45'),
            self::createTrigger('first monday of next month'),
            [
                new \DateTimeImmutable('2023-04-03 13:45:00'),
                new \DateTimeImmutable('2023-05-01 13:45:00'),
                new \DateTimeImmutable('2023-06-05 13:45:00'),
            ],
            20,
        ];
    }

    #[DataProvider('provideNonMovingIntervals')]
    public function testThrowsWhenIntervalDoesNotMoveTheRunDateForward(string $interval, string $from, string $run)
    {
        $trigger = new PeriodicalTrigger($interval, new \DateTimeImmutable($from));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The interval of the "every %s" trigger does not move the run date forward. Consider using a cron expression instead.', $interval));

        $trigger->getNextRunDate(new \DateTimeImmutable($run));
    }

    public static function provideNonMovingIntervals(): iterable
    {
        yield 'weekday name matching the current day' => ['Monday', '2024-11-25 15:53:20', '2024-11-25 15:53:20'];
        yield 'weekday name stalling after one advance' => ['Monday', '2024-11-26 15:53:20', '2024-12-31 00:00:00'];
        yield 'backward-moving interval' => ['1 day ago', '2024-11-25 15:53:20', '2024-11-25 15:53:20'];
        yield 'comma-separated weekdays' => ['Monday, Thursday, Saturday', '2024-11-25 15:53:20', '2024-12-31 00:00:00'];
    }

    #[DataProvider('providerGetNextRunDateAgain')]
    public function testGetNextRunDateAgain(PeriodicalTrigger $trigger, \DateTimeImmutable $lastRun, ?\DateTimeImmutable $expected)
    {
        $this->assertEquals($expected, $trigger->getNextRunDate($lastRun));
    }

    public static function providerGetNextRunDateAgain(): iterable
    {
        $trigger = new PeriodicalTrigger(
            600,
            new \DateTimeImmutable('2020-02-20T02:00:00+02:00'),
            new \DateTimeImmutable('2020-02-20T03:00:00+02:00')
        );

        yield [
            $trigger,
            new \DateTimeImmutable('@0'),
            new \DateTimeImmutable('2020-02-20T02:00:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T01:40:00+02:00'),
            new \DateTimeImmutable('2020-02-20T02:00:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T01:59:00+02:00'),
            new \DateTimeImmutable('2020-02-20T02:00:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T02:00:00+02:00'),
            new \DateTimeImmutable('2020-02-20T02:10:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T02:05:00+02:00'),
            new \DateTimeImmutable('2020-02-20T02:10:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T02:49:59.999999+02:00'),
            new \DateTimeImmutable('2020-02-20T02:50:00+02:00'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T02:50:00+02:00'),
            null,
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T03:00:00+02:00'),
            null,
        ];

        $trigger = new PeriodicalTrigger(
            600,
            new \DateTimeImmutable('2020-02-20T02:00:00Z'),
            new \DateTimeImmutable('2020-02-20T03:01:00Z')
        );

        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T02:59:59.999999Z'),
            new \DateTimeImmutable('2020-02-20T03:00:00Z'),
        ];
        yield [
            $trigger,
            new \DateTimeImmutable('2020-02-20T03:00:00Z'),
            null,
        ];

        $trigger = new PeriodicalTrigger(
            600,
            new \DateTimeImmutable('2020-02-20T02:00:00Z'),
            new \DateTimeImmutable('2020-02-20T02:00:00Z')
        );

        yield 'from equals until, run more than one interval before from' => [
            $trigger,
            new \DateTimeImmutable('2020-02-20T01:40:00Z'),
            null,
        ];

        $trigger = new PeriodicalTrigger(
            600,
            new \DateTimeImmutable('2020-02-20T03:00:00Z'),
            new \DateTimeImmutable('2020-02-20T02:00:00Z')
        );

        yield 'from after until, run before until' => [
            $trigger,
            new \DateTimeImmutable('2020-02-20T01:40:00Z'),
            null,
        ];
    }

    public function testFloatInterval()
    {
        $from = new \DateTimeImmutable('2026-11-09 10:00:00', new \DateTimeZone('UTC'));

        $trigger = new PeriodicalTrigger(1.5, $from);
        $this->assertSame('every 1.5 seconds', (string) $trigger);
        $this->assertSame('10:00:01.500000', $trigger->getNextRunDate($from)->format('H:i:s.u'));

        $trigger = new PeriodicalTrigger(0.1, $from);
        $run = $from;
        for ($i = 0; $i < 10; ++$i) {
            $run = $trigger->getNextRunDate($run);
        }
        $this->assertSame('10:00:01.000000', $run->format('H:i:s.u'));
    }

    #[DataProvider('provideRelativeStarts')]
    public function testRelativeStartIsResolvedFromTheStartOfTheSchedule(string $interval, string $from, string $expected)
    {
        $trigger = new PeriodicalTrigger($interval, $from, '2026-06-01');
        $trigger->continue((new \DateTimeImmutable('2026-01-05 08:20:00'))->setTimezone(new \DateTimeZone('Asia/Tokyo')));

        $this->assertEquals(new \DateTimeImmutable($expected), $trigger->getNextRunDate(new \DateTimeImmutable('2026-01-05 09:00:00')));
    }

    public static function provideRelativeStarts(): iterable
    {
        yield 'time of day' => ['1 week', '09:00', '2026-01-12 09:00:00'];
        yield 'time of day, in seconds' => ['604800', '09:00', '2026-01-12 09:00:00'];
        yield 'day of the week' => ['1 week', 'next wednesday 09:00', '2026-01-07 09:00:00'];
        yield 'next day' => ['2 hours', 'tomorrow 09:00', '2026-01-06 09:00:00'];
        yield 'interval' => ['1 hour', '+2 hours', '2026-01-05 10:20:00'];
        yield 'now' => ['1 hour', 'now', '2026-01-05 09:20:00'];
        yield 'full date' => ['1 week', '2026-01-01 09:00', '2026-01-08 09:00:00'];
    }

    #[DataProvider('provideStartsOfTheCurrentDay')]
    public function testStartFollowsTheCurrentDay(string $interval, string $from, string $until)
    {
        $trigger = new PeriodicalTrigger($interval, $from, $until);
        // the schedule started before the last clock change
        $transitions = (new \DateTimeZone('Europe/Paris'))->getTransitions(time() - 366 * 86400, time());
        $trigger->continue(new \DateTimeImmutable('@'.(end($transitions)['ts'] - 86400)));

        $this->assertEquals(new \DateTimeImmutable($from), $trigger->getNextRunDate(new \DateTimeImmutable('midnight Europe/Paris')));
    }

    public static function provideStartsOfTheCurrentDay(): iterable
    {
        yield 'time of day with an interval of 24 hours' => ['24 hours', '09:00 Europe/Paris', '3000-01-01'];
        yield 'time window' => ['1 hour', '08:00 Europe/Paris', '20:00 Europe/Paris'];
        yield 'relative end' => ['1 hour', 'tomorrow 08:00 Europe/Paris', 'tomorrow 20:00 Europe/Paris'];
    }

    private static function createTrigger(string|int|\DateInterval $interval): PeriodicalTrigger
    {
        return new PeriodicalTrigger($interval, '2023-03-19 13:45', '2023-06-19');
    }

    private function getNextRunDates(\DateTimeImmutable $from, TriggerInterface $trigger, int $count = 1): array
    {
        $dates = [];
        $i = 0;
        $next = $from;
        while ($i++ < $count) {
            $next = $trigger->getNextRunDate($next);
            if (!$next) {
                break;
            }

            $dates[] = $next;
        }

        return $dates;
    }
}
