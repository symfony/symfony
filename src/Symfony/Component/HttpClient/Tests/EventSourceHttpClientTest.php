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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Chunk\DataChunk;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Chunk\FirstChunk;
use Symfony\Component\HttpClient\Chunk\LastChunk;
use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\Exception\EventSourceException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
class EventSourceHttpClientTest extends TestCase
{
    #[TestWith(["\n"])]
    #[TestWith(["\r"])]
    #[TestWith(["\r\n"])]
    public function testGetServerSentEvents(string $sep)
    {
        $es = new EventSourceHttpClient(new MockHttpClient(function (string $method, string $url, array $options) use ($sep): MockResponse {
            $this->assertSame(['Accept: text/event-stream', 'Cache-Control: no-cache'], $options['headers']);

            return new MockResponse([
                str_replace("\n", $sep, <<<TXT
                    event: builderror
                    id: 46
                    data: {"foo": "bar"}

                    event: reload
                    id: 47
                    data: {}

                    : this is a oneline comment

                    : this is a
                    : multiline comment

                    : comments are ignored
                    event: reload

                    TXT
                ),
                str_replace("\n", $sep, <<<TXT
                    : anywhere
                    id: 48
                    data: {}

                    data: test
                    data:test
                    id: 49
                    event: testEvent


                    id: 50
                    data: <tag>
                    data
                    data:   <foo />
                    data
                    data: </tag>

                    id: 60
                    data
                    TXT
                ),
            ], [
                'canceled' => false,
                'http_method' => 'GET',
                'url' => 'http://localhost:8080/events',
                'response_headers' => ['content-type: text/event-stream'],
            ]);
        }));
        $res = $es->connect('http://localhost:8080/events');

        $expected = [
            new FirstChunk(),
            new ServerSentEvent(str_replace("\n", $sep, "event: builderror\nid: 46\ndata: {\"foo\": \"bar\"}\n\n")),
            new ServerSentEvent(str_replace("\n", $sep, "event: reload\nid: 47\ndata: {}\n\n")),
            new DataChunk(-1, str_replace("\n", $sep, ": this is a oneline comment\n\n")),
            new DataChunk(-1, str_replace("\n", $sep, ": this is a\n: multiline comment\n\n")),
            new ServerSentEvent(str_replace("\n", $sep, ": comments are ignored\nevent: reload\n: anywhere\nid: 48\ndata: {}\n\n")),
            new ServerSentEvent(str_replace("\n", $sep, "data: test\ndata:test\nid: 49\nevent: testEvent\n\n\n")),
            new ServerSentEvent(str_replace("\n", $sep, "id: 50\ndata: <tag>\ndata\ndata:   <foo />\ndata\ndata: </tag>\n\n")),
            new DataChunk(-1, str_replace("\n", $sep, "id: 60\ndata")),
            new LastChunk("\r\n" === $sep ? 355 : 322),
        ];
        foreach ($es->stream($res) as $chunk) {
            $this->assertEquals(array_shift($expected), $chunk);
        }
        $this->assertSame([], $expected);
    }

    public function testPostServerSentEvents()
    {
        $chunk = new DataChunk(0, '');
        $response = new MockResponse('', ['canceled' => false, 'http_method' => 'POST', 'url' => 'http://localhost:8080/events', 'response_headers' => ['content-type: text/event-stream']]);
        $responseStream = new ResponseStream((static function () use ($response, $chunk) {
            yield $response => new FirstChunk();
            yield $response => $chunk;
            yield $response => new ErrorChunk(0, 'timeout');
        })());

        $hasCorrectHeaders = function ($options) {
            $this->assertSame(['Accept: text/event-stream', 'Cache-Control: no-cache'], $options['headers']);
            $this->assertSame('mybody', $options['body']);

            return true;
        };

        $httpClient = $this->createStub(HttpClientInterface::class);

        $httpClient->method('request')
            ->willReturnCallback(function (string $method, string $url, array $options = []) use ($hasCorrectHeaders, $response) {
                $this->assertSame('POST', $method);
                $this->assertSame('http://localhost:8080/events', $url);
                $this->assertTrue($hasCorrectHeaders($options));

                return $response;
            });

        $httpClient->method('stream')->willReturn($responseStream);

        $es = new EventSourceHttpClient($httpClient);
        $res = $es->connect('http://localhost:8080/events', ['body' => 'mybody'], 'POST');
    }

    #[DataProvider('contentTypeProvider')]
    public function testContentType($contentType, $expected)
    {
        $chunk = new DataChunk(0, '');
        $response = new MockResponse('', ['canceled' => false, 'http_method' => 'GET', 'url' => 'http://localhost:8080/events', 'response_headers' => ['content-type: '.$contentType]]);
        $responseStream = new ResponseStream((static function () use ($response, $chunk) {
            yield $response => new FirstChunk();
            yield $response => $chunk;
            yield $response => new ErrorChunk(0, 'timeout');
        })());

        $hasCorrectHeaders = function ($options) {
            $this->assertSame(['Accept: text/event-stream', 'Cache-Control: no-cache'], $options['headers']);

            return true;
        };

        $httpClient = $this->createStub(HttpClientInterface::class);
        $httpClient->method('request')
            ->willReturnCallback(function (string $method, string $url, array $options = []) use ($hasCorrectHeaders, $response) {
                $this->assertSame('GET', $method);
                $this->assertSame('http://localhost:8080/events', $url);
                $this->assertTrue($hasCorrectHeaders($options));

                return $response;
            });

        $httpClient->method('stream')->willReturn($responseStream);

        $es = new EventSourceHttpClient($httpClient);
        $res = $es->connect('http://localhost:8080/events');

        if ($expected instanceof EventSourceException) {
            $this->expectExceptionMessage($expected->getMessage());
        }

        foreach ($es->stream($res) as $chunk) {
            if ($chunk->isTimeout()) {
                continue;
            }

            if ($chunk->isLast()) {
                return;
            }
        }
    }

    public function testFirstChunkIsYieldedAfterTimeout()
    {
        $es = new EventSourceHttpClient(new MockHttpClient([
            // Throws TransportException before any chunks are sent, emulating a stream timeout
            new MockResponse('', [
                'response_headers' => ['content-type: text/event-stream'],
                'error' => 'timeout',
            ]),
            new MockResponse("data: hello\n\n", [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
        ]), reconnectionTime: 0.0);

        $res = $es->connect('http://localhost:8080/events');

        $expected = [
            new FirstChunk(),
            new ServerSentEvent("data: hello\n\n"),
            new LastChunk(13),
        ];

        foreach ($es->stream($res) as $chunk) {
            $this->assertEquals(array_shift($expected), $chunk);
        }

        $this->assertSame([], $expected);
    }

    #[TestWith(["data: first\n\n", ['Last-Event-ID: 41']])]
    #[TestWith(["id: 42\ndata: first\n\ndata: second\n\n", ['Last-Event-ID: 42']])]
    #[TestWith(["id: 42\ndata: first\n\nid:\ndata: second\n\n", []])]
    #[TestWith(["id: 42\ndata: first\n\nid\ndata: second\n\n", []])]
    public function testLastEventIdOnReconnect(string $body, array $expected)
    {
        $actual = null;
        $headers = ['response_headers' => ['content-type: text/event-stream']];
        $client = new EventSourceHttpClient(new MockHttpClient([
            new MockResponse((static function () use ($body): \Generator {
                yield $body;

                throw new TransportException('Connection dropped');
            })(), $headers),
            static function ($method, $url, $options) use (&$actual, $headers) {
                $actual = $options['normalized_headers']['last-event-id'] ?? [];

                return new MockResponse("data: done\n\n", $headers);
            },
        ]), 0);

        $response = $client->connect('http://localhost/events', ['headers' => ['Last-Event-ID' => '41']]);
        foreach ($client->stream($response) as $chunk) {
            $chunk->getContent();
        }
        $this->assertSame($expected, $actual);
    }

    public function testFirstChunkIsNotYieldedAgainAfterReconnect()
    {
        $es = new EventSourceHttpClient(new MockHttpClient([
            new MockResponse((static function (): \Generator {
                yield "id: 1\nevent: message\ndata: hello\n\n";

                throw new TransportException('Connection dropped');
            })(), [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
            new MockResponse("id: 2\nevent: message\ndata: world\n\n", [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
        ]), reconnectionTime: 0.0);

        $res = $es->connect('http://localhost:8080/events');

        $events = [];
        foreach ($es->stream($res) as $chunk) {
            if ($chunk->isTimeout()) {
                continue;
            }

            if ($chunk->isLast()) {
                break;
            }

            if ($chunk instanceof ServerSentEvent) {
                $events[] = [$chunk->getId(), trim($chunk->getData())];
            }
        }

        $this->assertSame([['1', 'hello'], ['2', 'world']], $events);
    }

    public function testPostIsNotSentAgainWhenTheConnectionDrops()
    {
        $client = new MockHttpClient([
            new MockResponse((static function (): \Generator {
                yield "data: hello\n\n";

                throw new TransportException('Connection dropped');
            })(), [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
            new MockResponse("data: hello again\n\n", [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
        ]);
        $es = new EventSourceHttpClient($client, 0.0);

        $res = $es->connect('http://localhost:8080/events', ['body' => 'mybody'], 'POST');

        $events = [];
        try {
            foreach ($es->stream($res) as $chunk) {
                if ($chunk->isTimeout()) {
                    continue;
                }

                if ($chunk instanceof ServerSentEvent) {
                    $events[] = $chunk->getData();
                }
            }
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Connection dropped', $e->getMessage());
        }

        $this->assertSame(['hello'], $events);
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testPostIsNotSentAgainAfterAnIdleTimeout()
    {
        $client = new MockHttpClient([
            new MockResponse((static function (): \Generator {
                yield "data: hello\n\n";
                yield '';
                yield "data: world\n\n";
            })(), [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
            new MockResponse("data: hello again\n\n", [
                'response_headers' => ['content-type: text/event-stream'],
            ]),
        ]);
        $es = new EventSourceHttpClient($client, 0.0);

        $res = $es->connect('http://localhost:8080/events', ['body' => 'mybody'], 'POST');

        $events = [];
        // the idle timeout ends the first iteration
        for ($i = 0; $i < 2; ++$i) {
            foreach ($es->stream($res) as $chunk) {
                if (!$chunk->isTimeout() && $chunk instanceof ServerSentEvent) {
                    $events[] = $chunk->getData();
                }
            }
        }

        $this->assertSame(['hello', 'world'], $events);
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testConnectDoesNotLetTheDecoratedClientAddBackRemovedHeaders()
    {
        $requestHeaders = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestHeaders) {
            $requestHeaders = $options['headers'];

            return new MockResponse('', ['response_headers' => ['content-type' => 'text/event-stream']]);
        });

        $es = new EventSourceHttpClient($httpClient->withOptions(['headers' => ['Authorization' => 'Bearer foo', 'Cookie' => 'a=b']]));
        $es->connect('http://localhost:8080/events', ['headers' => ['Authorization' => [], 'Cookie' => []]])->getHeaders();

        $this->assertSame(['Accept: text/event-stream', 'Cache-Control: no-cache'], $requestHeaders);
    }

    #[TestWith(["\n", "\r\n"])]
    #[TestWith(["\r\n", "\r"])]
    #[TestWith(["\n", "\r"])]
    public function testMixedLineEndingsSeparateEvents(string $lineEnding, string $blankLine)
    {
        $client = new EventSourceHttpClient(new MockHttpClient(new MockResponse(['data: first'.$lineEnding, $blankLine."data: second\n\n"], [
            'response_headers' => ['content-type: text/event-stream'],
        ])));

        $events = [];
        foreach ($client->stream($client->connect('http://localhost/events')) as $chunk) {
            if ($chunk instanceof ServerSentEvent) {
                $events[] = $chunk->getData();
            }
        }

        $this->assertSame(['first', 'second'], $events);
    }

    public function testEventReceivedInManyChunks()
    {
        $es = new EventSourceHttpClient(new MockHttpClient(new MockResponse(array_merge(array_fill(0, 4000, ': '.str_repeat('x', 1997)."\n"), ["data: foo\n\n"]), [
            'response_headers' => ['content-type: text/event-stream'],
        ])));

        $start = microtime(true);
        $events = [];
        foreach ($es->stream($es->connect('http://localhost:8080/events')) as $chunk) {
            if ($chunk instanceof ServerSentEvent) {
                $events[] = $chunk->getData();
            }
        }

        $this->assertSame(['foo'], $events);
        $this->assertLessThan(4, microtime(true) - $start);
    }

    public static function contentTypeProvider()
    {
        return [
            ['text/event-stream', true],
            ['text/event-stream;charset=utf-8', true],
            ['text/event-stream;charset=UTF-8', true],
            ['Text/EVENT-STREAM;Charset="utf-8"', true],
            ['text/event-stream; charset="utf-8"', true],
            ['text/event-stream; charset=iso-8859-15', true],
            ['text/html', new EventSourceException('Response content-type is "text/html" while "text/event-stream" was expected for "http://localhost:8080/events".')],
            ['text/html; charset="utf-8"', new EventSourceException('Response content-type is "text/html; charset="utf-8"" while "text/event-stream" was expected for "http://localhost:8080/events".')],
            ['text/event-streambla', new EventSourceException('Response content-type is "text/event-streambla" while "text/event-stream" was expected for "http://localhost:8080/events".')],
        ];
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new EventSourceHttpClient($inner = new ShutdownAwareClient());
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new EventSourceHttpClient($inner = new ResettableClient());
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }
}
