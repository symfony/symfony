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

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Psr18NetworkException;
use Symfony\Component\HttpClient\Psr18RequestException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpClient\UriTemplateHttpClient;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class Psr18ClientTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        TestHttpServer::start();
    }

    /**
     * @requires function ob_gzhandler
     */
    public function testSendRequest()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:8057'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('content-type'));

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame('HTTP/1.1', $body['SERVER_PROTOCOL']);
    }

    /**
     * @requires extension curl
     */
    public function testSendRequestWithTraceableClient()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new TraceableHttpClient(new CurlHttpClient()), $factory, $factory);

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:8057'));

        $this->assertSame(200, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertSame('HTTP/1.1', $body['SERVER_PROTOCOL']);
    }

    public function testPostRequest()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $request = $factory->createRequest('POST', 'http://localhost:8057/post')
            ->withBody($factory->createStream('foo=0123456789'));

        $response = $client->sendRequest($request);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $body);
    }

    public function testUrisAreNotUriTemplates()
    {
        $urls = [];
        $expander = static function (string $url) use (&$urls): string {
            return $urls[] = $url;
        };
        $factory = new Psr17Factory();
        $client = new Psr18Client(new UriTemplateHttpClient(new MockHttpClient(), $expander, ['secret' => 'secret-token']), $factory, $factory);

        $client->sendRequest($factory->createRequest('GET', 'http://{secret}@example.com/'));

        $this->assertSame(['http://%7Bsecret%7D@example.com/'], $urls);
    }

    public function testNetworkException()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $this->expectException(Psr18NetworkException::class);
        $client->sendRequest($factory->createRequest('GET', 'http://localhost:8058'));
    }

    public function testRequestException()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $this->expectException(Psr18RequestException::class);
        $client->sendRequest($factory->createRequest('BAD.METHOD', 'http://localhost:8057'));
    }

    public function test404()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient());

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:8057/404'));
        $this->assertSame(404, $response->getStatusCode());
    }

    public function testInvalidHeaderResponse()
    {
        $responseHeaders = [
            // space in header name not allowed in RFC 7230
            ' X-XSS-Protection' => '0',
            'Cache-Control' => 'no-cache',
        ];
        $response = new MockResponse('body', ['response_headers' => $responseHeaders]);
        $this->assertArrayHasKey(' x-xss-protection', $response->getHeaders());

        $client = new Psr18Client(new MockHttpClient($response));
        $request = $client->createRequest('POST', 'http://localhost:8057/post')
            ->withBody($client->createStream('foo=0123456789'));

        $resultResponse = $client->sendRequest($request);
        $this->assertCount(1, $resultResponse->getHeaders());
    }

    public function testInvalidHeaderValueResponse()
    {
        $response = new MockResponse('body', ['response_headers' => ['X-Foo' => ['a', "b\x7F", 'c']]]);

        $client = new Psr18Client(new MockHttpClient($response));
        $resultResponse = $client->sendRequest($client->createRequest('GET', 'http://localhost:8057'));

        $this->assertSame(['a', 'c'], $resultResponse->getHeader('X-Foo'));
    }

    public function testResponseHeadersConversionTimeGrowsLinearly()
    {
        $time = static function (int $count): int {
            $client = new Psr18Client(new MockHttpClient(static function () use ($count) {
                return new MockResponse('body', ['response_headers' => ['X-Foo' => array_fill(0, $count, 'bar')]]);
            }));
            $request = $client->createRequest('GET', 'http://localhost:8057');
            $best = \PHP_INT_MAX;

            for ($i = 0; $i < 3; ++$i) {
                $start = hrtime(true);
                $client->sendRequest($request);
                $best = min($best, hrtime(true) - $start);
            }

            return $best;
        };

        // 16 times more values: linear conversion takes about 16 times longer, quadratic conversion 256 times longer
        $this->assertLessThan(64 * $time(1250), $time(20000));
    }

    public function testTooManyResponseHeaders()
    {
        $responseHeaders = [];
        for ($i = 0; $i <= 1000; ++$i) {
            $responseHeaders[] = 'X-Foo-'.$i.': bar';
        }

        $client = new Psr18Client(new MockHttpClient(new MockResponse('body', ['response_headers' => $responseHeaders])));

        $this->expectException(Psr18NetworkException::class);
        $this->expectExceptionMessage('The response has more than 1000 headers.');

        $client->sendRequest($client->createRequest('GET', 'http://localhost:8057'));
    }

    public function testResponseReasonPhrase()
    {
        $responseHeaders = [
            'HTTP/1.1 103 Very Early Hints',
        ];
        $response = new MockResponse('body', ['response_headers' => $responseHeaders]);

        $client = new Psr18Client(new MockHttpClient($response));
        $request = $client->createRequest('POST', 'http://localhost:8057/post')
            ->withBody($client->createStream('foo=0123456789'));

        $resultResponse = $client->sendRequest($request);
        $this->assertSame('Very Early Hints', $resultResponse->getReasonPhrase());
    }
}
