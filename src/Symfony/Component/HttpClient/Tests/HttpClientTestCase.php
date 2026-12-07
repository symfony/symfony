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

use Psr\Log\LoggerAwareInterface;
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\ClientState;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\StreamWrapper;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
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
    private static bool $vulcainStarted = false;

    public function testTimeoutOnDestruct()
    {
        if (!method_exists(parent::class, 'testTimeoutOnDestruct')) {
            $this->markTestSkipped('BaseHttpClientTestCase doesn\'t have testTimeoutOnDestruct().');
        }

        parent::testTimeoutOnDestruct();
    }

    /**
     * @requires extension openssl
     */
    public function testRedirectToADifferentSchemeDropsCredentials()
    {
        TestRedirectServer::start();
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'https://127.0.0.1:8059/', [
            'auth_basic' => 'foo:bar',
            'headers' => ['Cookie' => 'a=b', 'X-Custom' => 'kept'],
            'verify_peer' => false,
            'verify_host' => false,
        ]);
        $headers = $response->toArray();

        $this->assertSame('http://127.0.0.1:8059/', $response->getInfo('url'));
        $this->assertSame('kept', $headers['x-custom']);
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('cookie', $headers);
    }

    public function testAcceptHeader()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:8057');
        $requestHeaders = $response->toArray();

        $this->assertSame('*/*', $requestHeaders['HTTP_ACCEPT']);

        $response = $client->request('GET', 'http://localhost:8057', [
            'headers' => [
                'Accept' => 'foo/bar',
            ],
        ]);
        $requestHeaders = $response->toArray();

        $this->assertSame('foo/bar', $requestHeaders['HTTP_ACCEPT']);

        $response = $client->request('GET', 'http://localhost:8057', [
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
        $response = $client->request('GET', 'http://localhost:8057');
        $stream = $response->toStream();

        $this->assertSame("{\n    \"SER", fread($stream, 10));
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
        $response = $client->request('GET', 'http://localhost:8057');
        $h = fopen('php://temp', 'w+');
        stream_copy_to_stream($response->toStream(), $h);

        $this->assertTrue(rewind($h));
        $this->assertSame("{\n    \"SER", fread($h, 10));
        $this->assertSame('VER_PROTOCOL', fread($h, 12));
        $this->assertFalse(feof($h));
    }

    public function testToStream404()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/404');
        $stream = $response->toStream(false);

        $this->assertSame("{\n    \"SER", fread($stream, 10));
        $this->assertSame('VER_PROTOCOL', fread($stream, 12));
        $this->assertSame($response, stream_get_meta_data($stream)['wrapper_data']->getResponse());
        $this->assertSame(404, $response->getStatusCode());

        $response = $client->request('GET', 'http://localhost:8057/404');
        $this->expectException(ClientException::class);
        $response->toStream();
    }

    /**
     * @group transient-on-windows
     */
    public function testNonBlockingStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-body');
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
            $client->request('GET', 'http://localhost:8057/'),
            $client->request('GET', 'http://localhost:8057/'),
        ];
        $completed = [];

        foreach ($client->stream($responses) as $response => $chunk) {
            if ($chunk->isLast()) {
                $completed[spl_object_id($response)] = true;
            }
        }

        $this->assertCount(2, $completed);
    }

    public function testSeekAsyncStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-body');
        $stream = $response->toStream(false);

        $this->assertSame(0, fseek($stream, 0, \SEEK_CUR));
        $this->assertSame('<1>', fread($stream, 8192));
        $this->assertFalse(feof($stream));
        $this->assertSame('<2>', stream_get_contents($stream));
    }

    public function testResponseStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/103');

        $stream = $response->toStream();

        $this->assertSame('Here the body', stream_get_contents($stream));
        rewind($stream);
        $this->assertSame('Here the body', stream_get_contents($stream));
    }

    public function testStreamWrapperStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/103');

        $stream = StreamWrapper::createResource($response);

        $this->assertSame('Here the body', stream_get_contents($stream));
        rewind($stream);
        $this->assertSame('Here the body', stream_get_contents($stream));
    }

    public function testStreamWrapperWithClientStreamRewind()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/103');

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

        $responseAsArray = $client->request('GET', 'https://127.0.0.1:3000/json', [
            'headers' => [
                'Preload' => '/documents/*/id',
            ],
        ])->toArray();

        foreach ($responseAsArray['documents'] as $document) {
            $client->request('GET', 'https://127.0.0.1:3000'.$document['id'])->toArray();
        }

        $client->reset();

        $expected = [
            'Request: "GET https://127.0.0.1:3000/json"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/1"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/2"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/3"',
            'Response: "200 https://127.0.0.1:3000/json"',
            'Accepting pushed response: "GET https://127.0.0.1:3000/json/1"',
            'Response: "200 https://127.0.0.1:3000/json/1"',
            'Accepting pushed response: "GET https://127.0.0.1:3000/json/2"',
            'Response: "200 https://127.0.0.1:3000/json/2"',
            'Accepting pushed response: "GET https://127.0.0.1:3000/json/3"',
            'Response: "200 https://127.0.0.1:3000/json/3"',
        ];
        $this->assertSame($expected, $logger->logs);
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
        $response = $client->request('GET', 'http://localhost:8057/');

        $time = hrtime(true);
        $response->getInfo('pause_handler')(0.5);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(0.5, (hrtime(true) - $time) / 1E9);

        $response = $client->request('GET', 'http://localhost:8057/');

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
        $response = $client->request('GET', 'http://localhost:8057/');

        $time = microtime(true);
        $response->getInfo('pause_handler')(10);
        $response->getInfo('pause_handler')(0.5);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(0.5, microtime(true) - $time);
        $this->assertLessThanOrEqual(5, microtime(true) - $time);
    }

    public function testPauseDuringBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-body');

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
            $response = $client->request('GET', 'http://localhost:8057/');
            $response->getInfo('pause_handler')(0.1);
            $this->assertSame(200, $response->getStatusCode());
            $durations[] = (hrtime(true) - $time) / 1E9;
        }

        $this->assertLessThan(0.9, min($durations));
    }

    public function testPauseLongerThanTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/', ['timeout' => 0.5]);

        $time = hrtime(true);
        $response->getInfo('pause_handler')(1);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertGreaterThanOrEqual(0.9, (hrtime(true) - $time) / 1E9);
    }

    public function testPauseDuringBodyLongerThanTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-body', ['timeout' => 0.3]);

        $this->assertSame(200, $response->getStatusCode());
        $response->getInfo('pause_handler')(0.8);
        $this->assertSame('<1><2>', $response->getContent());
    }

    public function testPauseCountsTowardMaxDuration()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/', ['max_duration' => 1]);

        $time = hrtime(true);
        // The pause outlasts max_duration by far, so that a slow machine still sees max_duration first
        $response->getInfo('pause_handler')(30);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $duration = (hrtime(true) - $time) / 1E9;
            $this->assertSame('Max duration was reached for "http://localhost:8057/".', $e->getMessage());
        }

        $this->assertGreaterThanOrEqual(0.9, $duration);
        $this->assertLessThan(30, $duration);
    }

    public function testTransferAfterPauseCountsTowardMaxDuration()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-long', ['max_duration' => 1.5]);

        // The headers come after 1s, which is less than max_duration but far more than the 0.1s left after the pause
        $response->getInfo('pause_handler')(1.4);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(TimeoutException::class, $e);
        }

        // The test server handles requests one by one, so wait until the 1s sleep is over before the next test
        $this->assertSame(200, $client->request('GET', 'http://localhost:8057/')->getStatusCode());
    }

    /**
     * @group transient-on-windows
     */
    public function testPauseDoesNotDelayTheTimeoutOfOtherResponses()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $paused = $client->request('GET', 'http://localhost:8057/', ['timeout' => 0.2]);
        $paused->getInfo('pause_handler')(1.2);
        $idle = $client->request('GET', 'http://localhost:8057/timeout-body', ['timeout' => 0.2]);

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

        $responseAsArray = $client->request('GET', 'https://127.0.0.1:3000/json', [
            'headers' => [
                'Preload' => '/documents/*/id',
            ],
        ])->toArray();

        $i = 0;
        foreach ($responseAsArray['documents'] as $document) {
            $client->request('GET', 'https://127.0.0.1:3000'.$document['id'])->toArray();
            if (++$i >= 2) {
                break;
            }
        }

        $client->reset();

        $expected = [
            'Request: "GET https://127.0.0.1:3000/json"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/1"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/2"',
            'Queueing pushed response: "https://127.0.0.1:3000/json/3"',
            'Response: "200 https://127.0.0.1:3000/json"',
            'Accepting pushed response: "GET https://127.0.0.1:3000/json/1"',
            'Response: "200 https://127.0.0.1:3000/json/1"',
            'Accepting pushed response: "GET https://127.0.0.1:3000/json/2"',
            'Response: "200 https://127.0.0.1:3000/json/2"',
            'Unused pushed response: "https://127.0.0.1:3000/json/3"',
        ];
        $this->assertSame($expected, $logger->logs);
    }

    public function testGetContentThrowsWhenCanceledBeforeTheHeaders()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:8057/timeout-body');
        $response->cancel();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Response has been canceled.');

        $response->getContent();
    }

    public function testGetContentThrowsWhenCanceledDuringTheBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $cancel = false;
        $response = $client->request('GET', 'http://localhost:8057/max-duration', ['max_duration' => 10, 'on_progress' => static function (int $dlNow) use (&$response, &$cancel) {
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
        $kept = $client->request('GET', 'http://localhost:8057/chunked');
        $canceled = $client->request('GET', 'http://localhost:8057/timeout-body');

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
            'UPSTREAM' => 'http://127.0.0.1:8057',
            'ADDR' => ':3000',
            'KEY_FILE' => __DIR__.'/Fixtures/tls/server.key',
            'CERT_FILE' => __DIR__.'/Fixtures/tls/server.crt',
        ]);
        $process->start();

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
            $client->request('GET', 'http://localhost:8057/304');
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
        $client->request('GET', 'http://localhost:8057', ['on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$traceInfo) {
            $traceInfo = $info;
        }]);

        $this->assertNotEmpty($traceInfo['debug']);
    }

    public function testFixContentLength()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:8057/post', [
            'body' => 'abc=def',
            'headers' => ['Content-Length: 4'],
        ]);

        $body = $response->toArray();

        $this->assertSame(['abc' => 'def', 'REQUEST_METHOD' => 'POST'], $body);
    }

    public function testDropContentRelatedHeadersWhenFollowingRequestIsUsingGet()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:8057/302', [
            'body' => 'foo',
            'headers' => ['Content-Length: 3'],
        ]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testNegativeTimeout()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->assertSame(200, $client->request('GET', 'http://localhost:8057', [
            'timeout' => -1,
        ])->getStatusCode());
    }

    public function testRedirectAfterPost()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:8057/302/relative', [
            'body' => '',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsStringIgnoringCase("\r\nContent-Length: 0", $response->getInfo('debug'));
    }

    public function testEmptyPut()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('PUT', 'http://localhost:8057/post', [
            'headers' => ['Content-Length' => '0'],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString("\r\nContent-Length: ", $response->getInfo('debug'));
    }

    public function testNullBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $client->request('POST', 'http://localhost:8057/post', [
            'body' => null,
        ]);

        $this->expectNotToPerformAssertions();
    }

    public function testPipeBody()
    {
        $process = proc_open([\PHP_BINARY, '-r', 'echo "foo=0123456789";'], [1 => ['pipe', 'w']], $pipes);
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:8057/post', ['body' => $pipes[1]]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
        proc_close($process);
    }

    public function testMisspelledScheme()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid URL: host is missing in "http:/localhost:8057/".');

        $httpClient->request('GET', 'http:/localhost:8057/');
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

        $client->request('GET', 'http://localhost:8057/302?location=https://symfony.com/');
    }

    public function testNoPrivateNetwork304()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');
        $response = $client->request('GET', 'http://localhost:8057/304', [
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
        $response = $client->request('GET', 'http://localhost:8057/302/relative');

        $body = $response->toArray();

        $this->assertSame('/', $body['REQUEST_URI']);
        $this->assertNull($response->getInfo('redirect_url'));

        $response = $client->request('GET', 'http://localhost:8057/302/relative', [
            'max_redirects' => 0,
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:8057/', $response->getInfo('redirect_url'));
    }

    public function testNoPrivateNetworkWithUserinfoAndRedirect()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');
        $response = $client->request('GET', 'http://foo:bar@localhost:8057/302/relative');

        $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER']);
        $this->assertSame('http://localhost:8057/', $response->getInfo('url'));
    }

    public function testUserinfoFollowsRedirectsToTheSameOriginOnly()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        foreach ([$client, new NoPrivateNetworkHttpClient($client, '104.26.14.6/32')] as $client) {
            // "/301" redirects to another origin when it gets the credentials, and "/302" redirects back when it doesn't
            $response = $client->request('GET', 'http://foo:bar@localhost:8057/301');

            $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER'] ?? null);
            $this->assertSame('http://localhost:8057/', $response->getInfo('url'));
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
        $response = $client->request('GET', 'http://foo:bar@localhost:8057/302/relative', [
            'on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$progressInfo) {
                $progressInfo[] = [$info['url'] ?? null, $info['original_url'] ?? null, $info['redirect_url'] ?? null];
            },
        ]);

        $this->assertSame('foo', $response->toArray()['PHP_AUTH_USER']);
        $this->assertSame('http://localhost:8057/', $response->getInfo('url'));
        $this->assertSame('http://localhost:8057/302/relative', $response->getInfo('original_url'));

        $response = $client->request('GET', 'http://foo:bar@localhost:8057/302/relative', ['max_redirects' => 0]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:8057/', $response->getInfo('redirect_url'));

        try {
            $client->request('GET', 'http://foo:bar@localhost:8057/404')->getContent();
            $this->fail(ClientException::class.' expected');
        } catch (ClientException $e) {
            $this->assertSame('HTTP/1.1 404 Not Found returned for "http://localhost:8057/404".', $e->getMessage());
        }

        $this->assertStringNotContainsString('foo:bar', json_encode([$progressInfo, $logger->logs]));
    }

    public function testNoPrivateNetworkStream()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:8057');
        $client = new NoPrivateNetworkHttpClient($client, '104.26.14.6/32');

        $response = $client->request('GET', 'http://localhost:8057');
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

        $response = $client->request('GET', 'http://localhost:8057/#fragment', [
            'proxy' => 'http://localhost:8057',
        ]);
        $this->assertSame('http://localhost:8057/', $response->toArray()['REQUEST_URI']);

        // libcurl < 7.62 removes the fragment from CURLINFO_EFFECTIVE_URL
        $fragment = $client instanceof CurlHttpClient && 0x073E00 > curl_version()['version_number'] ? '' : '#fragment';
        $this->assertSame('http://localhost:8057/'.$fragment, $response->getInfo('url'));

        $response = $client->request('GET', 'http://localhost:8057/302?location=http://localhost:8057/%23fragment', [
            'proxy' => 'http://localhost:8057',
        ]);
        $this->assertSame('http://localhost:8057/', $response->toArray()['REQUEST_URI']);
    }

    public function testRedirectToTheFirstLocation()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:8057/302/two-locations', ['max_redirects' => 0]);

        if (!isset($response->getHeaders(false)['location'])) {
            $this->markTestSkipped('The test server of symfony/http-client-contracts has no "/302/two-locations" route.');
        }

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('http://localhost:8057/', $response->getInfo('redirect_url'));

        $response = $client->request('GET', 'http://localhost:8057/302/two-locations');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('http://localhost:8057/', $response->getInfo('url'));
    }

    public function testNoRedirectWithInvalidLocation()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://localhost:8057/302?location=localhost:8067');

        $this->assertSame(302, $response->getStatusCode());

        $response = $client->request('GET', 'http://localhost:8057/302?location=http:localhost');

        $this->assertSame(302, $response->getStatusCode());
    }

    /**
     * @dataProvider getRedirectWithAuthTests
     */
    public function testRedirectWithAuth(string $url, bool $redirectWithAuth)
    {
        $p = TestHttpServer::start(8067);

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
            'same host and port' => ['url' => 'http://localhost:8057/302', 'redirectWithAuth' => true],
            'other port' => ['url' => 'http://localhost:8067/302', 'redirectWithAuth' => false],
            'other host' => ['url' => 'http://127.0.0.1:8057/302', 'redirectWithAuth' => false],
        ];
    }

    /**
     * @dataProvider getRedirectWithHostHeaderTests
     */
    public function testRedirectWithHostHeader(string $url, bool $redirectWithAuth, string $expectedHost)
    {
        $p = TestHttpServer::start(8067);

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('GET', $url, [
                'query' => [
                    'status' => 302,
                    'headers' => ['Location: http://localhost:8057/'],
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

        $this->assertSame('http://localhost:8057/', $response->getInfo('url'));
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
            'same host and port' => ['url' => 'http://localhost:8057/custom', 'redirectWithAuth' => true, 'expectedHost' => 'localhost:8057'],
            'other port' => ['url' => 'http://localhost:8067/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:8057'],
            'other host' => ['url' => 'http://127.0.0.1:8057/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:8057'],
        ];
    }

    public function testDefaultContentType()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $client = $client->withOptions(['headers' => ['Content-Type: application/json']]);

        $response = $client->request('POST', 'http://localhost:8057/post', [
            'body' => ['abc' => 'def'],
        ]);

        $this->assertSame(['abc' => 'def', 'REQUEST_METHOD' => 'POST'], $response->toArray());

        $response = $client->request('POST', 'http://localhost:8057/post', [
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

        $response = $client->request('GET', 'http://localhost:8057/');
        $response->getContent();

        $pending = $client->request('GET', 'http://symfony.invalid:8057/', ['resolve' => ['symfony.invalid' => '127.0.0.1']]);
        unset($response);

        $this->assertSame(200, $pending->getStatusCode());
    }

    public function testHeadRequestWithClosureBody()
    {
        $p = TestHttpServer::start(8067);

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('HEAD', 'http://localhost:8057/head', [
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

    /**
     * @testWith [301]
     *           [302]
     *           [303]
     */
    public function testPostToGetRedirect(int $status)
    {
        $p = TestHttpServer::start(8067);

        try {
            $client = $this->getHttpClient(__FUNCTION__);

            $response = $client->request('POST', 'http://localhost:8057/custom?status='.$status.'&headers[]=Location%3A%20%2F');
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        $this->assertSame('GET', $body['REQUEST_METHOD']);
        $this->assertSame('/', $body['REQUEST_URI']);
    }

    public function testCrossOriginRedirectsCanBeDisabled()
    {
        $this->markTestSkipped('The "follow_cross_origin_redirects" option is not supported in this version of the HttpClient component.');
    }

    public function testResponseCanBeProcessedAfterClientReset()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://127.0.0.1:8057/timeout-body');
        $stream = $client->stream($response);

        $response->getStatusCode();
        $client->reset();
        $stream->current();

        $this->addToAssertionCount(1);
    }

    public function testMaxConnectDurationInfo()
    {
        $this->markTestSkipped('The "max_connect_duration" option is not supported in this version of the HttpClient component.');
    }

    public function testMaxConnectDuration()
    {
        $this->markTestSkipped('The "max_connect_duration" option is not supported in this version of the HttpClient component.');
    }
}
