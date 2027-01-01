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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\QueueingHttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\HttpClientTestCase;

class QueueingHttpClientIntegrationTest extends HttpClientTestCase
{
    use TestServerPortTrait;

    protected function getHttpClient(string $testCase): HttpClientInterface
    {
        return new QueueingHttpClient(HttpClient::create(), 2);
    }

    public function testProxy()
    {
        if (HttpClient::create() instanceof AmpHttpClient) {
            $this->markTestSkipped('A real proxy server would be needed.');
        }

        parent::testProxy();
    }

    public function testDefaultTimeoutOfDecoratedClientReplacesIniSetting()
    {
        $client = new QueueingHttpClient($this->createTransport('curl', ['timeout' => 5]), 1);
        $iniTimeout = ini_set('default_socket_timeout', '0');

        try {
            $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port().'/timeout-header')->getStatusCode());
        } finally {
            ini_set('default_socket_timeout', $iniTimeout);
        }
    }

    public function testQueuedRequestTimesOutWhenAllActiveOnesDo()
    {
        $client = new QueueingHttpClient($this->createTransport('curl', ['timeout' => 0.2]), 2);
        $first = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body', ['timeout' => 0.1]);
        $second = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $third = $client->request('GET', 'http://localhost:'.self::port().'/');
        $start = microtime(true);

        try {
            $third->getStatusCode();
            $this->fail('The request should time out.');
        } catch (TimeoutExceptionInterface $e) {
            $this->assertStringEndsWith('before the request was sent.', $e->getMessage());
            $this->assertGreaterThan(0.15, microtime(true) - $start);
        }

        $first->cancel();
        $second->cancel();
    }

    #[DataProvider('provideTransports')]
    public function testQueuedRequestDoesNotTimeOutWhenActiveResponsesReceiveData(string $transport)
    {
        $client = new QueueingHttpClient($this->createTransport($transport), 1);
        $first = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $second = $client->request('GET', 'http://localhost:'.self::port().'/', ['timeout' => 0.4]);

        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame('<1><2>', $first->getContent());
    }

    #[DataProvider('provideTransports')]
    public function testStreamTimeoutIncludesQueuedRequests(string $transport)
    {
        $client = new QueueingHttpClient($this->createTransport($transport), 1);
        $url = 'http://localhost:'.self::port().'/timeout-body';
        $responses = [$client->request('GET', $url), $client->request('GET', $url)];
        $timeouts = [];

        foreach ($client->stream($responses, 0.1) as $response => $chunk) {
            if ($chunk->isTimeout()) {
                $timeouts[] = array_search($response, $responses, true);
            }
        }

        $this->assertSame([0, 1], $timeouts);
        $this->assertSame('<1><2>', $responses[1]->getContent());
        $this->assertSame('<1><2>', $responses[0]->getContent());
    }

    #[DataProvider('provideTransports')]
    public function testPausedResponseDoesNotTimeOut(string $transport)
    {
        $client = new QueueingHttpClient($this->createTransport($transport, ['timeout' => 0.3]), 1);
        $first = $client->request('GET', 'http://localhost:'.self::port().'/');
        $first->getInfo('pause_handler')(0.5);
        $second = $client->request('GET', 'http://localhost:'.self::port().'/');

        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(200, $first->getStatusCode());
    }

    public function testIdleRequestIsRetriedByDecoratedClient()
    {
        $traceableClient = new TraceableHttpClient($this->createTransport('curl', ['timeout' => 0.1]));
        $client = new QueueingHttpClient(new RetryableHttpClient($traceableClient, new GenericRetryStrategy([0], 0), 1), 1);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-header');

        try {
            $response->getStatusCode();
            $this->fail('The request should time out.');
        } catch (TimeoutExceptionInterface) {
            $this->assertCount(2, $traceableClient->getTracedRequests());
        }
    }

    public function testNewRequestStartsWithFreshTimeout()
    {
        $client = new QueueingHttpClient($this->createTransport('curl'), 1);
        $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port().'/')->getStatusCode());

        $first = $client->request('GET', 'http://localhost:'.self::port().'/timeout-header', ['timeout' => 0.05]);
        $second = $client->request('GET', 'http://localhost:'.self::port().'/', ['timeout' => 0.18]);

        try {
            $first->getStatusCode();
            $this->fail('The first request should time out.');
        } catch (TimeoutExceptionInterface) {
            usleep(200000);
        }

        $this->assertSame(200, $second->getStatusCode());
    }

    public function testDestructActiveResponseFromProgressCallback()
    {
        $client = new QueueingHttpClient($this->createTransport('curl'), 1);
        $destruct = false;
        $first = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body', ['on_progress' => static function () use (&$first, &$destruct) {
            if ($destruct) {
                $first = null;
            }
        }]);
        $this->assertSame(200, $first->getStatusCode());

        $second = $client->request('GET', 'http://localhost:'.self::port().'/');
        $destruct = true;

        $this->assertSame(200, $second->getStatusCode());
        $this->assertNull($first);
    }

    public static function provideTransports(): iterable
    {
        yield 'curl' => ['curl'];
        yield 'native' => ['native'];
    }

    private function createTransport(string $transport, array $defaultOptions = []): HttpClientInterface
    {
        if ('native' === $transport) {
            return new NativeHttpClient($defaultOptions);
        }

        if (!\extension_loaded('curl')) {
            $this->markTestSkipped('The curl extension is required.');
        }

        return new CurlHttpClient($defaultOptions);
    }
}
