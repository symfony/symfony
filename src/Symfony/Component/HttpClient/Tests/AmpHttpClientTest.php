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

use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @group dns-sensitive
 */
class AmpHttpClientTest extends HttpClientTestCase
{
    private static $pinningServer;

    /**
     * @group transient
     * @group transient-on-windows
     */
    public function testNonBlockingStream()
    {
        parent::testNonBlockingStream();
    }

    /**
     * @group transient-on-windows
     */
    public function testResolve()
    {
        parent::testResolve();
    }

    /**
     * @requires extension zlib
     */
    public function testZlibStreamBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $body = fopen('compress.zlib://data:application/gzip;base64,'.base64_encode(gzencode('foo=0123456789')), 'r');

        $response = $client->request('POST', 'http://localhost:8057/post', ['body' => $body]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    public function testEncodedResponseStreamBody()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $body = (new MockHttpClient(new MockResponse('foo=0123456789', ['response_headers' => ['Content-Length' => '10', 'Content-Encoding' => 'gzip']])))->request('GET', 'http://example.com/')->toStream();

        $response = $client->request('POST', 'http://localhost:8057/post', ['body' => $body]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    protected function getHttpClient(string $testCase): HttpClientInterface
    {
        return new AmpHttpClient(['verify_peer' => false, 'verify_host' => false, 'timeout' => 5]);
    }

    public static function getRedirectWithHostHeaderTests()
    {
        // unlike curl and the native client, amphp keeps the user-provided Host header when the authority doesn't change
        return [
            'same host and port' => ['url' => 'http://localhost:8057/custom', 'redirectWithAuth' => true, 'expectedHost' => 'foo.example.com'],
            'other port' => ['url' => 'http://localhost:8067/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:8057'],
            'other host' => ['url' => 'http://127.0.0.1:8057/custom', 'redirectWithAuth' => false, 'expectedHost' => 'localhost:8057'],
        ];
    }

    public function testProxy()
    {
        $this->markTestSkipped('A real proxy server would be needed.');
    }

    public function testPushesAreRestrictedToTheOriginOfTheRequest()
    {
        $client = new AmpHttpClient();
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $handlePush = new \ReflectionMethod($state, 'handlePush');
        $options = HttpClientInterface::OPTIONS_DEFAULTS;
        $response = static fn () => (new \Amp\Deferred())->promise();

        $handlePush->invoke($state, new \Amp\Http\Client\Request('https://example.com:8443/pushed'), $response(), $options, 'https://example.com:8443');
        $this->assertCount(1, $state->pushedResponses['example.com:8443']);
        $state->pushedResponses = [];

        foreach (['https://example.com/pushed', 'http://example.com:8443/pushed', 'https://example.com:8444/pushed'] as $url) {
            try {
                $handlePush->invoke($state, new \Amp\Http\Client\Request($url), $response(), $options, 'https://example.com:8443');
                $this->fail(\sprintf('The push of "%s" should be rejected.', $url));
            } catch (\Amp\CancelledException $e) {
            }

            $this->assertSame([], $state->pushedResponses);
        }
    }

    /**
     * @testWith [0, false]
     *           [1, true]
     */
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

                public function request(\Amp\Http\Client\Request $request)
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

    /**
     * @requires extension openssl
     *
     * @testWith ["/drop"]
     *           ["/redirect"]
     */
    public function testPeerFingerprintIsCheckedOnEachConnection(string $path)
    {
        self::startPinningServer();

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

    private static function startPinningServer(): void
    {
        if (self::$pinningServer && self::$pinningServer->isRunning()) {
            return;
        }

        $finder = new PhpExecutableFinder();
        $process = new Process(array_merge([$finder->find(false)], $finder->findArguments(), [__DIR__.'/Fixtures/tls/pinning-server.php', '8063', '8064']));
        $process->start();
        self::$pinningServer = $process;
        register_shutdown_function([$process, 'stop']);

        do {
            usleep(50000);
        } while ($process->isRunning() && !@fsockopen('127.0.0.1', 8063));
    }
}
