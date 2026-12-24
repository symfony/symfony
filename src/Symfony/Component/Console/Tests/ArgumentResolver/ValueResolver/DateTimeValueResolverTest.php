<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\ArgumentResolver\ValueResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\DateTimeValueResolver;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\MapDateTime;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

class DateTimeValueResolverTest extends TestCase
{
    private readonly string $defaultTimezone;

    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
    }

    public static function getTimeZones()
    {
        yield ['UTC', false];
        yield ['Pacific/Honolulu', false];
        yield ['America/Toronto', false];
        yield ['UTC', true];
        yield ['Pacific/Honolulu', true];
        yield ['America/Toronto', true];
    }

    public static function getClasses()
    {
        yield [\DateTimeInterface::class];
        yield [\DateTime::class];
        yield [\DateTimeImmutable::class];
        yield [FooDateTime::class];
    }

    public function testUnsupportedArgument()
    {
        $resolver = new DateTimeValueResolver();
        $input = new ArrayInput(['created-at' => 'now'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (string $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $this->assertSame([], $resolver->resolve('createdAt', $input, $member));
    }

    #[DataProvider('getTimeZones')]
    public function testFullDate(string $timezone, bool $withClock)
    {
        date_default_timezone_set($withClock ? 'UTC' : $timezone);
        $resolver = new DateTimeValueResolver($withClock ? new MockClock('now', $timezone) : null);

        $input = new ArrayInput(['created-at' => '2012-07-21 00:00:00'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (\DateTimeImmutable $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertSame($timezone, $results[0]->getTimezone()->getName(), 'Default timezone');
        $this->assertEquals('2012-07-21 00:00:00', $results[0]->format('Y-m-d H:i:s'));
    }

    #[DataProvider('getTimeZones')]
    public function testUnixTimestamp(string $timezone, bool $withClock)
    {
        date_default_timezone_set($withClock ? 'UTC' : $timezone);
        $resolver = new DateTimeValueResolver($withClock ? new MockClock('now', $timezone) : null);

        $input = new ArrayInput(['created-at' => '989541720'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (\DateTimeImmutable $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertSame('+00:00', $results[0]->getTimezone()->getName(), 'Timestamps are UTC');
        $this->assertEquals('2001-05-11 00:42:00', $results[0]->format('Y-m-d H:i:s'));
    }

    #[DataProvider('provideZeroValues')]
    public function testZeroValue(string|int $value, bool $nullable, bool $withClock, ?string $format, string $expected, string $expectedTimezone)
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver($withClock ? new MockClock('2022-02-20 22:20:02', 'Pacific/Honolulu') : null);

        $input = new ArrayInput(['created-at' => $value], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $type = $nullable ? '?\\DateTimeImmutable' : '\\DateTimeImmutable';
        $attribute = null !== $format ? \sprintf('#[\\%s(format: "%s")] ', MapDateTime::class, $format) : '';
        $function = eval(\sprintf('return static fn (%s%s $createdAt) => null;', $attribute, $type));
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertSame($expectedTimezone, $results[0]->getTimezone()->getName());
        $this->assertSame($expected, $results[0]->format('Y-m-d H:i:s'));
    }

    public static function provideZeroValues(): iterable
    {
        yield 'string zero' => ['0', false, false, null, '1970-01-01 00:00:00', '+00:00'];
        yield 'int zero' => [0, false, false, null, '1970-01-01 00:00:00', '+00:00'];
        yield 'nullable string zero' => ['0', true, false, null, '1970-01-01 00:00:00', '+00:00'];
        yield 'nullable int zero' => [0, true, false, null, '1970-01-01 00:00:00', '+00:00'];
        yield 'string zero with clock' => ['0', false, true, null, '1970-01-01 00:00:00', '+00:00'];
        yield 'string zero with U format and clock' => ['0', false, true, 'U', '1970-01-01 00:00:00', '+00:00'];
        yield 'int zero with U format and clock' => [0, false, true, 'U', '1970-01-01 00:00:00', '+00:00'];
        yield 'string zero with G format and clock' => ['0', false, true, 'G', '2022-02-20 00:00:00', 'Pacific/Honolulu'];
    }

    public function testNullableWithEmptyArgument()
    {
        $resolver = new DateTimeValueResolver();
        $input = new ArrayInput(['created-at' => ''], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (?\DateTimeImmutable $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertNull($results[0]);
    }

    /**
     * @param class-string<\DateTimeInterface> $class
     */
    #[DataProvider('getClasses')]
    public function testNow(string $class)
    {
        date_default_timezone_set($timezone = 'Pacific/Honolulu');
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput([], new InputDefinition([
            new InputArgument('created-at', InputArgument::OPTIONAL),
        ]));

        $command = new class {
            public function __invoke(\DateTimeInterface $createdAt)
            {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];

        // Replace type with the class we're testing
        $function = eval(\sprintf('return fn (%s $createdAt) => null;', $class));
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf($class, $results[0]);
        $this->assertSame($timezone, $results[0]->getTimezone()->getName(), 'Default timezone');
        $this->assertEquals('0', $results[0]->diff(new \DateTimeImmutable())->format('%s'));
    }

    /**
     * @param class-string<\DateTimeInterface> $class
     */
    #[DataProvider('getClasses')]
    public function testNowWithClock(string $class)
    {
        date_default_timezone_set('Pacific/Honolulu');
        $clock = new MockClock('2022-02-20 22:20:02');
        $resolver = new DateTimeValueResolver($clock);

        $input = new ArrayInput([], new InputDefinition([
            new InputArgument('created-at', InputArgument::OPTIONAL),
        ]));

        $function = eval(\sprintf('return fn (%s $createdAt) => null;', $class));
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf($class, $results[0]);
        $this->assertSame('UTC', $results[0]->getTimezone()->getName(), 'Default timezone');
        $this->assertEquals($clock->now(), $results[0]);
    }

    /**
     * @param class-string<\DateTimeInterface> $class
     */
    #[DataProvider('getClasses')]
    public function testPreviouslyConvertedArgument(string $class)
    {
        $resolver = new DateTimeValueResolver();
        $datetime = new \DateTimeImmutable();
        $input = new ArrayInput(['created-at' => $datetime], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = eval(\sprintf('return fn (%s $createdAt) => null;', $class));
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertEquals($datetime, $results[0], 'The value is the same, but the class can be modified.');
        $this->assertInstanceOf($class, $results[0]);
    }

    public function testCustomClass()
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['created-at' => '2016-09-08 00:00:00'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (FooDateTime $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(FooDateTime::class, $results[0]);
        $this->assertEquals('2016-09-08 00:00:00+00:00', $results[0]->format('Y-m-d H:i:sP'));
    }

    #[DataProvider('getTimeZones')]
    public function testDateTimeImmutable(string $timezone, bool $withClock)
    {
        date_default_timezone_set($withClock ? 'UTC' : $timezone);
        $resolver = new DateTimeValueResolver($withClock ? new MockClock('now', $timezone) : null);

        $input = new ArrayInput(['created-at' => '2016-09-08 00:00:00 +05:00'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $function = static fn (\DateTimeImmutable $createdAt) => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertSame('+05:00', $results[0]->getTimezone()->getName(), 'Input timezone');
        $this->assertEquals('2016-09-08 00:00:00', $results[0]->format('Y-m-d H:i:s'));
    }

    #[DataProvider('getTimeZones')]
    public function testWithFormat(string $timezone, bool $withClock)
    {
        date_default_timezone_set($withClock ? 'UTC' : $timezone);
        $resolver = new DateTimeValueResolver($withClock ? new MockClock('now', $timezone) : null);

        $input = new ArrayInput(['created-at' => '09-08-16 12:34:56'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapDateTime(format: 'm-d-y H:i:s')]
                \DateTimeInterface $createdAt,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertSame($timezone, $results[0]->getTimezone()->getName(), 'Default timezone');
        $this->assertEquals('2016-09-08 12:34:56', $results[0]->format('Y-m-d H:i:s'));
    }

    public function testWithOption()
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['--created-at' => '2016-09-08 00:00:00'], new InputDefinition([
            new InputOption('created-at'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapDateTime(option: 'created-at')]
                \DateTimeImmutable $createdAt,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $results = $resolver->resolve('createdAt', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf(\DateTimeImmutable::class, $results[0]);
        $this->assertEquals('2016-09-08 00:00:00', $results[0]->format('Y-m-d H:i:s'));
    }

    public function testWithRenamedArgument()
    {
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['from' => '2016-09-08'], new InputDefinition([
            new InputArgument('from'),
        ]));

        $function = static fn (#[Argument(name: 'from')] ?\DateTimeImmutable $since) => null;
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('since', $input, $member);

        $this->assertSame('2016-09-08', $results[0]?->format('Y-m-d'));
    }

    public function testWithRenamedOption()
    {
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['--from' => '2016-09-08'], new InputDefinition([
            new InputOption('from', null, InputOption::VALUE_REQUIRED),
        ]));

        $function = static fn (#[Option(name: 'from')] ?\DateTimeImmutable $since = null) => null;
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('since', $input, $member);

        $this->assertSame('2016-09-08', $results[0]?->format('Y-m-d'));
    }

    public function testWithSameNamedArgumentAndOption()
    {
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['from' => '2016-09-08', '--from' => '2024-01-15'], new InputDefinition([
            new InputArgument('from'),
            new InputOption('from', null, InputOption::VALUE_REQUIRED),
        ]));

        $optionAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[Option(name: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $mapOptionAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[MapDateTime(option: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $argumentAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[Argument(name: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $mapArgumentAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[MapDateTime(argument: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);

        $this->assertSame('2024-01-15', $resolver->resolve('since', $input, $optionAttr)[0]?->format('Y-m-d'));
        $this->assertSame('2024-01-15', $resolver->resolve('since', $input, $mapOptionAttr)[0]?->format('Y-m-d'));
        $this->assertSame('2016-09-08', $resolver->resolve('since', $input, $argumentAttr)[0]?->format('Y-m-d'));
        $this->assertSame('2016-09-08', $resolver->resolve('since', $input, $mapArgumentAttr)[0]?->format('Y-m-d'));
    }

    public function testExplicitSourceDoesNotCrossFallBack()
    {
        $resolver = new DateTimeValueResolver();

        $optionOnlyInput = new ArrayInput(['--from' => '2024-01-15'], new InputDefinition([
            new InputOption('from', null, InputOption::VALUE_REQUIRED),
        ]));
        $argumentOnlyInput = new ArrayInput(['from' => '2016-09-08'], new InputDefinition([
            new InputArgument('from'),
        ]));

        $mapArgumentAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[MapDateTime(argument: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $argumentAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[Argument(name: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $mapOptionAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[MapDateTime(option: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);
        $optionAttr = new ReflectionMember((new \ReflectionFunction(static fn (#[Option(name: 'from')] ?\DateTimeImmutable $since = null) => null))->getParameters()[0]);

        $this->assertSame([null], $resolver->resolve('since', $optionOnlyInput, $mapArgumentAttr));
        $this->assertSame([null], $resolver->resolve('since', $optionOnlyInput, $argumentAttr));
        $this->assertSame([null], $resolver->resolve('since', $argumentOnlyInput, $mapOptionAttr));
        $this->assertSame([null], $resolver->resolve('since', $argumentOnlyInput, $optionAttr));
    }

    public function testVariadic()
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['dates' => ['2016-09-08', '2016-09-09']], new InputDefinition([
            new InputArgument('dates', InputArgument::IS_ARRAY),
        ]));

        $command = new class {
            public function __invoke(
                \DateTimeImmutable ...$dates,
            ) {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[0]);

        $results = $resolver->resolve('dates', $input, $member);

        $this->assertSame(['2016-09-08', '2016-09-09'], array_map(static fn (\DateTimeImmutable $date) => $date->format('Y-m-d'), $results));
    }

    public function testEmptyVariadic()
    {
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput([], new InputDefinition([
            new InputArgument('dates', InputArgument::IS_ARRAY),
        ]));

        $command = new class {
            public function __invoke(
                \DateTimeImmutable ...$dates,
            ) {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[0]);

        $this->assertSame([], $resolver->resolve('dates', $input, $member));
    }

    public static function provideInvalidDates()
    {
        return [
            'invalid date' => ['Invalid DateTime Format'],
            'nonexistent date' => ['2021-02-29'],
            'invalid format' => ['2012-07-21', 'd.m.Y'],
            'invalid ymd format' => ['2012-21-07', 'Y-m-d'],
            'null byte with format' => ["2012-07-21\0", 'Y-m-d'],
        ];
    }

    #[DataProvider('provideInvalidDates')]
    public function testRuntimeException(string $value, ?string $format = null)
    {
        $resolver = new DateTimeValueResolver();

        $input = new ArrayInput(['created-at' => $value], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        if ($format) {
            $command = eval(\sprintf('return new class {
                public function __invoke(
                    #[\\Symfony\\Component\\Console\\Attribute\\MapDateTime(format: "%s")]
                    \\DateTimeImmutable $createdAt
                ) {}
            };', $format));
            $reflection = new \ReflectionMethod($command, '__invoke');
            $parameter = $reflection->getParameters()[0];
            $member = new ReflectionMember($parameter);
        } else {
            $function = static fn (\DateTimeImmutable $createdAt) => null;
            $reflection = new \ReflectionFunction($function);
            $parameter = $reflection->getParameters()[0];
            $member = new ReflectionMember($parameter);
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid date given for parameter "$createdAt".');

        $resolver->resolve('createdAt', $input, $member);
    }

    public function testInvalidFormatWithDatePoint()
    {
        $input = new ArrayInput(['created-at' => '2012-07-21'], new InputDefinition([
            new InputArgument('created-at'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapDateTime(format: 'd.m.Y')]
                DatePoint $createdAt,
            ) {
            }
        };
        $member = new ReflectionMember((new \ReflectionMethod($command, '__invoke'))->getParameters()[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid date given for parameter "$createdAt".');

        (new DateTimeValueResolver())->resolve('createdAt', $input, $member);
    }

    public static function provideRelativeDates()
    {
        yield [\DateTimeImmutable::class, 'yesterday', '2022-02-19 00:00:00.000000'];
        yield [\DateTime::class, '+1 hour', '2022-02-20 23:20:02.123456'];
        yield [FooDateTime::class, 'noon', '2022-02-20 12:00:00.000000'];
        yield [DatePoint::class, 'first day of next month', '2022-03-01 22:20:02.123456'];
        yield [\DateTimeInterface::class, '2016-09-08', '2016-09-08 00:00:00.000000'];
        yield [\DateTimeInterface::class, '2016-09-08 +1 hour', '2016-09-08 01:00:00.000000'];
        yield [\DateTimeInterface::class, '2016-09-08 24:00', '2016-09-09 00:00:00.000000'];
        yield [\DateTimeInterface::class, '2016-060', '2016-02-29 00:00:00.000000'];
        yield [\DateTimeInterface::class, 'last day of february', '2022-02-28 00:00:00.000000'];
    }

    #[DataProvider('provideRelativeDates')]
    public function testRelativeDateWithClock(string $class, string $value, string $expected)
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver(new MockClock('2022-02-20 22:20:02.123456', 'Pacific/Honolulu'));

        $input = new ArrayInput(['--since' => $value], new InputDefinition([
            new InputOption('since', null, InputOption::VALUE_REQUIRED),
        ]));

        $function = eval(\sprintf('return fn (%s $since) => null;', $class));
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('since', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf($class, $results[0]);
        $this->assertSame('Pacific/Honolulu', $results[0]->getTimezone()->getName());
        $this->assertSame($expected, $results[0]->format('Y-m-d H:i:s.u'));
    }

    public static function provideDatesAroundDstChanges()
    {
        yield ['2018-11-04 16:00:00', 'America/Sao_Paulo', 'Sep 8', '2018-09-08 00:00:00 -03:00'];
        yield ['2018-11-04 16:00:00', 'America/Sao_Paulo', 'Sep 8 +1 hour', '2018-09-08 01:00:00 -03:00'];
        yield ['2018-11-04 16:00:00', 'America/Sao_Paulo', '2016-09-08', '2016-09-08 00:00:00 -03:00'];
        yield ['2026-07-01 12:00:00', 'Europe/Paris', '2025-10-26 02:30', '2025-10-26 02:30:00 +01:00'];
    }

    #[DataProvider('provideDatesAroundDstChanges')]
    public function testDateWithClockAroundDstChanges(string $now, string $timezone, string $value, string $expected)
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver(new MockClock($now, $timezone));

        $input = new ArrayInput(['--since' => $value], new InputDefinition([
            new InputOption('since', null, InputOption::VALUE_REQUIRED),
        ]));

        $function = static fn (\DateTimeImmutable $since) => null;
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('since', $input, $member);

        $this->assertCount(1, $results);
        $this->assertSame($expected, $results[0]->format('Y-m-d H:i:s P'));
    }

    public static function provideFormatsWithMissingFields()
    {
        yield [\DateTimeImmutable::class, 'H:i', '10:30', '2022-02-20 10:30:00.000000'];
        yield [\DateTime::class, 'Y-m-d', '2016-09-08', '2016-09-08 22:20:02.000000'];
        yield [FooDateTime::class, 'd', '05', '2022-02-05 22:20:02.000000'];
        yield [\DateTimeInterface::class, 'Y-m-d|', '2016-09-08', '2016-09-08 00:00:00.000000'];
    }

    #[DataProvider('provideFormatsWithMissingFields')]
    public function testWithFormatAndClock(string $class, string $format, string $value, string $expected)
    {
        date_default_timezone_set('UTC');
        $resolver = new DateTimeValueResolver(new MockClock('2022-02-20 22:20:02.123456', 'Pacific/Honolulu'));

        $input = new ArrayInput(['since' => $value], new InputDefinition([
            new InputArgument('since'),
        ]));

        $function = eval(\sprintf('return fn (#[\\Symfony\\Component\\Console\\Attribute\\MapDateTime(format: "%s")] %s $since) => null;', $format, $class));
        $member = new ReflectionMember((new \ReflectionFunction($function))->getParameters()[0]);

        $results = $resolver->resolve('since', $input, $member);

        $this->assertCount(1, $results);
        $this->assertInstanceOf($class, $results[0]);
        $this->assertSame('Pacific/Honolulu', $results[0]->getTimezone()->getName());
        $this->assertSame($expected, $results[0]->format('Y-m-d H:i:s.u'));
    }
}

class FooDateTime extends \DateTimeImmutable
{
}
