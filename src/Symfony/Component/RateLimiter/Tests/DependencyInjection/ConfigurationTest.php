<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\RateLimiter\RateLimiterBundle;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $this->assertSame([
            'limiters' => [],
            'enabled' => true,
            'builder' => [
                'lock_factory' => 'auto',
                'cache_pool' => 'cache.rate_limiter',
                'storage_service' => null,
            ],
        ], $this->process([]));
    }

    public function testLimitersCanBeDeclaredWithoutTheLimitersKey()
    {
        $config = $this->process([
            'foo' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute'],
        ]);

        $this->assertSame(['foo'], array_keys($config['limiters']));
        $this->assertTrue($config['enabled']);
    }

    public function testTheBuilderIsNotReadAsALimiterName()
    {
        // no "limiters" key: the shorthand would otherwise read "builder" as a limiter name
        $config = $this->process([
            'builder' => ['cache_pool' => 'my.pool'],
        ]);

        $this->assertSame([], $config['limiters']);
        $this->assertSame('my.pool', $config['builder']['cache_pool']);
    }

    public function testTheEnabledKeyIsNotReadAsALimiterName()
    {
        $config = $this->process([
            'enabled' => false,
            'foo' => ['policy' => 'no_limit'],
        ]);

        $this->assertFalse($config['enabled']);
        $this->assertSame(['foo'], array_keys($config['limiters']));
    }

    public function testTheBuilderCanBeConfiguredAlongsideLimiters()
    {
        $config = $this->process([
            'limiters' => ['foo' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 minute']],
            'builder' => ['cache_pool' => 'my.pool'],
        ]);

        $this->assertSame(['foo'], array_keys($config['limiters']));
        $this->assertSame('my.pool', $config['builder']['cache_pool']);
    }

    public function testALimitIsRequired()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('A limit must be provided when using a policy different than "compound" or "no_limit".');

        $this->process(['foo' => ['policy' => 'fixed_window', 'interval' => '1 minute']]);
    }

    #[DataProvider('provideIncompleteRateLimiters')]
    public function testAnIntervalIsRequired(array $limiter, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->process(['login' => $limiter]);
    }

    public static function provideIncompleteRateLimiters(): iterable
    {
        yield 'fixed_window' => [['policy' => 'fixed_window', 'limit' => 5], 'An "interval" must be provided when using the "fixed_window" or "sliding_window" policy.'];
        yield 'sliding_window' => [['policy' => 'sliding_window', 'limit' => 5], 'An "interval" must be provided when using the "fixed_window" or "sliding_window" policy.'];
        yield 'token_bucket' => [['policy' => 'token_bucket', 'limit' => 5], 'A "rate" with an "interval" must be provided when using the "token_bucket" policy.'];
        yield 'token_bucket with a misplaced interval' => [['policy' => 'token_bucket', 'limit' => 5, 'interval' => '1 minute'], 'A "rate" with an "interval" must be provided when using the "token_bucket" policy.'];
        yield 'token_bucket with a rate without interval' => [['policy' => 'token_bucket', 'limit' => 5, 'rate' => ['amount' => 5]], 'A "rate" with an "interval" must be provided when using the "token_bucket" policy.'];
    }

    public function testAnchorAtRequiresTheFixedWindowPolicy()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "anchor_at" option is only supported with the "fixed_window" policy.');

        $this->process(['foo' => ['policy' => 'sliding_window', 'limit' => 5, 'interval' => '1 month', 'anchor_at' => '2024-01-05 00:00:00 UTC']]);
    }

    #[DataProvider('provideCalendarIntervals')]
    public function testAnchorAtAcceptsCalendarIntervals(string $interval)
    {
        $config = $this->process(['foo' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => $interval, 'anchor_at' => '2024-01-05 00:00:00 UTC']]);

        $this->assertSame('2024-01-05 00:00:00 UTC', $config['limiters']['foo']['anchor_at']);
    }

    public static function provideCalendarIntervals(): iterable
    {
        yield ['1 day'];
        yield ['2 weeks'];
        yield ['1 month'];
        yield ['1 year'];
    }

    public function testAnchorAtRejectsIntervalsShorterThanADay()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "anchor_at" option requires an "interval" of days, weeks, months or years.');

        $this->process(['foo' => ['policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour', 'anchor_at' => '2024-01-05 00:00:00 UTC']]);
    }

    public function testLimiterNamesWithDashesAreNotNormalized()
    {
        $this->assertSame(['my-limiter'], array_keys($this->process(['my-limiter' => ['policy' => 'no_limit']])['limiters']));
        $this->assertSame(['my-limiter'], array_keys($this->process(['limiters' => ['my-limiter' => ['policy' => 'no_limit']]])['limiters']));
    }

    public function testCompoundLimiterNamesWithDashesAreNotNormalized()
    {
        $config = $this->process(['limiters' => [
            'my-limiter' => ['policy' => 'no_limit'],
            'compound' => ['policy' => 'compound', 'limiters' => ['my-limiter' => []]],
        ]]);

        $this->assertSame(['my-limiter'], array_keys($config['limiters']['compound']['limiters']));
    }

    private function process(mixed $config): array
    {
        return new Processor()->processConfiguration(new Configuration(new RateLimiterBundle(), null, 'rate_limiter'), [$config]);
    }
}
