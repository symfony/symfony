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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\CachePolicy;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

#[CoversClass(CachingHttpClient::class)]
#[Group('time-sensitive')]
class CachingHttpClientTest extends TestCase
{
    use TestServerPortTrait;

    private TagAwareAdapterInterface $cacheAdapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheAdapter = new TagAwareAdapter(new ArrayAdapter());

        if (class_exists(ClockMock::class)) {
            ClockMock::register(TagAwareAdapter::class);
        }
    }

    public function testBypassCacheWhenBodyPresent()
    {
        // If a request has a non-empty body, caching should be bypassed.
        $client = $this->buildClient([
            new MockResponse('cached response', ['http_code' => 200]),
            new MockResponse('non-cached response', ['http_code' => 200]),
        ]);

        // First request with a body; should always call underlying client.
        $options = ['body' => 'non-empty'];
        $client->request('GET', 'http://example.com/foo-bar', $options);
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame('non-cached response', $response->getContent(), 'Request with body should bypass cache.');
    }

    public function testItCachesQueryResponses()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $options = ['body' => 'query=foo', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']];
        $response = $client->request('QUERY', 'http://example.com/search', $options);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $options);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testDifferentQueryBodiesDoNotCollideInCache()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('bar', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('baz', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $headers = ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded']];

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => 'foo'] + $headers);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => 'foo'] + $headers);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => 'bar'] + $headers);
        $this->assertSame('bar', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/searchfoo', ['body' => ''] + $headers);
        $this->assertSame('baz', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => 'foo'] + $headers);
        $this->assertSame('foo', $response->getContent());
    }

    public function testQueryBodiesWithEmbeddedNullByteDoNotCollideInCache()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('bar', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $headers = ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded']];

        // bodies containing raw null bytes must still map to distinct cache entries
        $response = $client->request('QUERY', 'http://example.com/search', ['body' => "\0foo"] + $headers);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => "foo\0"] + $headers);
        $this->assertSame('bar', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => "\0foo"] + $headers);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', ['body' => "foo\0"] + $headers);
        $this->assertSame('bar', $response->getContent());
    }

    public function testQueryRequestsWithDifferentContentTypeDoNotCollideInCache()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('bar', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $formEncoded = [
            'body' => 'query=foo',
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
        ];
        $json = [
            'body' => 'query=foo',
            'headers' => ['Content-Type' => 'application/json'],
        ];

        $response = $client->request('QUERY', 'http://example.com/search', $formEncoded);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $formEncoded);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $json);
        $this->assertSame('bar', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $json);
        $this->assertSame('bar', $response->getContent());
    }

    public function testBypassCacheForQueryWithStreamedBody()
    {
        $client = $this->buildClient([
            new MockResponse('first stream response', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('second stream response', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('string body response', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $streamedOptions = ['body' => static function () { yield 'query=foo'; }];
        $response = $client->request('QUERY', 'http://example.com/search', $streamedOptions);
        $this->assertSame('first stream response', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $streamedOptions);
        $this->assertSame('second stream response', $response->getContent(), 'Streamed body should bypass cache.');

        $stringOptions = ['body' => 'query=foo', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']];
        $response = $client->request('QUERY', 'http://example.com/search', $stringOptions);
        $this->assertSame('string body response', $response->getContent());

        $response = $client->request('QUERY', 'http://example.com/search', $stringOptions);
        $this->assertSame('string body response', $response->getContent(), 'String body should be served from cache.');
    }

    public function testBypassCacheWhenRangeHeaderPresent()
    {
        // If a "range" header is present, caching is bypassed.
        $client = $this->buildClient([
            new MockResponse('first response', ['http_code' => 200]),
            new MockResponse('second response', ['http_code' => 200]),
        ]);

        $options = [
            'headers' => ['Range' => 'bytes=0-100'],
        ];
        $client->request('GET', 'http://example.com/foo-bar', $options);
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame('second response', $response->getContent(), 'Presence of range header must bypass caching.');
    }

    public function testBypassCacheForNonCacheableMethod()
    {
        // Methods not in CACHEABLE_METHODS (e.g. POST) bypass caching.
        $client = $this->buildClient([
            new MockResponse('first response', ['http_code' => 200]),
            new MockResponse('second response', ['http_code' => 200]),
        ]);

        $client->request('POST', 'http://example.com/foo-bar');
        $response = $client->request('POST', 'http://example.com/foo-bar');
        $this->assertSame('second response', $response->getContent(), 'Non-cacheable method must bypass caching.');
    }

    public function testItDoesNotCacheQueryWithoutContentType()
    {
        // A QUERY request without a Content-Type header is malformed per RFC 10008 §2 and must bypass caching.
        $client = $this->buildClient([
            new MockResponse('first response', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('second response', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $options = ['body' => 'query=foo'];
        $client->request('QUERY', 'http://example.com/search', $options);
        $response = $client->request('QUERY', 'http://example.com/search', $options);
        $this->assertSame('second response', $response->getContent(), 'Missing Content-Type must bypass caching.');
    }

    public function testItServesResponseFromCache()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
        $this->assertSame('2', $response->getHeaders()['age'][0]);
    }

    #[DataProvider('provideMissingCachedChunk')]
    public function testItTreatsMissingCachedChunkAsCacheMiss(array $options, int $status)
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('replacement', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());

        self::deleteCachedChunk($items, 'first second');

        $response = $client->request('GET', $url, $options);
        $this->assertSame($status, $response->getStatusCode());

        if (200 === $status) {
            $this->assertSame('replacement', $response->getContent());
            $this->assertSame('replacement', $client->request('GET', $url)->getContent());
            $this->assertSame(2, $mockClient->getRequestsCount());
        } else {
            $this->assertSame('', $response->getContent(false));
            $this->assertSame(1, $mockClient->getRequestsCount());
        }
    }

    public static function provideMissingCachedChunk(): iterable
    {
        yield 'origin fallback' => [[], 200];
        yield 'cache only' => [['headers' => ['Cache-Control' => 'only-if-cached']], 504];
    }

    public function testItRefetchesWithoutValidatorsWhenRevalidatedCachedChunkIsMissing()
    {
        $items = new ArrayAdapter(0, false);
        $replacement = new MockResponse('replacement', ['response_headers' => ['Cache-Control' => 'max-age=300']]);
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['Cache-Control' => 'max-age=0', 'ETag' => '"abc"']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"']]),
            $replacement,
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());
        self::deleteCachedChunk($items, 'first second');

        $response = $client->request('GET', $url);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('replacement', $response->getContent());
        $this->assertArrayNotHasKey('if-none-match', $replacement->getRequestOptions()['normalized_headers']);
        $this->assertCount(1, self::getCachedChunkKeys($items, 'replacement'));

        $this->assertSame('replacement', $client->request('GET', $url)->getContent());
        $this->assertSame(3, $mockClient->getRequestsCount());
    }

    public function testItDoesNotRevalidateTheRefetchOfAMissingCachedChunk()
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['Cache-Control' => 'max-age=0', 'ETag' => '"abc"']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"']]),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());
        self::deleteCachedChunk($items, 'first second');

        $this->assertSame(304, $client->request('GET', $url)->getStatusCode());
        $this->assertSame(3, $mockClient->getRequestsCount());
    }

    public function testItForwardsServerErrorWhenStaleCachedChunkIsMissing()
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['Cache-Control' => 'max-age=0, stale-if-error=60']]),
            new MockResponse('error', ['http_code' => 500]),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());
        self::deleteCachedChunk($items, 'first second');

        $response = $client->request('GET', $url);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('error', $response->getContent(false));
    }

    public function testItForwardsTransportErrorWhenStaleCachedChunkIsMissing()
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['Cache-Control' => 'max-age=0, stale-if-error=60']]),
            new MockResponse('', ['error' => 'Connection refused']),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());
        self::deleteCachedChunk($items, 'first second');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection refused');

        $client->request('GET', $url)->getStatusCode();
    }

    public function testItComputesAgeFromOldDateHeaderWhenNoAgeHeader()
    {
        $date = gmdate('D, d M Y H:i:s', time() - 60).' GMT';

        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                    'Date' => $date,
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $age = (int) $response->getHeaders()['age'][0];

        $this->assertGreaterThanOrEqual(60, $age);
        $this->assertLessThan(70, $age);
    }

    public function testItIncludesIncomingAgeHeaderWhenServingFromCache()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                    'Age' => '10',
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $age = (int) $response->getHeaders()['age'][0];

        $this->assertGreaterThanOrEqual(12, $age);
        $this->assertLessThan(20, $age);
    }

    public function testItSupportsVaryHeader()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                    'Vary' => 'Foo, Bar',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        // Request with one set of headers.
        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Foo' => 'foo', 'Bar' => 'bar']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // Same headers: should return cached "foo".
        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Foo' => 'foo', 'Bar' => 'bar']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // Different header values: returns a new response.
        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Foo' => 'bar', 'Bar' => 'foo']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testVariantsOfTheSameUrlAreCachedSideBySide()
    {
        $requestCount = 0;
        $client = new CachingHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestCount): MockResponse {
            ++$requestCount;

            return new MockResponse($options['normalized_headers']['accept'][0], ['response_headers' => ['Cache-Control' => 'max-age=300', 'Vary' => 'Accept']]);
        }), $this->cacheAdapter);

        foreach (['first', 'second'] as $round) {
            foreach (['application/json', 'application/xml'] as $type) {
                $response = $client->request('GET', 'http://example.com/', ['headers' => ['Accept' => $type]]);
                $this->assertSame('Accept: '.$type, $response->getContent(), $round);
            }
        }

        $this->assertSame(2, $requestCount);
    }

    public function testResponseStoredBeforeTheVaryHeaderChangedIsEvicted()
    {
        $client = new CachingHttpClient(new MockHttpClient([
            new MockResponse('for foo', ['response_headers' => ['Cache-Control' => 'max-age=300', 'Vary' => 'Foo']]),
            new MockResponse('without vary', ['response_headers' => ['Cache-Control' => 'max-age=1']]),
            new MockResponse('for bar', ['response_headers' => ['Cache-Control' => 'max-age=300', 'Vary' => 'Foo']]),
            new MockResponse('for foo again', ['response_headers' => ['Cache-Control' => 'max-age=300', 'Vary' => 'Foo']]),
        ]), $this->cacheAdapter);

        $this->assertSame('for foo', $client->request('GET', 'http://example.com/', ['headers' => ['Foo' => 'foo']])->getContent());
        $this->assertSame('for foo', $client->request('GET', 'http://example.com/', ['headers' => ['Foo' => 'foo']])->getContent());
        $this->assertSame('without vary', $client->request('GET', 'http://example.com/', ['headers' => ['Foo' => 'bar']])->getContent());
        sleep(2);
        $this->assertSame('for bar', $client->request('GET', 'http://example.com/', ['headers' => ['Foo' => 'bar']])->getContent());
        $this->assertSame('for foo again', $client->request('GET', 'http://example.com/', ['headers' => ['Foo' => 'foo']])->getContent());
    }

    public function testItDoesNotStoreConnectionNominatedHopByHopHeaders()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control: max-age=300',
                    'Connection: X-Hop-By-Hop',
                    'Keep-Alive: timeout=5',
                    'TE: trailers',
                    'Trailer: X-Trailer',
                    'Transfer-Encoding: chunked',
                    'Upgrade: websocket',
                    'X-Hop-By-Hop: secret',
                    'X-Keep: persisted',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame('secret', $response->getHeaders()['x-hop-by-hop'][0]);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $headers = $response->getHeaders();

        $this->assertArrayNotHasKey('x-hop-by-hop', $headers);
        $this->assertArrayNotHasKey('keep-alive', $headers);
        $this->assertArrayNotHasKey('te', $headers);
        $this->assertArrayNotHasKey('trailer', $headers);
        $this->assertArrayNotHasKey('transfer-encoding', $headers);
        $this->assertArrayNotHasKey('upgrade', $headers);
        $this->assertSame('persisted', $headers['x-keep'][0]);
    }

    public function testItDoesNotKeepConnectionNominatedHeadersAfter304Revalidation()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'ETag: "abc"',
                    'Cache-Control: max-age=0',
                    'X-Hop: old',
                ],
            ]),
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => [
                    'ETag: "abc"',
                    'Connection: X-Hop',
                    'X-Hop: new',
                    'Cache-Control: max-age=300',
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, sharedCache: false);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame('old', $response->getHeaders()['x-hop'][0]);
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertArrayNotHasKey('x-hop', $response->getHeaders());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertArrayNotHasKey('x-hop', $response->getHeaders());
        $this->assertSame('foo', $response->getContent());
    }

    public function testItDoesntServeAStaleResponse()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=5',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        // The first request returns "foo".
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(4);

        // After 4 seconds, the cached response is still considered valid.
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(1);

        // After an extra second the cache expires, so a new response is served.
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testAResponseWithoutExpirationAsStale()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'public',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        // The first request returns "foo".
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // After an extra second the cache expires, so a new response is served.
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testItRevalidatesAResponseWithNoCacheDirective()
    {
        // Use a private cache (sharedCache = false) so that revalidation is performed.
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => [
                        'Cache-Control' => 'no-cache, max-age=5',
                    ],
                ]),
                new MockResponse('bar'),
            ],
            sharedCache: false);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // The next request revalidates the response and should fetch "bar".
        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testItServesAStaleResponseIfError()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 404,
                    'response_headers' => [
                        'Cache-Control' => 'max-age=1, stale-if-error=5',
                    ],
                ]),
                new MockResponse('Internal Server Error', ['http_code' => 500]),
            ],
            sharedCache: false);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));

        sleep(5);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));
    }

    public function testSharedCacheDoesNotServeStaleResponseOnErrorWhenExpiredByMixedCaseSMaxAge()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 404,
                'response_headers' => [
                    'Cache-Control' => 'S-MaxAge=1, max-age=100, stale-if-error=5',
                ],
            ]),
            new MockResponse('Internal Server Error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));

        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(504, $response->getStatusCode());
    }

    public function testSharedCacheServesStaleResponseOnErrorWithMalformedSMaxAgeAndStaleIfError()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 404,
                'response_headers' => [
                    'Cache-Control' => 's-maxage=abc, stale-if-error=9999999999',
                ],
            ]),
            new MockResponse('Internal Server Error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-s-maxage-stale-if-error');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-s-maxage-stale-if-error');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));
    }

    public function testSharedCacheServesStaleResponseOnErrorWithDuplicateSMaxAgeAndStaleIfError()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 404,
                'response_headers' => [
                    'Cache-Control' => 's-maxage=1, s-maxage=2, stale-if-error=9999999999',
                ],
            ]),
            new MockResponse('Internal Server Error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-s-maxage-stale-if-error');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-s-maxage-stale-if-error');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent(false));
    }

    public function testPrivateCacheWithSharedCacheFalse()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => [
                        'Cache-Control' => 'private, max-age=5',
                    ],
                ]),
                new MockResponse('should not be served'),
            ],
            sharedCache: false);

        $response = $client->request('GET', 'http://example.com/test-private');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/test-private');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testItDoesntStoreAResponseWithNoStoreDirective()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'NO-STORE',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testItDoesntStoreAResponseWithUppercaseNoStoreDirectiveEvenWithMaxAge()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300, NO-STORE',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-no-store');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-no-store');
        $this->assertSame('bar', $response->getContent());
    }

    public function testItRevalidatesFreshResponseWhenRequestNoCacheDirectiveIsPresent()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
            new MockResponse('baz', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'no-cache']])->getContent());
    }

    public function testItRevalidatesFreshResponseWhenRequestMaxAgeZeroDirectiveIsPresent()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'max-age=0']])->getContent());
    }

    public function testRequestNoStoreBypassesLookupAndStorage()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'no-store']])->getContent());
        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
    }

    public function testOnlyIfCachedReturnsGatewayTimeoutOnCacheMiss()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'only-if-cached']]);
        $this->assertSame(504, $response->getStatusCode());
    }

    public function testOnlyIfCachedReturnsGatewayTimeoutWhenCacheIsBypassed()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'only-if-cached', 'Range' => 'bytes=0-100']]);

        $this->assertSame(504, $response->getStatusCode());
        $this->assertSame(0, $mockClient->getRequestsCount());
    }

    public function testOnlyIfCachedReturnsFreshCachedResponse()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'only-if-cached']]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testOnlyIfCachedReturnsGatewayTimeoutOnStaleCachedResponse()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=1',
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'only-if-cached']]);
        $this->assertSame(504, $response->getStatusCode());
    }

    public function testOnlyIfCachedWithNoCacheReturnsGatewayTimeout()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'only-if-cached, no-cache']]);

        $this->assertSame(504, $response->getStatusCode());
    }

    public function testRequestMaxAgeRejectsTooOldCachedResponse()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        sleep(2);

        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'max-age=1']])->getContent());
    }

    public function testRequestNoCachePreventsStaleIfErrorFallback()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=1, stale-if-error=60',
                ],
            ]),
            new MockResponse('error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'no-cache']]);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('error', $response->getContent(false));
    }

    public function testRequestMaxAgePreventsStaleIfErrorFallbackWhenCachedResponseIsTooOld()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300, stale-if-error=60',
                ],
            ]),
            new MockResponse('error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'max-age=1']]);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('error', $response->getContent(false));
    }

    public function testMalformedRequestMaxAgeIsIgnored()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'max-age=1x']])->getContent());
    }

    public function testRequestCacheControlParsesQuotedMixedCaseMaxAgeDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'MaX-aGe="0"']])->getContent());
    }

    public function testRequestCacheControlParsesMixedCaseNoCacheDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'NO-CACHE']])->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseFromRequestWithAuthorization()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                ]),
                new MockResponse('bar'),
            ],
            [
                'base_uri' => 'http://example.com',
                'headers' => [
                    'Authorization' => 'foo',
                ],
            ]
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testASharedCacheStoresAResponseWithPublicDirectiveFromRequestWithAuthorization()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => [
                        'Cache-Control' => 'public, max-age=300',
                    ],
                ]),
                new MockResponse('should not be served'),
            ],
            [
                'base_uri' => 'http://example.com',
                'headers' => [
                    'Authorization' => 'foo',
                ],
            ],
            true
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testASharedCacheStoresAResponseWithSMaxAgeDirectiveFromRequestWithAuthorization()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => [
                        'Cache-Control' => 's-maxage=5',
                    ],
                ]),
                new MockResponse('should not be served'),
            ],
            [
                'base_uri' => 'http://example.com',
                'headers' => [
                    'Authorization' => 'foo',
                ],
            ],
            true
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseWithMalformedSMaxAgeDirectiveFromRequestWithAuthorization()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 's-maxage=abc',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
            ['base_uri' => 'http://example.com', 'headers' => ['Authorization' => 'foo']],
            sharedCache: true,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-s-maxage');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-s-maxage');
        $this->assertSame('bar', $response->getContent());
    }

    public function testItStoresAResponseWithUppercaseMaxAgeDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'MAX-AGE=300',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testItStoresAResponseWithQuotedUppercaseMaxAgeDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'MAX-AGE="300"',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-quoted-max-age');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-quoted-max-age');
        $this->assertSame('foo', $response->getContent());
    }

    public function testItStoresAResponseWithEmptyCacheControlDirectives()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => ',,, max-age=300,,',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-empty-cache-control-directives');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-empty-cache-control-directives');
        $this->assertSame('foo', $response->getContent());
    }

    public function testItDoesntStoreAResponseWithMalformedMaxAgeDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=3x0',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-max-age');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-malformed-max-age');
        $this->assertSame('bar', $response->getContent());
    }

    public function testItDoesntStoreAResponseWithQuotedCommaInMaxAgeDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age="3,0"',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-quoted-comma-max-age');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-quoted-comma-max-age');
        $this->assertSame('bar', $response->getContent());
    }

    public function testCacheControlDuplicateDirectiveInvalidatesFreshness()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=0, MAX-AGE=300',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-max-age');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-max-age');
        $this->assertSame('bar', $response->getContent());
    }

    public function testCacheControlDuplicateDirectiveAcrossHeaderLinesInvalidatesFreshness()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => ['max-age=0', 'MAX-AGE=300'],
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-max-age-header-lines');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-duplicate-max-age-header-lines');
        $this->assertSame('bar', $response->getContent());
    }

    public function testASharedCacheStoresAResponseWithUppercasePublicDirectiveFromRequestWithAuthorization()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'PUBLIC, max-age=300',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
            ['base_uri' => 'http://example.com', 'headers' => ['Authorization' => 'foo']],
            sharedCache: true,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-public');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-public');
        $this->assertSame('foo', $response->getContent());
    }

    public function testASharedCacheStoresAResponseWithUppercaseSMaxAgeDirectiveFromRequestWithAuthorization()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'S-MAXAGE=300',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
            ['base_uri' => 'http://example.com', 'headers' => ['Authorization' => 'foo']],
            sharedCache: true,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-s-maxage');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-s-maxage');
        $this->assertSame('foo', $response->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseWithUppercasePrivateDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'PRIVATE, max-age=300',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
            sharedCache: true,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-private');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-private');
        $this->assertSame('bar', $response->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseWithUppercaseNoStoreDirective()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'NO-STORE, max-age=300',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $client = new CachingHttpClient(
            $mockClient,
            $this->cacheAdapter,
            sharedCache: true,
        );

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-no-store-shared');
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar-uppercase-no-store-shared');
        $this->assertSame('bar', $response->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseWithPrivateDirective()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'private, max-age=5',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testAPrivateCacheStoresAResponseWithPrivateDirective()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'private, max-age=5',
                ],
            ]),
            new MockResponse('should not be served'),
        ],
            sharedCache: false
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testASharedCacheDoesntStoreAResponseWithAuthenticationHeader()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                    'Set-Cookie' => 'foo=bar',
                ],
            ]),
            new MockResponse('bar'),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testAPrivateCacheStoresAResponseWithAuthenticationHeader()
    {
        $client = $this->buildClient(
            [
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => [
                        'Cache-Control' => 'max-age=300',
                        'Set-Cookie' => 'foo=bar',
                    ],
                ]),
                new MockResponse('should not be served'),
            ],
            sharedCache: false
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testCacheMissAfterInvalidation()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('bar'),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $client->request('DELETE', 'http://example.com/foo-bar');

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testChunkErrorServesStaleResponse()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=1, stale-if-error=3',
                ],
            ]),
            new MockResponse('', ['error' => 'Simulated']),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testChunkErrorMustRevalidate()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=1, must-revalidate',
                ],
            ]),
            new MockResponse('', ['error' => 'Simulated']),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(504, $response->getStatusCode());
    }

    public function testExceedingMaxAgeIsCappedByTtl()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ],
            sharedCache: true,
            maxTtl: 10
        );

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(11);

        $response = $client->request('GET', 'http://example.com/foo-bar');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testItCanStreamAsyncResponse()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200]),
        ]);

        $response = $client->request('GET', 'http://example.com/foo-bar');

        $this->assertInstanceOf(AsyncResponse::class, $response);

        $collected = '';
        foreach ($client->stream($response) as $chunk) {
            $collected .= $chunk->getContent();
        }

        $this->assertSame('foo', $collected);
    }

    public function testItCanStreamCachedResponse()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
        ]);

        $client->request('GET', 'http://example.com/foo-bar')->getContent(); // warm the cache
        $response = $client->request('GET', 'http://example.com/foo-bar');

        $this->assertInstanceOf(MockResponse::class, $response);

        $collected = '';
        foreach ($client->stream($response) as $chunk) {
            $collected .= $chunk->getContent();
        }

        $this->assertSame('foo', $collected);
    }

    public function testItCanStreamBoth()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client->request('GET', 'http://example.com/foo')->getContent(); // warm the cache
        $cachedResponse = $client->request('GET', 'http://example.com/foo');
        $asyncResponse = $client->request('GET', 'http://example.com/bar');

        $this->assertInstanceOf(MockResponse::class, $cachedResponse);
        $this->assertInstanceOf(AsyncResponse::class, $asyncResponse);

        $collected = '';
        foreach ($client->stream([$asyncResponse, $cachedResponse]) as $chunk) {
            $collected .= $chunk->getContent();
        }

        $this->assertSame('foobar', $collected);
    }

    public function testItCanStreamNoStoreResponseWithOtherResponses()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', ['http_code' => 200]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $noStoreResponse = $client->request('GET', 'http://example.com/foo', ['headers' => ['Cache-Control' => 'no-store']]);
        $asyncResponse = $client->request('GET', 'http://example.com/bar');

        $collected = '';
        foreach ($client->stream([$noStoreResponse, $asyncResponse]) as $chunk) {
            $collected .= $chunk->getContent();
        }

        $this->assertSame('foobar', $collected);
    }

    public function testMultipleChunksResponse()
    {
        $client = $this->buildClient([
            new MockResponse(['chunk1', 'chunk2', 'chunk3'], ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=5']]),
        ]);

        $response = $client->request('GET', 'http://example.com/multi-chunk');
        $content = '';
        foreach ($client->stream($response) as $chunk) {
            $content .= $chunk->getContent();
        }
        $this->assertSame('chunk1chunk2chunk3', $content);

        $response = $client->request('GET', 'http://example.com/multi-chunk');
        $content = '';
        foreach ($client->stream($response) as $chunk) {
            $content .= $chunk->getContent();
        }
        $this->assertSame('chunk1chunk2chunk3', $content);
    }

    public function testNumberOfCacheItemsDoesNotDependOnHowTheBodyIsChunked()
    {
        $items = new ArrayAdapter(0, false);
        $body = str_repeat('-', 20000);
        $mockClient = new MockHttpClient([
            new MockResponse($body, ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse(str_split($body), ['response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items));

        $this->assertSame($body, $client->request('GET', 'http://example.com/one-chunk')->getContent());
        $itemsCount = \count($items->getValues());

        $this->assertSame($body, $client->request('GET', 'http://example.com/one-byte-chunks')->getContent());
        $this->assertCount(2 * $itemsCount, $items->getValues());

        $this->assertSame($body, $client->request('GET', 'http://example.com/one-byte-chunks')->getContent());
        $this->assertSame(2, $mockClient->getRequestsCount());
    }

    public function testCachedBodyStoredInManySmallItemsIsReadInLargerPieces()
    {
        $items = new ArrayAdapter(0, false);
        $cache = new TagAwareAdapter($items);
        $mockClient = new MockHttpClient(new MockResponse('-', ['response_headers' => ['Cache-Control' => 'max-age=300']]));
        $client = new CachingHttpClient($mockClient, $cache);

        $this->assertSame('-', $client->request('GET', 'http://example.com/')->getContent());

        // store the body with one item per byte, like before chunks were merged
        $metadataKey = array_key_first(array_filter($items->getValues(), static fn ($value) => isset(($value['value'] ?? $value)['status_code'])));
        $metadata = $cache->getItem($metadataKey);
        $cache->saveDeferred($metadata->set(['next_chunk' => 'chunk0'] + $metadata->get()));
        $body = str_repeat('-', 20000);
        foreach (str_split($body) as $i => $byte) {
            $cache->saveDeferred($cache->getItem('chunk'.$i)->set(['content' => $byte, 'next_chunk' => 19999 > $i ? 'chunk'.($i + 1) : null]));
        }
        $cache->commit();

        $response = $client->request('GET', 'http://example.com/');
        $pieces = 0;
        foreach ($client->stream($response) as $chunk) {
            $pieces += '' !== $chunk->getContent();
        }

        $this->assertSame($body, $response->getContent());
        $this->assertSame(2, $pieces);
        $this->assertSame(1, $mockClient->getRequestsCount());
    }

    public function testItCachesHeuristicallyCacheableStatuses()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('method not allowed', ['http_code' => 405, 'response_headers' => ['Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT']]),
            new MockResponse('uri too long', ['http_code' => 414, 'response_headers' => ['Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT']]),
            new MockResponse('not implemented', ['http_code' => 501, 'response_headers' => ['Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT']]),
            new MockResponse('should not be served'),
            new MockResponse('should not be served'),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('method not allowed', $client->request('GET', 'http://example.com/405')->getContent(false));
        $this->assertSame('uri too long', $client->request('GET', 'http://example.com/414')->getContent(false));
        $this->assertSame('not implemented', $client->request('GET', 'http://example.com/501')->getContent(false));

        $this->assertSame('method not allowed', $client->request('GET', 'http://example.com/405')->getContent(false));
        $this->assertSame('uri too long', $client->request('GET', 'http://example.com/414')->getContent(false));
        $this->assertSame('not implemented', $client->request('GET', 'http://example.com/501')->getContent(false));
    }

    public function testItStoresResponsesWithExplicitFreshnessEvenForOtherStatuses()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('legal reasons', [
                'http_code' => 451,
                'response_headers' => [
                    'Cache-Control' => 'max-age=60',
                ],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('legal reasons', $client->request('GET', 'http://example.com/451')->getContent(false));
        $this->assertSame('legal reasons', $client->request('GET', 'http://example.com/451')->getContent(false));
    }

    public function testConditionalCacheableStatusCodeWithoutExpiration()
    {
        $client = $this->buildClient([
            new MockResponse('redirected', ['http_code' => 302]),
            new MockResponse('new redirect', ['http_code' => 302]),
        ]);

        $response = $client->request('GET', 'http://example.com/redirect');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('redirected', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/redirect');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('new redirect', $response->getContent(false));
    }

    public function testConditionalCacheableStatusCodeWithExpiration()
    {
        $client = $this->buildClient([
            new MockResponse('redirected', [
                'http_code' => 302,
                'response_headers' => ['Cache-Control' => 'max-age=5'],
            ]),
            new MockResponse('should not be served'),
        ]);

        $response = $client->request('GET', 'http://example.com/redirect');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('redirected', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/redirect');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('redirected', $response->getContent(false));
    }

    public function testHeuristicDefaultCacheableStatusCode()
    {
        $lastModified = gmdate('D, d M Y H:i:s', time() - 1000).' GMT';
        $mockClient = new MockHttpClient([
            new MockResponse('permanent redirect', [
                'http_code' => 308,
                'response_headers' => [
                    'Last-Modified' => $lastModified,
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 308]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/redirect-308');
        $this->assertSame(308, $response->getStatusCode());
        $this->assertSame('permanent redirect', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/redirect-308');
        $this->assertSame(308, $response->getStatusCode());
        $this->assertSame('permanent redirect', $response->getContent(false));
    }

    public function testExplicitFreshnessStatusCode206IsNotStored()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('partial response one', [
                'http_code' => 206,
                'response_headers' => [
                    'Cache-Control' => 'max-age=60',
                ],
            ]),
            new MockResponse('partial response two', [
                'http_code' => 206,
                'response_headers' => [
                    'Cache-Control' => 'max-age=60',
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/partial');
        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('partial response one', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/partial');
        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('partial response two', $response->getContent(false));
    }

    public function testRedirectsThatAreNotFollowedAreCachedSeparately()
    {
        $client = new CachingHttpClient(new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => ($options['max_redirects'] ?? 20)
            ? new MockResponse('final', ['response_headers' => ['Cache-Control' => 'max-age=300']])
            : new MockResponse('moved', ['http_code' => 301, 'response_headers' => ['Location' => '/final', 'Cache-Control' => 'max-age=300']])
        ), $this->cacheAdapter);

        foreach (['stored', 'cached'] as $state) {
            $response = $client->request('GET', 'http://example.com/moved', ['max_redirects' => 0]);
            $this->assertSame(301, $response->getStatusCode(), $state);
            $this->assertSame('moved', $response->getContent(false), $state);
            $this->assertSame('cached' === $state, isset($response->getHeaders(false)['age']), $state);

            $response = $client->request('GET', 'http://example.com/moved');
            $this->assertSame(200, $response->getStatusCode(), $state);
            $this->assertSame('final', $response->getContent(), $state);
            $this->assertSame('cached' === $state, isset($response->getHeaders()['age']), $state);
        }
    }

    public function testCrossOriginRedirectsThatAreNotFollowedAreCachedSeparately()
    {
        $client = new CachingHttpClient(new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => $options['follow_cross_origin_redirects']
            ? new MockResponse('final', ['response_headers' => ['Cache-Control' => 'max-age=300']])
            : new MockResponse('moved', ['http_code' => 301, 'response_headers' => ['Location' => 'http://example.org/', 'Cache-Control' => 'max-age=300']])
        ), $this->cacheAdapter);

        foreach ([[], ['max_redirects' => 0, 'extra' => ['pre_connect' => static function () {}, 'pre_connect_max_redirects' => 20]]] as $options) {
            foreach (['stored', 'cached'] as $state) {
                $response = $client->request('GET', 'http://example.com/moved', ['follow_cross_origin_redirects' => false] + $options);
                $this->assertSame('moved', $response->getContent(false), $state);
                $this->assertSame('cached' === $state, isset($response->getHeaders(false)['age']), $state);

                $response = $client->request('GET', 'http://example.com/moved', $options);
                $this->assertSame('final', $response->getContent(), $state);
                $this->assertSame('cached' === $state, isset($response->getHeaders()['age']), $state);
            }
        }
    }

    public function testRedirectsFollowedWithPreConnectAreCachedSeparately()
    {
        $client = new CachingHttpClient(new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => match (true) {
            isset($options['extra']['pre_connect']) && 0 < $options['extra']['pre_connect_max_redirects'] => new MockResponse('checked', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            0 < ($options['max_redirects'] ?? 20) => new MockResponse('final', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            default => new MockResponse('moved', ['http_code' => 301, 'response_headers' => ['Location' => '/final', 'Cache-Control' => 'max-age=300']]),
        }), $this->cacheAdapter);

        $preConnect = ['max_redirects' => 0, 'extra' => ['pre_connect' => static function () {}, 'pre_connect_max_redirects' => 20]];

        foreach (['stored', 'cached'] as $state) {
            $this->assertSame('moved', $client->request('GET', 'http://example.com/moved', ['max_redirects' => 0])->getContent(false), $state);
            $this->assertSame('final', $client->request('GET', 'http://example.com/moved')->getContent(), $state);
            $this->assertSame('checked', $client->request('GET', 'http://example.com/moved', $preConnect)->getContent(), $state);
        }
    }

    public function testExplicitFreshnessStandaloneStatusCode304IsNotStored()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => [
                    'Cache-Control' => 'max-age=60',
                ],
            ]),
            new MockResponse('fresh payload', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/not-modified');
        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/not-modified');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fresh payload', $response->getContent(false));
    }

    public function testExplicitFreshnessInformationalStatusCodeIsNotStored()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('', [
                'http_code' => 103,
                'response_headers' => [
                    'Cache-Control' => 'max-age=60',
                ],
            ]),
            new MockResponse('fresh payload', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/early-hints');
        $this->assertSame(103, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/early-hints');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fresh payload', $response->getContent(false));
    }

    #[DataProvider('provideInvalidExpires')]
    public function testInvalidExpiresDoesNotProvideExplicitFreshness(string|array $expires)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('invalid expires', [
                'http_code' => 302,
                'response_headers' => [
                    'Expires' => $expires,
                    'ETag' => '"v1"',
                ],
            ]),
            $secondResponse = new MockResponse('fresh redirect', ['http_code' => 302]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/invalid-expires');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('invalid expires', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/invalid-expires');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('fresh redirect', $response->getContent(false));
        $this->assertArrayNotHasKey('if-none-match', $secondResponse->getRequestOptions()['normalized_headers']);
    }

    #[DataProvider('provideInvalidExpires')]
    public function testInvalidExpiresMeansAlreadyExpired(string|array $expires)
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $mockClient = new MockHttpClient([
                new MockResponse('first', ['response_headers' => [
                    'Expires' => $expires,
                    'Last-Modified' => gmdate('D, d M Y H:i:s', time() - 30 * 86400).' GMT',
                ]]),
                new MockResponse('second'),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

            $this->assertSame('first', $client->request('GET', 'http://example.com/invalid-expires')->getContent());
            $this->assertSame('second', $client->request('GET', 'http://example.com/invalid-expires')->getContent());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public static function provideInvalidExpires(): iterable
    {
        yield ['0'];
        yield ['-1'];
        yield ['3600'];
        yield ['not-a-date'];
        yield [['0', 'Thu, 01 Jan 2099 00:00:00 GMT']];
        yield ['Thu, 01 Jan 2099 00:00:00 +0100'];
        yield ['Fri, 01 Jan 2099 00:00:00 GMT'];
    }

    #[DataProvider('provideHttpDateFormats')]
    public function testExpiresIsReadAsUtcInEachHttpDateFormat(\Closure $format)
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $mockClient = new MockHttpClient([
                new MockResponse('first', ['response_headers' => ['Expires' => $format(time() + 60)]]),
                new MockResponse('second'),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

            $this->assertSame('first', $client->request('GET', 'http://example.com/expires')->getContent());
            $this->assertSame('first', $client->request('GET', 'http://example.com/expires')->getContent());

            sleep(61);

            $this->assertSame('second', $client->request('GET', 'http://example.com/expires')->getContent());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public static function provideHttpDateFormats(): iterable
    {
        yield 'IMF-fixdate' => [static fn (int $time): string => gmdate('D, d M Y H:i:s \G\M\T', $time)];
        yield 'RFC 850' => [static fn (int $time): string => gmdate('l, d-M-y H:i:s \G\M\T', $time)];
        yield 'asctime' => [static fn (int $time): string => \sprintf('%s %2d %s', gmdate('D M', $time), gmdate('j', $time), gmdate('H:i:s Y', $time))];
        yield 'IMF-fixdate with +0000' => [static fn (int $time): string => gmdate('D, d M Y H:i:s +0000', $time)];
        yield 'IMF-fixdate with UTC' => [static fn (int $time): string => gmdate('D, d M Y H:i:s \U\T\C', $time)];
        yield 'IMF-fixdate in lowercase' => [static fn (int $time): string => strtolower(gmdate('D, d M Y H:i:s \G\M\T', $time))];
    }

    public function testExpiresAfter2038()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('first', ['response_headers' => ['Expires' => 'Thu, 01 Jan 2099 00:00:00 GMT']]),
            new MockResponse('second'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('first', $client->request('GET', 'http://example.com/expires')->getContent());
        $this->assertSame('first', $client->request('GET', 'http://example.com/expires')->getContent());
    }

    public function testRfc850TwoDigitYearMoreThan50YearsAheadIsInThePastCentury()
    {
        $utc = new \DateTimeZone('UTC');
        $nextFiftyYears = new \DateTimeImmutable(((int) gmdate('Y') + 50).'-01-01', $utc);
        $pastCentury = new \DateTimeImmutable(((int) gmdate('Y') + 51 - 100).'-01-01', $utc);

        $mockClient = new MockHttpClient([
            new MockResponse('next fifty years', ['response_headers' => ['Expires' => $nextFiftyYears->format('l, d-M-y H:i:s \G\M\T')]]),
            new MockResponse('past century', ['response_headers' => ['Expires' => $pastCentury->format('l, d-M-y H:i:s \G\M\T')]]),
            new MockResponse('fresh'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('next fifty years', $client->request('GET', 'http://example.com/next-fifty-years')->getContent());
        $this->assertSame('next fifty years', $client->request('GET', 'http://example.com/next-fifty-years')->getContent());
        $this->assertSame('past century', $client->request('GET', 'http://example.com/past-century')->getContent());
        $this->assertSame('fresh', $client->request('GET', 'http://example.com/past-century')->getContent());
    }

    public function testInvalidLastModifiedGivesNoHeuristicFreshness()
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $mockClient = new MockHttpClient([
                new MockResponse('first', ['response_headers' => ['Last-Modified' => '-1']]),
                new MockResponse('second'),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

            $this->assertSame('first', $client->request('GET', 'http://example.com/invalid-last-modified')->getContent());
            $this->assertSame('second', $client->request('GET', 'http://example.com/invalid-last-modified')->getContent());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testInvalidLastModifiedIsNotSentAsValidator()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('first', ['response_headers' => ['Last-Modified' => '-1', 'Cache-Control' => 'max-age=0']]),
            $secondResponse = new MockResponse('second'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('first', $client->request('GET', 'http://example.com/invalid-last-modified')->getContent());
        $this->assertSame('second', $client->request('GET', 'http://example.com/invalid-last-modified')->getContent());
        $this->assertArrayNotHasKey('if-modified-since', $secondResponse->getRequestOptions()['normalized_headers']);
    }

    public function testInvalidLastModifiedDoesNotMatchClientIfModifiedSince()
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $mockClient = new MockHttpClient([
                new MockResponse('cached', ['response_headers' => ['Last-Modified' => '-1', 'Cache-Control' => 'max-age=300']]),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

            $this->assertSame('cached', $client->request('GET', 'http://example.com/invalid-last-modified')->getContent());

            $response = $client->request('GET', 'http://example.com/invalid-last-modified', [
                'headers' => ['If-Modified-Since' => gmdate('D, d M Y H:i:s \G\M\T')],
            ]);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('cached', $response->getContent());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    #[DataProvider('provideInvalidDates')]
    public function testInvalidIfModifiedSinceIsIgnored(string $ifModifiedSince)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('cached', ['response_headers' => ['Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'max-age=300']]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('cached', $client->request('GET', 'http://example.com/invalid-if-modified-since')->getContent());

        $response = $client->request('GET', 'http://example.com/invalid-if-modified-since', [
            'headers' => ['If-Modified-Since' => $ifModifiedSince],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('cached', $response->getContent());
    }

    public static function provideInvalidDates(): iterable
    {
        yield ['-1'];
        yield ['3600'];
    }

    #[DataProvider('provideInvalidDateHeaders')]
    public function testInvalidDateFallsBackToTheResponseTime(array $headers)
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $mockClient = new MockHttpClient([
                new MockResponse('first', ['response_headers' => $headers]),
                new MockResponse('second'),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

            $this->assertSame('first', $client->request('GET', 'http://example.com/invalid-date')->getContent());
            $this->assertSame('first', $client->request('GET', 'http://example.com/invalid-date')->getContent());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public static function provideInvalidDateHeaders(): iterable
    {
        yield [['Date' => '-1', 'Cache-Control' => 'max-age=600']];
        yield [['Date' => '3600', 'Expires' => 'Thu, 01 Jan 2099 00:00:00 GMT']];
    }

    public function testPublicNonDefaultStatusCodeUsesHeuristicFreshness()
    {
        $lastModified = gmdate('D, d M Y H:i:s', time() - 1000).' GMT';
        $mockClient = new MockHttpClient([
            new MockResponse('created once', [
                'http_code' => 201,
                'response_headers' => [
                    'Cache-Control' => 'public',
                    'Last-Modified' => $lastModified,
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 201]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/created');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created once', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/created');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created once', $response->getContent(false));
    }

    public function testNonDefaultStatusCodeWithoutPublicDirectiveDoesNotUseHeuristicFreshness()
    {
        $lastModified = gmdate('D, d M Y H:i:s', time() - 1000).' GMT';
        $mockClient = new MockHttpClient([
            new MockResponse('created once', [
                'http_code' => 201,
                'response_headers' => [
                    'Last-Modified' => $lastModified,
                ],
            ]),
            new MockResponse('created twice', ['http_code' => 201]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/created');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created once', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/created');
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created twice', $response->getContent(false));
    }

    public function testETagRevalidation()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=5'],
            ]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc123"']]),
        ]);

        $response = $client->request('GET', 'http://example.com/etag');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(6);

        $response = $client->request('GET', 'http://example.com/etag');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testRevalidationUsesUpdatedMetadataFrom304Response()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=1'],
            ]),
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=60', 'X-Revalidated' => 'yes'],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/etag-updated-metadata');
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/etag-updated-metadata');
        $this->assertSame('foo', $response->getContent());
        $this->assertSame(['max-age=60'], $response->getHeaders()['cache-control']);
        $this->assertSame(['yes'], $response->getHeaders()['x-revalidated']);

        sleep(2);

        $response = $client->request('GET', 'http://example.com/etag-updated-metadata');
        $this->assertSame('foo', $response->getContent());
    }

    #[DataProvider('provideContentLengthsOfNotModifiedResponses')]
    public function testRevalidationKeepsTheContentLengthOfTheStoredResponse(string $contentLength)
    {
        $client = new CachingHttpClient(new MockHttpClient([
            new MockResponse('foo', ['response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=1', 'Content-Length' => '3']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=60', 'Content-Length' => $contentLength]]),
        ]), $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/')->getContent());

        sleep(2);

        foreach (['revalidated', 'cached'] as $state) {
            $response = $client->request('GET', 'http://example.com/');
            $this->assertSame('foo', $response->getContent(), $state);
            $this->assertSame(['3'], $response->getHeaders()['content-length'], $state);
        }
    }

    public static function provideContentLengthsOfNotModifiedResponses(): iterable
    {
        yield 'zero' => ['0'];
        yield 'shorter' => ['1'];
        yield 'longer' => ['1000'];
    }

    public function testRevalidationRetainsStoredFreshnessWhen304OmitsCacheDirectives()
    {
        $mockClient = new MockHttpClient((static function () {
            yield new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=60'],
            ]);
            yield new MockResponse('', [
                'http_code' => 304,
                'response_headers' => ['ETag' => '"abc123"'],
            ]);
            yield new MockResponse('should not be served');
        })());

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-retain-max-age')->getContent());

        sleep(61);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-retain-max-age')->getContent());
        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-retain-max-age')->getContent());
    }

    public function test304UpdatedMetadataCanInvalidateCacheability()
    {
        foreach (['no-store', 'private', 'max-age=60'] as $cacheControl) {
            $responseHeaders = ['ETag' => '"abc123"', 'Cache-Control' => $cacheControl];
            if ('max-age=60' === $cacheControl) {
                $responseHeaders['Set-Cookie'] = 'foo=bar';
            }

            $mockClient = new MockHttpClient([
                new MockResponse('foo', [
                    'http_code' => 200,
                    'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=1'],
                ]),
                new MockResponse('', [
                    'http_code' => 304,
                    'response_headers' => $responseHeaders,
                ]),
                new MockResponse('bar', [
                    'http_code' => 200,
                    'response_headers' => ['Cache-Control' => 'max-age=60'],
                ]),
            ]);

            $client = new CachingHttpClient($mockClient, $this->cacheAdapter, sharedCache: true);

            $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-invalidate-'.$cacheControl)->getContent());
            sleep(2);

            $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-invalidate-'.$cacheControl)->getContent());
            $this->assertSame('bar', $client->request('GET', 'http://example.com/etag-invalidate-'.$cacheControl)->getContent());
        }
    }

    public function test304UpdatedMetadataEvictsUncacheableResponseBeforeStaleFallback()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=1, stale-if-error=60'],
            ]),
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'no-store'],
            ]),
            new MockResponse('origin error', ['http_code' => 500]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-no-store-evicts')->getContent());
        sleep(2);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-no-store-evicts')->getContent());

        $response = $client->request('GET', 'http://example.com/etag-no-store-evicts');
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('origin error', $response->getContent(false));
    }

    public function test304VaryChangePreventsReuseWithDifferentVaryHeader()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=1', 'Vary' => 'Accept-Language'],
            ]),
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => ['ETag' => '"abc123"', 'Vary' => 'Accept-Encoding'],
            ]),
            new MockResponse('bar', [
                'http_code' => 200,
                'response_headers' => ['Cache-Control' => 'max-age=60', 'Vary' => 'Accept-Language'],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-vary-change', ['headers' => ['Accept-Language' => 'en']])->getContent());
        sleep(2);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-vary-change', ['headers' => ['Accept-Language' => 'en']])->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/etag-vary-change', ['headers' => ['Accept-Language' => 'fr']])->getContent());
    }

    public function testLastModifiedRevalidation()
    {
        $lastModified = 'Wed, 21 Oct 2015 07:28:00 GMT';
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['Last-Modified' => $lastModified, 'Cache-Control' => 'max-age=5'],
            ]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['Last-Modified' => $lastModified]]),
        ]);

        $response = $client->request('GET', 'http://example.com/last-modified');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(6);

        $response = $client->request('GET', 'http://example.com/last-modified');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testAgeCalculation()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $response = $client->request('GET', 'http://example.com/age-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(3);

        $response = $client->request('GET', 'http://example.com/age-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
        $this->assertSame('3', $response->getHeaders()['age'][0]);
    }

    public function testStartTimeInfoDoesNotAgeTheStoredResponse()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['Cache-Control' => 'max-age=300'],
                // replayed responses report the start time of the recording
                'start_time' => time() - 86400 * 90,
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/replayed')->getContent());

        $response = $client->request('GET', 'http://example.com/replayed');
        $this->assertSame('foo', $response->getContent());
        $this->assertSame('0', $response->getHeaders()['age'][0]);
    }

    public function testOldDateWithShortMaxAgeIsImmediatelyStale()
    {
        $date = gmdate('D, d M Y H:i:s', time() - 60).' GMT';
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Date' => $date,
                    'Cache-Control' => 'max-age=30',
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/date-max-age')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/date-max-age')->getContent());
    }

    public function testOldDateWithExpiresUsesRemainingTtl()
    {
        $dateTimestamp = time() - 60;
        $date = gmdate('D, d M Y H:i:s', $dateTimestamp).' GMT';
        $expires = gmdate('D, d M Y H:i:s', $dateTimestamp + 300).' GMT';

        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Date' => $date,
                    'Expires' => $expires,
                ],
            ]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client->request('GET', 'http://example.com/date-expires')->getContent();

        sleep(245);

        $this->assertSame('bar', $client->request('GET', 'http://example.com/date-expires')->getContent());
    }

    public function testRevalidationUsesUpdatedMetadataImmediately()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=1'],
            ]),
            new MockResponse('', [
                'http_code' => 304,
                'response_headers' => [
                    'ETag' => '"abc123"',
                    'Date' => gmdate('D, d M Y H:i:s', time() - 10).' GMT',
                    'Cache-Control' => 'max-age=30',
                ],
            ]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $this->assertSame('foo', $client->request('GET', 'http://example.com/etag-metadata')->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/etag-metadata');
        $this->assertSame('foo', $response->getContent());
        $this->assertGreaterThanOrEqual(10, (int) $response->getHeaders()['age'][0]);
    }

    public function testGatewayTimeoutOnMustRevalidateFailure()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['Cache-Control' => 'max-age=1, must-revalidate'],
            ]),
            new MockResponse('server error', ['http_code' => 500]),
        ]);

        $response = $client->request('GET', 'http://example.com/must-revalidate');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/must-revalidate');
        $this->assertSame(504, $response->getStatusCode());
    }

    #[DataProvider('provideRedirects')]
    public function testRedirectedResponseIsNotReusedLongerThanItsRedirects(array $redirectHeaders, array $expectedContents)
    {
        $version = 0;
        $client = new CachingHttpClient(new MockHttpClient(static function () use (&$version, $redirectHeaders): MockResponse {
            return new MockResponse('v'.++$version, [
                'response_headers' => [...$redirectHeaders, 'HTTP/1.1 200 OK', 'Cache-Control: max-age=3600'],
            ]);
        }), $this->cacheAdapter);

        $contents = [
            $client->request('GET', 'http://example.com/latest')->getContent(),
            $client->request('GET', 'http://example.com/latest')->getContent(),
        ];
        sleep(11);
        $contents[] = $client->request('GET', 'http://example.com/latest')->getContent();

        $this->assertSame($expectedContents, $contents);
    }

    public static function provideRedirects(): iterable
    {
        yield 'no redirect' => [[], ['v1', 'v1', 'v1']];
        yield 'informational response' => [['HTTP/1.1 103 Early Hints', 'Link: </style.css>'], ['v1', 'v1', 'v1']];

        yield '301' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1'], ['v1', 'v1', 'v1']];
        yield '308' => [['HTTP/2 308', 'location: /v1'], ['v1', 'v1', 'v1']];
        yield '301 modified recently' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Last-Modified: '.gmdate('D, d M Y H:i:s \G\M\T', time() - 5)], ['v1', 'v1', 'v1']];
        yield '301 that can be reused for longer' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: max-age=86400'], ['v1', 'v1', 'v1']];
        yield '301 that can be reused for 10 seconds' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: max-age=10'], ['v1', 'v1', 'v2']];
        yield '301 that is already expired' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Expires: 0'], ['v1', 'v2', 'v3']];
        yield '301 that must be revalidated' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: no-cache'], ['v1', 'v2', 'v3']];
        yield '301 that must not be stored' => [['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: no-store'], ['v1', 'v2', 'v3']];

        yield '302' => [['HTTP/1.1 302 Found', 'Location: /v1'], ['v1', 'v2', 'v3']];
        yield '303' => [['HTTP/1.1 303 See Other', 'Location: /v1'], ['v1', 'v2', 'v3']];
        yield '307' => [['HTTP/2 307', 'location: /v1'], ['v1', 'v2', 'v3']];
        yield '301 to a 302' => [['HTTP/1.1 301 Moved Permanently', 'Location: /last', 'HTTP/1.1 302 Found', 'Location: /v1'], ['v1', 'v2', 'v3']];
        yield '302 to a 301' => [['HTTP/1.1 302 Found', 'Location: /last', 'HTTP/1.1 301 Moved Permanently', 'Location: /v1'], ['v1', 'v2', 'v3']];
    }

    public function testRevalidationDoesNotExtendTheLifetimeBeyondTheOneOfTheRedirects()
    {
        $redirect = ['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: max-age=10'];
        $client = new CachingHttpClient(new MockHttpClient([
            new MockResponse('v1', ['response_headers' => [...$redirect, 'HTTP/1.1 200 OK', 'Cache-Control: max-age=3600', 'ETag: "v1"']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => [...$redirect, 'HTTP/1.1 304 Not Modified', 'Cache-Control: max-age=3600', 'ETag: "v1"']]),
            new MockResponse('v2'),
        ]), $this->cacheAdapter);

        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest')->getContent());
        sleep(11);
        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest')->getContent());
        sleep(11);
        $this->assertSame('v2', $client->request('GET', 'http://example.com/latest')->getContent());
    }

    public function testValidatorsOfAResponseReachedThroughATemporaryRedirectAreNotSent()
    {
        $sentValidators = [];
        $client = new CachingHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sentValidators): MockResponse {
            $sentValidators[] = $options['normalized_headers']['if-none-match'][0] ?? null;

            return new MockResponse('v1', ['response_headers' => ['HTTP/1.1 302 Found', 'Location: /v1', 'HTTP/1.1 200 OK', 'ETag: "v1"']]);
        }), $this->cacheAdapter);

        $client->request('GET', 'http://example.com/latest')->getContent();
        $client->request('GET', 'http://example.com/latest')->getContent();

        $this->assertSame([null, null], $sentValidators);
    }

    public function testRevalidationThroughATemporaryRedirectRemovesTheStoredResponse()
    {
        $permanent = ['HTTP/1.1 301 Moved Permanently', 'Location: /v1', 'Cache-Control: max-age=10'];
        $responses = [
            new MockResponse('v1', ['response_headers' => [...$permanent, 'HTTP/1.1 200 OK', 'Cache-Control: max-age=3600', 'ETag: "v1"']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['HTTP/1.1 302 Found', 'Location: /v1', 'HTTP/1.1 304 Not Modified', 'Cache-Control: max-age=3600', 'ETag: "v1"']]),
            new MockResponse('v2'),
        ];
        $sentValidators = [];
        $client = new CachingHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$responses, &$sentValidators): MockResponse {
            $sentValidators[] = $options['normalized_headers']['if-none-match'][0] ?? null;

            return array_shift($responses);
        }), $this->cacheAdapter);

        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest')->getContent());
        sleep(11);
        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest')->getContent());
        $this->assertSame('v2', $client->request('GET', 'http://example.com/latest')->getContent());
        $this->assertSame([null, 'If-None-Match: "v1"', null], $sentValidators);
    }

    public function testUnfollowedRedirectIsStoredWithItsOwnLifetime()
    {
        $client = new CachingHttpClient(new MockHttpClient([
            new MockResponse('v1', ['response_headers' => ['HTTP/1.1 302 Found', 'Location: /v1', 'Cache-Control: max-age=60']]),
            new MockResponse('v2'),
        ]), $this->cacheAdapter);

        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest', ['max_redirects' => 0])->getContent(false));
        $this->assertSame('v1', $client->request('GET', 'http://example.com/latest', ['max_redirects' => 0])->getContent(false));
    }

    public function testVaryAsteriskPreventsCaching()
    {
        $client = $this->buildClient([
            new MockResponse('foo', ['http_code' => 200, 'response_headers' => ['Vary' => '*']]),
            new MockResponse('bar', ['http_code' => 200]),
        ]);

        $response = $client->request('GET', 'http://example.com/vary-asterisk');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $response = $client->request('GET', 'http://example.com/vary-asterisk');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    #[DataProvider('provideDiscardedResponses')]
    public function testDiscardedResponseIsNotCached(\Closure $discard)
    {
        $mockClient = new MockHttpClient([
            new MockResponse(['foo', 'bar'], ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse(['foo', 'bar'], ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/discarded');
        $this->assertSame(200, $response->getStatusCode());
        $discard($response);
        unset($response);

        $response = $client->request('GET', 'http://example.com/discarded');
        $this->assertSame('foobar', $response->getContent());
        $this->assertSame(2, $mockClient->getRequestsCount());

        $response = $client->request('GET', 'http://example.com/discarded');
        $this->assertSame('foobar', $response->getContent());
        $this->assertSame(2, $mockClient->getRequestsCount());
    }

    public static function provideDiscardedResponses(): iterable
    {
        yield 'canceled' => [static fn (ResponseInterface $response) => $response->cancel()];
        yield 'destructed' => [static fn (ResponseInterface $response) => null];
    }

    #[DataProvider('provideDiscardedResponsesWithoutContent')]
    public function testDiscardedResponseWithoutContentIsCached(string $method, int $statusCode, array $headers)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('', ['http_code' => $statusCode, 'response_headers' => ['Cache-Control' => 'max-age=300'] + $headers]),
            new MockResponse('', ['http_code' => $statusCode, 'response_headers' => ['Cache-Control' => 'max-age=300'] + $headers]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request($method, 'http://example.com/discarded');
        $this->assertSame($statusCode, $response->getStatusCode());
        unset($response);

        $response = $client->request($method, 'http://example.com/discarded');
        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame(1, $mockClient->getRequestsCount());
    }

    public static function provideDiscardedResponsesWithoutContent(): iterable
    {
        yield 'HEAD' => ['HEAD', 200, ['Content-Length' => '3']];
        yield '204' => ['GET', 204, []];
        yield 'Content-Length: 0' => ['GET', 200, ['Content-Length' => '0']];
    }

    public function testResponseCanceledByDecoratedClientIsNotCached()
    {
        $mockClient = new MockHttpClient([
            new MockResponse(['foo', 'bar'], ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse(['foo', 'bar'], ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $decoratedClient = new class($mockClient) implements HttpClientInterface {
            use AsyncDecoratorTrait;

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context): \Generator {
                    yield 'bar' === $chunk->getContent() ? $context->cancel() : $chunk;
                });
            }
        };

        $client = new CachingHttpClient($decoratedClient, $this->cacheAdapter);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/canceled')->getContent());
        $this->assertSame('foo', $client->request('GET', 'http://example.com/canceled')->getContent());
        $this->assertSame(2, $mockClient->getRequestsCount());
    }

    public function testExcludedHeadersAreNotCached()
    {
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                    'Connection' => 'keep-alive',
                    'Proxy-Authenticate' => 'Basic',
                    'Proxy-Authentication-Info' => 'info',
                    'Proxy-Authorization' => 'Bearer token',
                    'Content-Type' => 'text/plain',
                    'X-Custom-Header' => 'custom-value',
                ],
            ]),
            new MockResponse('should not be served', ['http_code' => 200]),
        ]);

        $response = $client->request('GET', 'http://example.com/header-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        $cachedResponse = $client->request('GET', 'http://example.com/header-test');
        $this->assertSame(200, $cachedResponse->getStatusCode());
        $this->assertSame('foo', $cachedResponse->getContent());

        $cachedHeaders = $cachedResponse->getHeaders();

        $this->assertArrayNotHasKey('connection', $cachedHeaders);
        $this->assertArrayNotHasKey('proxy-authenticate', $cachedHeaders);
        $this->assertArrayNotHasKey('proxy-authentication-info', $cachedHeaders);
        $this->assertArrayNotHasKey('proxy-authorization', $cachedHeaders);

        $this->assertArrayHasKey('cache-control', $cachedHeaders);
        $this->assertArrayHasKey('content-type', $cachedHeaders);
        $this->assertArrayHasKey('x-custom-header', $cachedHeaders);
    }

    public function testHeuristicFreshnessWithLastModified()
    {
        $lastModified = gmdate('D, d M Y H:i:s T', time() - 3600); // 1 hour ago
        $client = $this->buildClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['Last-Modified' => $lastModified],
            ]),
            new MockResponse('bar'),
        ]);

        // First request caches with heuristic
        $response = $client->request('GET', 'http://example.com/heuristic');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // Heuristic: 10% of 3600s = 360s; should be fresh within this time
        sleep(359); // 5 minutes

        $response = $client->request('GET', 'http://example.com/heuristic');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        // After heuristic expires
        sleep(2); // Total 361s, past 360s heuristic

        $response = $client->request('GET', 'http://example.com/heuristic');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bar', $response->getContent());
    }

    public function testResponseInfluencingHeadersAffectCacheKey()
    {
        $client = $this->buildClient([
            new MockResponse('response for en', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('response for fr', ['http_code' => 200]),
        ]);

        // First request with Accept-Language: en
        $response = $client->request('GET', 'http://example.com/lang-test', ['headers' => ['Accept-Language' => 'en']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for en', $response->getContent());

        // Same request with Accept-Language: en should return cached response
        $response = $client->request('GET', 'http://example.com/lang-test', ['headers' => ['Accept-Language' => 'en']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for en', $response->getContent());

        // Request with Accept-Language: fr should fetch new response
        $response = $client->request('GET', 'http://example.com/lang-test', ['headers' => ['Accept-Language' => 'fr']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for fr', $response->getContent());
    }

    public function testUnsafeInvalidationInBypassFlow()
    {
        $client = $this->buildClient([
            new MockResponse('initial get', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('after invalidate', ['http_code' => 200]),
        ]);

        // Warm cache with GET
        $response = $client->request('GET', 'http://example.com/unsafe-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());

        // Unsafe POST with body (bypasses cache but invalidates on successful responses)
        $response = $client->request('POST', 'http://example.com/unsafe-test', ['body' => 'invalidate']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', $response->getContent());

        // Next GET should miss cache and fetch new
        $response = $client->request('GET', 'http://example.com/unsafe-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('after invalidate', $response->getContent());
    }

    public function testUnknownMethodInvalidationInBypassFlow()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('initial get', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('after invalidate', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/unknown-method-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());

        // Deliberately unknown methods are treated as unsafe and must invalidate cache entries on successful responses.
        $response = $client->request('FOO', 'http://example.com/unknown-method-test', ['body' => 'invalidate']);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', $response->getContent());

        $response = $client->request('GET', 'http://example.com/unknown-method-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('after invalidate', $response->getContent());
    }

    public function testNoInvalidationOnInformationalResponseInBypassFlow()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('initial get', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('', ['http_code' => 103]),
            new MockResponse('should not be fetched', ['http_code' => 200]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/no-invalidate-1xx-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());

        $response = $client->request('FOO', 'http://example.com/no-invalidate-1xx-test', ['body' => 'do not invalidate']);
        $this->assertSame(103, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));

        // Informational response must not invalidate.
        $response = $client->request('GET', 'http://example.com/no-invalidate-1xx-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());
    }

    public function testNoInvalidationOnErrorInBypassFlow()
    {
        $client = $this->buildClient([
            new MockResponse('initial get', ['http_code' => 200, 'response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('server error', ['http_code' => 500]),
            new MockResponse('should not be fetched'),
        ]);

        // Warm cache with GET
        $response = $client->request('GET', 'http://example.com/no-invalidate-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());

        // Unsafe POST with body (bypasses cache, but 500 shouldn't invalidate)
        $response = $client->request('POST', 'http://example.com/no-invalidate-test', ['body' => 'no invalidate']);
        $this->assertSame(500, $response->getStatusCode());

        // Next GET should hit cache
        $response = $client->request('GET', 'http://example.com/no-invalidate-test');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('initial get', $response->getContent());
    }

    public function testMultipleValuesForResponseInfluencingHeadersAffectCacheKey()
    {
        // Test that multiple values for a response-influencing header (like Accept-Language)
        // result in different cache keys and don't incorrectly share cached responses.
        $client = $this->buildClient([
            new MockResponse('response for de', [
                'http_code' => 200,
                'response_headers' => [
                    'Cache-Control' => 'max-age=300',
                ],
            ]),
            new MockResponse('response for de-fr', ['http_code' => 200]),
            new MockResponse('response for fr', ['http_code' => 200]),
        ]);

        // First request with Accept-Language: de
        $response = $client->request('GET', 'http://example.com/lang-multi', ['headers' => ['Accept-Language' => 'de']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for de', $response->getContent());

        // Same request with Accept-Language: de should return cached response
        $response = $client->request('GET', 'http://example.com/lang-multi', ['headers' => ['Accept-Language' => 'de']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for de', $response->getContent());

        // Request with multiple Accept-Language values should fetch new response
        // because the cache key includes all header values
        $response = $client->request('GET', 'http://example.com/lang-multi', ['headers' => ['Accept-Language' => ['de', 'fr']]]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for de-fr', $response->getContent());

        // Request with only Accept-Language: fr should fetch yet another response
        $response = $client->request('GET', 'http://example.com/lang-multi', ['headers' => ['Accept-Language' => 'fr']]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('response for fr', $response->getContent());
    }

    #[DataProvider('provideOptionsThatAffectCacheKey')]
    public function testWithOptionsAffectsCacheKey(array $aliceOptions, array $bobOptions)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('response for alice', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('response for bob', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('response for anonymous', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, ['base_uri' => 'http://example.com'], false);
        $alice = $client->withOptions($aliceOptions);

        $this->assertSame('response for alice', $alice->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('response for bob', $client->withOptions($bobOptions)->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('response for anonymous', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('response for alice', $alice->request('GET', 'http://example.com/foo-bar')->getContent());
    }

    public static function provideOptionsThatAffectCacheKey(): iterable
    {
        yield 'auth_bearer' => [['auth_bearer' => 'alice'], ['auth_bearer' => 'bob']];
        yield 'auth_basic' => [['auth_basic' => 'alice:secret'], ['auth_basic' => ['bob', 'secret']]];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer alice']], ['headers' => ['Authorization' => 'Bearer bob']]];
        yield 'Cookie header' => [['headers' => ['Cookie' => 'session=alice']], ['headers' => ['Cookie' => 'session=bob']]];
        yield 'Accept-Language header' => [['headers' => ['Accept-Language' => 'fr']], ['headers' => ['Accept-Language' => 'de']]];
        yield 'auth_ntlm' => [['auth_ntlm' => 'alice:secret'], ['auth_ntlm' => ['bob', 'secret']]];
        yield 'local_cert' => [['local_cert' => '/path/to/alice.pem'], ['local_cert' => '/path/to/bob.pem']];
        yield 'local_pk' => [['local_cert' => '/path/to/cert.pem', 'local_pk' => '/path/to/alice.key'], ['local_cert' => '/path/to/cert.pem', 'local_pk' => '/path/to/bob.key']];
        yield 'proxy' => [['proxy' => 'http://alice:secret@proxy.example.com:3128'], ['proxy' => 'http://bob:secret@proxy.example.com:3128']];
    }

    #[DataProvider('provideCredentials')]
    public function testASharedCacheDoesntStoreAResponseFromRequestWithAuthorizationFromWithOptions(array $options)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('bar'),
        ]);

        $client = (new CachingHttpClient($mockClient, $this->cacheAdapter, ['base_uri' => 'http://example.com']))->withOptions($options);

        $this->assertSame('foo', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('bar', $client->request('GET', 'http://example.com/foo-bar')->getContent());
    }

    public static function provideCredentials(): iterable
    {
        yield 'auth_bearer' => [['auth_bearer' => 'foo']];
        yield 'auth_basic' => [['auth_basic' => 'foo:bar']];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer foo']]];
        yield 'auth_ntlm' => [['auth_ntlm' => 'foo:bar']];
    }

    public function testOptionsFromWithOptionsReachTheDecoratedClient()
    {
        $requestOptions = null;
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        });

        $client = (new CachingHttpClient($mockClient, $this->cacheAdapter))->withOptions([
            'max_redirects' => 0,
            'timeout' => 1.5,
            'proxy' => 'http://proxy.example.com:3128',
            'peer_fingerprint' => ['pin-sha256' => ['AAAA']],
            'json' => ['foo' => 'bar'],
        ]);
        $client->request('POST', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame(1.5, $requestOptions['timeout']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['pin-sha256' => ['AAAA']], $requestOptions['peer_fingerprint']);
        $this->assertSame('{"foo":"bar"}', $requestOptions['body']);
    }

    public function testDefaultOptionsOfTheDecoratedClientApply()
    {
        $requestOptions = null;
        $mockClient = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        }))->withOptions([
            'max_redirects' => 0,
            'max_duration' => 2.5,
            'proxy' => 'http://proxy.example.com:3128',
            'peer_fingerprint' => ['pin-sha256' => ['AAAA']],
            'headers' => ['Accept' => 'application/json'],
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame(2.5, $requestOptions['max_duration']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['pin-sha256' => ['AAAA']], $requestOptions['peer_fingerprint']);
        $this->assertSame(['Accept: application/json'], $requestOptions['normalized_headers']['accept']);

        $client->request('POST', 'http://example.com/foo-bar', ['max_redirects' => 3, 'body' => 'foo'])->getContent();

        $this->assertSame(3, $requestOptions['max_redirects']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);

        $client->request('GET', 'http://example.com/foo-bar', ['headers' => ['Cache-Control' => 'no-store']])->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['Accept: application/json'], $requestOptions['normalized_headers']['accept']);
    }

    public function testOptionsGivenToTheConstructorOverrideTheOnesOfTheDecoratedClient()
    {
        $requestOptions = null;
        $mockClient = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        }))->withOptions(['max_redirects' => 0, 'proxy' => 'http://proxy.example.com:3128', 'headers' => ['Accept' => 'application/json']]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, ['max_redirects' => 5, 'headers' => ['Accept' => 'text/plain']]);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(5, $requestOptions['max_redirects']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['Accept: text/plain'], $requestOptions['normalized_headers']['accept']);

        $client = $client->withOptions(['headers' => ['X-Foo' => 'bar']]);
        $client->request('GET', 'http://example.com/foo')->getContent();

        $this->assertSame(5, $requestOptions['max_redirects']);
        $this->assertSame(['Accept: text/plain'], $requestOptions['normalized_headers']['accept']);
        $this->assertSame(['X-Foo: bar'], $requestOptions['normalized_headers']['x-foo']);
    }

    public function testBypassCacheWhenBodyComesFromWithOptions()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('first response', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('second response'),
        ]);

        $client = (new CachingHttpClient($mockClient, $this->cacheAdapter))->withOptions(['json' => ['foo' => 'bar']]);

        $this->assertSame('first response', $client->request('GET', 'http://example.com/foo-bar')->getContent());
        $this->assertSame('second response', $client->request('GET', 'http://example.com/foo-bar')->getContent());
    }

    public function testWithOptionsForwardsTheOptionsOfDecoratedClients()
    {
        $requestCount = 0;
        $mockClient = new MockHttpClient(static function () use (&$requestCount) {
            return new MockResponse('', ['http_code' => 3 > ++$requestCount ? 500 : 200]);
        });

        $client = new CachingHttpClient(new RetryableHttpClient($mockClient, new GenericRetryStrategy([500], 0), 2), $this->cacheAdapter);
        $client = $client->withOptions(['max_retries' => 1, 'base_uri' => ['http://example.com/', 'http://example.org/']]);

        $this->assertSame(500, $client->request('GET', 'http://example.com/foo-bar')->getStatusCode());
        $this->assertSame(2, $requestCount);
    }

    public function testRelativeUrlsAreForwardedResolvedAgainstTheBaseUri()
    {
        $mockClient = new MockHttpClient(static fn (string $method, string $url) => new MockResponse('fetched from '.$url, [
            'response_headers' => ['Cache-Control' => 'max-age=300'],
        ]), 'https://a.example.com/');

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, ['base_uri' => 'https://b.example.com/api/']);

        $this->assertSame('fetched from https://b.example.com/api/foo', $client->request('GET', 'foo')->getContent());
        $this->assertSame('fetched from https://c.example.com/bar', $client->request('GET', 'bar', ['base_uri' => 'https://c.example.com/'])->getContent());
        $this->assertSame('fetched from https://a.example.com/foo', $client->request('GET', 'https://a.example.com/foo')->getContent());

        $response = $client->request('GET', 'https://b.example.com/api/foo');
        $this->assertSame('fetched from https://b.example.com/api/foo', $response->getContent());
        $this->assertSame('https://b.example.com/api/foo', $response->getInfo('url'));
    }

    public function testRelativeUrlsArentResolvedAgainstABaseUriReplacedByBaseUrisForRetries()
    {
        $mockClient = new MockHttpClient(static fn (string $method, string $url) => new MockResponse('fetched from '.$url));
        $client = new CachingHttpClient(new RetryableHttpClient($mockClient), $this->cacheAdapter, ['base_uri' => 'https://a.example.com/']);
        $client = $client->withOptions(['base_uri' => ['https://b.example.com/', 'https://c.example.com/']]);

        $this->assertSame('fetched from https://b.example.com/foo', $client->request('GET', 'https://b.example.com/foo')->getContent());

        $this->expectException(InvalidArgumentException::class);
        $client->request('GET', 'foo');
    }

    public function testETagRevalidationWithTraceableClient()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"abc123"', 'Cache-Control' => 'max-age=5'],
            ]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc123"']]),
        ]);

        $cachingClient = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client = new TraceableHttpClient($cachingClient);

        $response = $client->request('GET', 'http://example.com/etag-traceable');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(6);

        $response = $client->request('GET', 'http://example.com/etag-traceable');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testConditional304FromUserHeadersIsPassedThroughAndDoesNotFreshenCacheWhenValidatorsDoNotMatch()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('cached', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"cache-etag"', 'Cache-Control' => 'max-age=0'],
            ]),
            new MockResponse('', ['http_code' => 304]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/user-conditional-304');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/user-conditional-304', [
            'headers' => ['If-None-Match' => '"user-etag"'],
        ]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testWithOptionsKeepsTheQueryOfPreviousCalls()
    {
        $client = (new CachingHttpClient(new MockHttpClient(), $this->cacheAdapter))->withOptions(['base_uri' => 'http://example.com/', 'query' => ['a' => 'a', 'b' => 'b']]);
        $client = $client->withOptions(['query' => ['b' => 'c']])->withOptions(['timeout' => 5]);

        $this->assertSame('http://example.com/foo?b=c&a=a', $client->request('GET', 'foo')->getInfo('url'));
    }

    #[DataProvider('provideClearedCredentials')]
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return new MockResponse();
        });

        $client = new CachingHttpClient($mockClient->withOptions($defaultOptions), $this->cacheAdapter);
        $client->request('GET', 'http://example.com/foo-bar', $options)->getContent();
        $client->request('GET', 'http://example.com/foo-bar', $options + ['extra' => ['no_cache' => true]])->getContent();

        $this->assertSame([[null, null], [null, null]], $requests);
    }

    public static function provideClearedCredentials(): iterable
    {
        yield 'auth_basic' => [['auth_basic' => 'foo:bar'], ['auth_basic' => null]];
        yield 'auth_bearer' => [['auth_bearer' => 'foo'], ['auth_bearer' => null]];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer foo']], ['headers' => ['Authorization' => []]]];
        yield 'Cookie header' => [['headers' => ['Cookie' => 'a=b']], ['headers' => ['Cookie' => []]]];
    }

    public function testConditional304FromUserHeadersIsPassedThroughAndFreshensCacheWhenValidatorsMatch()
    {
        $requestCount = 0;
        $mockClient = new MockHttpClient(static function () use (&$requestCount) {
            ++$requestCount;

            return match ($requestCount) {
                1 => new MockResponse('cached', [
                    'http_code' => 200,
                    'response_headers' => ['ETag' => '"cache-etag"', 'Cache-Control' => 'max-age=0'],
                ]),
                2 => new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"cache-etag"', 'Cache-Control' => 'max-age=60']]),
                default => new MockResponse('should not be requested', ['http_code' => 500]),
            };
        });

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/matching-user-conditional-304');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/matching-user-conditional-304', [
            'headers' => ['If-None-Match' => '"cache-etag"'],
        ]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));

        $response = $client->request('GET', 'http://example.com/matching-user-conditional-304');
        $this->assertSame('cached', $response->getContent());
        $this->assertSame(2, $requestCount);
    }

    #[DataProvider('provideRevalidationValidators')]
    public function testConditional304ExtendsTheLifetimeOfCachedChunks(array $options, int $status)
    {
        $mockClient = new MockHttpClient([
            new MockResponse(['first ', 'second'], ['response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=1']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=60']]),
        ]);
        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, [], true, 3);
        $url = 'https://example.com/resource';

        $this->assertSame('first second', $client->request('GET', $url)->getContent());

        sleep(2);
        $this->assertSame($status, $client->request('GET', $url, $options)->getStatusCode());

        sleep(2);
        $this->assertSame('first second', $client->request('GET', $url)->getContent());
    }

    #[DataProvider('provideRevalidationValidators')]
    public function testConditional304ExtendsTheLifetimeOfVaryFields(array $options, int $status)
    {
        $mockClient = new MockHttpClient([
            new MockResponse('body', ['response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=1', 'Vary' => 'Foo']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=60']]),
            new MockResponse('should not be requested'),
        ]);
        $client = new CachingHttpClient($mockClient, $this->cacheAdapter, [], true, 3);
        $url = 'https://example.com/resource';

        $this->assertSame('body', $client->request('GET', $url)->getContent());

        sleep(2);
        $this->assertSame($status, $client->request('GET', $url, $options)->getStatusCode());

        sleep(2);
        $this->assertSame('body', $client->request('GET', $url)->getContent());
    }

    public static function provideRevalidationValidators(): iterable
    {
        yield 'cache validators' => [[], 200];
        yield 'request validators' => [['headers' => ['If-None-Match' => '"abc"']], 304];
    }

    public function testConditional304DoesNotExtendTheLifetimeOfCachedChunksOfAnUncacheableResponse()
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse('body', ['response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=1']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'no-store']]),
        ]);
        $client = new CachingHttpClient($mockClient, new TagAwareAdapter($items), [], true, 3);
        $url = 'https://example.com/resource';

        $this->assertSame('body', $client->request('GET', $url)->getContent());
        [$chunkKey] = self::getCachedChunkKeys($items, 'body');

        sleep(2);
        $this->assertSame(304, $client->request('GET', $url, ['headers' => ['If-None-Match' => '"abc"']])->getStatusCode());

        sleep(2);
        $this->assertFalse($items->hasItem($chunkKey));
    }

    #[DataProvider('provideRevalidationValidators')]
    public function testConditional304KeepsTheTagsOfCachedChunks(array $options, int $status)
    {
        $items = new ArrayAdapter(0, false);
        $mockClient = new MockHttpClient([
            new MockResponse('body', ['response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=0']]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc"', 'Cache-Control' => 'max-age=60']]),
            new MockResponse('created', ['http_code' => 201]),
        ]);
        $client = new CachingHttpClient($mockClient, $cache = new TagAwareAdapter($items));
        $url = 'https://example.com/resource';

        $this->assertSame('body', $client->request('GET', $url)->getContent());
        [$chunkKey] = self::getCachedChunkKeys($items, 'body');
        $this->assertSame($status, $client->request('GET', $url, $options)->getStatusCode());
        $this->assertSame(201, $client->request('POST', $url, ['body' => 'data'])->getStatusCode());

        $this->assertFalse($cache->hasItem($chunkKey));
    }

    public function testConditional304FromCacheRevalidationIsPassedThroughWhenResponseValidatorsDoNotMatch()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('cached', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"cache-etag"', 'Cache-Control' => 'max-age=0'],
            ]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"other-etag"']]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/mismatching-response-validator-304');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/mismatching-response-validator-304');

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testRevalidationForwardsExpectedConditionalHeaders()
    {
        $requestCount = 0;
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requestCount) {
            ++$requestCount;

            if (1 === $requestCount) {
                return new MockResponse('cached', [
                    'http_code' => 200,
                    'response_headers' => ['ETag' => '"cache-etag"', 'Last-Modified' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'max-age=0'],
                ]);
            }

            if (2 === $requestCount) {
                $this->assertSame(['If-None-Match: "user-etag"'], $options['normalized_headers']['if-none-match'] ?? []);
                $this->assertArrayNotHasKey('if-modified-since', $options['normalized_headers']);

                return new MockResponse('', ['http_code' => 304]);
            }

            $this->assertSame(['If-None-Match: "cache-etag"'], $options['normalized_headers']['if-none-match'] ?? []);
            $this->assertArrayHasKey('if-modified-since', $options['normalized_headers']);

            return new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"cache-etag"']]);
        });

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/conditional-headers');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/conditional-headers', [
            'headers' => ['If-None-Match' => '"user-etag"'],
        ]);
        $this->assertSame(304, $response->getStatusCode());

        $response = $client->request('GET', 'http://example.com/conditional-headers');
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test304StrongEtagDoesNotMatchWeakCachedEtag()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('cached', [
                'http_code' => 200,
                'response_headers' => ['ETag' => 'W/"abc123"', 'Cache-Control' => 'max-age=0'],
            ]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => ['ETag' => '"abc123"']]),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/strong-vs-weak');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/strong-vs-weak');
        $this->assertSame(304, $response->getStatusCode());
    }

    public function testFreshCachedResponseHonorsMatchingClientIfNoneMatch()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('cached', [
                'http_code' => 200,
                'response_headers' => ['ETag' => '"cache-etag"', 'Cache-Control' => 'max-age=300'],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/fresh-client-conditional');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/fresh-client-conditional', [
            'headers' => ['If-None-Match' => 'W/"cache-etag"'],
        ]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testFreshCachedResponseHonorsMatchingClientIfModifiedSince()
    {
        $lastModified = 'Wed, 21 Oct 2015 07:28:00 GMT';
        $mockClient = new MockHttpClient([
            new MockResponse('cached', [
                'http_code' => 200,
                'response_headers' => ['Last-Modified' => $lastModified, 'Cache-Control' => 'max-age=300'],
            ]),
            new MockResponse('should not be served'),
        ]);

        $client = new CachingHttpClient($mockClient, $this->cacheAdapter);

        $response = $client->request('GET', 'http://example.com/fresh-client-modified-since');
        $this->assertSame('cached', $response->getContent());

        $response = $client->request('GET', 'http://example.com/fresh-client-modified-since', [
            'headers' => ['If-Modified-Since' => $lastModified],
        ]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testStaleResponseWithTraceableClient()
    {
        $mockClient = new MockHttpClient([
            new MockResponse('foo', [
                'http_code' => 200,
                'response_headers' => ['Cache-Control' => 'max-age=1, stale-if-error=60'],
            ]),
            new MockResponse('', ['http_code' => 500]),
        ]);

        $cachingClient = new CachingHttpClient($mockClient, $this->cacheAdapter);
        $client = new TraceableHttpClient($cachingClient);

        $response = $client->request('GET', 'http://example.com/stale-traceable');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());

        sleep(2);

        $response = $client->request('GET', 'http://example.com/stale-traceable');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getContent());
    }

    public function testETagRevalidationWithNativeHttpClient()
    {
        TestHttpServer::start();

        $client = new TraceableHttpClient(new CachingHttpClient(new NativeHttpClient(), $this->cacheAdapter));

        $response = $client->request('GET', 'http://localhost:'.self::port().'/304/etag');
        $this->assertSame(200, $response->getStatusCode());
        if (!$body = $response->getContent()) {
            $this->markTestSkipped('Legacy symfony/http-client-contracts in use');
        }

        // the server returns 304 when If-None-Match matches
        $response = $client->request('GET', 'http://localhost:'.self::port().'/304/etag');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($body, $response->getContent());
    }

    public function testResponseWithManyHeadersAndChunks()
    {
        ClockMock::withClockMock(false);

        $client = new CachingHttpClient(new MockHttpClient(new MockResponse(array_fill(0, 1000, 'x'), [
            'response_headers' => array_fill(0, 10000, 'X-Foo: bar'),
        ])), $this->cacheAdapter);

        $start = microtime(true);
        $this->assertSame(str_repeat('x', 1000), $client->request('GET', 'http://example.com/')->getContent());
        $this->assertLessThan(1, microtime(true) - $start);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testNullMaxTtlTriggersDeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 8.1: Passing null as "$maxTtl" to "Symfony\Component\HttpClient\CachingHttpClient::__construct()" is deprecated, pass a positive integer instead.');

        new CachingHttpClient(new MockHttpClient([]), $this->cacheAdapter, [], true, null);
    }

    public function testTagsAllowTargetedInvalidation()
    {
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('miss'),
        ]);
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->tag(['product-1', 'catalog'])]];

        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());

        $this->cacheAdapter->invalidateTags(['catalog']);

        $this->assertSame('miss', $client->request('GET', 'http://example.com/p', $options)->getContent());
    }

    public function testTagsCanBeDerivedFromTheHeaders()
    {
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => ['Cache-Control' => 'max-age=300', 'X-Entity' => 'order-7']]),
            new MockResponse('miss'),
        ]);
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache, int $status, array $headers) => $cache->tag($headers['x-entity'] ?? [])]];

        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());

        $this->cacheAdapter->invalidateTags(['order-7']);

        $this->assertSame('miss', $client->request('GET', 'http://example.com/p', $options)->getContent());
    }

    public function testTagsCanBeDerivedFromTheBody()
    {
        $client = $this->buildClient([
            new MockResponse('{"id":9}', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('miss'),
        ]);
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->tagFromBody(
            static fn (string $body): array => \is_array($data = json_decode($body, true)) ? ['item-'.$data['id']] : [],
        )]];

        $this->assertSame('{"id":9}', $client->request('GET', 'http://example.com/p', $options)->getContent());

        $this->cacheAdapter->invalidateTags(['item-9']);

        $this->assertSame('miss', $client->request('GET', 'http://example.com/p', $options)->getContent());
    }

    public function testNumberOfCacheItemsDoesNotDependOnHowTheBodyIsChunkedWhenTaggingFromTheBody()
    {
        $items = new ArrayAdapter(0, false);
        $body = str_repeat('-', 20000);
        $mockClient = new MockHttpClient([
            new MockResponse($body, ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse(str_split($body), ['response_headers' => ['Cache-Control' => 'max-age=300']]),
            new MockResponse('miss'),
        ]);
        $client = new CachingHttpClient($mockClient, $adapter = new TagAwareAdapter($items, new ArrayAdapter()));
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->tagFromBody(static fn (string $body): array => ['length-'.\strlen($body)])]];

        $this->assertSame($body, $client->request('GET', 'http://example.com/one-chunk', $options)->getContent());
        $itemsCount = \count($items->getValues());

        $this->assertSame($body, $client->request('GET', 'http://example.com/one-byte-chunks', $options)->getContent());
        $this->assertCount(2 * $itemsCount, $items->getValues());
        $this->assertSame($body, $client->request('GET', 'http://example.com/one-byte-chunks', $options)->getContent());

        $adapter->invalidateTags(['length-20000']);

        $this->assertSame('miss', $client->request('GET', 'http://example.com/one-byte-chunks', $options)->getContent());
    }

    public function testTagsFromTheBodyAreDroppedAndLoggedWhenBufferingIsOff()
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, $message];
            }
        };

        $client = $this->buildClient([
            new MockResponse('{"id":9}', ['response_headers' => ['Cache-Control' => 'max-age=300']]),
        ]);
        $client->setLogger($logger);

        $response = $client->request('GET', 'http://example.com/p', [
            'buffer' => false,
            'extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->tagFromBody(static fn (string $body): array => ['item-9'])],
        ]);
        foreach ($client->stream($response) as $chunk) {
        }

        $this->assertContains(
            [LogLevel::WARNING, 'Ignoring the tags of "tagFromBody()" for "{method} {url}": the "extra.cache_policy" option needs the "buffer" option to be true to read the response body.'],
            $logger->records,
        );
    }

    #[TestWith(['no-store'])]
    #[TestWith(['no-cache'])]
    #[TestWith(['no-cache, private'])]
    public function testExpiresAfterCachesAResponseThatSaysNotTo(string $cacheControl)
    {
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => ['Cache-Control' => $cacheControl]]),
            new MockResponse('miss'),
        ]);
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->expiresAfter(3600)]];

        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent(), 'the forced TTL wins over the cache directives of the response');
    }

    public function testExpiresAfterKeepsARevalidatedResponseThatIsNotCacheable()
    {
        $headers = ['ETag' => '"v1"', 'Cache-Control' => 'private'];
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => $headers]),
            new MockResponse('', ['http_code' => 304, 'response_headers' => $headers]),
            new MockResponse('miss'),
        ]);
        $ttls = [0, 3600];
        $options = ['extra' => ['cache_policy' => static function (CachePolicy $cache) use (&$ttls) { $cache->expiresAfter(array_shift($ttls)); }]];

        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
        $this->assertSame([], $ttls, 'the second request revalidated the response');
        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
    }

    public function testWithoutTheHookANoStoreResponseIsNotCached()
    {
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => ['Cache-Control' => 'no-store']]),
            new MockResponse('miss'),
        ]);

        $this->assertSame('body', $client->request('GET', 'http://example.com/p')->getContent());
        $this->assertSame('miss', $client->request('GET', 'http://example.com/p')->getContent());
    }

    public function testExpiresAfterReplacesTheFreshnessOfTheHeaders()
    {
        $client = $this->buildClient([
            new MockResponse('body', ['response_headers' => ['Cache-Control' => 'max-age=0']]),
            new MockResponse('miss'),
        ]);
        $options = ['extra' => ['cache_policy' => static fn (CachePolicy $cache) => $cache->expiresAfter(3600)]];

        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent());
        $this->assertSame('body', $client->request('GET', 'http://example.com/p', $options)->getContent(), 'max-age=0 would have revalidated, the forced TTL keeps it fresh');
    }

    public function testTheHookMustBeCallable()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "extra.cache_policy" option must be a callable, "string" given.');

        $this->buildClient([new MockResponse('body')])->request('GET', 'http://example.com/p', ['extra' => ['cache_policy' => 'nope']]);
    }

    private function buildClient(iterable $responses, array $defaultOptions = [], bool $sharedCache = true, int $maxTtl = 86400): CachingHttpClient
    {
        return new CachingHttpClient(
            new MockHttpClient($responses),
            $this->cacheAdapter,
            $defaultOptions,
            $sharedCache,
            $maxTtl,
        );
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new CachingHttpClient($inner = new ShutdownAwareClient(), $this->cacheAdapter);
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new CachingHttpClient($inner = new ResettableClient(), $this->cacheAdapter);
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }

    private static function deleteCachedChunk(ArrayAdapter $items, string $content): void
    {
        $keys = self::getCachedChunkKeys($items, $content);
        self::assertCount(1, $keys);
        self::assertTrue($items->deleteItem($keys[0]));
    }

    private static function getCachedChunkKeys(ArrayAdapter $items, string $content): array
    {
        return array_keys(array_filter($items->getValues(), static fn ($value) => $content === (($value['value'] ?? $value)['content'] ?? null)));
    }
}
