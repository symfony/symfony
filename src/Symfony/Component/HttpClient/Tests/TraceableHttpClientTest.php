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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\TraceableResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class TraceableHttpClientTest extends TestCase
{
    use TestServerPortTrait;

    public static function setUpBeforeClass(): void
    {
        TestHttpServer::start();
    }

    public function testContentLimitOnlyTruncatesTheTrace()
    {
        $client = new TraceableHttpClient(new MockHttpClient([new MockResponse('abcdef'), new MockResponse('abc')]));
        $client = $client->withOptions(['extra' => ['trace_content' => 3]]);

        $this->assertSame('abcdef', $client->request('GET', '/')->getContent());
        $this->assertSame('abc', $client->request('GET', '/')->getContent());

        [$long, $short] = $client->getTracedRequests();
        $this->assertSame('abc', $long['content']);
        $this->assertTrue($long['info']['trace_content_truncated']);
        $this->assertSame('abc', $short['content']);
        $this->assertArrayNotHasKey('trace_content_truncated', $short['info']);
    }

    #[DataProvider('provideContentsCutInsideACharacter')]
    public function testContentLimitDoesNotCutInsideACharacter(string $content, int $limit, string $expected)
    {
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse($content)));

        $this->assertSame($content, $client->request('GET', '/', ['extra' => ['trace_content' => $limit]])->getContent());
        $this->assertSame($expected, $client->getTracedRequests()[0]['content']);
    }

    public static function provideContentsCutInsideACharacter(): iterable
    {
        yield '2 bytes, first one' => ['aéa', 2, 'a'];
        yield '2 bytes, complete' => ['aéa', 3, 'aé'];
        yield '3 bytes, first one' => ['a€a', 2, 'a'];
        yield '3 bytes, first two' => ['a€a', 3, 'a'];
        yield '3 bytes, complete' => ['a€a', 4, 'a€'];
        yield '4 bytes, first three' => ['a😀a', 4, 'a'];
        yield '4 bytes, complete' => ['a😀a', 5, 'a😀'];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testContentLimitAppliesToDecodedArrays(bool $buffer)
    {
        $client = new TraceableHttpClient(new MockHttpClient([new MockResponse('[123]'), new MockResponse(' [123]')]));
        $options = ['buffer' => $buffer, 'extra' => ['trace_content' => 5]];

        $this->assertSame([123], $client->request('GET', '/', $options)->toArray());
        $this->assertSame([123], $client->request('GET', '/', $options)->toArray());

        [$short, $long] = $client->getTracedRequests();
        $this->assertSame([123], $short['content']);
        $this->assertArrayNotHasKey('trace_content_truncated', $short['info']);
        $this->assertSame(' [123', $long['content']);
        $this->assertTrue($long['info']['trace_content_truncated']);
    }

    #[TestWith(['[', true])]
    #[TestWith(['[', 5])]
    #[TestWith(['1', true])]
    #[TestWith(['1', 5])]
    public function testInvalidJsonDoesNotExposeTheSecretsOfTheUrl(string $content, bool|int $traceContent)
    {
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse($content)));
        $response = $client->request('GET', 'https://example.com/?access_token=s3cret', ['extra' => ['trace_content' => $traceContent]]);

        try {
            $response->toArray();
            $this->fail('Expected a JsonException.');
        } catch (JsonException $e) {
            $this->assertStringContainsString('https://example.com/?access_token=', $e->getMessage());
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    public function testTrueLiftsTheDefaultContentLimit()
    {
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse('abc')));
        $client = $client->withOptions(['extra' => ['trace_content' => 1]]);
        $client->request('GET', '/', ['extra' => ['trace_content' => true]])->getContent();

        $this->assertSame('abc', $client->getTracedRequests()[0]['content']);
    }

    public function testContentLimitCanBeOverriddenForARequest()
    {
        $client = new TraceableHttpClient(ScopingHttpClient::forBaseUri(new MockHttpClient([new MockResponse('abc'), new MockResponse('abc')]), 'https://example.com/', ['extra' => ['trace_content' => 1]]));

        $client->request('GET', '/', ['extra' => ['trace_content' => 2]])->getContent();
        $client->request('GET', '/', ['extra' => ['trace_content' => false]])->getContent();

        $this->assertSame('ab', $client->getTracedRequests()[0]['content']);
        $this->assertNull($client->getTracedRequests()[1]['content']);
    }

    public function testZeroContentLimitOnScopedClient()
    {
        $client = new TraceableHttpClient(ScopingHttpClient::forBaseUri(new MockHttpClient(new MockResponse('error', ['http_code' => 503])), 'https://example.com/', ['extra' => ['trace_content' => 0]]));

        $this->assertSame('error', $client->request('GET', '/')->getContent(false));
        $this->assertSame('', $client->getTracedRequests()[0]['content']);
        $this->assertTrue($client->getTracedRequests()[0]['info']['trace_content_truncated']);
    }

    public function testInvalidContentLimit()
    {
        $client = new TraceableHttpClient(new MockHttpClient());

        $this->expectException(\InvalidArgumentException::class);
        $client->request('GET', '/', ['extra' => ['trace_content' => -1]]);
    }

    public function testItTracesRequest()
    {
        $httpClient = $this->createStub(HttpClientInterface::class);
        $httpClient
            ->method('request')
            ->willReturnCallback(function (string $method, string $url, array $options = []) {
                $this->assertSame('GET', $method);
                $this->assertSame('/foo/bar', $url);
                unset($options['on_progress'], $options['extra']);
                $this->assertEquals(['options1' => 'foo'], $options);

                return MockResponse::fromRequest('GET', '/foo/bar', ['options1' => 'foo'], new MockResponse('hello'));
            })
        ;

        $sut = new TraceableHttpClient($httpClient);

        $sut->request('GET', '/foo/bar', ['options1' => 'foo'])->getContent();

        $this->assertCount(1, $tracedRequests = $sut->getTracedRequests());
        $actualTracedRequest = $tracedRequests[0];
        $this->assertEquals([
            'method' => 'GET',
            'url' => '/foo/bar',
            'options' => ['options1' => 'foo'],
            'info' => [],
            'content' => 'hello',
        ], $actualTracedRequest);

        $sut->request('GET', '/foo/bar', ['options1' => 'foo', 'extra' => ['trace_content' => false]])->getContent();

        $this->assertCount(2, $tracedRequests = $sut->getTracedRequests());
        $actualTracedRequest = $tracedRequests[1];
        $this->assertEquals([
            'method' => 'GET',
            'url' => '/foo/bar',
            'options' => ['options1' => 'foo', 'extra' => ['trace_content' => false]],
            'info' => [],
            'content' => null,
        ], $actualTracedRequest);
    }

    public function testItCollectsInfoOnRealRequest()
    {
        $sut = new TraceableHttpClient(new MockHttpClient());
        $sut->request('GET', 'http://localhost:'.self::port());
        $this->assertCount(1, $tracedRequests = $sut->getTracedRequests());
        $actualTracedRequest = $tracedRequests[0];
        $this->assertSame('GET', $actualTracedRequest['info']['http_method']);
        $this->assertSame('http://localhost:'.self::port().'/', $actualTracedRequest['info']['url']);
    }

    public function testItExecutesOnProgressOption()
    {
        $sut = new TraceableHttpClient(new MockHttpClient());
        $foo = 0;
        $sut->request('GET', 'http://localhost:'.self::port(), ['on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$foo) {
            ++$foo;
        }]);
        $this->assertCount(1, $tracedRequests = $sut->getTracedRequests());
        $actualTracedRequest = $tracedRequests[0];
        $this->assertGreaterThan(0, $foo);
    }

    public function testItResetsTraces()
    {
        $sut = new TraceableHttpClient(new MockHttpClient());
        $sut->request('GET', 'https://example.com/foo/bar');
        $sut->reset();
        $this->assertCount(0, $sut->getTracedRequests());
    }

    public function testStream()
    {
        $sut = new TraceableHttpClient(new NativeHttpClient());
        $response = $sut->request('GET', 'http://localhost:'.self::port().'/chunked');
        $chunks = [];
        foreach ($sut->stream($response) as $r => $chunk) {
            $chunks[] = $chunk->getContent();
        }
        $this->assertSame($response, $r);
        $this->assertGreaterThan(1, \count($chunks));
        $this->assertSame('Symfony is awesome!', implode('', $chunks));
    }

    #[RequiresPhpExtension('curl')]
    public function testToStreamOutlivesTheResponse()
    {
        $sut = new TraceableHttpClient(new CurlHttpClient());
        $stream = $sut->request('GET', 'http://localhost:'.self::port().'/chunked')->toStream();

        $this->assertSame('Symfony is awesome!', stream_get_contents($stream));
    }

    public function testDestructLeavesTheWrappedResponseAlone()
    {
        $response = new class extends MockResponse {
            public int $destructCount = 0;

            public function __destruct()
            {
                ++$this->destructCount;
            }
        };
        $content = false;
        $traceableResponse = new TraceableResponse(new MockHttpClient(), $response, $content);
        unset($traceableResponse);

        $this->assertSame(0, $response->destructCount);
    }

    public function testResponseIsUsableAfterShutdownDestructors()
    {
        $sut = new TraceableHttpClient(new MockHttpClient(new MockResponse('OK')));
        $response = $sut->request('GET', 'https://example.com/');

        // At shutdown, PHP calls the destructors of the remaining objects in no particular order, so another destructor can still use the response afterwards
        if (method_exists($response, '__destruct')) {
            $response->__destruct();
        }

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testToArrayChecksStatusCodeBeforeDecoding()
    {
        $this->expectException(ClientExceptionInterface::class);

        $sut = new TraceableHttpClient(new MockHttpClient($responseFactory = static fn (): MockResponse => new MockResponse('Errored.', ['http_code' => 400])));

        $response = $sut->request('GET', 'https://example.com/foo/bar');
        $response->toArray();
    }

    public function testStopwatch()
    {
        $sw = new Stopwatch(true);
        $sut = new TraceableHttpClient(new NativeHttpClient(), $sw);
        $response = $sut->request('GET', 'http://localhost:'.self::port());

        $response->getStatusCode();
        $response->getHeaders();
        $response->getContent();

        $this->assertArrayHasKey('__root__', $sections = $sw->getSections());
        $this->assertCount(1, $events = $sections['__root__']->getEvents());
        $this->assertArrayHasKey('GET http://localhost:'.self::port(), $events);
        $this->assertCount(3, $events['GET http://localhost:'.self::port()]->getPeriods());
        $this->assertGreaterThan(0.0, $events['GET http://localhost:'.self::port()]->getDuration());
    }

    public function testStopwatchError()
    {
        $sw = new Stopwatch(true);
        $sut = new TraceableHttpClient(new NativeHttpClient(), $sw);
        $response = $sut->request('GET', 'http://localhost:'.self::port().'/404');

        try {
            $response->getContent();
            $this->fail('Response should have thrown an exception');
        } catch (ClientException $e) {
            // no-op
        }

        $this->assertArrayHasKey('__root__', $sections = $sw->getSections());
        $this->assertCount(1, $events = $sections['__root__']->getEvents());
        $this->assertArrayHasKey('GET http://localhost:'.self::port().'/404', $events);
        $this->assertCount(1, $events['GET http://localhost:'.self::port().'/404']->getPeriods());
    }

    public function testStopwatchStream()
    {
        $sw = new Stopwatch(true);
        $sut = new TraceableHttpClient(new NativeHttpClient(), $sw);
        $response = $sut->request('GET', 'http://localhost:'.self::port());

        $chunkCount = 0;
        foreach ($sut->stream([$response]) as $chunk) {
            ++$chunkCount;
        }

        $this->assertArrayHasKey('__root__', $sections = $sw->getSections());
        $this->assertCount(1, $events = $sections['__root__']->getEvents());
        $this->assertArrayHasKey('GET http://localhost:'.self::port(), $events);
        $this->assertGreaterThanOrEqual($chunkCount, \count($events['GET http://localhost:'.self::port()]->getPeriods()));
    }

    public function testStopwatchStreamError()
    {
        $sw = new Stopwatch(true);
        $sut = new TraceableHttpClient(new NativeHttpClient(), $sw);
        $response = $sut->request('GET', 'http://localhost:'.self::port().'/404');

        try {
            $chunkCount = 0;
            foreach ($sut->stream([$response]) as $chunk) {
                ++$chunkCount;
            }
            $this->fail('Response should have thrown an exception');
        } catch (ClientException $e) {
            // no-op
        }

        $this->assertArrayHasKey('__root__', $sections = $sw->getSections());
        $this->assertCount(1, $events = $sections['__root__']->getEvents());
        $this->assertArrayHasKey('GET http://localhost:'.self::port().'/404', $events);
        $this->assertGreaterThanOrEqual($chunkCount, \count($events['GET http://localhost:'.self::port().'/404']->getPeriods()));
    }

    public function testStopwatchDestruct()
    {
        $sw = new Stopwatch(true);
        $sut = new TraceableHttpClient(new NativeHttpClient(), $sw);
        $sut->request('GET', 'http://localhost:'.self::port());

        $this->assertArrayHasKey('__root__', $sections = $sw->getSections());
        $this->assertCount(1, $events = $sections['__root__']->getEvents());
        $this->assertArrayHasKey('GET http://localhost:'.self::port(), $events);
        $this->assertCount(1, $events['GET http://localhost:'.self::port()]->getPeriods());
        $this->assertGreaterThan(0.0, $events['GET http://localhost:'.self::port()]->getDuration());
    }

    public function testStopwatchIncludesTheDestructorOfTheWrappedResponse()
    {
        $event = (new Stopwatch(true))->start('GET https://example.com/');
        $eventWasStarted = null;
        $response = new class extends MockResponse {
            public \Closure $onDestruct;

            public function __destruct()
            {
                ($this->onDestruct)();
            }
        };
        $response->onDestruct = static function () use ($event, &$eventWasStarted) {
            $eventWasStarted = $event->isStarted();
        };
        $content = false;
        $traceableResponse = new TraceableResponse(new MockHttpClient(), $response, $content, $event);
        unset($response, $traceableResponse);

        $this->assertTrue($eventWasStarted);
        $this->assertFalse($event->isStarted());
    }

    public function testWithOptions()
    {
        $sut = new TraceableHttpClient(new NativeHttpClient());

        $sut2 = $sut->withOptions(['base_uri' => 'http://localhost:'.self::port()]);

        $response = $sut2->request('GET', '/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));

        $this->assertCount(1, $sut->getTracedRequests());
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new TraceableHttpClient($inner = new ShutdownAwareClient());
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new TraceableHttpClient($inner = new ResettableClient());
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }

    #[DataProvider('provideClientsThatDisableContentTracing')]
    public function testDefaultOptionsCanDisableContentTracing(TraceableHttpClient $sut)
    {
        $this->assertSame('hello', $sut->request('POST', 'https://example.com/', ['body' => 'payload'])->getContent());

        $tracedRequest = $sut->getTracedRequests()[0];
        $this->assertFalse($tracedRequest['content']);
        $this->assertArrayNotHasKey('body', $tracedRequest['options']);
    }

    public static function provideClientsThatDisableContentTracing(): iterable
    {
        yield 'withOptions()' => [(new TraceableHttpClient(new MockHttpClient(new MockResponse('hello'))))->withOptions(['extra' => ['trace_content' => false]])];
        yield 'scoped client' => [new TraceableHttpClient(ScopingHttpClient::forBaseUri(new MockHttpClient(new MockResponse('hello')), 'https://example.com/', ['extra' => ['trace_content' => false]]))];
    }

    public function testRequestOptionOverridesTheDefaultContentTracing()
    {
        $sut = new TraceableHttpClient(ScopingHttpClient::forBaseUri(new MockHttpClient(new MockResponse('hello')), 'https://example.com/', ['extra' => ['trace_content' => false]]));

        $sut->request('GET', '/', ['extra' => ['trace_content' => true]])->getContent();

        $this->assertSame('hello', $sut->getTracedRequests()[0]['content']);
    }

    public function testDefaultOptionsOfTheOuterClientOverrideTheContentTracingOfTheInnerOne()
    {
        $sut = new TraceableHttpClient(ScopingHttpClient::forBaseUri((new MockHttpClient(new MockResponse('hello')))->withOptions(['extra' => ['trace_content' => false]]), 'https://example.com/', ['extra' => ['trace_content' => true]]));

        $sut->request('GET', '/')->getContent();

        $this->assertSame('hello', $sut->getTracedRequests()[0]['content']);
    }
}
