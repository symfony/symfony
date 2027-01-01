<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\DataCollector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\DataCollector\HttpClientDataCollector;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Tests\TestServerPortTrait;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class HttpClientDataCollectorTest extends TestCase
{
    use TestServerPortTrait;

    public static function setUpBeforeClass(): void
    {
        TestHttpServer::start();
    }

    public function testItCollectsRequestCount()
    {
        $httpClient1 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/301',
            ],
        ]);
        $httpClient2 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/404',
            ],
        ]);
        $httpClient3 = $this->httpClientThatHasTracedRequests([]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->registerClient('http_client2', $httpClient2);
        $sut->registerClient('http_client3', $httpClient3);
        $this->assertSame(0, $sut->getRequestCount());
        $sut->lateCollect();
        $this->assertSame(3, $sut->getRequestCount());
    }

    public function testItCollectsErrorCount()
    {
        $httpClient1 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/301',
            ],
        ]);
        $httpClient2 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => '/404',
                'options' => ['base_uri' => 'http://localhost:'.self::port().'/'],
            ],
        ]);
        $httpClient3 = $this->httpClientThatHasTracedRequests([]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->registerClient('http_client2', $httpClient2);
        $sut->registerClient('http_client3', $httpClient3);
        $this->assertSame(0, $sut->getErrorCount());
        $sut->lateCollect();
        $this->assertSame(1, $sut->getErrorCount());
    }

    public function testItCollectsErrorCountByClient()
    {
        $httpClient1 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/301',
            ],
        ]);
        $httpClient2 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => '/404',
                'options' => ['base_uri' => 'http://localhost:'.self::port().'/'],
            ],
        ]);
        $httpClient3 = $this->httpClientThatHasTracedRequests([]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->registerClient('http_client2', $httpClient2);
        $sut->registerClient('http_client3', $httpClient3);
        $this->assertSame([], $sut->getClients());
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        $this->assertSame(0, $collectedData['http_client1']['error_count']);
        $this->assertSame(1, $collectedData['http_client2']['error_count']);
        $this->assertSame(0, $collectedData['http_client3']['error_count']);
    }

    public function testItCollectsTracesByClient()
    {
        $httpClient1 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/301',
            ],
        ]);
        $httpClient2 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => '/404',
                'options' => ['base_uri' => 'http://localhost:'.self::port().'/'],
            ],
        ]);
        $httpClient3 = $this->httpClientThatHasTracedRequests([]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->registerClient('http_client2', $httpClient2);
        $sut->registerClient('http_client3', $httpClient3);
        $this->assertSame([], $sut->getClients());
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        $this->assertCount(2, $collectedData['http_client1']['traces']);
        $this->assertCount(1, $collectedData['http_client2']['traces']);
        $this->assertCount(0, $collectedData['http_client3']['traces']);
    }

    public function testItCollectsTimingAndSizeOfEachRequest()
    {
        $httpClient = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/post',
                'options' => ['body' => 'foo=0123456789'],
            ],
        ]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();
        $traces = $sut->getClients()['http_client']['traces'];
        $this->assertCount(2, $traces);

        $this->assertIsFloat($traces[0]['total_time']);
        $this->assertGreaterThan(0, $traces[0]['total_time']);
        $this->assertIsInt($traces[0]['size_download']);
        $this->assertGreaterThan(0, $traces[0]['size_download']);
        $this->assertArrayNotHasKey('size_upload', $traces[0]);

        $this->assertIsFloat($traces[1]['total_time']);
        $this->assertGreaterThan(0, $traces[1]['total_time']);
        $this->assertGreaterThan(0, $traces[1]['size_download']);
        $this->assertSame(14, $traces[1]['size_upload']);
    }

    public function testItSkipsEmptyTimingAndSize()
    {
        $httpClient = new TraceableHttpClient(new MockHttpClient([
            new MockResponse('', ['total_time' => 0.0, 'size_download' => 0, 'size_upload' => 0]),
            new MockResponse('hello'),
        ]));
        $httpClient->request('GET', 'http://example.com/')->getContent(false);
        $httpClient->request('GET', 'http://example.com/other')->getContent(false);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();
        $traces = $sut->getClients()['http_client']['traces'];

        // an empty response body is a meaningful value, an empty request body is the default
        $this->assertArrayNotHasKey('total_time', $traces[0]);
        $this->assertSame(0, $traces[0]['size_download']);
        $this->assertArrayNotHasKey('size_upload', $traces[0]);

        // transports that report no size at all are not reported either
        $this->assertArrayNotHasKey('size_download', $traces[1]);
        $this->assertArrayNotHasKey('size_upload', $traces[1]);
    }

    public function testItShowsNextToTheContentThatTheContentIsTruncated()
    {
        $httpClient = new TraceableHttpClient(new MockHttpClient(new MockResponse('hello')));
        $httpClient->request('GET', 'http://example.com/', ['extra' => ['trace_content' => 2]])->getContent();
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();
        $trace = $sut->getClients()['http_client']['traces'][0];

        $this->assertSame(['he'], $trace['info']['response_content']->getValue(true));
        $this->assertTrue($trace['info']['trace_content_truncated']);
    }

    public function testItCollectsTotalTime()
    {
        $httpClient1 = new TraceableHttpClient(new MockHttpClient(new MockResponse('', ['total_time' => 0.5])));
        $httpClient1->request('GET', 'http://example.com/')->getContent(false);
        $httpClient2 = new TraceableHttpClient(new MockHttpClient(new MockResponse('', ['total_time' => 0.25])));
        $httpClient2->request('GET', 'http://example.com/other')->getContent(false);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->registerClient('http_client2', $httpClient2);
        $this->assertSame(0.0, $sut->getTotalTime());
        $sut->lateCollect();

        $this->assertSame(0.75, $sut->getTotalTime());
    }

    public function testItIsEmptyAfterReset()
    {
        $httpClient1 = $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/',
            ],
        ]);
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client1', $httpClient1);
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        $this->assertCount(1, $collectedData['http_client1']['traces']);
        $sut->reset();
        $this->assertSame([], $sut->getClients());
        $this->assertSame(0, $sut->getErrorCount());
        $this->assertSame(0, $sut->getRequestCount());
        $this->assertSame(0.0, $sut->getTotalTime());
    }

    #[DataProvider('provideCurlRequests')]
    public function testItGeneratesCurlCommandsAsExpected(array $request, string $expectedCurlCommand)
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([$request]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];

        self::assertSame(str_replace(['"', "'"], '', $expectedCurlCommand), str_replace(['"', "'"], '', $curlCommand));
    }

    public static function provideCurlRequests(): iterable
    {
        yield 'GET' => [
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/json',
            ],
            'curl \\
  --compressed \\
  --request GET \\
  --url http://localhost:'.self::port().'/json \\
  --header Accept: */* \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)',
        ];
        yield 'GET with base uri' => [
            [
                'method' => 'GET',
                'url' => '1',
                'options' => [
                    'base_uri' => 'http://localhost:'.self::port().'/json/',
                ],
            ],
            'curl \\
  --compressed \\
  --request GET \\
  --url http://localhost:'.self::port().'/json/1 \\
  --header Accept: */* \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)',
        ];
        yield 'GET with resolve' => [
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'resolve' => [
                        'localhost' => '127.0.0.1',
                        'example.com' => null,
                    ],
                ],
            ],
            'curl \\
  --compressed \\
  --resolve localhost:'.self::port().':127.0.0.1 \\
  --request GET \\
  --url http://localhost:'.self::port().'/json \\
  --header Accept: */* \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)',
        ];
        yield 'HEAD' => [
            [
                'method' => 'HEAD',
                'url' => 'http://localhost:'.self::port().'/json',
            ],
            'curl \\
  --compressed \\
  --head \\
  --url http://localhost:'.self::port().'/json \\
  --header Accept: */* \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)',
        ];
        yield 'POST with string body' => [
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'body' => 'foo bar baz',
                ],
            ],
            'curl \\
  --compressed \\
  --request POST \\
  --url http://localhost:'.self::port().'/json \\
  --header Accept: */* \\
  --header Content-Length: 11 \\
  --header Content-Type: application/x-www-form-urlencoded \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native) \\
  --data-raw foo bar baz',
        ];
        yield 'POST with array body' => [
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'body' => [
                        'foo' => 'fooval',
                        'bar' => 'barval',
                        'baz' => 'bazval',
                        'foobar' => [
                            'baz' => 'bazval',
                            'qux' => 'quxval',
                        ],
                        'bazqux' => ['bazquxval1', 'bazquxval2'],
                        'object' => (object) [
                            'fooprop' => 'foopropval',
                            'barprop' => 'barpropval',
                        ],
                        'tostring' => new class {
                            public function __toString(): string
                            {
                                return 'tostringval';
                            }
                        },
                    ],
                ],
            ],
            'curl \\
  --compressed \\
  --request POST \\
  --url http://localhost:'.self::port().'/json \\
  --header Accept: */* \\
  --header Content-Type: application/x-www-form-urlencoded \\
  --header Content-Length: 211 \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native) \\
  --data-raw foo=fooval --data-raw bar=barval --data-raw baz=bazval --data-raw foobar%5Bbaz%5D=bazval --data-raw foobar%5Bqux%5D=quxval --data-raw bazqux%5B0%5D=bazquxval1 --data-raw bazqux%5B1%5D=bazquxval2 --data-raw object%5Bfooprop%5D=foopropval --data-raw object%5Bbarprop%5D=barpropval --data-raw tostring=tostringval',
        ];

        // escapeshellarg on Windows replaces double quotes & percent signs with spaces
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            yield 'GET with query' => [
                [
                    'method' => 'GET',
                    'url' => 'http://localhost:'.self::port().'/?foo=fooval&bar=barval',
                    'options' => [
                        'query' => [
                            'bar' => 'newbarval',
                            'foobar' => [
                                'baz' => 'bazval',
                                'qux' => 'quxval',
                            ],
                            'bazqux' => ['bazquxval1', 'bazquxval2'],
                        ],
                    ],
                ],
                'curl \\
  --compressed \\
  --request GET \\
  --url http://localhost:'.self::port().'/?foo=fooval&bar=newbarval&foobar[baz]=bazval&foobar[qux]=quxval&bazqux[0]=bazquxval1&bazqux[1]=bazquxval2 \\
  --header Accept: */* \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)',
            ];
            yield 'POST with json' => [
                [
                    'method' => 'POST',
                    'url' => 'http://localhost:'.self::port().'/json',
                    'options' => [
                        'json' => [
                            'foo' => [
                                'bar' => 'baz',
                                'qux' => [1.10, 1.0],
                                'fred' => ['<foo>', "'bar'", '"baz"', '&belong&'],
                            ],
                        ],
                    ],
                ],
                'curl \\
  --compressed \\
  --request POST \\
  --url http://localhost:'.self::port().'/json \\
  --header Content-Type: application/json \\
  --header Accept: */* \\
  --header Content-Length: 121 \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native) \\
  --data-raw {"foo":{"bar":"baz","qux":[1.1,1.0],"fred":["\u003Cfoo\u003E","\u0027bar\u0027","\u0022baz\u0022","\u0026belong\u0026"]}}',
            ];
        }
    }

    public function testItEscapesCurlCommandArgumentsForAPosixShell()
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'headers' => [
                        'X-Shell' => 'a`id`b $(id) & echo',
                        'X-Binary' => "a\xffb",
                    ],
                    'body' => "it's `id` \$(id)",
                ],
            ],
        ]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];

        self::assertStringContainsString("--header 'X-Shell: a`id`b \$(id) & echo'", $curlCommand);
        self::assertStringContainsString("--header 'X-Binary: a\xffb'", $curlCommand);
        self::assertStringContainsString("--data-raw 'it'\\''s `id` \$(id)'", $curlCommand);
    }

    public function testItGeneratesCurlCommandsWithEncodedFormData()
    {
        $curlCommand = $this->generateCurlCommandFromDebugInfo("> POST / HTTP/1.1\r\nHost: example.com\r\nContent-Length: 51\r\n\r\n", options: ['body' => ['email' => 'user@example.com', 'text' => 'a+b & c=d']]);

        self::assertStringEndsWith("--data-raw 'email=user%40example.com' --data-raw 'text=a%2Bb+%26+c%3Dd'", $curlCommand);
    }

    #[DataProvider('provideFalsyPayloads')]
    public function testItGeneratesCurlCommandsWithFalsyPayloads(array $options, string $expectedPayload)
    {
        $curlCommand = $this->generateCurlCommandFromDebugInfo("> POST / HTTP/1.1\r\nHost: example.com\r\nContent-Length: ".\strlen($expectedPayload)."\r\n\r\n", options: $options);

        self::assertStringEndsWith("--data-raw '".$expectedPayload."'", $curlCommand);
    }

    public static function provideFalsyPayloads(): iterable
    {
        yield 'empty JSON array' => [['json' => []], '[]'];
        yield 'JSON zero' => [['json' => 0], '0'];
        yield 'JSON false' => [['json' => false], 'false'];
        yield 'JSON empty string' => [['json' => ''], '""'];
        yield 'body with a zero' => [['body' => '0'], '0'];
    }

    #[DataProvider('provideEmptyBodies')]
    public function testItGeneratesCurlCommandsWithoutDataForEmptyBodies(array $options)
    {
        $curlCommand = $this->generateCurlCommandFromDebugInfo("> POST / HTTP/1.1\r\nHost: example.com\r\nContent-Length: 0\r\n\r\n", options: $options);

        self::assertStringEndsWith("--header 'Content-Length: 0'", $curlCommand);
    }

    public static function provideEmptyBodies(): iterable
    {
        yield 'no body' => [[]];
        yield 'empty string' => [['body' => '']];
        yield 'empty array' => [['body' => []]];
        yield 'null' => [['json' => null, 'body' => null]];
    }

    #[RequiresPhpExtension('curl')]
    public function testItGeneratesCurlCommandsForPendingResponses()
    {
        $httpClient = new TraceableHttpClient(new CurlHttpClient());
        $response = $httpClient->request('POST', 'http://localhost:'.self::port().'/timeout-body', ['json' => ['foo' => 'bar']]);
        $response->getStatusCode();

        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();
        $curlCommand = $sut->getClients()['http_client']['traces'][0]['curlCommand'];

        self::assertStringContainsString("--data-raw '{\"foo\":\"bar\"}'", $curlCommand);
    }

    public function testItDoesNotFollowRedirectionsWhenGeneratingCurlCommands()
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/301',
                'options' => [
                    'auth_basic' => 'foo:bar',
                ],
            ],
        ]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];
        self::assertSame('curl \\
  --compressed \\
  --request GET \\
  --url http://localhost:'.self::port().'/301 \\
  --header Accept: */* \\
  --header Authorization: Basic Zm9vOmJhcg== \\
  --header Accept-Encoding: gzip \\
  --header User-Agent: Symfony HttpClient (Native)', str_replace(['"', "'"], '', $curlCommand)
        );
    }

    public function testItDoesNotGeneratesCurlCommandsForUnsupportedBodyType()
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([
            [
                'method' => 'GET',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'body' => static fn (int $size): string => '',
                ],
            ],
        ]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];
        self::assertNull($curlCommand);
    }

    public function testItDoesGenerateCurlCommandsForBigData()
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'body' => str_repeat('1', 257000),
                ],
            ],
        ]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];
        self::assertNotNull($curlCommand);
    }

    public function testItDoesNotGeneratesCurlCommandsForUploadedFiles()
    {
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $this->httpClientThatHasTracedRequests([
            [
                'method' => 'POST',
                'url' => 'http://localhost:'.self::port().'/json',
                'options' => [
                    'body' => ['file' => fopen('data://text/plain,', 'r')],
                ],
            ],
        ]));
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];
        self::assertNull($curlCommand);
    }

    #[RequiresPhpExtension('curl')]
    public function testGeneratingCurlCommandForArraysWithResourcesAndUnreachableHost()
    {
        $httpClient = new TraceableHttpClient(new CurlHttpClient());
        try {
            $httpClient->request('POST', 'http://localhast:8057/', [
                'body' => ['file' => fopen('data://text/plain,', 'r')],
            ]);
        } catch (TransportException) {
        }
        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();
        $collectedData = $sut->getClients();
        self::assertCount(1, $collectedData['http_client']['traces']);
        $curlCommand = $collectedData['http_client']['traces'][0]['curlCommand'];
        self::assertNull($curlCommand);
    }

    #[DataProvider('provideDefaultPorts')]
    public function testItUsesTheDefaultPortOfTheSchemeInResolve(string $url, int $expectedPort)
    {
        $curlCommand = $this->generateCurlCommandFromDebugInfo("> GET / HTTP/1.1\r\nHost: example.com\r\n\r\n< HTTP/1.1 200 OK\r\n< \r\n", $url, ['resolve' => ['example.com' => '127.0.0.1']]);

        self::assertStringContainsString("--resolve 'example.com:$expectedPort:127.0.0.1'", $curlCommand);
    }

    public function testCurlCommandUsesFirstAddressFromResolveList()
    {
        $command = $this->generateCurlCommandFromDebugInfo("> GET / HTTP/1.1\r\nHost: example.com\r\n\r\n< HTTP/1.1 200 OK\r\n< \r\n", 'http://example.com/', ['resolve' => ['example.com' => ['192.0.2.1', '192.0.2.2']]]);

        self::assertStringContainsString("--resolve 'example.com:80:192.0.2.1'", $command);
    }

    public static function provideDefaultPorts(): iterable
    {
        yield 'http' => ['http://example.com/', 80];
        yield 'https' => ['https://example.com/', 443];
    }

    public function testItGeneratesCurlCommandsForTheFirstRequestOnly()
    {
        $request = "> GET / HTTP/1.1\r\nHost: example.com\r\nAccept: */*\r\n\r\n";
        $curlCommand = $this->generateCurlCommandFromDebugInfo($request."* Connection died, retrying a fresh connect (retry count: 1)\n".$request."< HTTP/1.1 200 OK\r\n< \r\n");

        self::assertSame("curl \\\n  --compressed \\\n  --request GET \\\n  --url 'http://example.com/' \\\n  --header 'Accept: */*'", $curlCommand);
    }

    public function testItGeneratesCurlCommandsForTheRequestSentThroughAProxyTunnel()
    {
        $tunnel = "* Establishing HTTP proxy tunnel to example.com:443\n> CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\nProxy-Authorization: Basic dXNlcjpwYXNz\r\nProxy-Connection: Keep-Alive\r\n\r\n< HTTP/1.1 200 Connection established\r\n< \r\n* CONNECT tunnel established, response 200\n";
        $request = "> GET / HTTP/1.1\r\nHost: example.com\r\nAccept: */*\r\n\r\n";
        $curlCommand = $this->generateCurlCommandFromDebugInfo($tunnel.$request."< HTTP/1.1 200 OK\r\n< \r\n", 'https://example.com/');

        self::assertSame("curl \\\n  --compressed \\\n  --request GET \\\n  --url 'https://example.com/' \\\n  --header 'Accept: */*'", $curlCommand);
    }

    public function testItDoesNotGenerateCurlCommandsWhenTheProxyTunnelFails()
    {
        $tunnel = "> CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\nProxy-Connection: Keep-Alive\r\n\r\n< HTTP/1.1 407 Proxy Authentication Required\r\n< \r\n";

        self::assertNull($this->generateCurlCommandFromDebugInfo($tunnel, 'https://example.com/'));
    }

    public function testItDoesNotGenerateCurlCommandsWhenTheDebugInfoIsDisabled()
    {
        self::assertNull($this->generateCurlCommandFromDebugInfo('Due to a bug in curl 7.64.0, the debug log is disabled; use another version to work around the issue.'));
    }

    private function generateCurlCommandFromDebugInfo(string $debug, string $url = 'http://example.com/', array $options = []): ?string
    {
        $httpClient = new TraceableHttpClient(new MockHttpClient(new MockResponse('', ['debug' => $debug])));
        $httpClient->request('GET', $url, $options)->getContent();

        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $httpClient);
        $sut->lateCollect();

        return $sut->getClients()['http_client']['traces'][0]['curlCommand'];
    }

    private function httpClientThatHasTracedRequests($tracedRequests): TraceableHttpClient
    {
        $httpClient = new TraceableHttpClient(new NativeHttpClient());

        foreach ($tracedRequests as $request) {
            $response = $httpClient->request($request['method'], $request['url'], $request['options'] ?? []);
            $response->getContent(false); // disables exceptions from destructors
        }

        return $httpClient;
    }

    #[DataProvider('provideClientIsResetWhenExpectedCases')]
    public function testClientIsResetWhenExpected(\Closure $request, bool $wasReset)
    {
        $mockHttpClient = new class extends MockHttpClient {
            public bool $wasReset = false;

            public function reset(): void
            {
                parent::reset();

                $this->wasReset = true;
            }
        };

        $sut = new HttpClientDataCollector();
        $sut->registerClient('http_client', $traceableHttpClient = new TraceableHttpClient($mockHttpClient));
        $request($traceableHttpClient);
        $sut->lateCollect();

        $this->assertSame($wasReset, $mockHttpClient->wasReset);
    }

    public static function provideClientIsResetWhenExpectedCases(): iterable
    {
        yield [
            static function (TraceableHttpClient $traceableHttpClient) {
                $response = $traceableHttpClient->request('GET', 'http://localhost/');
                $response->getContent();
            },
            true,
        ];

        yield [
            static fn () => null,
            false,
        ];
    }
}
