<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Tests\Bridge\HttpClient;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CircuitBreaker\Bridge\HttpClient\CircuitBreakerHttpClient;
use Symfony\Component\CircuitBreaker\CircuitBreaker;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Storage\InMemoryStateStore;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class CircuitBreakerHttpClientTest extends TestCase
{
    private const URL = 'https://shipping.example/quote';

    public function testCountsOnlyTheFinalStatusAfterRetries()
    {
        $mock = new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('quote'),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('down', ['http_code' => 503]),
        ]);
        $client = new CircuitBreakerHttpClient(new RetryableHttpClient($mock, new GenericRetryStrategy(GenericRetryStrategy::DEFAULT_RETRY_STATUS_CODES, 0), 1), new CircuitBreaker(new InMemoryStateStore(1)));

        $this->assertSame('quote', $client->request('GET', self::URL)->getContent());
        $response = $client->request('GET', self::URL);
        $this->assertSame(503, $response->getStatusCode());

        try {
            $client->request('GET', self::URL);
            $this->fail('The circuit should be open.');
        } catch (TransportExceptionInterface $e) {
            $this->assertInstanceOf(CircuitOpenException::class, $e->getPrevious());
        }
        $this->assertSame(4, $mock->getRequestsCount());
        $this->assertSame('down', $response->getContent(false));
    }

    #[TestWith(['text/plain', 'down'])]
    #[TestWith(['text/html', '<p>down</p>'])]
    #[TestWith(['application/json', '{"title":"down"}'])]
    public function testServerExceptionOpensCircuitRegardlessOfContentType(string $contentType, string $body)
    {
        $mock = new MockHttpClient(new MockResponse($body, ['http_code' => 503, 'response_headers' => ['Content-Type: '.$contentType]]));
        $client = new CircuitBreakerHttpClient($mock, $breaker = new CircuitBreaker(new InMemoryStateStore(1)));

        try {
            $client->request('GET', self::URL)->getContent();
            $this->fail('The response should have thrown.');
        } catch (ServerExceptionInterface $e) {
            $this->assertSame(503, $e->getResponse()->getStatusCode());
        }

        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }

    public function testStreamingFailureAfterHeadersOpensCircuit()
    {
        $client = new CircuitBreakerHttpClient(new MockHttpClient(new MockResponse(['partial', new TransportException('connection lost')])), $breaker = new CircuitBreaker(new InMemoryStateStore(1)));
        $response = $client->request('GET', self::URL);
        $this->assertSame(200, $response->getStatusCode());

        try {
            $response->getContent();
            $this->fail('The stream should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('connection lost', $e->getMessage());
        }

        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }

    public function testProbeRemainsPendingUntilTheLastChunk()
    {
        $breaker = new CircuitBreaker(new InMemoryStateStore(1, 1, 10, $clock = new MockClock()));
        $client = new CircuitBreakerHttpClient(new MockHttpClient([
            new MockResponse('down', ['http_code' => 503]),
            new MockResponse(['one', '', 'two']),
            new MockResponse('ok'),
        ]), $breaker);
        $client->request('GET', self::URL)->getContent(false);
        $clock->sleep(1);
        $response = $client->request('GET', self::URL);
        $body = '';
        foreach ($client->stream($response) as $chunk) {
            if ($chunk->isTimeout()) {
                break;
            }
            $body .= $chunk->getContent();
        }
        $this->assertSame('one', $body);
        try {
            $breaker->acquire();
            $this->fail('The probe is still running.');
        } catch (CircuitOpenException) {
        }

        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
        }
        $this->assertSame('onetwo', $body);
        $this->assertSame('ok', $client->request('GET', self::URL)->getContent());
    }

    public function testCancellationAndClientErrorsLeaveTheFailureCountUnchanged()
    {
        $client = new CircuitBreakerHttpClient(new MockHttpClient([
            new MockResponse('down', ['http_code' => 503]),
            new MockResponse('cancel'),
            new MockResponse('invalid', ['http_code' => 422]),
            new MockResponse('down', ['http_code' => 500]),
        ]), $breaker = new CircuitBreaker(new InMemoryStateStore(2)));
        $client->request('GET', self::URL)->getContent(false);
        $client->request('GET', self::URL)->cancel();
        $client->request('GET', self::URL)->getContent(false);
        $client->request('GET', self::URL)->getContent(false);

        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }

    public function testImmediateTransportFailurePropagates()
    {
        $exception = new TransportException('offline');
        $client = new CircuitBreakerHttpClient(new MockHttpClient(static fn () => throw $exception), $breaker = new CircuitBreaker(new InMemoryStateStore(1)));
        try {
            $client->request('GET', self::URL);
            $this->fail('The transport should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame($exception, $e);
        }

        $this->expectException(CircuitOpenException::class);
        $breaker->acquire();
    }
}
