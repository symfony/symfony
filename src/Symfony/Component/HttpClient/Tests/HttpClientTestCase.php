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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerAwareInterface;
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\ClientState;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\StreamWrapper;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\HttpClientTestCase as BaseHttpClientTestCase;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

/*
Tests for HTTP2 Push need a recent version of both PHP and curl. This docker command should run them:
docker run -it --rm -v $(pwd):/app -v /path/to/vulcain:/usr/local/bin/vulcain -w /app php:7.3-alpine ./phpunit src/Symfony/Component/HttpClient --filter Push
The vulcain binary can be found at https://github.com/symfony-tools/binary-utils/releases/download/v0.1/vulcain_0.1.3_Linux_x86_64.tar.gz - see https://github.com/dunglas/vulcain for source
*/

abstract class HttpClientTestCase extends BaseHttpClientTestCase
{
    use TestServerPortTrait;

    private static bool $vulcainStarted = false;

    public function testTimeoutOnInitialize()
    {
        $this->skipIfTestServerLacksSlowHeaders();

        parent::testTimeoutOnInitialize();
    }

    public function testTimeoutOnDestruct()
    {
        if (!method_exists(parent::class, 'testTimeoutOnDestruct')) {
            $this->markTestSkipped('BaseHttpClientTestCase doesn\'t have testTimeoutOnDestruct().');
        }

        $this->skipIfTestServerLacksSlowHeaders();

        parent::testTimeoutOnDestruct();
    }

    public function testDefaultHeadersOnClonedClients()
    {
        $url = 'http://localhost:'.self::port().'/';
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['headers' => ['X-Tag' => 'original']]);
        $clone = $client->withOptions(['headers' => ['x-tag' => 'updated']])->withOptions(['timeout' => 5]);

        $this->assertSame('updated', $clone->request('GET', $url)->toArray()['HTTP_X_TAG']);
        $this->assertArrayNotHasKey('HTTP_X_TAG', $clone->request('GET', $url, ['headers' => ['X-Tag' => null]])->toArray());
        $this->assertSame('original', $client->request('GET', $url, ['normalized_headers' => ['x-tag' => ['X-Tag: ignored']]])->toArray()['HTTP_X_TAG']);
    }

    public function testDefaultHeadersPassedByReference()
    {
        $url = 'http://localhost:'.self::port().'/';
        $headers = ['X-Tag' => 'original'];
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['headers' => &$headers]);
        $headers = ['X-Tag' => 'updated'];
        $clone = $client->withOptions(['timeout' => 5]);
        $headers = ['X-Tag' => 'latest'];

        $this->assertSame('updated', $clone->request('GET', $url)->toArray()['HTTP_X_TAG']);
        $this->assertSame('latest', $client->request('GET', $url)->toArray()['HTTP_X_TAG']);
    }

    public function testRemovingDefaultContentTypeOnClone()
    {
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['headers' => ['Content-Type' => 'text/plain', 'X-Tag' => 'original']]);
        $clone = $client->withOptions(['headers' => ['content-type' => null]])->withOptions(['timeout' => 5]);

        $response = $clone->request('POST', 'http://localhost:'.self::port().'/post', ['json' => ['abc' => 'def']]);

        $this->assertSame('application/json', $response->toArray()['content-type'] ?? null);
    }

    public function testQueryPairs()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/?a=a', [
            'query' => [['b' => 'b'], ['b' => 'c']],
        ]);

        $this->assertSame('/?a=a&b=b&b=c', $response->toArray()['REQUEST_URI']);
    }

    public function testTrailersAreExposedOnceTheResponseIsComplete()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/trailers');

        $this->assertSame('hello', $response->getContent());
        $this->assertSame(['grpc-status' => ['0'], 'x-repeat' => ['a', 'b']], $response->getInfo('trailers'));
        $this->assertArrayNotHasKey('grpc-status', $response->getHeaders());
    }

    public function testTrailersAreNullBeforeTheResponseCompletes()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/trailers');

        $this->assertNull($response->getInfo('trailers'));
        $response->getContent();
        $this->assertNotNull($response->getInfo('trailers'));
    }

    public function testTrailersAreEmptyWhenTheServerSentNone()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $chunked = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/no-trailers');
        $sized = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/content-length');

        $this->assertSame('hello', $chunked->getContent());
        $this->assertSame([], $chunked->getInfo('trailers'));
        $this->assertSame('hello', $sized->getContent());
        $this->assertSame([], $sized->getInfo('trailers'));
    }

    public function testTrailersAreEmptyWhenNoContentIsExpected()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $head = $client->request('HEAD', 'http://localhost:'.self::port().'/head');
        $notModified = $client->request('GET', 'http://localhost:'.self::port().'/304');

        $this->assertSame(200, $head->getStatusCode());
        $this->assertSame('', $head->getContent());
        $this->assertSame([], $head->getInfo('trailers'));
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame('', $notModified->getContent(false));
        $this->assertSame([], $notModified->getInfo('trailers'));
    }

    public function testTrailersOfAnErrorResponse()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/trailers-500');

        $this->assertSame('hello', $response->getContent(false));
        $this->assertSame(['grpc-status' => ['13']], $response->getInfo('trailers'));
    }

    public function testTrailersOfARedirectAreNotKept()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/redirect');

        $this->assertSame('hello', $response->getContent());
        $this->assertSame(['grpc-status' => ['0'], 'x-repeat' => ['a', 'b']], $response->getInfo('trailers'));
    }

    public function testTrailersOfAnIncompleteTransferAreNull()
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).'/broken');

        try {
            $response->getContent();
            $this->fail(TransportExceptionInterface::class.' expected');
        } catch (TransportExceptionInterface) {
        }

        $this->assertNull($response->getInfo('trailers'));
    }

    #[TestWith(['/unterminated-trailers'])]
    #[TestWith(['/truncated-trailers'])]
    #[TestWith(['/oversized-trailers'])]
    public function testTrailersOfAnIncompleteTrailerSectionAreNull(string $path)
    {
        TestSocketServer::start('trailers/server.php', self::port(8061));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8061).$path);

        try {
            $response->getContent();
            $this->fail(TransportExceptionInterface::class.' expected');
        } catch (TransportExceptionInterface) {
        }

        $this->assertNull($response->getInfo('trailers'));
    }

    public function testHttp2WithPriorKnowledge()
    {
        TestSocketServer::start('h2c/server.php', self::port(8062));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://127.0.0.1:'.self::port(8062).'/', [
            'http_version' => '2.0',
            'body' => 'hello',
        ]);

        $this->assertSame('hello', $response->getContent());
        $this->assertStringStartsWith('HTTP/2 200', $response->getInfo('response_headers')[0]);
    }

    #[RequiresPhpExtension('openssl')]
    public function testRedirectFromHttpsToHttpIsNotFollowed()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'https://127.0.0.1:'.self::port(8059).'/', [
            'body' => 'foo',
            'verify_peer' => false,
            'verify_host' => false,
        ]);

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('POST', $response->getInfo('http_method'));
        $this->assertSame('https://127.0.0.1:'.self::port(8059).'/', $response->getInfo('url'));
        $this->assertSame('http://127.0.0.1:'.self::port(8059).'/', $response->getInfo('redirect_url'));
        $this->assertSame(0, $response->getInfo('redirect_count'));
    }

    public function testTimeoutOnStreamCountsTowardTheTimeoutOfBlockingCalls()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $p = TestHttpServer::start(self::port(8067));
        $response = $client->request('GET', 'http://localhost:'.self::port(8067).'/timeout-long', ['timeout' => 0.5]);

        try {
            foreach ($client->stream($response) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
                $time = hrtime(true);

                try {
                    $response->getStatusCode();
                    $this->fail(TimeoutException::class.' expected');
                } catch (TimeoutException) {
                }

                $this->assertLessThan(0.4, (hrtime(true) - $time) / 1E9);
            }
        } finally {
            $p->stop();
        }
    }

    public function testTimeoutOnStreamCountsTowardTheTimeoutOfBlockingCallsAfterBreak()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $p = TestHttpServer::start(self::port(8067));
        $response = $client->request('GET', 'http://localhost:'.self::port(8067).'/timeout-long', ['timeout' => 0.5]);

        try {
            foreach ($client->stream($response) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
                break;
            }

            $time = hrtime(true);

            try {
                $response->getStatusCode();
                $this->fail(TimeoutException::class.' expected');
            } catch (TimeoutException) {
            }

            $this->assertLessThan(0.4, (hrtime(true) - $time) / 1E9);
        } finally {
            $p->stop();
        }
    }

    #[RequiresPhpExtension('openssl')]
    public function testRedirectToADifferentSchemeDropsCredentials()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8059).'/upgrade', [
            'auth_basic' => 'foo:bar',
            'headers' => ['Cookie' => 'a=b', 'X-Custom' => 'kept'],
            'verify_peer' => false,
            'verify_host' => false,
        ]);
        $headers = $response->toArray();

        $this->assertSame('https://127.0.0.1:'.self::port(8059).'/echo', $response->getInfo('url'));
        $this->assertSame('kept', $headers['x-custom']);
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('cookie', $headers);
    }

    public function testAcceptHeader()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port());
        $requestHeaders = $response->toArray();

        $this->assertSame('*/*', $requestHeaders['HTTP_ACCEPT']);

        $response = $client->request('GET', 'http://localhost:'.self::port(), [
            'headers' => [
                'Accept' => 'foo/bar',
            ],
        ]);
        $requestHeaders = $response->toArray();

        $this->assertSame('foo/bar', $requestHeaders['HTTP_ACCEPT']);

        $response = $client->request('GET', 'http://localhost:'.self::port(), [
            'headers' => [
                'Accept' => null,
            ],
        ]);
        $requestHeaders = $response->toArray();

        $this->assertArrayNotHasKey('HTTP_ACCEPT', $requestHeaders);
    }

    public function testToStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port());
        $stream = $response->toStream();

        $this->assertSame(substr("{\n    \"SERVER_PROTOCOL", 0, 10), fread($stream, 10));
        $this->assertSame('VER_PROTOCOL', fread($stream, 12));
        $this->assertFalse(feof($stream));
        $this->assertTrue(rewind($stream));

        $this->assertIsArray(json_decode(fread($stream, 1024), true));
        $this->assertSame('', fread($stream, 1));
        $this->assertTrue(feof($stream));
    }

    public function testStreamCopyToStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port());
        $h = fopen('php://temp', 'w+');
        stream_copy_to_stream($response->toStream(), $h);

        $this->assertTrue(rewind($h));
        $this->assertSame(substr("{\n    \"SERVER_PROTOCOL", 0, 10), fread($h, 10));
        $this->assertSame('VER_PROTOCOL', fread($h, 12));
        $this->assertFalse(feof($h));
    }

    public function testToStream404()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/404');
        $stream = $response->toStream(false);

        $this->assertSame(substr("{\n    \"SERVER_PROTOCOL", 0, 10), fread($stream, 10));
        $this->assertSame('VER_PROTOCOL', fread($stream, 12));
        $this->assertSame($response, stream_get_meta_data($stream)['wrapper_data']->getResponse());
        $this->assertSame(404, $response->getStatusCode());

        $response = $client->request('GET', 'http://localhost:'.self::port().'/404');
        $this->expectException(ClientException::class);
        $response->toStream();
    }

    #[Group('transient-on-windows')]
    public function testNonBlockingStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $stream = $response->toStream();
        usleep(10000);

        $this->assertTrue(stream_set_blocking($stream, false));
        $this->assertSame('<1>', fread($stream, 8192));
        $this->assertFalse(feof($stream));

        $this->assertTrue(stream_set_blocking($stream, true));
        $this->assertSame('<2>', fread($stream, 8192));
        $this->assertSame('', fread($stream, 8192));
        $this->assertTrue(feof($stream));
    }

    public function testStreamYieldsAllResponses()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $responses = [
            $client->request('GET', 'http://localhost:'.self::port().'/'),
            $client->request('GET', 'http://localhost:'.self::port().'/'),
        ];
        $completed = [];

        foreach ($client->stream($responses) as $response => $chunk) {
            if ($chunk->isLast()) {
                $completed[spl_object_id($response)] = true;
            }
        }

        $this->assertCount(2, $completed);
    }

    public function testBackpressureLimitsUnreadResponseData()
    {
        $this->assertBackpressureLimitsResponseData(__FUNCTION__, '/body');
    }

    public function testBackpressureLimitsUnreadChunkedResponseData()
    {
        $this->assertBackpressureLimitsResponseData(__FUNCTION__, '/chunked');
    }

    public function testBackpressureRemainsAfterReleasingAManualPause()
    {
        $this->assertBackpressureLimitsResponseData(__FUNCTION__, '/body', true);
    }

    public function testBackpressurePreservesAManualPause()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        if (!$client instanceof CurlHttpClient) {
            $this->markTestSkipped('This test requires cURL backpressure.');
        }

        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $response = $client->request('GET', 'http://localhost:'.self::port(8067).'/body', ['buffer' => false]);
            $this->assertSame(200, $response->getStatusCode());
            usleep(100000);

            $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
            $pause = $response->getInfo('pause_handler');
            $body = '';
            $timedOut = false;

            do {
                $received = false;
                foreach ($client->stream($response) as $chunk) {
                    if ('' !== $data = $chunk->getContent()) {
                        $body .= $data;
                        $received = true;
                        break;
                    }
                }

                $this->assertTrue($received);
                $this->assertPendingResponseDataIsBounded($client);
                usleep(1000);
            } while ($client instanceof CurlHttpClient && !$state->pausedHandles);

            if ($client instanceof CurlHttpClient) {
                $this->assertNotEmpty($state->pausedHandles);
            }

            $pause(30);

            try {
                foreach ($client->stream($response, 0.1) as $chunk) {
                    if ($chunk->isTimeout()) {
                        $timedOut = true;
                        break;
                    }

                    $body .= $chunk->getContent();
                    $this->assertPendingResponseDataIsBounded($client);
                }
            } finally {
                $pause(0);
            }

            $this->assertTrue($timedOut);
            $this->assertSame($this->getBackpressureBodyHash(), hash('sha256', $body.stream_get_contents($response->toStream(false))));
        } finally {
            $server->stop();
        }
    }

    public function testBackpressureCanBeCanceled()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $response = $client->request('GET', 'http://localhost:'.self::port(8067).'/body', ['buffer' => false]);
            $this->assertSame(200, $response->getStatusCode());
            usleep(100000);

            $stream = $response->toStream(false);
            $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);

            do {
                $this->assertNotEmpty(fread($stream, 8192));
                $this->assertPendingResponseDataIsBounded($client);
                usleep(1000);
            } while ($client instanceof CurlHttpClient && !$state->pausedHandles && !feof($stream));

            if ($client instanceof CurlHttpClient) {
                $this->assertNotEmpty($state->pausedHandles);
            }

            $response->cancel();
            fclose($stream);

            $this->assertTrue($response->getInfo('canceled'));
            $this->assertSame([], $state->handlesActivity);
            $this->assertSame([], $state->openHandles);
            $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port().'/')->getStatusCode());
        } finally {
            $server->stop();
        }
    }

    public function testBackpressureAllowsOutOfOrderResponseConsumption()
    {
        $clientClass = $this->getHttpClient(__FUNCTION__)::class;
        $client = AmpHttpClient::class === $clientClass ? new $clientClass([], null, 1) : new $clientClass([], 1);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $first = $client->request('GET', 'http://localhost:'.self::port(8067).'/body', ['buffer' => false, 'timeout' => 30]);
            $this->assertSame(200, $first->getStatusCode());

            $second = $client->request('GET', 'http://localhost:'.self::port(8067).'/', ['timeout' => 30]);

            $this->assertSame('Success', $second->getContent());
            $this->assertSame($this->getBackpressureBodyHash(), hash('sha256', stream_get_contents($first->toStream(false))));
        } finally {
            $server->stop();
        }
    }

    public function testSeekAsyncStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $stream = $response->toStream(false);

        $this->assertSame(0, fseek($stream, 0, \SEEK_CUR));
        $this->assertSame('<1>', fread($stream, 8192));
        $this->assertFalse(feof($stream));
        $this->assertSame('<2>', stream_get_contents($stream));
    }

    public function testResponseStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/103');

        $stream = $response->toStream();

        $this->assertSame('Here the body', stream_get_contents($stream));
        rewind($stream);
        $this->assertSame('Here the body', stream_get_contents($stream));
    }

    public function testStreamWrapperStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/103');

        $stream = StreamWrapper::createResource($response);

        $this->assertSame('Here the body', stream_get_contents($stream));
        rewind($stream);
        $this->assertSame('Here the body', stream_get_contents($stream));
    }

    public function testStreamWrapperWithClientStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/103');

        $stream = StreamWrapper::createResource($response, $client);

        $this->assertSame('Here the body', stream_get_contents($stream));
        rewind($stream);
        $this->assertSame('Here the body', stream_get_contents($stream));
    }

    public function testHttp2PushVulcain()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        self::startVulcain($client);
        $logger = new TestLogger();
        $client->setLogger($logger);
        $origin = 'https://127.0.0.1:'.self::port(3000);

        $responseAsArray = $client->request('GET', $origin.'/json', [
            'headers' => [
                'Preload' => '/documents/*/id',
            ],
        ])->toArray();

        foreach ($responseAsArray['documents'] as $document) {
            $client->request('GET', $origin.$document['id'])->toArray();
        }

        $client->reset();

        $expected = <<<EOTXT
            Request: "GET {$origin}/json"
            Queueing pushed response: "{$origin}/json/1"
            Queueing pushed response: "{$origin}/json/2"
            Queueing pushed response: "{$origin}/json/3"
            Response: "200 {$origin}/json" %f seconds
            Accepting pushed response: "GET {$origin}/json/1"
            Response: "200 {$origin}/json/1" %f seconds
            Accepting pushed response: "GET {$origin}/json/2"
            Response: "200 {$origin}/json/2" %f seconds
            Accepting pushed response: "GET {$origin}/json/3"
            Response: "200 {$origin}/json/3" %f seconds
            EOTXT;
        $this->assertStringMatchesFormat($expected, implode("\n", $logger->logs));
    }

    public function testHttp2PushVulcainWithOtherTlsOptions()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        self::startVulcain($client);
        $logger = new TestLogger();
        $client->setLogger($logger);

        $client->request('GET', 'https://127.0.0.1:3000/json', [
            'headers' => [
                'Preload' => '/documents/*/id',
            ],
        ])->toArray();

        $requests = [
            '/json/1' => ['verify_peer' => true],
            '/json/2' => ['cafile' => __DIR__.'/Fixtures/tls/server.crt'],
            '/json/3' => ['ciphers' => 'DEFAULT'],
        ];

        foreach ($requests as $path => $options) {
            try {
                $client->request('GET', 'https://127.0.0.1:3000'.$path, $options)->getStatusCode();
            } catch (TransportException $e) {
            }
        }

        $client->reset();

        foreach ($requests as $path => $options) {
            $this->assertNotContains('Accepting pushed response: "GET https://127.0.0.1:3000'.$path.'"', $logger->logs);
            $this->assertContains('Request: "GET https://127.0.0.1:3000'.$path.'"', $logger->logs);
        }
    }

    public function testPause()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/');

        $time = hrtime(true);
        $response->getInfo('pause_handler')(0.5);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(0.5, (hrtime(true) - $time) / 1E9);

        $response = $client->request('GET', 'http://localhost:'.self::port().'/');

        $time = hrtime(true);
        // The pause outlasts the stream timeout by far, so that a slow machine still sees the timeout first
        $response->getInfo('pause_handler')(30);

        foreach ($client->stream($response, 0.5) as $chunk) {
            $this->assertTrue($chunk->isTimeout());
            $response->cancel();
        }
        $response = null;
        $this->assertLessThan(30, (hrtime(true) - $time) / 1E9);
        $this->assertGreaterThanOrEqual(0.5, (hrtime(true) - $time) / 1E9);
    }

    public function testPauseReplace()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/');

        $time = hrtime(true);
        $response->getInfo('pause_handler')(30);
        $response->getInfo('pause_handler')(0.5);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(0.5, (hrtime(true) - $time) / 1E9);
        $this->assertLessThan(30, (hrtime(true) - $time) / 1E9);
    }

    public function testPauseDuringBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');

        $time = microtime(true);
        $this->assertSame(200, $response->getStatusCode());
        $response->getInfo('pause_handler')(1);
        $response->getContent();
        $this->assertGreaterThanOrEqual(1, microtime(true) - $time);
    }

    public function testPauseBeforeTheRequestIsSent()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $durations = [];
        for ($i = 0; $i < 5; ++$i) {
            $time = hrtime(true);
            $response = $client->request('GET', 'http://localhost:'.self::port().'/');
            $response->getInfo('pause_handler')(0.1);
            $this->assertSame(200, $response->getStatusCode());
            $durations[] = (hrtime(true) - $time) / 1E9;
        }

        $this->assertLessThan(0.9, min($durations));
    }

    public function testNotATimeout()
    {
        $this->retryWhenTheServerStalls(parent::testNotATimeout(...));
    }

    public function testPauseLongerThanTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->retryWhenTheServerStalls(function () use ($client) {
            $response = $client->request('GET', 'http://localhost:'.self::port().'/', ['timeout' => 0.5]);

            $time = hrtime(true);
            $response->getInfo('pause_handler')(1);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertGreaterThanOrEqual(0.9, (hrtime(true) - $time) / 1E9);
        });
    }

    /**
     * On a busy machine, the test server can take longer to answer than the timeout of the request.
     * A client that measures the timeout wrongly fails at each attempt.
     */
    private function retryWhenTheServerStalls(\Closure $test): void
    {
        for ($attempt = 1; true; ++$attempt) {
            try {
                $test();

                return;
            } catch (TransportException $e) {
                if (3 === $attempt) {
                    throw $e;
                }
            }
        }
    }

    public function testPauseDuringBodyLongerThanTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body', ['timeout' => 0.3]);

        $this->assertSame(200, $response->getStatusCode());
        $response->getInfo('pause_handler')(0.8);
        $this->assertSame('<1><2>', $response->getContent());
    }

    public function testPauseCountsTowardMaxDuration()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/', ['max_duration' => 1]);

        $time = hrtime(true);
        // The pause outlasts max_duration by far, so that a slow machine still sees max_duration first
        $response->getInfo('pause_handler')(30);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $duration = (hrtime(true) - $time) / 1E9;
            $this->assertSame('Max duration was reached for "http://localhost:'.self::port().'/".', $e->getMessage());
        }

        $this->assertGreaterThanOrEqual(0.9, $duration);
        $this->assertLessThan(30, $duration);
    }

    public function testTransferAfterPauseCountsTowardMaxDuration()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-long', ['max_duration' => 1.5]);

        // The headers come after 1s, which is less than max_duration but far more than the 0.1s left after the pause
        $response->getInfo('pause_handler')(1.4);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(TimeoutException::class, $e);
        }

        // The test server handles requests one by one, so wait until the 1s sleep is over before the next test
        $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port().'/')->getStatusCode());
    }

    #[Group('transient-on-windows')]
    public function testPauseDoesNotDelayTheTimeoutOfOtherResponses()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $paused = $client->request('GET', 'http://localhost:'.self::port().'/', ['timeout' => 0.2]);
        $paused->getInfo('pause_handler')(1.2);
        $idle = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body', ['timeout' => 0.2]);

        $time = hrtime(true);
        $timeouts = [];

        foreach ($client->stream([$paused, $idle]) as $response => $chunk) {
            if ($chunk->isTimeout()) {
                $timeouts[] = [$response, (hrtime(true) - $time) / 1E9];
            }
        }

        $this->assertCount(1, $timeouts);
        $this->assertSame($idle, $timeouts[0][0]);
        $this->assertLessThan(1, $timeouts[0][1]);
        $this->assertSame(200, $paused->getStatusCode());
        $this->assertGreaterThanOrEqual(1.1, (hrtime(true) - $time) / 1E9);
    }

    public function testHttp2PushVulcainWithUnusedResponse()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        self::startVulcain($client);
        $logger = new TestLogger();
        $client->setLogger($logger);
        $origin = 'https://127.0.0.1:'.self::port(3000);

        $responseAsArray = $client->request('GET', $origin.'/json', [
            'headers' => [
                'Preload' => '/documents/*/id',
            ],
        ])->toArray();

        $i = 0;
        foreach ($responseAsArray['documents'] as $document) {
            $client->request('GET', $origin.$document['id'])->toArray();
            if (++$i >= 2) {
                break;
            }
        }

        $client->reset();

        $expected = <<<EOTXT
            Request: "GET {$origin}/json"
            Queueing pushed response: "{$origin}/json/1"
            Queueing pushed response: "{$origin}/json/2"
            Queueing pushed response: "{$origin}/json/3"
            Response: "200 {$origin}/json" %f seconds
            Accepting pushed response: "GET {$origin}/json/1"
            Response: "200 {$origin}/json/1" %f seconds
            Accepting pushed response: "GET {$origin}/json/2"
            Response: "200 {$origin}/json/2" %f seconds
            Unused pushed response: "{$origin}/json/3"
            EOTXT;
        $this->assertStringMatchesFormat($expected, implode("\n", $logger->logs));
    }

    public function testGetContentThrowsWhenCanceledBeforeTheHeaders()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $response->cancel();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Response has been canceled.');

        $response->getContent();
    }

    public function testGetContentThrowsWhenCanceledDuringTheBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $cancel = false;
        $response = $client->request('GET', 'http://localhost:'.self::port().'/max-duration', ['max_duration' => 10, 'on_progress' => static function (int $dlNow) use (&$response, &$cancel) {
            if ($cancel && $dlNow) {
                $cancel = false;
                $response->cancel();
            }
        }]);

        $this->assertSame(200, $response->getStatusCode());
        $cancel = true;

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Response has been canceled.');

        $response->getContent();
    }

    public function testCancelingAResponseWhileStreamingKeepsStreamingTheOthers()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $kept = $client->request('GET', 'http://localhost:'.self::port().'/chunked');
        $canceled = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');

        foreach ($client->stream([$kept, $canceled]) as $response => $chunk) {
            if ($chunk->isFirst() && $response === $canceled) {
                $response->cancel();
            }
        }

        $this->assertSame('Symfony is awesome!', $kept->getContent());
        $this->assertTrue($canceled->getInfo('canceled'));
    }

    public function testDnsFailure()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://bad.host.test/');

        $this->expectException(TransportException::class);
        $response->getStatusCode();
    }

    private static function startVulcain(HttpClientInterface $client)
    {
        if (self::$vulcainStarted) {
            return;
        }

        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('Testing with the "vulcain" is not supported on Windows.');
        }

        $process = new Process(['vulcain'], null, [
            'DEBUG' => 1,
            'UPSTREAM' => 'http://127.0.0.1:'.self::port(),
            'ADDR' => ':'.self::port(3000),
            'KEY_FILE' => __DIR__.'/Fixtures/tls/server.key',
            'CERT_FILE' => __DIR__.'/Fixtures/tls/server.crt',
        ]);

        try {
            $process->start();
        } catch (ProcessFailedException $e) {
            self::markTestSkipped('vulcain failed: '.$e->getMessage());
        }

        register_shutdown_function($process->stop(...));
        sleep('\\' === \DIRECTORY_SEPARATOR ? 10 : 1);

        if (!$process->isRunning()) {
            if ('\\' !== \DIRECTORY_SEPARATOR && 127 === $process->getExitCode()) {
                self::markTestSkipped('vulcain binary is missing');
            }

            if ('\\' !== \DIRECTORY_SEPARATOR && 126 === $process->getExitCode()) {
                self::markTestSkipped('vulcain binary is not executable');
            }

            self::markTestSkipped((new ProcessFailedException($process))->getMessage());
        }

        self::$vulcainStarted = true;
    }

    public function testHandleIsRemovedOnException()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        try {
            $client->request('GET', 'http://localhost:'.self::port().'/304');
            $this->fail(RedirectionExceptionInterface::class.' expected');
        } catch (RedirectionExceptionInterface $e) {
            // The response content-type mustn't be json as that calls getContent
            // @see src/Symfony/Component/HttpClient/Exception/HttpExceptionTrait.php:58
            $this->assertStringNotContainsString('json', $e->getResponse()->getHeaders(false)['content-type'][0] ?? '');
            unset($e);

            $r = new \ReflectionProperty($client, 'multi');
            /** @var ClientState $clientState */
            $clientState = $r->getValue($client);

            $this->assertCount(0, $clientState->handlesActivity);
            $this->assertCount(0, $clientState->openHandles);
        }
    }

    public function testDebugInfoOnDestruct()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $traceInfo = [];
        $client->request('GET', 'http://localhost:'.self::port(), ['on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$traceInfo) {
            $traceInfo = $info;
        }]);

        $this->assertNotEmpty($traceInfo['debug']);
    }

    public function testFixContentLength()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', [
            'body' => 'abc=def',
            'headers' => ['Content-Length: 4'],
        ]);

        $body = $response->toArray();

        $this->assertSame(['abc' => 'def', 'REQUEST_METHOD' => 'POST'], $body);
    }

    public function testDropContentRelatedHeadersWhenFollowingRequestIsUsingGet()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/302', [
            'body' => 'foo',
            'headers' => ['Content-Length: 3'],
        ]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testNegativeTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port(), [
            'timeout' => -1,
        ])->getStatusCode());
    }

    public function testRedirectAfterPost()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/302/relative', [
            'body' => '',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsStringIgnoringCase("\r\nContent-Length: 0", $response->getInfo('debug'));
    }

    public function testEmptyPut()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('PUT', 'http://localhost:'.self::port().'/post', [
            'headers' => ['Content-Length' => '0'],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsStringIgnoringCase("\r\nContent-Length: ", $response->getInfo('debug'));
    }

    public function testNullBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $client->request('POST', 'http://localhost:'.self::port().'/post', [
            'body' => null,
        ]);

        $this->expectNotToPerformAssertions();
    }

    public function testPipeBody()
    {
        $process = proc_open([\PHP_BINARY, '-r', 'echo "foo=0123456789";'], [1 => ['pipe', 'w']], $pipes);
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $pipes[1]]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
        proc_close($process);
    }

    public function testMisspelledScheme()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid URL: host is missing in "http:/localhost:'.self::port().'/".');

        $httpClient->request('GET', 'http:/localhost:'.self::port().'/');
    }

    public function testNoPrivateNetwork()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "localhost" is blocked');

        $client->request('GET', 'http://localhost:8888');
    }

    public function testNoPrivateNetworkWithResolve()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "symfony.com" is blocked');

        $client->request('GET', 'http://symfony.com', ['resolve' => ['symfony.com' => '127.0.0.1']]);
    }

    #[Group('dns-sensitive')]
    public function testNoPrivateNetworkWithResolveAndRedirect()
    {
        DnsMock::withMockedHosts([
            'localhost' => [
                [
                    'host' => 'localhost',
                    'class' => 'IN',
                    'ttl' => 15,
                    'type' => 'A',
                    'ip' => '127.0.0.1',
                ],
            ],
            'symfony.com' => [
                [
                    'host' => 'symfony.com',
                    'class' => 'IN',
                    'ttl' => 15,
                    'type' => 'A',
                    'ip' => '10.0.0.1',
                ],
            ],
        ]);

        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '10.0.0.1/32');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "symfony.com" is blocked');

        $client->request('GET', 'http://localhost:'.self::port().'/302?location=https://symfony.com/');
    }

    public function testNoPrivateNetwork304()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');
        $response = $client->request('GET', 'http://localhost:'.self::port().'/304', [
            'headers' => ['If-Match' => '"abc"'],
            'buffer' => false,
        ]);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testNoPrivateNetwork302()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');
        $response = $client->request('GET', 'http://localhost:'.self::port().'/302/relative');

        $body = $response->toArray();

        $this->assertSame('/', $body['REQUEST_URI']);
        $this->assertNull($response->getInfo('redirect_url'));

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302/relative', [
            'max_redirects' => 0,
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('redirect_url'));
    }

    public function testNoPrivateNetworkWithUserinfoAndRedirect()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');
        $response = $client->request('GET', 'http://foo:bar@localhost:'.self::port().'/302/relative');

        $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER']);
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
    }

    public function testUserinfoFollowsRedirectsToTheSameOriginOnly()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        foreach ([$client, new NoPrivateNetworkHttpClient($client, '104.26.14.6/32')] as $client) {
            // "/301" redirects to another origin when it gets the credentials, and "/302" redirects back when it doesn't
            $response = $client->request('GET', 'http://foo:bar@localhost:'.self::port().'/301');

            $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER'] ?? null);
            $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
            $this->assertSame(2, $response->getInfo('redirect_count'));
        }
    }

    public function testUserinfoIsNotReported()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $logger = new TestLogger();

        if ($client instanceof LoggerAwareInterface) {
            $client->setLogger($logger);
        }

        $progressInfo = [];
        $response = $client->request('GET', 'http://foo:bar@localhost:'.self::port().'/302/relative', [
            'on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$progressInfo) {
                $progressInfo[] = [$info['url'] ?? null, $info['original_url'] ?? null, $info['redirect_url'] ?? null];
            },
        ]);

        $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER']);
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
        $this->assertSame('http://localhost:'.self::port().'/302/relative', $response->getInfo('original_url'));

        $response = $client->request('GET', 'http://foo:bar@localhost:'.self::port().'/302/relative', ['max_redirects' => 0]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('redirect_url'));

        try {
            $client->request('GET', 'http://foo:bar@localhost:'.self::port().'/404')->getContent();
            $this->fail(ClientException::class.' expected');
        } catch (ClientException $e) {
            $this->assertSame('HTTP/1.1 404 Not Found returned for "http://localhost:'.self::port().'/404".', $e->getMessage());
        }

        $this->assertStringNotContainsString('foo:bar', json_encode([$progressInfo, $logger->logs]));
    }

    public function testSensitiveQueryParametersAreNotReported()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $logger = new TestLogger();

        if ($client instanceof LoggerAwareInterface) {
            $client->setLogger($logger);
        }

        $response = $client->request('GET', 'http://localhost:'.self::port().'/404?token=secret');

        try {
            $response->getContent();
            $this->fail(ClientException::class.' expected');
        } catch (ClientException $e) {
            $this->assertSame('HTTP/1.1 404 Not Found returned for "http://localhost:'.self::port().'/404?token=REDACTED".', $e->getMessage());
        }

        $this->assertSame('http://localhost:'.self::port().'/404?token=secret', $response->getInfo('url'));
        $this->assertStringNotContainsString('secret', json_encode($logger->logs));
    }

    public function testNoPrivateNetworkStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port());
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');

        $response = $client->request('GET', 'http://localhost:'.self::port());
        $chunks = $client->stream($response);
        $result = [];

        foreach ($chunks as $r => $chunk) {
            if ($chunk->isTimeout()) {
                $result[] = 't';
            } elseif ($chunk->isLast()) {
                $result[] = 'l';
            } elseif ($chunk->isFirst()) {
                $result[] = 'f';
            }
        }

        $this->assertSame($response, $r);
        $this->assertSame(['f', 'l'], $result);

        $chunk = null;
        $i = 0;

        foreach ($client->stream($response) as $chunk) {
            ++$i;
        }

        $this->assertSame(1, $i);
        $this->assertTrue($chunk->isLast());
    }

    public function testProxyDoesNotReceiveTheFragment()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port().'/#fragment', [
            'proxy' => 'http://localhost:'.self::port(),
        ]);
        $this->assertSame('http://localhost:'.self::port().'/', $response->toArray()['REQUEST_URI']);

        // libcurl < 7.62 removes the fragment from CURLINFO_EFFECTIVE_URL
        $fragment = $client instanceof CurlHttpClient && 0x073E00 > curl_version()['version_number'] ? '' : '#fragment';
        $this->assertSame('http://localhost:'.self::port().'/'.$fragment, $response->getInfo('url'));

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://localhost:'.self::port().'/%23fragment', [
            'proxy' => 'http://localhost:'.self::port(),
        ]);
        $this->assertSame('http://localhost:'.self::port().'/', $response->toArray()['REQUEST_URI']);
    }

    public function testNoPrivateNetworkLetsTheClientDropCredentialsOnRedirects()
    {
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['base_uri' => 'http://127.0.0.1:'.self::port().'/', 'headers' => ['Cookie' => 'a=b']]);
        $client = new ScopingHttpClient($client, ['http://localhost:'.self::port().'/' => []]);
        $client = (new NoPrivateNetworkHttpClient($client, '10.0.0.0/8'))->withOptions(['base_uri' => 'http://127.0.0.1:'.self::port().'/', 'auth_bearer' => 'SECRET']);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/301/proxy');
        $body = $response->toArray();

        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
        $this->assertSame(1, $response->getInfo('redirect_count'));
        $this->assertArrayNotHasKey('HTTP_AUTHORIZATION', $body);
        $this->assertArrayNotHasKey('HTTP_COOKIE', $body);
    }

    public function testNoPrivateNetworkSendsStreamBodiesAgainOnRedirects()
    {
        $body = fopen('php://temp', 'r+');
        fwrite($body, 'skipped foo=0123456789');
        fseek($body, 8);

        $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '10.0.0.0/8');
        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => $body]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    public function testNoPrivateNetworkBlocksRedirectsBeforeConnecting()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, ['10.0.0.0/8', '127.0.0.2/32']);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "127.0.0.2" is blocked for "http://127.0.0.2:'.self::port().'/".');

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/302?location=http://127.0.0.2:'.self::port().'/')->getStatusCode();
    }

    public function testNoPrivateNetworkChecksHostNamesBehindAProxy()
    {
        $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '127.0.0.1/32');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "localhost" is blocked for "http://localhost:'.self::port().'/".');

        $client->request('GET', 'http://localhost:'.self::port().'/', ['proxy' => 'http://127.0.0.2:'.self::port()])->getStatusCode();
    }

    public function testPreConnect()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $calls = [];

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://127.0.0.1:'.self::port().'/', [
            'resolve' => ['localhost' => '127.0.0.1'],
            'extra' => ['pre_connect' => static function (string $ip, string $host, int $port, string $url) use (&$calls) {
                $calls[] = [$ip, $host, $port, $url];
            }],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            ['127.0.0.1', 'localhost', self::port(), 'http://localhost:'.self::port().'/302?location=http://127.0.0.1:'.self::port().'/'],
            ['127.0.0.1', '127.0.0.1', self::port(), 'http://127.0.0.1:'.self::port().'/'],
        ], $calls);
    }

    public function testPreConnectPreventsTheConnection()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Blocked 127.0.0.1:'.self::port(8067).'.');

        $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://127.0.0.1:'.self::port(8067).'/', [
            'resolve' => ['localhost' => '127.0.0.1'],
            'extra' => ['pre_connect' => static function (string $ip, string $host, int $port) {
                if (self::port(8067) === $port) {
                    throw new TransportException(\sprintf('Blocked %s:%d.', $ip, $port));
                }
            }],
        ])->getStatusCode();
    }

    public function testPreConnectWithProxy()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $calls = [];

        try {
            $client->request('GET', 'http://example.com/', [
                'proxy' => 'http://127.0.0.1:'.self::port(),
                'resolve' => ['example.com' => '104.26.14.6'],
                'extra' => ['pre_connect' => static function (string $ip, string $host, int $port, string $url) use (&$calls) {
                    $calls[] = [$ip, $host, $port, $url];

                    if ('127.0.0.1' === $ip) {
                        throw new TransportException('Blocked.');
                    }
                }],
            ])->getStatusCode();

            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertSame('Blocked.', $e->getMessage());
        }

        $this->assertSame([
            ['104.26.14.6', 'example.com', 80, 'http://example.com/'],
            ['127.0.0.1', '127.0.0.1', self::port(), 'http://example.com/'],
        ], $calls);
    }

    public function testPreConnectMaxRedirects()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port().'/301/proxy', [
            'max_redirects' => 0,
            'extra' => ['pre_connect_max_redirects' => 1],
        ]);

        $this->assertSame(301, $response->getStatusCode());

        $response = $client->request('GET', 'http://localhost:'.self::port().'/301/proxy', [
            'max_redirects' => 0,
            'extra' => [
                'pre_connect' => static function () {},
                'pre_connect_max_redirects' => 1,
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getInfo('redirect_count'));
    }

    public function testPreConnectIsNotCalledForRedirectsThatAreNotFollowed()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $calls = [];

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://foo.example:'.self::port().'/', [
            'max_redirects' => 0,
            'resolve' => ['localhost' => '127.0.0.1'],
            'extra' => ['pre_connect' => static function (string $ip, string $host) use (&$calls) {
                $calls[] = [$ip, $host];
            }],
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://foo.example:'.self::port().'/', $response->getInfo('redirect_url'));
        $this->assertSame([['127.0.0.1', 'localhost']], $calls);
    }

    public function testRedirectToTheFirstLocation()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302/two-locations', ['max_redirects' => 0]);

        if (!isset($response->getHeaders(false)['location'])) {
            $this->markTestSkipped('The test server of symfony/http-client-contracts has no "/302/two-locations" route.');
        }

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('redirect_url'));

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302/two-locations');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
    }

    public function testNoRedirectWithInvalidLocation()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=localhost:'.self::port(8067));

        $this->assertSame(302, $response->getStatusCode());

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http:localhost');

        $this->assertSame(302, $response->getStatusCode());
    }

    #[DataProvider('getRedirectWithAuthTests')]
    public function testRedirectWithAuth(string $url, bool $redirectWithAuth)
    {
        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('GET', $url, [
                'headers' => [
                    'cookie' => 'foo=bar',
                ],
            ]);
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        if ($redirectWithAuth) {
            $this->assertArrayHasKey('HTTP_COOKIE', $body);
        } else {
            $this->assertArrayNotHasKey('HTTP_COOKIE', $body);
        }
    }

    public static function getRedirectWithAuthTests()
    {
        return [
            'same host and port' => ['url' => 'http://localhost:'.self::port().'/302', 'redirectWithAuth' => true],
            'other port' => ['url' => 'http://localhost:'.self::port(8067).'/302', 'redirectWithAuth' => false],
            'other host' => ['url' => 'http://127.0.0.1:'.self::port().'/302', 'redirectWithAuth' => false],
        ];
    }

    #[DataProvider('getRedirectWithHostHeaderTests')]
    public function testRedirectWithHostHeader(string $url, bool $redirectWithAuth, string $expectedHost)
    {
        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('GET', $url, [
                'query' => [
                    'status' => 302,
                    'headers' => ['Location: http://localhost:'.self::port().'/'],
                ],
                'headers' => [
                    'Host' => 'foo.example.com',
                    'Authorization' => 'Basic Zm9vOmJhcg==',
                ],
            ]);
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
        $this->assertSame($expectedHost, $body['HTTP_HOST']);

        if ($redirectWithAuth) {
            $this->assertSame('Basic Zm9vOmJhcg==', $body['HTTP_AUTHORIZATION']);
        } else {
            $this->assertArrayNotHasKey('HTTP_AUTHORIZATION', $body);
        }
    }

    public static function getRedirectWithHostHeaderTests()
    {
        return [
            'same host and port' => ['url' => 'http://localhost:'.self::port().'/custom', 'redirectWithAuth' => true, 'expectedHost' => 'localhost:'.self::port()],
            'other port' => ['url' => 'http://localhost:'.self::port(8067).'/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:'.self::port()],
            'other host' => ['url' => 'http://127.0.0.1:'.self::port().'/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:'.self::port()],
        ];
    }

    public function testWithOptionsKeepsTheQueryOfPreviousCalls()
    {
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['base_uri' => 'http://localhost:'.self::port().'/', 'query' => ['a' => 'a', 'b' => 'b']]);
        $client = $client->withOptions(['query' => ['b' => 'c']])->withOptions(['timeout' => 30]);

        $this->assertSame('/?b=c&a=a', $client->request('GET', '/')->toArray()['REQUEST_URI']);
    }

    public function testWithOptionsKeepsTheQueryPairsOfPreviousCalls()
    {
        $client = $this->getHttpClient(__FUNCTION__)->withOptions(['base_uri' => 'http://localhost:'.self::port().'/', 'query' => [['a' => 'a'], ['a' => 'b'], ['c' => 'c']]]);
        $client = $client->withOptions(['query' => ['c' => 'd']])->withOptions(['timeout' => 5]);

        $this->assertSame('/?a=a&a=b&c=d', $client->request('GET', '/')->toArray()['REQUEST_URI']);
    }

    public function testDefaultContentType()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = $client->withOptions(['headers' => ['Content-Type: application/json']]);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', [
            'body' => ['abc' => 'def'],
        ]);

        $this->assertSame(['abc' => 'def', 'REQUEST_METHOD' => 'POST'], $response->toArray());

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', [
            'body' => '{"abc": "def"}',
        ]);

        $this->assertSame(['abc' => 'def', 'content-type' => 'application/json', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    public function testDoesNotThrowOnDestructIfExceptionCaughtEarlierWithGetStatusCode()
    {
        $client = new RetryableHttpClient($this->getHttpClient(__FUNCTION__));
        $client = $client->withOptions([
            'max_duration' => 0.1,
            'timeout' => 0.1,
        ]);

        $response = $client->request('GET', 'https://127.0.0.1:8000/api/cheeses');

        try {
            $response->getStatusCode();
            $this->fail('TransportException expected');
        } catch (TransportException) {
        }

        try {
            unset($response);
        } catch (TransportException $e) {
            $this->fail('Caught '.$e::class.'('.$e->getMessage().') but destruct should not throw');
        }
        $this->expectNotToPerformAssertions();
    }

    public function testDoesNotThrowOnDestructIfExceptionCaughtEarlierEvenWithoutGetStatusCode()
    {
        $client = new RetryableHttpClient($this->getHttpClient(__FUNCTION__));
        $client = $client->withOptions([
            'max_duration' => 0.1,
            'timeout' => 0.1,
        ]);

        $response = $client->request('GET', 'https://127.0.0.1:8000/api/cheeses');

        try {
            foreach ($client->stream($response) as $chunk) {
            }
            $this->fail('TransportException expected');
        } catch (TransportException) {
        }

        try {
            unset($response);
        } catch (TransportException $e) {
            $this->fail('Caught '.$e::class.'('.$e->getMessage().') but destruct should not throw');
        }
        $this->expectNotToPerformAssertions();
    }

    public function testDestructingATracedResponseKeepsTheResolveOptionOfPendingRequests()
    {
        $client = new TraceableHttpClient($this->getHttpClient(__FUNCTION__));

        $response = $client->request('GET', 'http://localhost:'.self::port().'/');
        $response->getContent();

        $pending = $client->request('GET', 'http://symfony.invalid:'.self::port().'/', ['resolve' => ['symfony.invalid' => '127.0.0.1']]);
        unset($response);

        $this->assertSame(200, $pending->getStatusCode());
    }

    public function testHeadRequestWithClosureBody()
    {
        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('HEAD', 'http://localhost:'.self::port().'/head', [
                'body' => static fn () => '',
            ]);
            $headers = $response->getHeaders();
        } finally {
            $p->stop();
        }

        $this->assertArrayHasKey('x-request-vars', $headers);

        $vars = json_decode($headers['x-request-vars'][0], true);
        $this->assertIsArray($vars);
        $this->assertSame('HEAD', $vars['REQUEST_METHOD']);
    }

    #[TestWith([301])]
    #[TestWith([302])]
    #[TestWith([303])]
    public function testPostToGetRedirect(int $status)
    {
        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('POST', 'http://localhost:'.self::port().'/custom?status='.$status.'&headers[]=Location%3A%20%2F');
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        $this->assertSame('GET', $body['REQUEST_METHOD']);
        $this->assertSame('/', $body['REQUEST_URI']);
    }

    #[TestWith(['PUT', 301])]
    #[TestWith(['PUT', 302])]
    #[TestWith(['PUT', 307])]
    #[TestWith(['PUT', 308])]
    #[TestWith(['PATCH', 301])]
    #[TestWith(['PATCH', 302])]
    #[TestWith(['DELETE', 301])]
    #[TestWith(['DELETE', 302])]
    public function testBodyIsKeptWhenRedirectingNonPostRequests(string $method, int $status)
    {
        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request($method, 'http://localhost:'.self::port().'/custom?status='.$status.'&headers[]=Location%3A%20%2Fpost', [
                'json' => ['abc' => 'def'],
            ]);
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        $this->assertSame($method, $body['REQUEST_METHOD']);
        $this->assertSame('def', $body['abc'] ?? null);
        $this->assertSame('application/json', $body['content-type']);
    }

    public function testResponseCanBeProcessedAfterClientReset()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/timeout-body');
        $stream = $client->stream($response);

        $response->getStatusCode();
        $client->reset();
        $stream->current();

        $this->addToAssertionCount(1);
    }

    public function testUnixSocket()
    {
        if (!file_exists('/var/run/docker.sock')) {
            $this->markTestSkipped('Docker socket not found.');
        }

        $client = $this->getHttpClient(__FUNCTION__)
            ->withOptions([
                'base_uri' => 'http://docker',
                'bindto' => '/run/docker.sock',
            ]);

        $response = $client->request('GET', '/info');

        $this->assertSame(200, $response->getStatusCode());

        $info = $response->getInfo();
        $this->assertSame('/run/docker.sock', $info['primary_ip']);
    }

    private function assertBackpressureLimitsResponseData(string $testCase, string $path, bool $releasePause = false): void
    {
        $client = $this->getHttpClient($testCase);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $response = $client->request('GET', 'http://localhost:'.self::port(8067).$path, ['buffer' => false]);
            $this->assertSame(200, $response->getStatusCode());
            usleep(100000);
            $stream = $response->toStream(false);
            $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
            $body = '';

            while (!feof($stream)) {
                $body .= fread($stream, 8192);
                $this->assertPendingResponseDataIsBounded($client);

                if ($releasePause && (!$client instanceof CurlHttpClient || $state->pausedHandles)) {
                    if ($client instanceof CurlHttpClient) {
                        $this->assertNotEmpty($state->pausedHandles);
                    }

                    $pause = $response->getInfo('pause_handler');
                    $pause(30);
                    $pause(0);
                    $releasePause = false;
                }

                if ($client instanceof CurlHttpClient) {
                    // Give curl time to fill its buffers and pause; other clients only read
                    // while their event loop runs, so sleeping would just slow the draining
                    // down, up to the 10s send timeout of PHP's built-in server on busy CIs
                    usleep(1000);
                }
            }

            $this->assertFalse($releasePause);
            $this->assertSame($this->getBackpressureBodyHash(), hash('sha256', $body));
        } finally {
            $server->stop();
        }
    }

    private function assertPendingResponseDataIsBounded(HttpClientInterface $client): void
    {
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $pendingBytes = 0;

        foreach ($state->handlesActivity as $activity) {
            foreach ($activity as $chunk) {
                $pendingBytes += \is_string($chunk) ? \strlen($chunk) : 0;
            }
        }

        $this->assertLessThanOrEqual(1048576 + 16384, $pendingBytes);
    }

    private function getBackpressureBodyHash(): string
    {
        $hash = hash_init('sha256');
        for ($i = 0; $i < 256; ++$i) {
            hash_update($hash, str_repeat(\chr($i), 16384));
        }

        return hash_final($hash);
    }

    private function skipIfTestServerLacksSlowHeaders(): void
    {
        $server = \dirname((new \ReflectionClass(TestHttpServer::class))->getFileName()).'/Fixtures/web/index.php';

        if (!str_contains(file_get_contents($server), "'/timeout-header-slow'")) {
            $this->markTestSkipped('The test server of symfony/http-client-contracts has no "/timeout-header-slow" route.');
        }
    }
}
