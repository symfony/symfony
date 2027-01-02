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
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\CurlClientState;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

#[RequiresPhpExtension('curl')]
#[Group('dns-sensitive')]
class CurlHttpClientTest extends HttpClientTestCase
{
    private const HTTPS_PROXY_ERROR = 'Cannot use an "https://" proxy: the installed curl does not support HTTPS proxies and could connect to it in cleartext; curl 7.52 or higher is required.';

    protected function getHttpClient(string $testCase): CurlHttpClient
    {
        $usePersistentConnections = str_contains($testCase, 'Persistent');
        if (!str_contains($testCase, 'Push')) {
            return new CurlHttpClient(['verify_peer' => false, 'verify_host' => false, 'extra' => ['use_persistent_connections' => $usePersistentConnections]]);
        }

        if (!\defined('CURLMOPT_PUSHFUNCTION') || 0x073D00 > ($v = curl_version())['version_number'] || !(\CURL_VERSION_HTTP2 & $v['features'])) {
            $this->markTestSkipped('curl <7.61 is used or it is not compiled with support for HTTP/2 PUSH');
        }

        return new CurlHttpClient(['verify_peer' => false, 'verify_host' => false, 'extra' => ['use_persistent_connections' => $usePersistentConnections]], 6, 50);
    }

    public function testFailedBodyReadAbortsUpload()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'data');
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
        stream_filter_register('curl.upload.failure', $filter::class);
        stream_filter_append($stream, 'curl.upload.failure', \STREAM_FILTER_READ);

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('POST', 'http://'.stream_socket_get_name($server, false), ['body' => $stream]);

        try {
            $response->getStatusCode();
            $this->fail('Expected the upload to fail.');
        } catch (TransportException $e) {
            $this->assertSame('Failed to read the request body stream.', $e->getMessage());
        }
        unset($response, $client);

        $request = stream_get_contents(stream_socket_accept($server, 5));
        if ('' !== $request) { // recent versions of cURL send nothing when the first read of the body fails
            $this->assertStringContainsString('Transfer-Encoding: chunked', $request);
        }
        if (\PHP_VERSION_ID >= 80204) { // older versions ignore the abort code returned by CURLOPT_READFUNCTION
            $this->assertStringEndsNotWith("0\r\n\r\n", $request);
        }
    }

    public function testPostRewoundResourceAgain()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $h = fopen('php://temp', 'w+');
        fwrite($h, 'foo=0123456789');

        foreach ([1, 2] as $attempt) {
            rewind($h);
            $response = $client->request('POST', 'http://localhost:'.self::port().'/post', ['body' => $h]);

            $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray(), "Request #{$attempt}");
        }
    }

    public function testLargeChunkOfTheBodyIsNotCopiedOnEachRead()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $chunk = str_repeat('*', $size = 4 << 20);

        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $response = $client->request('PUT', 'http://localhost:'.self::port().'/post', ['body' => (static fn () => yield $chunk)()]);

        $this->assertSame('PUT', $response->toArray()['REQUEST_METHOD']);
        $this->assertGreaterThanOrEqual($size, $response->getInfo('size_upload'));
        $this->assertLessThan($size, memory_get_peak_usage() - $memory);
    }

    #[TestWith([''])]
    #[TestWith(['skipped '])]
    public function testRedirect307SendsTheResourceBodyAgain(string $skipped)
    {
        if (!\defined('CURLOPT_SEEKFUNCTION')) {
            $this->markTestSkipped('CURLOPT_SEEKFUNCTION is not available.');
        }

        $client = $this->getHttpClient(__FUNCTION__);

        $h = fopen('php://temp', 'w+');
        fwrite($h, $skipped.'foo=0123456789');
        fseek($h, \strlen($skipped));

        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => $h]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
    }

    public function testTimeoutIsNotAFatalError()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Too transient on Windows');
        }

        parent::testTimeoutIsNotAFatalError();
    }

    public function testCancelFromOnProgressInStreamWritesNothingToStdout()
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/Fixtures/cancel_from_on_progress_in_stream.php', self::port()]);
        $process->mustRun();

        self::assertSame('Response has been canceled.', $process->getOutput());
    }

    public function testHandleIsReinitOnReset()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);

        $r = new \ReflectionProperty($httpClient, 'multi');
        $clientState = $r->getValue($httpClient);
        $initialShareId = $clientState->share;
        $httpClient->reset();
        self::assertNotSame($initialShareId, $clientState->share);
    }

    public function testShutdownResetClosesTheMultiHandle()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getContent();
        $handle = \WeakReference::create($state->handle);

        $client->reset();
        $this->assertNotNull($handle->get());

        $client->reset(true);
        $this->assertNull($handle->get());

        $this->assertSame(200, $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getStatusCode());
    }

    public function testShutdownResetKeepsTheMultiHandleOfOpenResponses()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $state = (new \ReflectionProperty($client, 'multi'))->getValue($client);
        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/json');
        $handle = \WeakReference::create($state->handle);

        $client->reset(true);

        $this->assertNotNull($handle->get());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testCurlClientStateIsSharedBetweenClones()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $cloneA = $client->withOptions(['headers' => ['Foo: bar']]);
        $cloneB = $client->withOptions(['headers' => ['Foo: baz']]);

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertSame($state, $r->getValue($cloneA));
        self::assertSame($state, $r->getValue($cloneB));
    }

    public function testCurlClientStateInitializesHandlesLazily()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertFalse(isset($state->handle));
        self::assertFalse(isset($state->share));
        self::assertFalse(isset($state->persistentShare));

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getStatusCode();

        self::assertInstanceOf(\CurlMultiHandle::class, $state->handle);
        self::assertInstanceOf(\CurlShareHandle::class, $state->share);
        self::assertFalse(isset($state->persistentShare));
    }

    public function testCurlClientPersistentStateInitializesHandlesLazily()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertFalse(isset($state->handle));
        self::assertFalse(isset($state->share));
        self::assertFalse(isset($state->persistentShare));

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getStatusCode();

        self::assertInstanceOf(\CurlMultiHandle::class, $state->handle);

        if (\PHP_VERSION_ID >= 80500) {
            self::assertFalse(isset($state->share));
            self::assertInstanceOf(\CurlSharePersistentHandle::class, $state->persistentShare);
        } else {
            self::assertInstanceOf(\CurlShareHandle::class, $state->share);
            self::assertSame($state->share, $state->persistentShare);
        }
    }

    public function testProcessAfterReset()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/json');

        $client->reset();

        $this->assertSame(['application/json'], $response->getHeaders()['content-type']);
    }

    public function testOverridingRefererUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set "CURLOPT_REFERER" with "extra.curl", use option "headers" instead.');

        $httpClient->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_REFERER => 'Banana',
                ],
            ],
        ]);
    }

    public function testOverridingCookieUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set "CURLOPT_COOKIE" with "extra.curl", use option "headers" instead.');

        $httpClient->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_COOKIE => 'foo=bar',
                ],
            ],
        ]);
    }

    public function testSendingCredentialsToOtherHostsUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set "CURLOPT_UNRESTRICTED_AUTH" with "extra.curl".');

        $httpClient->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_UNRESTRICTED_AUTH => true,
                ],
            ],
        ]);
    }

    public function testOverridingProtocolsUsingCurlOptions()
    {
        if (!\defined('CURLOPT_PROTOCOLS_STR')) {
            $this->markTestSkipped('CURLOPT_PROTOCOLS_STR requires PHP 8.3 and curl 7.85.');
        }

        $httpClient = $this->getHttpClient(__FUNCTION__);

        foreach (['CURLOPT_PROTOCOLS_STR', 'CURLOPT_REDIR_PROTOCOLS_STR'] as $option) {
            try {
                $httpClient->request('GET', 'http://localhost:8057/', [
                    'extra' => [
                        'curl' => [
                            \constant($option) => 'all',
                        ],
                    ],
                ]);
                $this->fail(\sprintf('"%s" should be rejected.', $option));
            } catch (InvalidArgumentException $e) {
                $this->assertSame(\sprintf('Cannot set "%s" with "extra.curl".', $option), $e->getMessage());
            }
        }
    }

    public function testOverridingHttpMethodUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The HTTP method cannot be overridden using "extra.curl".');

        $httpClient->request('POST', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_HTTPGET => true,
                ],
            ],
        ]);
    }

    public function testOverridingInternalAttributesUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set "CURLOPT_PRIVATE" with "extra.curl".');

        $httpClient->request('POST', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_PRIVATE => 'overridden private',
                ],
            ],
        ]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDigestAuthenticationUsingCurlOptions(bool $only)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/custom?'.http_build_query([
            'status' => 401,
            'headers' => ['WWW-Authenticate: Digest realm="test", nonce="test-nonce", qop="auth"'],
        ]), [
            'extra' => ['curl' => [
                \CURLOPT_HTTPAUTH => \CURLAUTH_DIGEST | ($only ? \CURLAUTH_ONLY : 0),
                \CURLOPT_USERNAME => 'user',
                \CURLOPT_PASSWORD => 'password',
            ]],
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringStartsWith('Digest ', $response->toArray(false)['HTTP_AUTHORIZATION']);
    }

    #[TestWith([200])]
    #[TestWith([401])]
    public function testDigestAuthenticationReturnsOnlyFinalResponse(int $status)
    {
        $challenge = "WWW-Authenticate: Digest realm=\"test\", nonce=\"test-nonce\", qop=\"auth\"\r\n";
        $final = 200 === $status ? "200 OK\r\n" : "401 Unauthorized\r\n".$challenge;
        $response = $this->respondAndClose('GET', [
            "HTTP/1.1 401 Unauthorized\r\n".$challenge."Content-Length: 0\r\nConnection: close\r\n\r\n",
            'HTTP/1.1 '.$final."X-Final: yes\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok",
        ], [
            'extra' => ['curl' => [
                \CURLOPT_HTTPAUTH => \CURLAUTH_DIGEST,
                \CURLOPT_USERNAME => 'user',
                \CURLOPT_PASSWORD => 'password',
            ]],
        ]);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['yes'], $response->getHeaders(false)['x-final']);
        $this->assertSame('ok', $response->getContent(false));
        $this->assertSame([], $response->getInfo('trailers'));
    }

    public function testDigestAuthenticationWithEmptyUnauthorizedResponse()
    {
        $challenge = "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Digest realm=\"test\", nonce=\"test-nonce\", qop=\"auth\"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
        $response = $this->respondAndClose('GET', [$challenge, $challenge], [
            'extra' => ['curl' => [
                \CURLOPT_HTTPAUTH => \CURLAUTH_DIGEST,
                \CURLOPT_USERNAME => 'user',
                \CURLOPT_PASSWORD => 'password',
            ]],
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testAwsAuthenticationUsingCurlOptions()
    {
        if (!\defined('CURLAUTH_AWS_SIGV4') || !\defined('CURLOPT_AWS_SIGV4')) {
            $this->markTestSkipped('AWS signature authentication is not supported by this curl version.');
        }
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => ['curl' => [
                \CURLOPT_HTTPAUTH => \CURLAUTH_AWS_SIGV4,
                \CURLOPT_AWS_SIGV4 => 'aws:amz:us-east-1:service',
                \CURLOPT_USERNAME => 'access-key',
                \CURLOPT_PASSWORD => 'secret-key',
            ]],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 ', $response->toArray()['HTTP_AUTHORIZATION']);
    }

    public function testNegotiateAuthenticationUsingCurlOptions()
    {
        if (!(curl_version()['features'] & \CURL_VERSION_SPNEGO)) {
            $this->markTestSkipped('Negotiate authentication is not supported by this curl build.');
        }
        $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => ['curl' => [\CURLOPT_HTTPAUTH => \CURLAUTH_NEGOTIATE]],
        ]);

        $this->assertSame(200, $response->getStatusCode());
    }

    #[DataProvider('provideAuthenticationMethodsWithDedicatedOptions')]
    public function testAuthenticationUsingCurlOptionsWithDedicatedOptionIsRejected(int $method, string $option)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Cannot set "CURLOPT_HTTPAUTH" with "extra.curl", use option "%s" instead.', $option));

        $client->request('GET', 'http://localhost:'.self::port().'/', ['extra' => ['curl' => [\CURLOPT_HTTPAUTH => $method]]]);
    }

    public static function provideAuthenticationMethodsWithDedicatedOptions(): iterable
    {
        if (!\extension_loaded('curl')) {
            yield [0, 'auth_basic'];

            return;
        }

        yield 'basic' => [\CURLAUTH_BASIC, 'auth_basic'];
        yield 'basic and digest' => [\CURLAUTH_BASIC | \CURLAUTH_DIGEST, 'auth_basic'];
        yield 'any' => [\CURLAUTH_ANY, 'auth_basic'];
        yield 'ntlm' => [\CURLAUTH_NTLM, 'auth_ntlm'];
        yield 'ntlm and negotiate' => [\CURLAUTH_NTLM | \CURLAUTH_NEGOTIATE, 'auth_ntlm'];
        yield 'any safe' => [\CURLAUTH_ANYSAFE, 'auth_ntlm'];
        if (\defined('CURLAUTH_NTLM_WB')) {
            yield 'ntlm winbind' => [\CURLAUTH_NTLM_WB, 'auth_ntlm'];
        }
        if (\defined('CURLAUTH_BEARER')) {
            yield 'bearer' => [\CURLAUTH_BEARER, 'auth_bearer'];
            yield 'bearer and digest' => [\CURLAUTH_BEARER | \CURLAUTH_DIGEST, 'auth_bearer'];
        }
    }

    #[TestWith(['4'])]
    #[TestWith([4.0])]
    #[TestWith([true])]
    public function testAuthenticationUsingCurlOptionsRequiresInteger(mixed $method)
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "CURLOPT_HTTPAUTH" value in "extra.curl" must be an integer.');

        $client->request('GET', 'http://localhost:'.self::port().'/', ['extra' => ['curl' => [\CURLOPT_HTTPAUTH => $method]]]);
    }

    public function testOverridingMaxConnectDurationUsingCurlOptions()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set "CURLOPT_CONNECTTIMEOUT_MS" with "extra.curl", use option "max_connect_duration" instead.');

        $httpClient->request('GET', 'http://localhost:'.self::port().'/', [
            'extra' => [
                'curl' => [
                    \CURLOPT_CONNECTTIMEOUT_MS => 5000,
                ],
            ],
        ]);
    }

    public function testHttpsProxyIsRejectedWhenCurlLacksSupport()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment([], [], false, function () use ($client) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(self::HTTPS_PROXY_ERROR);

            $client->request('GET', 'http://127.0.0.1:'.self::port().'/', ['proxy' => 'https://127.0.0.1:'.self::port()]);
        });
    }

    public function testHttpsProxyFromServerVarsIsRejectedWhenCurlLacksSupport()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment(['https_proxy' => 'https://127.0.0.1:'.self::port()], [], false, function () use ($client) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(self::HTTPS_PROXY_ERROR);

            $client->request('GET', 'https://127.0.0.1:'.self::port().'/');
        });
    }

    public function testProxyFromProcessEnvIsNotUsed()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('http_proxy and HTTP_PROXY are the same environment variable on Windows.');
        }

        $client = $this->getHttpClient(__FUNCTION__);

        // Only curl reads the process environment, and it must not do so behind our back
        $this->withProxyEnvironment([], ['http_proxy' => 'http://127.0.0.1:9'], true, function () use ($client) {
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/');

            $this->assertSame(200, $response->getStatusCode());
        });
    }

    public function testHttpsProxyIsRejectedOnRedirectWhenCurlLacksSupport()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment(['https_proxy' => 'https://127.0.0.1:'.self::port()], [], false, function () use ($client) {
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/302?location=https://127.0.0.1:'.self::port().'/');

            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(self::HTTPS_PROXY_ERROR);

            $response->getStatusCode();
        });
    }

    public function testHttpsProxyIsNotRejectedWhenNoProxyMatches()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment([], [], false, function () use ($client) {
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/', [
                'proxy' => 'https://127.0.0.1:'.self::port(),
                'no_proxy' => '127.0.0.1',
            ]);

            $this->assertSame(200, $response->getStatusCode());
        });
    }

    public function testHttpsProxyIsNotRejectedWhenCurlSupportsIt()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment([], [], true, function () use ($client) {
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/', ['proxy' => 'https://127.0.0.1:'.self::port()]);
            $response->cancel();

            $this->addToAssertionCount(1);
        });
    }

    #[DataProvider('provideHttp3Requests')]
    public function testHttp3IsRequestedWhenItCanBeUsed(?string $httpVersion, string $url, array $options, bool $http3)
    {
        if (!\defined('CURL_HTTP_VERSION_3ONLY') || \CURL_VERSION_HTTP3 & curl_version()['features']) {
            $this->markTestSkipped('This test needs curl 7.88 or higher without HTTP/3 support.');
        }

        $client = $this->getHttpClient(__FUNCTION__);

        $this->withProxyEnvironment([], [], true, function () use ($client, $httpVersion, $url, $options, $http3) {
            // The installed curl rejects HTTP/3, so requesting it fails before any connection is made
            CurlClientState::$curlVersion['features'] |= \CURL_VERSION_HTTP3;

            if ($http3) {
                $this->expectException(TransportException::class);
                $this->expectExceptionMessage('Curl option "CURLOPT_HTTP_VERSION" is not supported.');
            }

            $client->request('GET', $url, ['http_version' => $httpVersion] + $options)->cancel();

            $this->addToAssertionCount(1);
        });
    }

    public static function provideHttp3Requests(): iterable
    {
        yield [null, 'https://127.0.0.1:'.self::port().'/', [], false];
        yield ['3.0', 'https://127.0.0.1:'.self::port().'/', [], true];
        yield [null, 'http://127.0.0.1:'.self::port().'/', [], false];
        yield ['3.0', 'http://127.0.0.1:'.self::port().'/', [], false];
        yield ['2.0', 'https://127.0.0.1:'.self::port().'/', [], false];
        yield ['1.1', 'https://127.0.0.1:'.self::port().'/', [], false];
        yield [null, 'https://127.0.0.1:'.self::port().'/', ['proxy' => 'http://127.0.0.1:'.self::port()], false];
        yield ['3.0', 'https://127.0.0.1:'.self::port().'/', ['proxy' => 'http://127.0.0.1:'.self::port()], false];
    }

    public function testKeepAuthorizationHeaderOnRedirectToSameHostWithConfiguredHostToIpAddressMapping()
    {
        $httpClient = $this->getHttpClient(__FUNCTION__);
        $response = $httpClient->request('POST', 'http://127.0.0.1:'.self::port().'/301', [
            'headers' => [
                'Authorization' => 'Basic Zm9vOmJhcg==',
            ],
            'resolve' => [
                'symfony.com' => '10.10.10.10',
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('/302', $response->toArray()['REQUEST_URI'] ?? null);
    }

    public function testRedirect307DoesNotWaitFor100Continue()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => ['foo' => str_repeat('a', 2 << 20)]]);

        $this->assertSame(2 << 20, \strlen($response->toArray()['foo']));
        $this->assertStringNotContainsStringIgnoringCase('Expect: 100-continue', $response->getInfo('debug'));
    }

    public function testRedirect307DoesNotSendAChunkedBodyWithAContentLength()
    {
        if (!\defined('CURLOPT_SEEKFUNCTION')) {
            $this->markTestSkipped('CURLOPT_SEEKFUNCTION is not available.');
        }

        $client = $this->getHttpClient(__FUNCTION__);

        $h = fopen('php://temp', 'w+');
        fwrite($h, 'foo=0123456789');
        rewind($h);

        $response = $client->request('POST', 'http://localhost:'.self::port().'/307', [
            'body' => $h,
            'headers' => ['Content-Length' => 14],
        ]);

        $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray());
        $this->assertStringNotContainsStringIgnoringCase('Transfer-Encoding: chunked', $response->getInfo('debug'));
    }

    public function testNtlmRequiresFreshConnectionStateIsEmptyByDefault()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertSame([], $state->ntlmRequiresFreshConnection);
    }

    public function testNtlmFreshConnectionForcedWhenOriginKnown()
    {
        self::skipIfNtlmIsNotSupported();

        $client = $this->getHttpClient(__FUNCTION__);

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/')->getContent();

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);
        $state->ntlmRequiresFreshConnection['http://127.0.0.1:'.self::port()] = true;

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/', [
            'auth_ntlm' => 'user:pass',
        ]);
        $response->getStatusCode();

        self::assertStringNotContainsString('Re-using existing connection', $response->getInfo('debug'));
    }

    public function testAuthNtlmWinsOverUserinfo()
    {
        self::skipIfNtlmIsNotSupported();

        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://foo:bar@127.0.0.1:'.self::port().'/', ['auth_ntlm' => 'user:pass']);

        $this->assertMatchesRegularExpression('/^NTLM [^ ,]++$/', $response->toArray()['HTTP_AUTHORIZATION']);
        $this->assertSame('http://127.0.0.1:'.self::port().'/', $response->getInfo('url'));
    }

    public function testNtlmStateNotMutatedByNonNtlmRequest()
    {
        // A plain (non-NTLM) request must not touch the NTLM origin map. This guards against
        // a regression where the detection logic fires on every CURLMSG_DONE event (e.g. an
        // inverted condition guard) — which would silently mark every origin as needing a
        // fresh NTLM connection.
        $client = $this->getHttpClient(__FUNCTION__);
        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getContent();

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertSame([], $state->ntlmRequiresFreshConnection);
    }

    public function testNtlmStateNotMutatedByFreshConnectionNtlm401()
    {
        self::skipIfNtlmIsNotSupported();

        // A 401 + NTLM challenge that arrives on a fresh connection (NUM_CONNECTS != 0) is
        // the legitimate first leg of libcurl's in-request handshake — not the cross-request
        // de-auth case. Detection must NOT fire, and the origin must NOT be marked.
        $client = $this->getHttpClient(__FUNCTION__);
        $client->request('GET', 'http://127.0.0.1:'.self::port().'/custom?'.http_build_query([
            'status' => 401,
            'headers' => ['WWW-Authenticate: NTLM TlRMTVNTUAACAAAAAwADADgAAAAGgokCB7m5ksVjjAsAAAAAAAAAAHYAdgA7AAAACgB8TwAAAA9QUkQ=', 'Content-Length: 0'],
        ]), [
            'auth_ntlm' => 'user:pass',
        ])->getStatusCode();

        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);

        self::assertSame([], $state->ntlmRequiresFreshConnection);
    }

    public function testNoNtlmLogMessagesForNonNtlmRequest()
    {
        // The observable signal for "we discarded a connection" is a specific log line.
        // A plain request must not produce that line — protects against bugs that cause
        // the retry/discovery path to fire unconditionally.
        $client = $this->getHttpClient(__FUNCTION__);
        $logger = new TestLogger();
        $client->setLogger($logger);

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/json')->getContent();

        $ntlmLogs = array_filter($logger->logs, static fn ($msg) => str_contains($msg, 'NTLM'));
        self::assertSame([], $ntlmLogs);
    }

    public function testNtlmLoopGuardDoesNotRetryWhenOriginAlreadyKnown()
    {
        self::skipIfNtlmIsNotSupported();

        $client = $this->getHttpClient(__FUNCTION__);
        $r = new \ReflectionProperty($client, 'multi');
        $state = $r->getValue($client);
        $state->ntlmRequiresFreshConnection['http://127.0.0.1:'.self::port()] = true;

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/custom?'.http_build_query([
            'status' => 401,
            'headers' => ['WWW-Authenticate: NTLM TlRMTVNTUAACAAAAAwADADgAAAAGgokCB7m5ksVjjAsAAAAAAAAAAHYAdgA7AAAACgB8TwAAAA9QUkQ=', 'Content-Length: 0'],
        ]), [
            'auth_ntlm' => 'user:pass',
        ]);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testHandleIsReleasedAfterGettingTheContentOfAHeadResponse()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('HEAD', 'http://127.0.0.1:'.self::port().'/head');
        $handle = \WeakReference::create((new \ReflectionProperty($response, 'handle'))->getValue($response));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        unset($response);

        self::assertNull($handle->get());
    }

    public function testHandleIsReleasedWhenTheResponseIsDestructedByACallback()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/');
        $handle = \WeakReference::create((new \ReflectionProperty($response, 'handle'))->getValue($response));

        self::assertSame(200, $response->getStatusCode());

        $client->request('GET', 'http://127.0.0.1:'.self::port().'/', ['on_progress' => static function () use (&$response) {
            $response = null;
        }])->getContent();

        self::assertNull($response);
        self::assertNull($handle->get());
    }

    public function testResponseDebugBufferClosesOnDestruct()
    {
        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('HEAD', 'http://127.0.0.1:'.self::port().'/head');

        $r = new \ReflectionProperty($response, 'debugBuffer');
        $debugBuffer = (int) $r->getValue($response);

        self::assertSame(200, $response->getStatusCode());
        $response->getContent();
        unset($response);

        self::assertArrayNotHasKey($debugBuffer, get_resources('stream'));
    }

    public function testDebugInfoOnDestructWhileTheBodyIsInFlight()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $traceInfo = [];
        $client->request('GET', 'http://localhost:'.self::port().'/timeout-body', ['on_progress' => static function (int $dlNow, int $dlSize, array $info) use (&$traceInfo) {
            $traceInfo = $info;
        }]);

        self::assertNotEmpty($traceInfo['debug']);
    }

    public function testDebugInfoAfterDestructThrew()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        try {
            $client->request('GET', 'http://localhost:'.self::port().'/404');
            $this->fail(ClientException::class.' expected');
        } catch (ClientException $e) {
            self::assertNotEmpty($e->getResponse()->getInfo('debug'));
        }
    }

    public function testCancelFromOnProgressWritesNothingToStderr()
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/Fixtures/cancel_from_on_progress.php', self::port()]);
        $process->mustRun();

        self::assertSame('Response has been canceled.', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
    }

    public function testResolveIsNotReadAsARemoval()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot resolve host "-symfony.com": curl would read it as the removal of an entry.');

        $client->request('GET', 'http://-symfony.com:8057/', ['resolve' => ['-symfony.com' => '127.0.0.1']]);
    }

    public function testNumericResolveIsNotReadAsARemoval()
    {
        $client = $this->getHttpClient(__FUNCTION__);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot resolve host "-5": curl would read it as the removal of an entry.');

        $client->request('GET', 'http://-5:8057/', ['resolve' => ['-5' => '127.0.0.1']]);
    }

    #[DataProvider('provideRelativeRedirectsToGet')]
    public function testRelativeRedirectToGetDropsCredentialsOnOtherOrigins(string $url, string $expectedUrl, bool $expectCredentials)
    {
        if (!str_contains(file_get_contents(\dirname((new \ReflectionClass(TestHttpServer::class))->getFileName()).'/Fixtures/web/index.php'), "case '/custom':")) {
            $this->markTestSkipped('The installed symfony/http-client-contracts has no "/custom" route.');
        }

        $p = TestHttpServer::start(self::port(8067));

        try {
            $client = $this->getHttpClient(__FUNCTION__);
            $response = $client->request('GET', $url, [
                'auth_bearer' => 'foo',
                'headers' => ['Cookie' => 'foo=bar'],
            ]);
            $body = $response->toArray();
        } finally {
            $p->stop();
        }

        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertSame($expectCredentials ? ['Bearer foo', 'foo=bar'] : [null, null], [$body['HTTP_AUTHORIZATION'] ?? null, $body['HTTP_COOKIE'] ?? null]);
    }

    public static function provideRelativeRedirectsToGet(): iterable
    {
        $seeOther = 'custom?'.http_build_query(['status' => 303, 'headers' => ['Location: /']]);

        yield 'same origin' => ['http://localhost:'.self::port().'/'.$seeOther, 'http://localhost:'.self::port().'/', true];
        yield 'same origin with user info' => ['http://foo:bar@localhost:'.self::port().'/'.$seeOther, 'http://localhost:'.self::port().'/', true];
        yield 'other origin' => ['http://localhost:'.self::port().'/custom?'.http_build_query(['status' => 302, 'headers' => ['Location: http://localhost:'.self::port(8067).'/'.$seeOther]]), 'http://localhost:'.self::port(8067).'/', false];
    }

    #[TestWith(['GET', "HTTP/1.1 200 OK\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 200 OK\r\nContent-Ty"])]
    #[TestWith(['POST', "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n"])]
    #[TestWith(['GET', "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    public function testConnectionClosedBeforeTheEndOfTheHeadersIsATransportError(string $method, string $reply)
    {
        $response = $this->respondAndClose($method, $reply, ['query' => ['token' => 'secret']]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('{^Connection closed before the end of the response headers for "http://127\.0\.0\.1:\d+/\?token=REDACTED"\.$}');

        $response->getStatusCode();
    }

    #[TestWith(['POST', "HTTP/1.1 204 No Content\r\n\r\n", 204])]
    #[TestWith(['GET', "HTTP/1.1 302 Found\r\nLocation: \r\nContent-Length: 0\r\n\r\n", 302])]
    public function testConnectionClosedAfterTheEndOfTheHeadersIsNotAnError(string $method, string $reply, int $statusCode)
    {
        $response = $this->respondAndClose($method, $reply);

        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    public function testHeadersThatEndWithLineFeedsOnly()
    {
        $response = $this->respondAndClose('GET', "HTTP/1.1 103 Early Hints\nLink: </style.css>\n\nHTTP/1.1 302 Found\nLocation: /foo\nX-Foo: bar\nContent-Length: 3\n\nfoo", ['max_redirects' => 0]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(['location' => ['/foo'], 'x-foo' => ['bar'], 'content-length' => ['3']], $response->getHeaders(false));
        $this->assertStringEndsWith('/foo', $response->getInfo('redirect_url'));
        $this->assertSame('foo', $response->getContent(false));
    }

    public function testNtlmChallengeThatCompletesWhileAnotherResponseIsAwaitedIsNotATransportError()
    {
        self::skipIfNtlmIsNotSupported();

        $client = $this->getHttpClient(__FUNCTION__);
        $response = $this->respondAndClose('GET', "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: NTLM TlRMTVNTUAACAAAAAwADADgAAAAGgokCB7m5ksVjjAsAAAAAAAAAAHYAdgA7AAAACgB8TwAAAA9QUkQ=\r\nConnection: close\r\nContent-Length: 0\r\n\r\n", ['auth_ntlm' => 'user:pass'], $client);

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $awaited = $client->request('GET', 'http://'.stream_socket_get_name($server, false).'/');

        foreach ($client->stream($awaited, 0.1) as $chunk) {
            $this->assertTrue($chunk->isTimeout());
        }
        $awaited->cancel();

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testNoPrivateNetworkLetsCurlDropNtlmCredentialsOnRedirects()
    {
        $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '10.0.0.0/8');

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/301/proxy', ['auth_ntlm' => 'foo:bar']);
        $body = $response->toArray();

        $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
        $this->assertArrayNotHasKey('HTTP_AUTHORIZATION', $body);
    }

    public function testNoPrivateNetworkChecksHostNamesWithoutConnectTo()
    {
        $this->withoutConnectTo(function () {
            $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '127.0.0.1/32');

            $this->expectException(TransportException::class);
            $this->expectExceptionMessage('Host "localhost" is blocked for "http://localhost:'.self::port().'/".');

            $client->request('GET', 'http://localhost:'.self::port().'/')->getStatusCode();
        });
    }

    public function testNoPrivateNetworkChecksRedirectsWithoutConnectTo()
    {
        $this->withoutConnectTo(function () {
            $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '127.0.0.2/32');

            $this->expectException(TransportException::class);
            $this->expectExceptionMessage('Host "private.test" is blocked for "http://private.test:'.self::port().'/".');

            $client->request('GET', 'http://127.0.0.1:'.self::port().'/302?location=http://private.test:'.self::port().'/', [
                'resolve' => ['private.test' => '127.0.0.2'],
            ])->getStatusCode();
        });
    }

    public function testNoPrivateNetworkFollowsRedirectsWithoutConnectTo()
    {
        $this->withoutConnectTo(function () {
            $client = new NoPrivateNetworkHttpClient($this->getHttpClient(__FUNCTION__), '10.0.0.0/8');
            $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/302');

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('http://localhost:'.self::port().'/', $response->getInfo('url'));
            $this->assertSame(1, $response->getInfo('redirect_count'));
        });
    }

    #[Group('integration')]
    public function testMaxConnections()
    {
        foreach ($ports = [80, 8681, 8682, 8683, 8684] as $port) {
            if (!($fp = @fsockopen('localhost', $port, $errorCode, $errorMessage, 2))) {
                self::markTestSkipped('FrankenPHP is not running');
            }
            fclose($fp);
        }

        $httpClient = $this->getHttpClient(__FUNCTION__);

        $expectedResults = [
            [false, false, false, false, false],
            [true, true, true, true, true],
            [true, true, true, true, true],
        ];

        foreach ($expectedResults as $expectedResult) {
            foreach ($ports as $i => $port) {
                $response = $httpClient->request('GET', \sprintf('http://localhost:%s/http-client', $port));
                $response->getContent();

                self::assertSame($expectedResult[$i], str_contains($response->getInfo('debug'), 'Re-using existing connection'));
            }
        }
    }

    /**
     * Runs $test with a controlled proxy environment and a curl that pretends to support HTTPS proxies or not.
     */
    private function withProxyEnvironment(array $server, array $env, bool $httpsProxySupport, \Closure $test): void
    {
        $backup = [];

        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $backup[$name] = [\array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null, getenv($name, true)];
            unset($_SERVER[$name]);
            putenv($name);
        }

        foreach ($server as $name => $value) {
            $_SERVER[$name] = $value;
        }

        foreach ($env as $name => $value) {
            putenv($name.'='.$value);
        }

        $curlVersion = CurlClientState::$curlVersion ?? curl_version();
        $httpsProxyFeature = \defined('CURL_VERSION_HTTPS_PROXY') ? \CURL_VERSION_HTTPS_PROXY : 1 << 21;
        CurlClientState::$curlVersion = ['features' => $httpsProxySupport ? $curlVersion['features'] | $httpsProxyFeature : $curlVersion['features'] & ~$httpsProxyFeature] + $curlVersion;

        try {
            $test();
        } finally {
            CurlClientState::$curlVersion = $curlVersion;

            foreach ($backup as $name => [$serverValue, $envValue]) {
                if (null === $serverValue) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $serverValue;
                }

                false === $envValue ? putenv($name) : putenv($name.'='.$envValue);
            }
        }
    }

    public function testResolveDoesNotReuseAConnectionToAnotherIp()
    {
        $server = $this->startKeepAliveServer();
        $port = $server->getOutput();
        $client = $this->getHttpClient(__FUNCTION__);
        $replies = [];

        foreach (['127.0.0.1', '127.0.0.2', '127.0.0.2', '127.0.0.1'] as $ip) {
            $replies[] = \array_slice($client->request('GET', "http://symfony.test:$port/", ['resolve' => ['symfony.test' => $ip]])->toArray(), 0, 2);
        }

        $this->assertSame([['127.0.0.1', 1], ['127.0.0.2', 2], ['127.0.0.2', 2], ['127.0.0.1', 1]], $replies);
    }

    public function testResolveDoesNotReuseAConnectionToAnotherIpOnRedirect()
    {
        $server = $this->startKeepAliveServer();
        $port = $server->getOutput();
        $client = $this->getHttpClient(__FUNCTION__);
        $client->request('GET', "http://localhost:$port/")->getContent();

        $response = $client->request('GET', "http://127.0.0.1:$port/?location=http://localhost:$port/", ['resolve' => ['localhost' => '127.0.0.2']]);

        $this->assertSame('127.0.0.2', $response->toArray()[0]);
    }

    public function testResolveDoesNotTunnelRequestsThroughProxies()
    {
        $server = $this->startKeepAliveServer();
        $port = $server->getOutput();
        $client = $this->getHttpClient(__FUNCTION__);

        $response = $client->request('GET', 'http://symfony.test/', [
            'proxy' => "http://127.0.0.1:$port",
            'resolve' => ['symfony.test' => '127.0.0.2'],
        ]);

        $this->assertSame(['127.0.0.1', 1, 'GET http://symfony.test/ HTTP/1.1'], $response->toArray());
    }

    private function startKeepAliveServer(): Process
    {
        $server = new Process([\PHP_BINARY, __DIR__.'/Fixtures/keep-alive-server.php']);
        $server->start();
        $server->waitUntil(static fn ($type) => Process::OUT === $type);

        return $server;
    }

    /**
     * Runs $test with a curl that pretends to be older than 7.49, which added CURLOPT_CONNECT_TO.
     */
    private function withoutConnectTo(\Closure $test): void
    {
        $curlVersion = CurlClientState::$curlVersion ?? curl_version();
        CurlClientState::$curlVersion = ['version_number' => 0x073000] + $curlVersion;

        try {
            $test();
        } finally {
            CurlClientState::$curlVersion = $curlVersion;
        }
    }

    private function respondAndClose(string $method, string|array $reply, array $options = [], ?CurlHttpClient $client = null): ResponseInterface
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $replies = (array) $reply;
        $client ??= $this->getHttpClient(__FUNCTION__);
        $response = $client->request($method, 'http://'.stream_socket_get_name($server, false).'/', $options + ['body' => 'POST' === $method ? 'foo=bar' : '']);

        stream_set_blocking($server, false);
        $connection = false;
        $request = '';

        for ($i = 0; $i < 500; ++$i) {
            foreach ($client->stream($response, 0.01) as $chunk) {
                $this->assertTrue($chunk->isTimeout());
            }

            if (false === $connection) {
                $connection = @stream_socket_accept($server, 0);

                continue;
            }

            $request .= fread($connection, 8192);

            // read the whole request first, so that closing does not reset the connection
            if (false !== $end = strpos($request, "\r\n\r\n")) {
                $length = preg_match('/^Content-Length: (\d+)\r$/mi', $request, $m) ? (int) $m[1] : 0;

                if (\strlen($request) >= $end + 4 + $length) {
                    fwrite($connection, array_shift($replies));
                    fclose($connection);
                    if ($replies) {
                        $connection = false;
                        $request = '';

                        continue;
                    }

                    fclose($server);

                    return $response;
                }
            }
        }

        $this->fail('The request was not received.');
    }

    private static function skipIfNtlmIsNotSupported(): void
    {
        if (!(\CURL_VERSION_NTLM & curl_version()['features'])) {
            self::markTestSkipped('curl is not compiled with support for NTLM.');
        }
    }
}
