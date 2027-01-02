<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\OptionsResolver\Exception\MissingOptionsException;
use Symfony\Component\RateLimiter\Policy\FixedWindowLimiter;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\Policy\SlidingWindowLimiter;
use Symfony\Component\RateLimiter\Policy\TokenBucketLimiter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class RateLimiterFactoryTest extends TestCase
{
    #[DataProvider('validConfigProvider')]
    public function testValidConfig(string $expectedClass, array $config)
    {
        $factory = new RateLimiterFactory($config, new InMemoryStorage());
        $rateLimiter = $factory->create('key');
        $this->assertInstanceOf($expectedClass, $rateLimiter);
    }

    public static function validConfigProvider()
    {
        yield [TokenBucketLimiter::class, [
            'policy' => 'token_bucket',
            'id' => 'test',
            'limit' => 5,
            'rate' => [
                'interval' => '5 seconds',
            ],
        ]];
        yield [FixedWindowLimiter::class, [
            'policy' => 'fixed_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => '5 seconds',
        ]];
        yield [FixedWindowLimiter::class, [
            'policy' => 'fixed_window',
            'id' => 'test',
            'limit' => 10,
            'interval' => '1 month',
            'anchor_at' => '2024-01-05 00:00:00 UTC',
        ]];
        yield [SlidingWindowLimiter::class, [
            'policy' => 'sliding_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => '5 seconds',
        ]];
        yield [NoLimiter::class, [
            'policy' => 'no_limit',
            'id' => 'test',
        ]];
        yield 'fixed_window with a DateInterval' => [FixedWindowLimiter::class, [
            'policy' => 'fixed_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => new \DateInterval('PT5S'),
        ]];
        yield 'sliding_window with a DateInterval' => [SlidingWindowLimiter::class, [
            'policy' => 'sliding_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => new \DateInterval('PT5S'),
        ]];
        yield 'token_bucket with a DateInterval' => [TokenBucketLimiter::class, [
            'policy' => 'token_bucket',
            'id' => 'test',
            'limit' => 5,
            'rate' => [
                'interval' => new \DateInterval('PT5S'),
            ],
        ]];
    }

    #[DataProvider('invalidConfigProvider')]
    public function testInvalidConfig(string $exceptionClass, array $config)
    {
        $this->expectException($exceptionClass);

        $factory = new RateLimiterFactory($config, new InMemoryStorage());
    }

    public static function invalidConfigProvider()
    {
        yield [MissingOptionsException::class, [
            'policy' => 'token_bucket',
        ]];
    }

    public function testAnchorAtUnparseableStringThrowsInvalidArgumentException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot parse "anchor_at" value "not a date".');

        new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => '1 month',
            'anchor_at' => 'not a date',
        ], new InMemoryStorage());
    }

    public function testAnchorAtTimezoneLessStringDefaultsToUtc()
    {
        $originalTimezone = date_default_timezone_get();
        try {
            // A non-UTC default timezone would shift the anchor's UTC timestamp if it leaked through
            date_default_timezone_set('Asia/Tokyo');

            $factoryUtc = new RateLimiterFactory([
                'policy' => 'fixed_window',
                'id' => 'test',
                'limit' => 5,
                'interval' => '1 month',
                'anchor_at' => '2024-01-05 00:00:00',
            ], new InMemoryStorage());

            $factoryExplicit = new RateLimiterFactory([
                'policy' => 'fixed_window',
                'id' => 'test',
                'limit' => 5,
                'interval' => '1 month',
                'anchor_at' => '2024-01-05 00:00:00 UTC',
            ], new InMemoryStorage());

            $reflection = new \ReflectionProperty(RateLimiterFactory::class, 'config');
            $this->assertSame(
                $reflection->getValue($factoryExplicit)['anchor_at']->getTimestamp(),
                $reflection->getValue($factoryUtc)['anchor_at']->getTimestamp(),
            );
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testAnchorAtRejectedOnNonFixedWindow()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "anchor_at" option is only supported with the "fixed_window" policy.');

        new RateLimiterFactory([
            'policy' => 'sliding_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => '5 seconds',
            'anchor_at' => '2024-01-05 00:00:00 UTC',
        ], new InMemoryStorage());
    }

    #[Group('time-sensitive')]
    #[TestWith(['30 days', '2026-01-15', '2026-02-09'])]
    #[TestWith(['30 days', '2026-02-15', '2026-03-11'])]
    #[TestWith(['90 days', '2026-02-15', '2026-04-10'])]
    #[TestWith(['6 weeks', '2026-11-15', '2026-12-12'])]
    public function testAnchoredWindowsWithAnIntervalInDaysDoNotDependOnTheCurrentDate(string $interval, string $now, string $expectedResetAt)
    {
        ClockMock::register(InMemoryStorage::class);
        ClockMock::register(FixedWindowLimiter::class);
        ClockMock::withClockMock((new \DateTimeImmutable($now.' UTC'))->getTimestamp());

        $factory = new RateLimiterFactory([
            'policy' => 'fixed_window',
            'id' => 'test',
            'limit' => 5,
            'interval' => $interval,
            'anchor_at' => '2026-01-10 00:00:00 UTC',
        ], new InMemoryStorage());

        $this->assertSame($expectedResetAt.' 00:00:00', $factory->create('key')->consume()->getResetAt()->format('Y-m-d H:i:s'));
    }

    #[Group('time-sensitive')]
    public function testExpirationTimeCalculationWhenUsingDefaultTimezoneRomeWithIntervalAfterCETChange()
    {
        $originalTimezone = date_default_timezone_get();
        try {
            // Timestamp for 'Sun 27 Oct 2024 12:59:40 AM UTC' that's just 20 seconds before switch CEST->CET
            ClockMock::withClockMock(1729990780);

            // This is a prerequisite for the bug to happen
            date_default_timezone_set('Europe/Rome');

            $storage = new InMemoryStorage();
            $factory = new RateLimiterFactory(
                [
                    'id' => 'id_1',
                    'policy' => 'fixed_window',
                    'limit' => 30,
                    'interval' => '21 seconds',
                ],
                $storage
            );
            $rateLimiter = $factory->create('key');
            $rateLimiter->consume(1);
            $limiterState = $storage->fetch('id_1-key');
            // As expected the expiration is equal to the interval we defined
            $this->assertSame(21, $limiterState->getExpirationTime());
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }
}
