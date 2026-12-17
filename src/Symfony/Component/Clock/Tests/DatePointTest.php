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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class DatePointTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testDatePoint()
    {
        self::mockTime('2010-01-28 15:00:00 UTC');

        $date = new DatePoint();
        $this->assertSame('2010-01-28 15:00:00 UTC', $date->format('Y-m-d H:i:s e'));

        $date = new DatePoint('+1 day Europe/Paris');
        $this->assertSame('2010-01-29 16:00:00 Europe/Paris', $date->format('Y-m-d H:i:s e'));

        $date = new DatePoint('2022-01-28 15:00:00 Europe/Paris');
        $this->assertSame('2022-01-28 15:00:00 Europe/Paris', $date->format('Y-m-d H:i:s e'));
    }

    #[DataProvider('provideDatetimeStrings')]
    public function testNativeClockGivesSameResultAsReferenceDate(string $datetime, ?string $timezone)
    {
        Clock::set(new NativeClock('Europe/Madrid'));
        $timezone = null === $timezone ? null : new \DateTimeZone($timezone);

        $before = new DatePoint($datetime, $timezone, new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid')));
        $date = new DatePoint($datetime, $timezone);
        $after = new DatePoint($datetime, $timezone, new \DateTimeImmutable('now', new \DateTimeZone('Europe/Madrid')));

        $this->assertSame($before->getTimezone()->getName(), $date->getTimezone()->getName());
        $this->assertGreaterThanOrEqual($before, $date);
        $this->assertLessThanOrEqual($after, $date);
    }

    public static function provideDatetimeStrings(): iterable
    {
        foreach ([null, 'America/New_York'] as $timezone) {
            yield ['now', $timezone];
            yield ['+1 day', $timezone];
            yield ['+90 minutes', $timezone];
            yield ['2024-01-01', $timezone];
            yield ['2024-01-01 10:00', $timezone];
            yield ['2024-03-31 02:30', $timezone];
            yield ['10:00', $timezone];
            yield ['tomorrow', $timezone];
            yield ['midnight', $timezone];
            yield ['noon', $timezone];
            yield ['yesterday 14:00', $timezone];
            yield ['first day of next month', $timezone];
            yield ['last monday', $timezone];
            yield ['2024-01-01 10:00 Europe/Paris', $timezone];
            yield ['now Asia/Tokyo', $timezone];
            yield ['+1 day Asia/Tokyo', $timezone];
            yield ['10:00 Asia/Tokyo', $timezone];
            yield ['+1 hour +05:00', $timezone];
            yield ['2024-01-01T10:00:00+05:00', $timezone];
            yield ['@1700000000', $timezone];
        }
    }

    #[TestWith(['Europe/Paris', '2016-10-30', '02:30'])]
    #[TestWith(['Australia/Sydney', '2016-04-03', '02:30'])]
    #[TestWith(['America/New_York', '2016-11-06', '01:30'])]
    public function testNativeClockGivesSameResultAsReferenceDateInFallBackHour(string $timezone, string $day, string $time)
    {
        Clock::set(new NativeClock());
        $timezone = new \DateTimeZone($timezone);

        // a date relative to today that falls in the repeated hour of a past fall-back day
        $datetime = \sprintf('-%d days %s', (new \DateTimeImmutable($day, $timezone))->diff(new \DateTimeImmutable('today', $timezone))->days, $time);

        $expected = new DatePoint($datetime, $timezone, new \DateTimeImmutable('now', $timezone));

        $this->assertSame($expected->format('Y-m-d H:i:sP'), (new DatePoint($datetime, $timezone))->format('Y-m-d H:i:sP'));
    }

    public function testEmptyStringIsRejectedWithNativeClock()
    {
        Clock::set(new NativeClock());

        $this->expectException(\DateMalformedStringException::class);

        new DatePoint('');
    }

    public function testUsesTimezoneOfGlobalNativeClock()
    {
        Clock::set(new NativeClock('Asia/Tokyo'));

        $this->assertSame('Asia/Tokyo', (new DatePoint())->getTimezone()->getName());
        $this->assertSame('Asia/Tokyo', (new DatePoint('+1 day'))->getTimezone()->getName());
        $this->assertSame('UTC', (new DatePoint('now', new \DateTimeZone('UTC')))->getTimezone()->getName());
    }

    public function testNowWithNativeClock()
    {
        Clock::set(new NativeClock('Asia/Tokyo'));

        $before = new \DateTimeImmutable();
        $date = new DatePoint();
        $after = new \DateTimeImmutable();

        $this->assertSame('Asia/Tokyo', $date->getTimezone()->getName());
        $this->assertGreaterThanOrEqual($before, $date);
        $this->assertLessThanOrEqual($after, $date);

        $this->assertSame('UTC', (new DatePoint('now', new \DateTimeZone('UTC')))->getTimezone()->getName());
    }

    #[TestWith(['2016-10-30 02:30:00+02:00', 'now', '2016-10-30 00:30:00 UTC'])]
    #[TestWith(['2016-10-30 02:30:01+02:00', '+1 second', '2016-10-30 00:30:00 UTC'])]
    #[TestWith(['2016-10-30 02:30:00+01:00', 'now', '2016-10-30 01:30:00 UTC'])]
    #[TestWith(['2016-10-30 02:30:01+01:00', '+1 second', '2016-10-30 01:30:00 UTC'])]
    #[TestWith(['2016-10-30 02:30:00+01:00', '2016-10-30 02:30', '2016-07-14 12:00:00 UTC'])]
    #[TestWith(['2016-10-30 02:30:00+02:00', '2016-10-30 02:30 Europe/Paris', '2016-01-14 12:00:00 UTC'])]
    #[TestWith(['2016-11-06 01:30:00-04:00', 'now', '2016-11-06 05:30:00 UTC', 'America/New_York'])]
    #[TestWith(['2016-11-06 01:30:01-04:00', '+1 second', '2016-11-06 05:30:00 UTC', 'America/New_York'])]
    #[TestWith(['2016-11-06 01:30:00-05:00', 'now', '2016-11-06 06:30:00 UTC', 'America/New_York'])]
    #[TestWith(['2016-11-06 01:30:01-05:00', '+1 second', '2016-11-06 06:30:00 UTC', 'America/New_York'])]
    public function testFallBackHourWithReference(string $expected, string $datetime, string $reference, string $timezone = 'Europe/Paris')
    {
        $timezone = new \DateTimeZone($timezone);

        $date = new DatePoint($datetime, $timezone, new \DateTimeImmutable($reference));
        $this->assertSame($expected, $date->format('Y-m-d H:i:sP'));

        self::mockTime(new \DateTimeImmutable($reference));

        $date = new DatePoint($datetime, $timezone);
        $this->assertSame($expected, $date->format('Y-m-d H:i:sP'));
    }

    #[TestWith(['2016-11-06 05:30:00 UTC'])]
    #[TestWith(['2016-11-06 06:30:00 UTC'])]
    public function testFallBackHourWithTimezoneThatCannotBeParsedInString(string $reference)
    {
        if (!\in_array('US/Eastern', \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            $this->markTestSkipped('Timezone "US/Eastern" is not available in the current timezone database.');
        }

        $date = new DatePoint('now', new \DateTimeZone('US/Eastern'), new \DateTimeImmutable($reference));

        $this->assertSame('2016-11-06 01:30:00 US/Eastern', $date->format('Y-m-d H:i:s e'));
    }

    public function testCreateFromFormat()
    {
        $date = DatePoint::createFromFormat('Y-m-d H:i:s', '2010-01-28 15:00:00');

        $this->assertInstanceOf(DatePoint::class, $date);
        $this->assertSame('2010-01-28 15:00:00', $date->format('Y-m-d H:i:s'));

        $this->expectException(\DateMalformedStringException::class);
        $this->expectExceptionMessage('A four digit year could not be found');
        DatePoint::createFromFormat('Y-m-d H:i:s', 'Bad Date');
    }

    #[DataProvider('provideValidTimestamps')]
    public function testCreateFromTimestamp(int|float $timestamp, string $expected)
    {
        $date = DatePoint::createFromTimestamp($timestamp);

        $this->assertInstanceOf(DatePoint::class, $date);
        $this->assertSame($expected, $date->format('Y-m-d\TH:i:s.uP'));
    }

    public static function provideValidTimestamps(): iterable
    {
        yield 'positive integer' => [1359188516, '2013-01-26T08:21:56.000000+00:00'];
        yield 'positive float' => [1359188516.123456, '2013-01-26T08:21:56.123456+00:00'];
        yield 'positive integer-ish float' => [1359188516.0, '2013-01-26T08:21:56.000000+00:00'];
        yield 'zero as integer' => [0, '1970-01-01T00:00:00.000000+00:00'];
        yield 'zero as float' => [0.0, '1970-01-01T00:00:00.000000+00:00'];
        yield 'negative integer' => [-100, '1969-12-31T23:58:20.000000+00:00'];
        yield 'negative float' => [-100.123456, '1969-12-31T23:58:19.876544+00:00'];
        yield 'negative integer-ish float' => [-100.0, '1969-12-31T23:58:20.000000+00:00'];
    }

    #[DataProvider('provideOutOfRangeFloatTimestamps')]
    public function testCreateFromTimestampWithFloatOutOfRange(float $timestamp)
    {
        $this->expectException(\DateRangeError::class);
        $this->expectExceptionMessage('DateTimeImmutable::createFromTimestamp(): Argument #1 ($timestamp) must be a finite number between');
        DatePoint::createFromTimestamp($timestamp);
    }

    public static function provideOutOfRangeFloatTimestamps(): iterable
    {
        yield 'too large (positive)' => [1e20];
        yield 'too large (negative)' => [-1e20];
        yield 'NaN' => [\NAN];
        yield 'infinity' => [\INF];
    }

    public function testModify()
    {
        $date = new DatePoint('2010-01-28 15:00:00');
        $date = $date->modify('+1 day');

        $this->assertInstanceOf(DatePoint::class, $date);
        $this->assertSame('2010-01-29 15:00:00', $date->format('Y-m-d H:i:s'));

        $this->expectException(\DateMalformedStringException::class);
        $this->expectExceptionMessage('Failed to parse time string (Bad Date)');
        $_ = $date->modify('Bad Date');
    }

    public function testMicrosecond()
    {
        $date = new DatePoint('2010-01-28 15:00:00.123456');

        $this->assertSame('2010-01-28 15:00:00.123456', $date->format('Y-m-d H:i:s.u'));

        $date = $date->setMicrosecond(789);

        $this->assertSame('2010-01-28 15:00:00.000789', $date->format('Y-m-d H:i:s.u'));
        $this->assertSame(789, $date->getMicrosecond());

        $this->expectException(\DateRangeError::class);
        $this->expectExceptionMessage('DatePoint::setMicrosecond(): Argument #1 ($microsecond) must be between 0 and 999999, 1000000 given');
        $_ = $date->setMicrosecond(1000000);
    }

    public function testNoDiscard()
    {
        $methods = [];

        foreach ((new \ReflectionClass(DatePoint::class))->getMethods() as $method) {
            if ($method->getAttributes('NoDiscard')) {
                $methods[] = $method->name;
            }
        }

        sort($methods);

        $this->assertSame(['add', 'modify', 'setDate', 'setISODate', 'setMicrosecond', 'setTime', 'setTimestamp', 'setTimezone', 'sub'], $methods);
    }

    #[TestWith(['2024-04-01 00:00:00.000000', '2024-04'])]
    #[TestWith(['2024-04-09 00:00:00.000000', '2024-04-09'])]
    #[TestWith(['2024-04-09 03:00:00.000000', '2024-04-09 03:00'])]
    #[TestWith(['2024-04-09 00:00:00.123456', '2024-04-09 00:00:00.123456'])]
    public function testTimeDefaultsToMidnight(string $expected, string $datetime)
    {
        $date = new \DateTimeImmutable($datetime);
        $this->assertSame($expected, $date->format('Y-m-d H:i:s.u'));

        $date = new DatePoint($datetime);
        $this->assertSame($expected, $date->format('Y-m-d H:i:s.u'));
    }

    #[TestWith(['2016-09-08 01:00:00.000000', '2016-09-08 +1 hour'])]
    #[TestWith(['2016-09-07 23:00:00.000000', '2016-09-08 -1 hour'])]
    #[TestWith(['2016-09-09 12:00:00.000000', '2016-09-08 +36 hours'])]
    #[TestWith(['2016-09-08 01:00:00.000000', '+1 hour 2016-09-08'])]
    #[TestWith(['2016-09-01 01:00:00.000000', '2016-09 +1 hour'])]
    #[TestWith(['2018-11-04 01:00:00.000000', '2018-11-04', 'America/Sao_Paulo'])]
    #[TestWith(['2016-09-08 10:30:00.000000', '2016-09-08T1030'])]
    #[TestWith(['2016-09-09 10:30:00.000000', '2016-09-08 t1030 +1 day'])]
    public function testTimeDefaultsToMidnightWithReference(string $expected, string $datetime, string $timezone = 'UTC')
    {
        $timezone = new \DateTimeZone($timezone);

        $date = new \DateTimeImmutable($datetime, $timezone);
        $this->assertSame($expected, $date->format('Y-m-d H:i:s.u'));

        $date = new DatePoint($datetime, $timezone, new \DateTimeImmutable('2024-01-10 22:20:02.654321', $timezone));
        $this->assertSame($expected, $date->format('Y-m-d H:i:s.u'));
    }

    #[TestWith(['3000-01-01 00:00:00.000000', '3000-01-01'])]
    #[TestWith(['1800-01-01 00:00:00.000000', '1800-01-01'])]
    #[TestWith(['3000-01-01 10:00:00.000000', '10:00', '3000-01-01 05:06:07.123456'])]
    #[TestWith(['3000-01-01 10:30:00.000000', 't1030', '3000-01-01 05:06:07.123456'])]
    #[TestWith(['1800-01-01 10:30:00.000000', 't1030', '1800-01-01 05:06:07.123456'])]
    #[TestWith(['3000-01-02 05:06:07.123456', '+1 day', '3000-01-01 05:06:07.123456'])]
    public function testDatesOutsideThe32BitTimestampRange(string $expected, string $datetime, ?string $reference = null)
    {
        $timezone = new \DateTimeZone('UTC');
        $date = new DatePoint($datetime, $timezone, null !== $reference ? new \DateTimeImmutable($reference, $timezone) : null);

        $this->assertSame($expected, $date->format('Y-m-d H:i:s.u'));
    }

    #[TestWith(['3000-01-01 00:00:00.000000', '3000-01-01'])]
    #[TestWith(['1800-01-01 00:00:00.000000', '1800-01-01'])]
    public function testDatesOutsideThe32BitTimestampRangeWithNativeClock(string $expected, string $datetime)
    {
        Clock::set(new NativeClock('UTC'));

        $this->assertSame($expected, (new DatePoint($datetime))->format('Y-m-d H:i:s.u'));
    }
}
