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
use Symfony\Component\HttpClient\Chunk\JsonLine;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\JsonLinesHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class JsonLinesHttpClientTest extends TestCase
{
    public function testLinesAcrossChunks()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse(['{"id":', "12345678901234567890}\r", "\n\n \r\nfalse\nnull\n\"a\\nb\"\n[1]"])));

        $this->assertSame([['id' => '12345678901234567890'], false, null, "a\nb", [1]], self::getValues($client, $client->request('GET', 'https://example.com/')));
    }

    public function testContentIsKeptAsIs()
    {
        $body = "{\"id\": 1}\r\n\n[1,\t2]\n \n3\n ";
        $client = new JsonLinesHttpClient(new MockHttpClient(static fn () => new MockResponse($body)));

        $this->assertSame($body, $client->request('GET', 'https://example.com/')->getContent());

        $content = '';
        foreach ($client->stream($client->request('GET', 'https://example.com/')) as $chunk) {
            $content .= $chunk->getContent();
        }
        $this->assertSame($body, $content);
    }

    public function testNextLinesCanBeReadAfterAnInvalidOne()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse("1\n\n{\n4\n")));
        $values = [];

        foreach ($client->stream($client->request('GET', 'https://example.com/')) as $chunk) {
            if (!$chunk instanceof JsonLine) {
                continue;
            }

            try {
                $values[] = $chunk->getValue();
            } catch (JsonException $e) {
                $values[] = $e->getMessage();
            }
        }

        $this->assertCount(3, $values);
        $this->assertSame(1, $values[0]);
        $this->assertStringStartsWith('Invalid JSON on line 3: "Syntax error', $values[1]);
        $this->assertSame(4, $values[2]);
    }

    public function testLinesAreStreamedBeforeTheEndOfTheResponse()
    {
        $body = static function () {
            yield "1\n2";
            throw new TransportException('Interrupted');
        };
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse($body())));
        $values = [];

        try {
            foreach ($client->stream($client->request('GET', 'https://example.com/')) as $chunk) {
                if ($chunk instanceof JsonLine) {
                    $values[] = $chunk->getValue();
                }
            }
            $this->fail(TransportException::class.' expected.');
        } catch (TransportException $e) {
            $this->assertSame('Interrupted', $e->getMessage());
        }

        $this->assertSame([1], $values);
    }

    public function testStreamSeveralResponses()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(static fn ($method, $url) => new MockResponse('https://example.com/a' === $url ? ['{"a"', ":1}\n{", '"a":2}'] : ['{"b"', ":1}\n{", '"b":2}'])));
        $a = $client->request('GET', 'https://example.com/a');
        $b = $client->request('GET', 'https://example.com/b');
        $values = [];

        foreach ($client->stream([$a, $b]) as $response => $chunk) {
            if ($chunk instanceof JsonLine) {
                $values[$response === $a ? 'a' : 'b'][] = $chunk->getValue();
            }
        }

        ksort($values);
        $this->assertSame(['a' => [['a' => 1], ['a' => 2]], 'b' => [['b' => 1], ['b' => 2]]], $values);
    }

    public function testDefaultOptions()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function ($method, $url, $options) use (&$requests) {
            $requests[] = [$options['normalized_headers']['accept'], $options['extra'] ?? null];

            return new MockResponse("1\n2");
        });
        $client = new JsonLinesHttpClient($mockClient);

        $response = $client->request('GET', 'https://example.com/');
        $this->assertSame([1, 2], self::getValues($client, $response));

        $client->request('GET', 'https://example.com/', ['headers' => ['accept' => 'text/plain'], 'extra' => ['foo' => 'bar', 'trace_content' => true]]);

        $this->assertSame(2, $mockClient->getRequestsCount());

        $client->request('GET', 'https://example.com/', ['headers' => ['aCcEpT: text/plain']]);
        $client->withOptions(['headers' => ['Accept' => 'application/json']])->withOptions(['timeout' => 5])->request('GET', 'https://example.com/');
        $client->withOptions(['timeout' => 5])->request('GET', 'https://example.com/');

        $this->assertSame([
            [['Accept: application/jsonl, application/x-ndjson'], ['trace_content' => false]],
            [['accept: text/plain'], ['foo' => 'bar', 'trace_content' => true]],
            [['aCcEpT: text/plain'], ['trace_content' => false]],
            [['Accept: application/json'], ['trace_content' => false]],
            [['Accept: application/jsonl, application/x-ndjson'], ['trace_content' => false]],
        ], $requests);

        // the content isn't buffered, so it can be read only once
        $this->expectException(TransportException::class);
        $response->getContent();
    }

    public function testBufferAndTraceOptionsAreInheritedAndCanBeOverridden()
    {
        $traces = [];
        $client = new JsonLinesHttpClient(new MockHttpClient(static function ($method, $url, $options) use (&$traces) {
            $traces[] = $options['extra']['trace_content'];

            return new MockResponse("1\n2\n");
        }));
        $buffer = fopen('php://temp', 'w+');
        $configured = $client->withOptions(['buffer' => $buffer, 'extra' => ['trace_content' => 100]])->withOptions(['timeout' => 5]);

        self::getValues($configured, $configured->request('GET', 'https://example.com/'));
        self::getValues($configured, $configured->request('GET', 'https://example.com/', ['buffer' => false, 'extra' => ['trace_content' => true]]));
        self::getValues($client, $client->request('GET', 'https://example.com/'));

        $this->assertSame("1\n2\n", stream_get_contents($buffer, -1, 0));
        $this->assertSame([100, true, false], $traces);
    }

    public function testLastLineWithoutNewlineIsNotBufferedByDefault()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse('1')));
        $response = $client->request('GET', 'https://example.com/');

        $this->assertSame([1], self::getValues($client, $response));

        $this->expectException(TransportException::class);
        $response->getContent();
    }

    public function testErrorResponse()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse("{\n\"error\": true\n}", ['http_code' => 503])));
        $response = $client->request('GET', 'https://example.com/');

        try {
            self::getValues($client, $response);
            $this->fail(ServerException::class.' expected.');
        } catch (ServerException) {
        }

        $this->assertSame(['error' => true], $response->toArray(false));
    }

    public function testEmptyResponse()
    {
        $client = new JsonLinesHttpClient(new MockHttpClient(new MockResponse('')));
        $response = $client->request('GET', 'https://example.com/');

        $this->assertSame([], self::getValues($client, $response));
        $this->assertSame('', $response->getContent());
    }

    private static function getValues(JsonLinesHttpClient $client, ResponseInterface $response): array
    {
        $values = [];

        foreach ($client->stream($response) as $chunk) {
            if ($chunk instanceof JsonLine) {
                $values[] = $chunk->getValue();
            }
        }

        return $values;
    }
}
