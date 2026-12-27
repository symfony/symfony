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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Psr18NetworkException;
use Symfony\Component\HttpClient\Psr18RequestException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\Tests\Fixtures\UnknownSizeStream;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpClient\UriTemplateHttpClient;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class Psr18ClientTest extends TestCase
{
    use TestServerPortTrait;

    public static function setUpBeforeClass(): void
    {
        TestHttpServer::start();
    }

    #[RequiresFunction('ob_gzhandler')]
    public function testSendRequest()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:'.self::port()));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('content-type'));

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame('HTTP/1.1', $body['SERVER_PROTOCOL']);
    }

    #[RequiresPhpExtension('curl')]
    public function testSendRequestWithTraceableClient()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new TraceableHttpClient(new CurlHttpClient()), $factory, $factory);

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:'.self::port()));

        $this->assertSame(200, $response->getStatusCode());

        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertSame('HTTP/1.1', $body['SERVER_PROTOCOL']);
    }

    public function testPostRequest()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $request = $factory->createRequest('POST', 'http://localhost:'.self::port().'/post')
            ->withBody($factory->createStream('foo=0123456789'));

        $response = $client->sendRequest($request);
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $body);
    }

    public function testRequestWithEmptyUnknownSizeBodyDoesNotPassAStreamingBody()
    {
        $factory = new Psr17Factory();
        $body = new UnknownSizeStream('', seekable: false);
        $body->getContents();
        $client = new Psr18Client(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('TRACE', $method);
            $this->assertSame('', $options['body']);

            return new MockResponse();
        }), $factory, $factory);

        $client->sendRequest($factory->createRequest('TRACE', 'http://localhost')->withBody($body));
    }

    public function testRequestWithConsumedSeekableUnknownSizeBodyIsRestreamed()
    {
        $factory = new Psr17Factory();
        $body = new UnknownSizeStream('IMPORTANT-PAYLOAD');
        $body->getContents();
        $this->assertTrue($body->eof());
        $client = new Psr18Client(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sentBody): MockResponse {
            $sentBody = $options['body'];

            if (!\is_string($sentBody)) {
                $received = '';
                while ('' !== $chunk = $sentBody()) {
                    $received .= $chunk;
                }
                $sentBody = $received;
            }

            return new MockResponse();
        }), $factory, $factory);

        $client->sendRequest($factory->createRequest('POST', 'http://localhost')->withBody($body));

        $this->assertSame('IMPORTANT-PAYLOAD', $sentBody);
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

    #[DataProvider('provideRequestBodyNotMatchingItsSize')]
    public function testRequestBodyNotMatchingItsSize(int $length, string $expectedMessage)
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new MockHttpClient(new MockResponse()), $factory, $factory);

        $file = fopen('php://temp', 'r+');
        fwrite($file, str_repeat('-', 1 << 21));
        $body = $factory->createStreamFromResource($file);
        $this->assertSame(1 << 21, $body->getSize());
        ftruncate($file, $length);

        $this->expectException(Psr18NetworkException::class);
        $this->expectExceptionMessage($expectedMessage);

        $client->sendRequest($factory->createRequest('POST', 'http://localhost')->withBody($body));
    }

    public static function provideRequestBodyNotMatchingItsSize(): iterable
    {
        yield [(1 << 21) + 1, 'Uploaded stream is longer than expected.'];
        yield [(1 << 21) - 1, 'Uploaded stream is shorter than expected.'];
    }

    #[TestWith([null])]
    #[TestWith([7])]
    public function testConsumedBodyWithFailedRewind(?int $size)
    {
        $factory = new Psr17Factory();
        $body = new class('payload', $size) extends UnknownSizeStream {
            public function __construct(string $content, private ?int $size)
            {
                parent::__construct($content);
            }

            public function getSize(): ?int
            {
                return $this->size;
            }

            public function seek($offset, $whence = \SEEK_SET): void
            {
                throw new \RuntimeException('Seek failed');
            }
        };
        $body->getContents();
        $client = new Psr18Client(new MockHttpClient(), $factory, $factory);

        $this->expectException(Psr18NetworkException::class);
        $this->expectExceptionMessage('Cannot rewind the request body.');
        $client->sendRequest($factory->createRequest('POST', 'https://example.com')->withBody($body));
    }

    public function testNetworkException()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $this->expectException(Psr18NetworkException::class);
        $client->sendRequest($factory->createRequest('GET', 'http://localhost:'.self::port(8058)));
    }

    public function testRequestException()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient(), $factory, $factory);

        $this->expectException(Psr18RequestException::class);
        $client->sendRequest($factory->createRequest('BAD.METHOD', 'http://localhost:'.self::port()));
    }

    public function test404()
    {
        $factory = new Psr17Factory();
        $client = new Psr18Client(new NativeHttpClient());

        $response = $client->sendRequest($factory->createRequest('GET', 'http://localhost:'.self::port().'/404'));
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
        $request = $client->createRequest('POST', 'http://localhost:'.self::port().'/post')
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
            $client = new Psr18Client(new MockHttpClient(static fn () => new MockResponse('body', ['response_headers' => ['X-Foo' => array_fill(0, $count, 'bar')]])));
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
        $request = $client->createRequest('POST', 'http://localhost:'.self::port().'/post')
            ->withBody($client->createStream('foo=0123456789'));

        $resultResponse = $client->sendRequest($request);
        $this->assertSame('Very Early Hints', $resultResponse->getReasonPhrase());
    }

    public function testAutoUpgradeHttpVersion()
    {
        $clientWithoutOption = new Psr18Client(new MockHttpClient(static fn (string $method, string $url, array $options) => new MockResponse(json_encode([
            'SERVER_PROTOCOL' => 'HTTP/'.$options['http_version'] ?? '',
        ]), [
            'response_headers' => [
                'Content-Type' => 'application/json',
            ],
        ])));
        $clientWithOptionFalse = $clientWithoutOption->withOptions(['auto_upgrade_http_version' => false]);

        foreach (['1.0', '1.1', '2.0', '3.0'] as $httpVersion) {
            $request = $clientWithoutOption->createRequest('GET', 'http://localhost:'.self::port())
                ->withProtocolVersion($httpVersion);

            $responseWithoutOption = $clientWithoutOption->sendRequest($request);
            $bodyWithoutOption = json_decode((string) $responseWithoutOption->getBody(), true);
            if ('1.0' === $httpVersion) {
                $this->assertSame('HTTP/1.0', $bodyWithoutOption['SERVER_PROTOCOL']);
            } else {
                $this->assertSame('HTTP/', $bodyWithoutOption['SERVER_PROTOCOL']);
            }

            $responseWithOptionFalse = $clientWithOptionFalse->sendRequest($request);
            $bodyWithOptionFalse = json_decode((string) $responseWithOptionFalse->getBody(), true);
            $this->assertSame('HTTP/'.$httpVersion, $bodyWithOptionFalse['SERVER_PROTOCOL']);
        }
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new Psr18Client($inner = new ShutdownAwareClient());
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new Psr18Client($inner = new ResettableClient());
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }
}
