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

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Dns;
use Amp\Future;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\AmpClientState;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

use function Amp\async;
use function Amp\delay;
use function Amp\Socket\listen;

#[Group('dns-sensitive')]
class AmpHttpClientTest extends HttpClientTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // amphp/dns loads the system configuration on first use, which runs PowerShell on Windows and can outlast the timeout of the first test
        Dns\resolve('localhost');
    }

    #[Group('transient')]
    #[Group('transient-on-windows')]
    public function testNonBlockingStream()
    {
        parent::testNonBlockingStream();
    }

    #[Group('transient-on-windows')]
    public function testSeekAsyncStream()
    {
        parent::testSeekAsyncStream();
    }

    #[Group('transient-on-windows')]
    public function testResolve()
    {
        parent::testResolve();
    }

    #[Group('transient-on-windows')]
    public function testNotATimeout()
    {
        parent::testNotATimeout();
    }

    #[Group('transient-on-windows')]
    public function testTimeoutIsNotAFatalError()
    {
        parent::testTimeoutIsNotAFatalError();
    }

    #[Group('transient-on-windows')]
    public function testTimeoutOnInitialize()
    {
        parent::testTimeoutOnInitialize();
    }

    #[Group('transient-on-windows')]
    public function testTimeoutOnDestruct()
    {
        parent::testTimeoutOnDestruct();
    }

    #[Group('transient-on-windows')]
    public function testBackpressureAllowsOutOfOrderResponseConsumption()
    {
        parent::testBackpressureAllowsOutOfOrderResponseConsumption();
    }

    #[TestWith(['/body', false])]
    #[TestWith(['/chunked', false])]
    #[TestWith(['/body', true])]
    public function testBackpressureWhileOtherFibersRun(string $path, bool $cancel)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $response = $client->request('GET', 'http://localhost:'.self::port(8067).$path, ['buffer' => false]);
            $stream = $response->toStream(false);
            $data = fread($stream, 8192);
            $this->assertNotEmpty($data);

            delay(0.2);
            $this->assertNotEmpty($state->handlesActivity);
            $this->assertAmpPendingDataIsBounded($state);

            if ($cancel) {
                $response->cancel();
                fclose($stream);
                delay(0);

                $this->assertSame([], $state->handlesActivity);
                $this->assertSame([], $state->openHandles);

                return;
            }

            $actual = hash_init('sha256');
            hash_update($actual, $data);
            $length = \strlen($data);
            $reads = 0;

            while (!feof($stream)) {
                $data = fread($stream, 8192);
                hash_update($actual, $data);
                $length += \strlen($data);

                if (0 === ++$reads % 64) {
                    delay(0.01);
                    $this->assertAmpPendingDataIsBounded($state);
                }
            }

            $this->assertSame(4194304, $length);
            $this->assertSame($this->getAmpBackpressureBodyHash(), hash_final($actual));
        } finally {
            $server->stop();
        }
    }

    public function testBackpressureReleasesAResponseWhenAnotherResponseIsSelected()
    {
        $client = new AmpHttpClient(['timeout' => 30], null, 1);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $server = TestHttpServer::start(self::port(8067), __DIR__.'/Fixtures/backpressure');

        try {
            $first = $client->request('GET', 'http://localhost:'.self::port(8067).'/body', ['buffer' => false]);
            $stream = $first->toStream(false);
            $data = fread($stream, 8192);
            $this->assertNotEmpty($data);

            delay(0.2);
            $this->assertNotEmpty($state->handlesActivity);
            $this->assertAmpPendingDataIsBounded($state);

            $second = $client->request('GET', 'http://localhost:'.self::port(8067).'/');
            $this->assertSame('Success', $second->getContent());

            $actual = hash_init('sha256');
            hash_update($actual, $data);
            $this->assertSame(4194304, \strlen($data) + hash_update_stream($actual, $stream));
            $this->assertSame($this->getAmpBackpressureBodyHash(), hash_final($actual));
        } finally {
            $server->stop();
        }
    }

    #[Group('transient-on-windows')]
    public function testPauseDuringBodyLongerThanTimeout()
    {
        parent::testPauseDuringBodyLongerThanTimeout();
    }

    #[Group('transient-on-windows')]
    #[Group('network')]
    public function testMaxConnectDuration()
    {
        parent::testMaxConnectDuration();
    }

    #[RequiresPhpExtension('zlib')]
    public function testZlibStreamBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $body = fopen('compress.zlib://data:application/gzip;base64,'.base64_encode(gzencode('foo=0123456789')), 'r');

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $body]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    public function testEncodedResponseStreamBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $body = (new MockHttpClient(new MockResponse('foo=0123456789', ['response_headers' => ['Content-Length' => '10', 'Content-Encoding' => 'gzip']])))->request('GET', 'http://example.com/')->toStream();

        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $body]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    #[TestWith([''])]
    #[TestWith(['skipped '])]
    public function testRedirect307SendsTheResourceBodyAgain(string $skipped)
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $h = fopen('php://temp', 'w+');
        fwrite($h, $skipped.'foo=0123456789');
        fseek($h, \strlen($skipped));

        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => $h]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    #[TestWith(['closure'])]
    #[TestWith(['stream'])]
    public function testRedirect307FailsWhenTheBodyCannotBeReadAgain(string $type)
    {
        $client = $this->getHttpClient(__FUNCTION__);

        if ('stream' === $type) {
            [$body, $h] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            fwrite($h, 'foo=0123456789');
            fclose($h);
        } else {
            $chunks = ['foo=0123456789'];
            $body = static function () use (&$chunks) {
                return array_shift($chunks) ?? '';
            };
        }

        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => $body]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Cannot follow the redirect to "http://localhost:'.self::port().'/post": the request body cannot be read again.');

        $response->getStatusCode();
    }

    public function testRedirectFailureDoesNotReportSensitiveQueryParameters()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $chunks = ['foo=0123456789'];
        $body = static function () use (&$chunks) {
            return array_shift($chunks) ?? '';
        };

        $response = $client->request('PUT', 'http://localhost:'.self::port().'/302', ['query' => ['location' => 'http://localhost:'.self::port().'/post?token=secret'], 'body' => $body]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Cannot follow the redirect to "http://localhost:'.self::port().'/post?token=REDACTED": the request body cannot be read again.');

        $response->getStatusCode();
    }

    protected function getHttpClient(string $testCase): HttpClientInterface
    {
        return new AmpHttpClient(['verify_peer' => false, 'verify_host' => false, 'timeout' => 30]);
    }

    public static function getRedirectWithHostHeaderTests()
    {
        // unlike curl and the native client, amphp keeps the user-provided Host header when the authority doesn't change
        return [
            'same host and port' => ['url' => 'http://localhost:'.self::port().'/custom', 'redirectWithAuth' => true, 'expectedHost' => 'foo.example.com'],
            'other port' => ['url' => 'http://localhost:'.self::port(8067).'/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:'.self::port()],
            'other host' => ['url' => 'http://127.0.0.1:'.self::port().'/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:'.self::port()],
        ];
    }

    public function testProxy()
    {
        $this->markTestSkipped('A real proxy server would be needed.');
    }

    #[Group('transient-on-windows')]
    public function testMaxConnectDurationPreservesAsync()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $responses = [];
        for ($i = 0; $i < 3; ++$i) {
            $responses[] = $client->request('GET', 'http://localhost:'.self::port().'/', [
                'max_connect_duration' => 5.0,
            ]);
        }

        $start = microtime(true);
        foreach ($client->stream($responses) as $chunk) {
            if ($chunk->isFirst()) {
                // noop - connection completed
            }
        }
        $duration = microtime(true) - $start;

        $this->assertLessThan(2, $duration, 'Requests should be processed concurrently');
    }

    #[Group('transient-on-windows')]
    #[TestWith(['/'])]
    #[TestWith(['/timeout-body'])]
    public function testEndOfResponseIsNotDelayed(string $path)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().$path);
        $lastData = null;

        foreach ($client->stream($response) as $chunk) {
            if ($chunk->isLast()) {
                $this->assertLessThan(0.5, (hrtime(true) - $lastData) / 1E9);
            } elseif ('' !== $chunk->getContent()) {
                $lastData = hrtime(true);
            }
        }
    }

    #[Group('transient-on-windows')]
    public function testFailureBeforeHeadersIsNotDelayed()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => static function () {
            throw new \RuntimeException('Cannot read the body.');
        }]);

        $start = hrtime(true);

        try {
            $response->getHeaders();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertSame('Cannot read the body.', $e->getMessage());
        }

        $this->assertLessThan(0.5, (hrtime(true) - $start) / 1E9);
    }

    #[Group('transient-on-windows')]
    #[TestWith(['GET'])]
    #[TestWith(['HEAD'])]
    public function testCompletedResponseDoesNotBlockOtherResponses(string $method)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $completed = $client->request($method, 'http://localhost:'.self::port().'/head');
        $this->assertSame(200, $completed->getStatusCode());

        $response = $client->request('GET', 'http://localhost:'.self::port().'/', ['timeout' => 2]);

        $start = hrtime(true);
        $response->getContent();

        $this->assertLessThan(0.5, (hrtime(true) - $start) / 1E9);
    }

    public function testShutdownResetClosesTheConnectionPools()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getContent();
        $pool = \WeakReference::create(current((new \ReflectionProperty($state, 'clients'))->getValue($state))[0]);

        $client->reset();
        $this->assertNotNull($pool->get());

        $client->reset(true);
        $this->assertNull($pool->get());

        $this->assertSame(200, $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getStatusCode());
    }

    public function testCanceledResponsesDoNotLeakActivity()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $client->request('GET', 'http://localhost:'.self::port().'/timeout-header')->cancel();

        $response = $client->request('GET', 'http://localhost:'.self::port().'/timeout-body');
        $this->assertSame(200, $response->getStatusCode());
        $response->cancel();

        $client->request('GET', 'http://localhost:'.self::port().'/')->getContent();

        $this->assertSame([], (new \ReflectionProperty($client, 'multi'))->getValue($client)->handlesActivity);
    }

    public function testResponseCanceledBeforeTheEventLoopRunsIsNotSent()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $client = $this->getHttpClient(__FUNCTION__);

        $client->request('GET', 'http://'.stream_socket_get_name($server, false).'/')->cancel();
        $client->request('GET', 'http://localhost:'.self::port().'/')->getContent();

        $this->assertFalse(@stream_socket_accept($server, 0.1));
    }

    public function testConcurrentStreamsWaitOnlyForTheirOwnResponses()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('Concurrent streams need amphp/http-client 5.');
        }

        $server = listen('127.0.0.1:0');
        $busyIsDone = new DeferredFuture();

        async(static function () use ($server, $busyIsDone) {
            while ($socket = $server->accept()) {
                async(static function () use ($socket, $busyIsDone) {
                    $request = '';
                    while (!str_contains($request, "\r\n\r\n") && null !== $data = $socket->read()) {
                        $request .= $data;
                    }

                    if (str_starts_with($request, 'GET /busy ')) {
                        $socket->write("HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n");
                        for ($i = 0; $i < 100; ++$i) {
                            delay(0.001);
                            $socket->write('-');
                        }
                        $busyIsDone->complete();
                    } else {
                        $busyIsDone->getFuture()->await();
                        $socket->write("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
                    }

                    $socket->end();
                });
            }
        });

        $client = $this->getHttpClient(__FUNCTION__);
        $url = 'http://'.$server->getAddress().'/';
        $progressCalls = 0;
        $idle = $client->request('GET', $url.'idle', ['on_progress' => static function () use (&$progressCalls) {
            ++$progressCalls;
        }]);
        $busy = $client->request('GET', $url.'busy');

        $idle = async($idle->getContent(...));
        $busy = async($busy->getContent(...));

        $this->assertSame(str_repeat('-', 100), $busy->await());
        $this->assertSame('', $idle->await());
        $server->close();

        $this->assertLessThan(50, $progressCalls);
    }

    public function testPushesAreRestrictedToTheOriginOfTheRequest()
    {
        $client = new AmpHttpClient();
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $handlePush = new \ReflectionMethod($state, 'handlePush');
        $options = HttpClientInterface::OPTIONS_DEFAULTS;
        $response = static fn () => class_exists(DeferredFuture::class) ? (new DeferredFuture())->getFuture() : (new \Amp\Deferred())->promise();
        $request = new Request('https://example.com:8443/pushed');

        if (class_exists(DeferredFuture::class)) {
            // with amphp/http-client 5, the push handler waits until the pushed response is used
            $accepted = async($handlePush->invoke(...), $state, $request, $response(), $options, 'https://example.com:8443');
            delay(0);
            $this->assertCount(1, $state->pushedResponses['example.com:8443']);
            $state->pushedResponses['example.com:8443'][0][1]->complete();
            $accepted->await();
        } else {
            $handlePush->invoke($state, $request, $response(), $options, 'https://example.com:8443');
            $this->assertCount(1, $state->pushedResponses['example.com:8443']);
        }
        $state->pushedResponses = [];

        foreach (['https://example.com/pushed', 'http://example.com:8443/pushed', 'https://example.com:8444/pushed'] as $url) {
            try {
                $handlePush->invoke($state, new Request($url), $response(), $options, 'https://example.com:8443');
                $this->fail(\sprintf('The push of "%s" should be rejected.', $url));
            } catch (CancelledException $e) {
            }

            $this->assertSame([], $state->pushedResponses);
        }
    }

    public function testPushedResponsesRequireTheCredentialsOfThePromisedRequest()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test is for amphp/http-client 5.');
        }

        $auth = ['auth_bearer' => 'secret'];

        $client = $this->createClientReceivingPushes('https://example.com/private', ['authorization' => 'Bearer secret']);
        $client->request('GET', 'https://example.com/', $auth)->getContent();
        $this->assertSame('not pushed', $client->request('GET', 'https://example.com/private')->getContent());

        $client = $this->createClientReceivingPushes('https://example.com/private', ['authorization' => 'Bearer secret']);
        $client->request('GET', 'https://example.com/', $auth)->getContent();
        $this->assertSame('pushed', $client->request('GET', 'https://example.com/private', $auth)->getContent());
    }

    #[TestWith([0, false])]
    #[TestWith([1, true])]
    public function testPushesAreRefusedWhenNoneCanBeQueued(int $maxPendingPushes, bool $acceptsPushes)
    {
        $pushHandlers = [];
        $clientConfigurator = static function () use (&$pushHandlers) {
            return new class($pushHandlers) {
                private $pushHandlers;

                public function __construct(array &$pushHandlers)
                {
                    $this->pushHandlers = &$pushHandlers;
                }

                public function request(Request $request)
                {
                    $this->pushHandlers[] = $request->getPushHandler();

                    throw new \RuntimeException('Not sent.');
                }
            };
        };

        $client = new AmpHttpClient([], $clientConfigurator, 6, $maxPendingPushes);

        try {
            $client->request('GET', 'https://example.com/')->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
        }

        $this->assertCount(1, $pushHandlers);
        // amphp refuses pushes when the request has no push handler
        $this->assertSame($acceptsPushes, null !== $pushHandlers[0]);
    }

    public function testFailedPushesDoNotBreakLaterRequests()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test is for amphp/http-client 5.');
        }

        $client = new AmpHttpClient([], static fn () => new class {
            public function request(Request $request, Cancellation $cancellation): Response
            {
                if ('/' === $request->getUri()->getPath()) {
                    // amphp fails the pushed responses that are still pending when their parent stream is closed
                    async($request->getPushHandler(), new Request('https://example.com/pushed/1'), Future::error(new CancelledException()))->ignore();
                    async($request->getPushHandler(), new Request('https://example.com/pushed/2'), Future::error(new CancelledException()))->ignore();
                }

                return new Response('2', 200, null, [], 'body', $request);
            }
        }, 6, 1);

        $this->assertSame('body', $client->request('GET', 'https://example.com/')->getContent());

        $client->reset();
        gc_collect_cycles();

        $this->assertSame('body', $client->request('GET', 'https://example.com/other')->getContent());
    }

    public function testFailedPushesAreNotUsed()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test is for amphp/http-client 5.');
        }

        $client = new AmpHttpClient([], static fn () => new class {
            public function request(Request $request, Cancellation $cancellation): Response
            {
                if ('/' === $request->getUri()->getPath()) {
                    async($request->getPushHandler(), new Request('https://example.com/pushed'), Future::error(new CancelledException()))->ignore();
                }

                return new Response('2', 200, null, [], 'body of '.$request->getUri()->getPath(), $request);
            }
        });

        $this->assertSame('body of /', $client->request('GET', 'https://example.com/')->getContent());
        $this->assertSame('body of /pushed', $client->request('GET', 'https://example.com/pushed')->getContent());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testResetAfterCancelingARequestThatWaitsForAPush(bool $resetFirst)
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test is for amphp/http-client 5.');
        }

        $client = new AmpHttpClient([], static fn () => new class {
            public function request(Request $request, Cancellation $cancellation): Response
            {
                if ('/' === $request->getUri()->getPath()) {
                    async($request->getPushHandler(), new Request('https://example.com/pushed'), (new DeferredFuture())->getFuture())->ignore();
                }

                return new Response('2', 200, null, [], 'body', $request);
            }
        });

        $this->assertSame('body', $client->request('GET', 'https://example.com/')->getContent());

        $response = $client->request('GET', 'https://example.com/pushed');
        delay(0);
        $response->cancel();
        $resetFirst || delay(0);
        $client->reset();

        $this->assertSame('body', $client->request('GET', 'https://example.com/pushed')->getContent());
    }

    #[RequiresPhpExtension('openssl')]
    #[TestWith(['/drop'])]
    #[TestWith(['/redirect'])]
    public function testPeerFingerprintIsCheckedOnEachConnection(string $path)
    {
        TestSocketServer::start('tls/pinning-server.php', 8063);

        $publicKey = openssl_pkey_get_details(openssl_pkey_get_public('file://'.__DIR__.'/Fixtures/tls/server.crt'))['key'];
        $publicKey = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $publicKey));
        $options = ['peer_fingerprint' => ['pin-sha256' => base64_encode(hash('sha256', $publicKey, true))]];

        $client = $this->getHttpClient(__FUNCTION__);
        $this->assertSame(200, $client->request('GET', 'https://127.0.0.1:8063/', $options)->getStatusCode());

        // the connection used after the dropped one, or for the redirect, has another key
        $response = $client->request('GET', 'https://127.0.0.1:8063'.$path, $options);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('SSL public key does not match pinned public key');

        $response->getHeaders();
    }

    public function testProxyDoesNotReceiveTheFragment()
    {
        $this->markTestSkipped('A real proxy server would be needed.');
    }

    public function testNoPrivateNetworkWithResolveAndRedirect()
    {
        // amphp follows the redirect and resolves its host itself, so DnsMock doesn't apply
        $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '10.0.0.1/32');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "symfony.com" is blocked');

        $client->request('GET', 'http://localhost:'.self::port().'/302?location=https://symfony.com/', ['resolve' => ['symfony.com' => '10.0.0.1']])->getStatusCode();
    }

    public function testNoPrivateNetworkChecksRedirectsBehindAProxy()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test needs amphp/http-client 5.');
        }

        $proxy = listen('127.0.0.1:0');

        async(static function () use ($proxy) {
            while ($socket = $proxy->accept()) {
                async(static function () use ($socket) {
                    // Accept the CONNECT request, then answer the requests sent through the tunnel
                    $response = "HTTP/1.1 200 Connection established\r\n\r\n";
                    $request = '';

                    while (null !== $data = $socket->read()) {
                        for ($request .= $data; false !== $i = strpos($request, "\r\n\r\n"); $request = substr($request, $i + 4)) {
                            $socket->write($response);
                            $response = "HTTP/1.1 302 Found\r\nLocation: http://10.0.0.5/\r\nContent-Length: 0\r\n\r\n";
                        }
                    }
                });
            }
        });

        $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '10.0.0.0/8');
        $response = $client->request('GET', 'http://104.26.14.6/', ['proxy' => 'http://'.$proxy->getAddress()]);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected.');
        } catch (TransportException $e) {
            $this->assertSame('Host "10.0.0.5" is blocked for "http://10.0.0.5/".', $e->getMessage());
        } finally {
            $proxy->close();
        }
    }

    public function testHostWithoutDnsRecordIsNotResolvedBehindAProxy()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test needs amphp/http-client 5.');
        }

        $resolver = Dns\dnsResolver();
        Dns\dnsResolver(new class implements Dns\DnsResolver {
            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
            {
                return [];
            }

            public function query(string $name, int $type, ?Cancellation $cancellation = null): array
            {
                return [];
            }
        });

        try {
            $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'http://no-record.test:'.self::port().'/', [
                'proxy' => 'http://127.0.0.1:'.self::port(),
                'extra' => ['pre_connect' => static function () {}],
            ]);

            $this->expectException(TransportException::class);
            $this->expectExceptionMessage('Could not resolve host "no-record.test".');

            $response->getStatusCode();
        } finally {
            Dns\dnsResolver($resolver);
        }
    }

    public function testPreConnectIsCalledForPooledConnections()
    {
        if (!class_exists(DeferredFuture::class)) {
            $this->markTestSkipped('This test needs amphp/http-client 5.');
        }

        $server = listen('127.0.0.1:0');
        $port = $server->getAddress()->getPort();

        async(static function () use ($server, $port) {
            while ($socket = $server->accept()) {
                async(static function () use ($socket, $port) {
                    // Keep the connection open, so that the next requests reuse it
                    $request = '';

                    while (null !== $data = $socket->read()) {
                        for ($request .= $data; false !== $i = strpos($request, "\r\n\r\n"); $request = substr($request, $i + 4)) {
                            if (str_starts_with($request, 'GET /redirect ')) {
                                $socket->write("HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{$port}/\r\nContent-Length: 0\r\n\r\n");
                            } else {
                                $socket->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
                            }
                        }
                    }
                });
            }
        });

        $client = $this->getHttpClient(__FUNCTION__);
        $this->assertSame('OK', $client->request('GET', 'http://127.0.0.1:'.$port.'/')->getContent());

        $calls = [];
        $response = $client->request('GET', 'http://localhost:'.$port.'/redirect', [
            'resolve' => ['localhost' => '127.0.0.1'],
            'extra' => ['pre_connect' => static function (string $ip, string $host, int $port, string $url) use (&$calls) {
                $calls[] = [$ip, $host, $port, $url];
            }],
        ]);

        try {
            $this->assertSame('OK', $response->getContent());
        } finally {
            $server->close();
        }

        $this->assertSame([
            ['127.0.0.1', 'localhost', $port, 'http://localhost:'.$port.'/redirect'],
            ['127.0.0.1', '127.0.0.1', $port, 'http://127.0.0.1:'.$port.'/'],
        ], $calls);
    }

    private function assertAmpPendingDataIsBounded(AmpClientState $state): void
    {
        $pendingBytes = 0;
        foreach ($state->handlesActivity as $activity) {
            foreach ($activity as $chunk) {
                $pendingBytes += \is_string($chunk) ? \strlen($chunk) : 0;
            }
        }

        $this->assertLessThanOrEqual(1048576 + 8192, $pendingBytes);
    }

    private function getAmpBackpressureBodyHash(): string
    {
        $hash = hash_init('sha256');
        for ($i = 0; $i < 256; ++$i) {
            hash_update($hash, str_repeat(\chr($i), 16384));
        }

        return hash_final($hash);
    }

    private function createClientReceivingPushes(string $pushedUrl, array $pushedHeaders): AmpHttpClient
    {
        return new AmpHttpClient([], static fn () => new class($pushedUrl, $pushedHeaders) {
            public function __construct(
                private string $pushedUrl,
                private array $pushedHeaders,
            ) {
            }

            public function request(Request $request, Cancellation $cancellation): Response
            {
                if ('/' === $request->getUri()->getPath()) {
                    $pushedRequest = new Request($this->pushedUrl);
                    $pushedRequest->setHeaders($this->pushedHeaders);
                    async($request->getPushHandler(), $pushedRequest, Future::complete(new Response('2', 200, null, [], 'pushed', $pushedRequest)))->ignore();
                }

                return new Response('2', 200, null, [], 'not pushed', $request);
            }
        });
    }
}
