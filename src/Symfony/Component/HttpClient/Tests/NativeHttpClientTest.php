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
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\NativeClientState;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

#[Group('dns-sensitive')]
class NativeHttpClientTest extends HttpClientTestCase
{
    protected function getHttpClient(string $testCase): HttpClientInterface
    {
        return new NativeHttpClient([], 'testBackpressureDuringInterleavedRequests' === $testCase ? 1 : 6);
    }

    public function testDebugIncludesResponseHeaders()
    {
        $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'http://localhost:'.self::port().'/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('< '.implode("\r\n< ", $response->getInfo('response_headers'))."\r\n< \r\n", $response->getInfo('debug'));
    }

    #[TestWith(['/body', false])]
    #[TestWith(['/chunked', false])]
    #[TestWith(['/body', true])]
    public function testBackpressureDuringInterleavedRequests(string $path, bool $cancel)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');
        $driverServer = TestHttpServer::start(self::port(8068), __DIR__.'/Fixtures/backpressure');

        try {
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8067).$path, ['buffer' => false]);
            $this->assertSame(200, $response->getStatusCode());
            usleep(100000);

            $actual = hash_init('sha256');
            $length = 0;

            for ($i = 0; $i < 200; ++$i) {
                $driver = $client->request('GET', 'http://localhost:'.self::port(8068).'/', ['buffer' => false]);
                $received = false;

                foreach ($client->stream([$response, $driver]) as $current => $chunk) {
                    $this->assertSame($response, $current);
                    if ('' === $data = $chunk->getContent()) {
                        continue;
                    }

                    hash_update($actual, $data);
                    $length += \strlen($data);
                    $received = true;
                    break;
                }

                $driver->cancel();
                $driverServer->getIncrementalErrorOutput();
                $this->assertTrue($received);
                $this->assertNativePendingDataIsBounded($state);
                usleep(1000);
            }

            if ($cancel) {
                $response->cancel();

                $this->assertSame([], $state->handlesActivity);
                $this->assertSame([], $state->openHandles);
                $this->assertSame(200, $client->request('GET', 'http://localhost:'.self::port().'/')->getStatusCode());

                return;
            }

            $next = $client->request('GET', 'http://127.0.0.1:'.self::port(8067).'/', ['timeout' => 30]);
            $this->assertSame('Success', $next->getContent());

            $stream = $response->toStream(false);
            $length += hash_update_stream($actual, $stream);
            fclose($stream);

            $expected = hash_init('sha256');
            for ($i = 0; $i < 256; ++$i) {
                hash_update($expected, str_repeat(\chr($i), 16384));
            }

            $this->assertSame(4194304, $length);
            $this->assertSame(hash_final($expected), hash_final($actual));
        } finally {
            $driverServer->stop();
            $server->stop();
        }
    }

    public function testStalledStreamAbortsUpload()
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $client = $this->getHttpClient(__FUNCTION__);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Failed to read the request body stream.');
        $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $reader])->getStatusCode();
    }

    public function testFailedBodyReadAbortsUpload()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'payload');
        rewind($stream);
        $filter = new class extends \php_user_filter {
            public function filter($in, $out, &$consumed, bool $closing): int
            {
                while ($bucket = stream_bucket_make_writeable($in)) {
                    $consumed += $bucket->datalen;
                }

                return \PSFS_ERR_FATAL;
            }
        };
        stream_filter_register('native.upload.failure', $filter::class);
        stream_filter_append($stream, 'native.upload.failure', \STREAM_FILTER_READ);

        $client = $this->getHttpClient(__FUNCTION__);
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Failed to read the request body stream.');
        $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $stream])->getStatusCode();
    }

    public function testInformationalResponseStream()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support informational status codes.');
    }

    public function testSeveralInformationalResponses()
    {
        $earlyHints = "HTTP/1.1 103 Early Hints\r\nLink: </style.css>; rel=preload\r\n\r\n";
        $server = $this->startRespondAndCloseServer("HTTP/1.1 100 Continue\r\n\r\n".$earlyHints.$earlyHints."HTTP/1.1 201 Created\r\nContent-Length: 3\r\n\r\nfoo");
        $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'http://'.$server->getOutput().'/');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['content-length' => ['3']], $response->getHeaders());
        $this->assertSame('foo', $response->getContent());
    }

    public function testTimeoutOnInitialize()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support opening concurrent requests.');
    }

    public function testTimeoutOnDestruct()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support opening concurrent requests.');
    }

    public function testTimeoutOnStreamCountsTowardTheTimeoutOfBlockingCalls()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t yield timeout chunks before the headers.');
    }

    public function testTimeoutOnStreamCountsTowardTheTimeoutOfBlockingCallsAfterBreak()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t yield timeout chunks before the headers.');
    }

    public function testHttp2PushVulcain()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testHttp2PushVulcainWithOtherTlsOptions()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testHttp2PushVulcainWithUnusedResponse()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testHttp2WithPriorKnowledge()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testIPv6Resolve()
    {
        TestHttpServer::start(-self::port(8087));

        DnsMock::withMockedHosts([
            'symfony.com' => [
                [
                    'type' => 'AAAA',
                    'ipv6' => '::1',
                ],
            ],
        ]);

        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://symfony.com:'.self::port(8087).'/');

        $this->assertSame(200, $response->getStatusCode());

        DnsMock::withMockedHosts([]);
    }

    public function testUnixSocket()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support binding to unix sockets.');
    }

    #[TestWith(['GET', "HTTP/1.1 200 OK\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 200 OK\r\nContent-Ty"])]
    #[TestWith(['POST', "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n"])]
    #[TestWith(['GET', "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    #[TestWith(['GET', "HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\n"])]
    #[TestWith(['GET', "HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    public function testConnectionClosedBeforeTheEndOfTheHeadersIsATransportError(string $method, string $reply)
    {
        $server = $this->startRespondAndCloseServer($reply);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/?token=secret', ['body' => 'POST' === $method ? 'foo=bar' : '']);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection closed before the end of the response headers for "http://'.$server->getOutput().'/?token=REDACTED".');

        $response->getStatusCode();
    }

    #[TestWith(['POST', "HTTP/1.1 204 No Content\r\n\r\n", 204, ''])]
    #[TestWith(['GET', "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n", 200, ''])]
    #[TestWith(['GET', "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nfoo", 200, 'foo'])]
    public function testConnectionClosedAfterTheEndOfTheHeadersIsNotAnError(string $method, string $reply, int $statusCode, string $content)
    {
        $server = $this->startRespondAndCloseServer($reply);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/', ['body' => 'POST' === $method ? 'foo=bar' : '']);

        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertSame($content, $response->getContent(false));
    }

    #[TestWith(["Transfer-Encoding: Chunked\r\n"])]
    #[TestWith(["Transfer-Encoding: chunked\r\nContent-Length: 3\r\n"])]
    public function testChunkedBody(string $headers)
    {
        $server = $this->startRespondAndCloseServer("HTTP/1.1 200 OK\r\n$headers\r\n3\r\nfoo\r\n3\r\nbar\r\n0\r\n\r\n");
        $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'http://'.$server->getOutput().'/');

        $this->assertSame('foobar', $response->getContent());
    }

    #[TestWith(['HEAD', "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\n", 200])]
    #[TestWith(['GET', "HTTP/1.1 204 No Content\r\nContent-Length: 3\r\n\r\n", 204])]
    #[TestWith(['GET', "HTTP/1.1 304 Not Modified\r\nContent-Length: 3\r\n\r\n", 304])]
    public function testOnProgressIsCalledOnCompletionWhenNoBodyIsExpected(string $method, string $reply, int $statusCode)
    {
        $server = $this->startRespondAndCloseServer($reply);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/', [
            'on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$lastDlNow, &$lastInfo) { [$lastDlNow, $lastInfo] = [$dlNow, $info]; },
        ]);

        $this->assertSame('', $response->getContent(false));
        $this->assertSame(0, $lastDlNow);
        $this->assertSame($statusCode, $lastInfo['http_code']);
        $this->assertSame($response->getInfo('response_headers'), $lastInfo['response_headers']);
    }

    #[TestWith(['GET', "HTTP/1.1 200 OK\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 200 OK\r\nContent-Ty"])]
    #[TestWith(['GET', "HTTP/1.1 302 Found\r\nLocation: /foo\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    public function testIdleTimeoutBeforeTheEndOfTheHeadersIsATransportError(string $method, string $reply)
    {
        $server = $this->startRespondAndCloseServer($reply, 5);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/?token=secret', ['body' => 'POST' === $method ? 'foo=bar' : '', 'timeout' => 0.5]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Idle timeout reached for "http://'.$server->getOutput().'/?token=REDACTED".');

        $response->getStatusCode();
    }

    #[RequiresPhpExtension('openssl')]
    #[DataProvider('provideProxyAuthorizationIsNotSentThroughTheTunnel')]
    public function testProxyAuthorizationIsNotSentThroughTheTunnel(string $proxyAuth, array $headers)
    {
        TestSocketServer::start('tls/proxy-server.php', self::port(8069));

        $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'https://localhost/', [
            'proxy' => 'http://'.$proxyAuth.'@127.0.0.1:'.self::port(8069),
            'headers' => $headers,
            'cafile' => __DIR__.'/Fixtures/tls/server.crt',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('proxy-authorization', $response->toArray());
    }

    public function testErrorsTriggeredByOnProgressAreForwardedToThePreviousHandler()
    {
        $errors = [];
        set_error_handler(static function ($type, $message) use (&$errors) { $errors[$message] = $type; });
        try {
            $response = (new NativeHttpClient())->request('GET', 'http://localhost:'.self::port().'/', [
                'on_progress' => static function ($dlNow, $dlSize, $info) {
                    if ($info['http_code']) {
                        return; // the connection is already established
                    }

                    @trigger_error('Deprecated in on_progress', \E_USER_DEPRECATED);
                    trigger_error('Warning in on_progress', \E_USER_WARNING);
                    hex2bin('0');
                },
            ]);
            $statusCode = $response->getStatusCode();
        } finally {
            restore_error_handler();
        }

        $this->assertSame(200, $statusCode);
        $this->assertSame([
            'Deprecated in on_progress' => \E_USER_DEPRECATED,
            'Warning in on_progress' => \E_USER_WARNING,
            'hex2bin(): Hexadecimal input string must have an even length' => \E_WARNING,
        ], $errors);
    }

    public function testConnectionFailureWhenAnotherHandlerSilencesTheWarning()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://'.stream_socket_get_name($server, false).'/';
        fclose($server);

        $response = (new NativeHttpClient())->request('GET', $url.'?token=secret', ['on_progress' => static fn () => \Fiber::suspend()]);
        $fiber = new \Fiber($response->getStatusCode(...));
        $fiber->start();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage(\sprintf('Connection could not be established for "%s?token=REDACTED".', $url));
        set_error_handler(static fn () => true);
        try {
            $fiber->resume();
        } finally {
            restore_error_handler();
        }
    }

    public function testNoticeWhileSendingTheRequestIsATransportError()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows reports the closed connection when reading the response, not when sending the request.');
        }

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $response = (new NativeHttpClient())->request('POST', 'http://'.stream_socket_get_name($server, false).'/', [
            'body' => str_repeat('a', 8 << 20),
            'on_progress' => static function ($dlNow, $dlSize, $info) use ($server) {
                if ($info['connect_time']) {
                    fclose(stream_socket_accept($server));
                }
            },
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/^fopen\(\): Send of \d+ bytes failed with errno=/');
        $response->getStatusCode();
    }

    public function testReadingALargeBodyDoesNotLoadItInMemory()
    {
        $response = $this->getHttpClient(__FUNCTION__)->request('POST', 'http://localhost:'.self::port().'/post', [
            'body' => ['foo' => str_repeat('0123456789', 700000)],
            'buffer' => false,
        ]);
        $stream = $response->toStream();
        $memory = memory_get_usage();
        memory_reset_peak_usage();

        for ($size = 0; !feof($stream);) {
            $size += \strlen(fread($stream, 8192));
        }

        $this->assertGreaterThan(7000000, $size);
        $this->assertLessThan(1000000, memory_get_peak_usage() - $memory);
    }

    public static function provideProxyAuthorizationIsNotSentThroughTheTunnel(): iterable
    {
        yield ['user:pass', []];
        yield ['user:pass', ['Cookie' => 'foo=proxy-authorization:']];
        yield ['user:pass', ['X-Proxy-Authorization' => 'foo']];
        yield ['foo:bar', ['Proxy-Authorization' => 'Basic '.base64_encode('user:pass')]];
    }

    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function testSensitiveQueryParametersAreNotReportedWhenTheConnectionFails(string $htmlErrors)
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://'.stream_socket_get_name($server, false).'/?foo=bar&token=secret';
        fclose($server);

        $previous = ini_set('html_errors', $htmlErrors);

        try {
            $this->getHttpClient(__FUNCTION__)->request('GET', $url)->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('secret', $e->getMessage());
        } finally {
            ini_set('html_errors', $previous);
        }
    }

    private function assertNativePendingDataIsBounded(NativeClientState $state): void
    {
        $pendingBytes = 0;
        foreach ($state->handlesActivity as $activity) {
            foreach ($activity as $chunk) {
                $pendingBytes += \is_string($chunk) ? \strlen($chunk) : 0;
            }
        }

        $this->assertLessThanOrEqual(1048576 + 16384, $pendingBytes);
    }

    private function startRespondAndCloseServer(string $reply, int $delay = 0): Process
    {
        $server = new Process([\PHP_BINARY, __DIR__.'/Fixtures/respond-and-close.php', (string) $delay], null, null, $reply);
        $server->start();
        $server->waitUntil(static fn ($type) => Process::OUT === $type);

        return $server;
    }
}
