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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\InstrumentedHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class InstrumentedHttpClientTest extends TestCase
{
    private array $started = [];
    private array $finished = [];

    public function testObservesOnlyNumericTransferInfoOnceWithoutReadingTheBody()
    {
        $read = false;
        $body = static function () use (&$read) {
            $read = true;
            yield 'body';
        };
        $response = new MockResponse($body(), [
            'http_code' => 404,
            'redirect_count' => 2,
            'total_time' => 0.125,
            'size_download' => 4,
            'connect_time' => 'private',
            'response_headers' => ['Set-Cookie: secret'],
        ]);
        $client = new InstrumentedHttpClient(new MockHttpClient($response), $this->observe(...));
        $response = $client->request('GET', 'https://example.com/?token=secret', ['user_data' => 'secret']);

        $this->assertSame(['GET'], $this->started);
        $this->assertFalse($read);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->finished);
        $this->assertSame('body', $response->getContent(false));
        $this->assertSame('body', $response->getContent(false));
        $response->cancel();

        $this->assertSame([['GET', 'completed', ['http_code' => 404, 'redirect_count' => 2, 'total_time' => 0.125, 'size_download' => 4]]], $this->finished);
    }

    public function testStreamCanResumeAfterTimeout()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse(['a', '', 'b'])), $this->observe(...));
        $response = $client->request('GET', '/', ['buffer' => false]);
        $body = '';

        foreach ($client->stream($response) as $key => $chunk) {
            $this->assertSame($response, $key);
            if ($chunk->isTimeout()) {
                break;
            }
            $body .= $chunk->getContent();
        }
        $this->assertSame('a', $body);
        $this->assertSame([], $this->finished);

        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
        }
        $this->assertSame('ab', $body);
        $this->assertSame(['completed'], array_column($this->finished, 1));
    }

    public function testConcurrentRequestsHaveIndependentObservers()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient([new MockResponse('ok'), new MockResponse(), new MockResponse()]), $this->observe(...));
        $first = $client->request('GET', '/');
        $second = $client->request('POST', '/');
        $third = $client->request('HEAD', '/');
        $second->cancel();
        $second->cancel();
        $this->assertSame('ok', $first->getContent());
        unset($third);

        $this->assertSame(['POST', 'GET', 'HEAD'], array_column($this->finished, 0));
        $this->assertSame(['canceled', 'completed', 'canceled'], array_column($this->finished, 1));
    }

    public function testRequestFailureIsRethrown()
    {
        $exception = new TransportException('network failure');
        $client = new InstrumentedHttpClient(new MockHttpClient(static fn () => throw $exception), $this->observe(...));

        try {
            $client->request('GET', '/');
            $this->fail('The request should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame([['GET', 'failed', []]], $this->finished);
    }

    public function testTransportFailureWhileReading()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse(['data', new TransportException('connection lost')])), $this->observe(...));
        $response = $client->request('GET', '/');

        try {
            $response->getContent();
            $this->fail('The response should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }

        $response->cancel();
        $this->assertSame(['failed'], array_column($this->finished, 1));
    }

    public function testBufferFailureClosesTheObservation()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse('ok')), $this->observe(...));
        $response = $client->request('GET', '/', ['buffer' => static fn () => throw new \RuntimeException('buffer failed')]);

        try {
            $response->getContent();
            $this->fail('The buffer callback should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('buffer failed', $e->getMessage());
        }

        $response->cancel();
        $this->assertSame(['failed'], array_column($this->finished, 1));
    }

    public function testObservesRetriedRequestOnce()
    {
        $inner = new MockHttpClient([new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After: 0']]), new MockResponse('ok')]);
        $client = new InstrumentedHttpClient(new RetryableHttpClient($inner), $this->observe(...));

        $this->assertSame('ok', $client->request('GET', '/')->getContent());
        $this->assertSame(2, $inner->getRequestsCount());
        $this->assertSame(['GET'], $this->started);
        $this->assertSame(['completed'], array_column($this->finished, 1));
        $this->assertSame(1, $this->finished[0][2]['retry_count']);
        $this->assertSame(200, $this->finished[0][2]['http_code']);
    }

    public function testPreservesBufferConfiguredOnInnerClient()
    {
        $buffer = fopen('php://temp', 'w+');
        $inner = (new MockHttpClient(new MockResponse('ok')))->withOptions(['buffer' => $buffer]);
        $client = new InstrumentedHttpClient($inner, $this->observe(...));
        $response = $client->request('GET', '/');

        $this->assertSame('ok', $response->getContent());
        $this->assertSame('ok', stream_get_contents($buffer, -1, 0));
        $this->assertSame(['completed'], array_column($this->finished, 1));
    }

    public function testPreservesUnbufferedInnerClient()
    {
        $inner = (new MockHttpClient(new MockResponse('ok')))->withOptions(['buffer' => false]);
        $client = new InstrumentedHttpClient($inner, $this->observe(...));
        $response = $client->request('GET', '/');

        $this->assertSame('ok', $response->getContent());
        $this->expectException(TransportExceptionInterface::class);
        $response->getContent();
    }

    public function testObservedStreamCanBeRewound()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse('ok')), $this->observe(...));
        $stream = $client->request('GET', '/')->toStream();

        $this->assertSame([], $this->finished);
        $this->assertSame('ok', stream_get_contents($stream));
        $this->assertTrue(rewind($stream));
        $this->assertSame('ok', stream_get_contents($stream));
        $this->assertSame(['completed'], array_column($this->finished, 1));
    }

    public function testStreamFailureIsRethrown()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse([new TransportException('connection lost')])), $this->observe(...));
        $response = $client->request('GET', '/');

        try {
            foreach ($client->stream($response) as $chunk) {
                $chunk->getContent();
            }
            $this->fail('The response should have failed.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }

        $this->assertSame(['failed'], array_column($this->finished, 1));
    }

    public function testDecodingErrorsDoNotChangeTheTransferOutcome()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient([new MockResponse('[1]'), new MockResponse('invalid')]), $this->observe(...));
        $this->assertSame([1], $client->request('GET', '/')->toArray());

        try {
            $client->request('GET', '/')->toArray();
            $this->fail('The response should contain invalid JSON.');
        } catch (DecodingExceptionInterface) {
        }

        $this->assertSame(['completed', 'completed'], array_column($this->finished, 1));
    }

    public function testUncheckedTimeoutStillThrows()
    {
        $client = new InstrumentedHttpClient(new MockHttpClient(new MockResponse([''])), $this->observe(...));
        $response = $client->request('GET', '/');

        $this->expectException(TransportExceptionInterface::class);
        foreach ($client->stream($response) as $chunk) {
        }
    }

    public function testWithOptionsAndReset()
    {
        $inner = new ResettableClient(new MockResponse('ok'));
        $client = new InstrumentedHttpClient($inner, $this->observe(...));
        $buffer = fopen('php://memory', 'w+');

        $this->assertSame('ok', $client->withOptions(['buffer' => $buffer])->request('GET', '/')->getContent());
        $this->assertSame('ok', stream_get_contents($buffer, -1, 0));
        $this->assertSame(['completed'], array_column($this->finished, 1));
        $client->reset();
        $this->assertSame([[]], $inner->resets);
    }

    public function testObserverFailureDoesNotAffectTheResponse()
    {
        $inner = new MockHttpClient([new MockResponse('one'), new MockResponse('two')]);
        $client = new InstrumentedHttpClient($inner, static fn () => throw new \RuntimeException());
        $this->assertSame('one', $client->request('GET', '/')->getContent());

        $client = new InstrumentedHttpClient($inner, static fn () => static fn () => throw new \RuntimeException());
        $this->assertSame('two', $client->request('GET', '/')->getContent());
    }

    private function observe(string $method): \Closure
    {
        $this->started[] = $method;

        return function (string $outcome, array $info) use ($method) {
            $this->finished[] = [$method, $outcome, $info];
        };
    }
}
