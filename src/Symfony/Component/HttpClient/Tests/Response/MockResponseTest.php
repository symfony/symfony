<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\Response;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MockResponseTest extends TestCase
{
    public function testTotalTimeShouldBeSimulatedWhenNotProvided()
    {
        $response = new MockResponse('body');
        $response = MockResponse::fromRequest('GET', 'https://example.com/file.txt', [], $response);

        $this->assertNotNull($response->getInfo('total_time'));
        $this->assertGreaterThan(0.0, $response->getInfo('total_time'));
    }

    public function testTotalTimeShouldNotBeSimulatedWhenProvided()
    {
        $totalTime = 4.2;
        $response = new MockResponse('body', ['total_time' => $totalTime]);
        $response = MockResponse::fromRequest('GET', 'https://example.com/file.txt', [], $response);

        $this->assertEquals($totalTime, $response->getInfo('total_time'));
    }

    public function testTrailersAreHeldUntilTheResponseCompletes()
    {
        $client = new MockHttpClient(new MockResponse(['hel', 'lo'], ['trailers' => ['grpc-status' => ['0']]]));
        $response = $client->request('GET', 'https://example.com');
        $seen = [];

        foreach ($client->stream($response) as $chunk) {
            $seen[] = [$chunk->isLast(), $response->getInfo('trailers')];
        }

        $this->assertSame([false, null], $seen[0]);
        $this->assertSame([true, ['grpc-status' => ['0']]], end($seen));
    }

    public function testTrailersOfAFailedResponseAreNull()
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'boom', 'trailers' => ['grpc-status' => ['0']]]));
        $response = $client->request('GET', 'https://example.com');

        try {
            $response->getContent();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException) {
        }

        $this->assertNull($response->getInfo('trailers'));
    }

    public function testToArray()
    {
        $data = ['color' => 'orange', 'size' => 42];
        $response = new MockResponse(json_encode($data));
        $response = MockResponse::fromRequest('GET', 'https://example.com/file.json', [], $response);

        $this->assertSame($data, $response->toArray());
    }

    #[DataProvider('toArrayErrors')]
    public function testToArrayError($content, $responseHeaders, $message)
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionMessage($message);

        $response = new MockResponse($content, ['response_headers' => $responseHeaders]);
        $response = MockResponse::fromRequest('GET', 'https://example.com/file.json', [], $response);
        $response->toArray();
    }

    public function testUrlHttpMethodMockResponse()
    {
        $responseMock = new MockResponse(json_encode(['foo' => 'bar']));
        $url = 'https://example.com/some-endpoint';
        $response = MockResponse::fromRequest('GET', $url, [], $responseMock);

        $this->assertSame('GET', $response->getInfo('http_method'));
        $this->assertSame('GET', $responseMock->getRequestMethod());

        $this->assertSame($url, $response->getInfo('url'));
        $this->assertSame($url, $responseMock->getRequestUrl());
    }

    public static function toArrayErrors()
    {
        yield [
            'content' => '',
            'responseHeaders' => [],
            'message' => 'Response body is empty.',
        ];

        yield [
            'content' => 'not json',
            'responseHeaders' => [],
            'message' => \PHP_VERSION_ID < 80600 ? 'Syntax error for "https://example.com/file.json".' : 'Syntax error near location 1:1 for "https://example.com/file.json".',
        ];

        yield [
            'content' => '[1,2}',
            'responseHeaders' => [],
            'message' => \PHP_VERSION_ID < 80600 ? 'State mismatch (invalid or malformed JSON) for "https://example.com/file.json".' : 'State mismatch (invalid or malformed JSON) near location 1:5 for "https://example.com/file.json".',
        ];

        yield [
            'content' => '"not an array"',
            'responseHeaders' => [],
            'message' => 'JSON content was expected to decode to an array, "string" returned for "https://example.com/file.json".',
        ];

        yield [
            'content' => '8',
            'responseHeaders' => [],
            'message' => 'JSON content was expected to decode to an array, "int" returned for "https://example.com/file.json".',
        ];
    }

    public function testRedirectUrlIsResolvedFromTheLocationHeader()
    {
        $response = MockResponse::fromRequest('GET', 'https://example.com/foo/bar?a=b', [], new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['Location' => '../baz?c=d'],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/baz?c=d', $response->getInfo('redirect_url'));

        $response = MockResponse::fromRequest('GET', 'https://example.com/', [], new MockResponse('', [
            'http_code' => 307,
            'response_headers' => ['Location' => 'https://example.org/'],
            'redirect_url' => 'https://example.net/',
        ]));

        $this->assertSame(307, $response->getStatusCode());
        $this->assertSame('https://example.net/', $response->getInfo('redirect_url'));

        $response = MockResponse::fromRequest('GET', 'https://example.com/', [], new MockResponse('', [
            'http_code' => 301,
            'response_headers' => ['Location' => 'https://example.org/'],
            'redirect_url' => null,
        ]));

        $this->assertSame(301, $response->getStatusCode());
        $this->assertNull($response->getInfo('redirect_url'));

        $response = MockResponse::fromRequest('GET', 'https://example.com/', [], new MockResponse('', [
            'http_code' => 201,
            'response_headers' => ['Location' => 'https://example.org/'],
        ]));

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNull($response->getInfo('redirect_url'));

        $response = MockResponse::fromRequest('GET', 'https://example.com/', [], new MockResponse('', ['http_code' => 302]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertNull($response->getInfo('redirect_url'));
    }

    public function testErrorIsTakenIntoAccountInInitialization()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('ccc error');

        MockResponse::fromRequest('GET', 'https://symfony.com', [], new MockResponse('', [
            'error' => 'ccc error',
        ]))->getStatusCode();
    }

    public function testCancelingAMockResponseNotIssuedByMockHttpClient()
    {
        $mockResponse = new MockResponse();
        $mockResponse->cancel();

        $this->assertTrue($mockResponse->getInfo('canceled'));
    }

    public function testStreamSizeIsReadFromContentLength()
    {
        $client = new MockHttpClient([
            new MockResponse('body', ['response_headers' => ['Content-Length' => '4']]),
            new MockResponse('body'),
            new MockResponse('body', ['response_headers' => ['Content-Length' => '4', 'Content-Encoding' => 'gzip']]),
            new MockResponse('body', ['response_headers' => ['Content-Length' => '4', 'Transfer-Encoding' => 'chunked']]),
        ]);

        $this->assertSame(4, fstat($client->request('GET', 'http://example.com/')->toStream())['size']);
        $this->assertFalse(fstat($client->request('GET', 'http://example.com/')->toStream()));
        $this->assertFalse(fstat($client->request('GET', 'http://example.com/')->toStream()));
        $this->assertFalse(fstat($client->request('GET', 'http://example.com/')->toStream()));
    }

    public function testMustBeIssuedByMockHttpClient()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MockResponse instances must be issued by MockHttpClient before processing.');

        (new MockResponse())->getContent();
    }

    public function testFromFile()
    {
        $client = new MockHttpClient(MockResponse::fromFile(__DIR__.'/Fixtures/response.txt'));
        $response = $client->request('GET', 'https://symfony.com');

        $this->assertSame('foo bar ccc', $response->getContent());
    }
}
