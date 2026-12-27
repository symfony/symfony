<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\ThrottlingHttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class ThrottlingHttpClientTest extends TestCase
{
    public function testFailedReservationPreventsDispatch()
    {
        $limiter = $this->createStub(\Symfony\Component\RateLimiter\LimiterInterface::class);
        $limiter->method('reserve')->willThrowException(new \RuntimeException('Storage unavailable'));
        $client = new MockHttpClient();

        $this->expectException(\RuntimeException::class);
        try {
            (new ThrottlingHttpClient($client, $limiter))->request('POST', 'https://example.com/orders');
        } finally {
            $this->assertSame(0, $client->getRequestsCount());
        }
    }

    public function testResetPreservesSharedQuota()
    {
        $factory = new RateLimiterFactory([
            'id' => 'api',
            'policy' => 'token_bucket',
            'limit' => 1,
            'rate' => ['interval' => '1 hour'],
        ], new InMemoryStorage());
        $inner = new MockHttpClient();
        $client = new ThrottlingHttpClient($inner, $factory->create());

        $client->request('GET', 'https://example.com/');
        $client->reset();

        $this->assertSame(0, $inner->getRequestsCount());
        $this->assertFalse($factory->create()->consume()->isAccepted());
    }

    public function testThrottling()
    {
        $failPauseHandler = static function (float $duration) {
            self::fail(\sprintf('The pause handler should\'t have been called, but it was called with %f.', $duration));
        };

        $pauseHandler = static fn (float $expectedDuration) => static function (float $duration) use ($expectedDuration) {
            self::assertEqualsWithDelta($expectedDuration, $duration, 1);
        };

        $rateLimiterFactory = new RateLimiterFactory([
            'id' => 'token_bucket',
            'policy' => 'token_bucket',
            'limit' => 2,
            'rate' => ['interval' => '5 seconds', 'amount' => 2],
        ], new InMemoryStorage());

        $client = new ThrottlingHttpClient(
            new MockHttpClient([
                new MockResponse('', ['http_code' => 200, 'pause_handler' => $failPauseHandler]),
                new MockResponse('', ['http_code' => 200, 'pause_handler' => $failPauseHandler]),
                new MockResponse('', ['http_code' => 200, 'pause_handler' => $pauseHandler(5)]),
                new MockResponse('', ['http_code' => 200, 'pause_handler' => $pauseHandler(5)]),
                new MockResponse('', ['http_code' => 200, 'pause_handler' => $pauseHandler(10)]),
            ]),
            $rateLimiterFactory->create(),
        );

        $client->request('GET', 'http://example.com/foo');
        $client->request('GET', 'http://example.com/bar');
        $client->request('GET', 'http://example.com/baz');
        $client->request('GET', 'http://example.com/qux');
        $client->request('GET', 'http://example.com/corge');
    }

    #[Group('time-sensitive')]
    public function testThrottlingWithoutPauseHandler()
    {
        $rateLimiterFactory = new RateLimiterFactory([
            'id' => 'token_bucket',
            'policy' => 'token_bucket',
            'limit' => 1,
            'rate' => ['interval' => '5 seconds'],
        ], new InMemoryStorage());

        $client = new ThrottlingHttpClient(new MockHttpClient(), $rateLimiterFactory->create());

        $start = microtime(true);
        $client->request('GET', 'http://example.com/foo');
        $client->request('GET', 'http://example.com/bar');

        $this->assertEqualsWithDelta(5, microtime(true) - $start, 1);
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new ThrottlingHttpClient($inner = new ShutdownAwareClient(), new RateLimiterFactory(['id' => 'foo', 'policy' => 'no_limit'], new InMemoryStorage())->create());
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new ThrottlingHttpClient($inner = new ResettableClient(), new RateLimiterFactory(['id' => 'foo', 'policy' => 'no_limit'], new InMemoryStorage())->create());
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }
}
