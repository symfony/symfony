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
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[IgnoreDeprecations]
#[Group('legacy')]
class LegacyCachingHttpClientTest extends TestCase
{
    public function testRequestHeaders()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $options = [
            'headers' => [
                'Application-Name' => 'test1234',
                'Test-Name-Header' => 'test12345',
            ],
        ];

        $mockClient = new MockHttpClient();
        $store = new Store(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__));
        $client = new CachingHttpClient($mockClient, $store, $options);

        $response = $client->request('GET', 'http://example.com/foo-bar');

        rmdir(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__));
        self::assertInstanceOf(MockResponse::class, $response);
        self::assertSame($response->getRequestOptions()['normalized_headers']['application-name'][0], 'Application-Name: test1234');
        self::assertSame($response->getRequestOptions()['normalized_headers']['test-name-header'][0], 'Test-Name-Header: test12345');
    }

    public function testDefaultOptionsOfTheDecoratedClientApply()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $requestOptions = null;
        $mockClient = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        }))->withOptions([
            'max_redirects' => 0,
            'max_duration' => 2.5,
            'proxy' => 'http://proxy.example.com:3128',
            'peer_fingerprint' => ['pin-sha256' => ['AAAA']],
        ]);

        $client = new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__)));
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame(2.5, $requestOptions['max_duration']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['pin-sha256' => ['AAAA']], $requestOptions['peer_fingerprint']);

        $client->request('POST', 'http://example.com/foo-bar', ['max_redirects' => 3, 'body' => 'foo'])->getContent();

        $this->assertSame(3, $requestOptions['max_redirects']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
    }

    public function testOptionsGivenToTheConstructorOverrideTheOnesOfTheDecoratedClient()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $requestOptions = null;
        $mockClient = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        }))->withOptions(['max_duration' => 2.5, 'proxy' => 'http://proxy.example.com:3128']);

        $client = new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__)), ['max_duration' => 5.5]);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(5.5, $requestOptions['max_duration']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
    }

    public function testOptionsSetWithWithOptionsReachTheDecoratedClient()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $requestOptions = null;
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        });

        $client = (new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__)), ['max_duration' => 5.5]))->withOptions([
            'max_redirects' => 0,
            'proxy' => 'http://proxy.example.com:3128',
            'peer_fingerprint' => ['pin-sha256' => ['AAAA']],
        ]);

        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame(5.5, $requestOptions['max_duration']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['pin-sha256' => ['AAAA']], $requestOptions['peer_fingerprint']);

        $client->request('POST', 'http://example.com/foo-bar', ['body' => 'foo'])->getContent();

        $this->assertSame(0, $requestOptions['max_redirects']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
        $this->assertSame(['pin-sha256' => ['AAAA']], $requestOptions['peer_fingerprint']);
    }

    public function testOverridesDefaultsAndKeepsMultipleHeaderValues()
    {
        $capturedHeaders = null;

        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedHeaders) {
            $capturedHeaders = $options['normalized_headers'];

            return new MockResponse();
        });

        $cacheDir = sys_get_temp_dir().'/sf_http_cache_'.uniqid('', true);
        $store = new Store($cacheDir);
        $client = new CachingHttpClient($mockClient, $store);

        try {
            $client->request('GET', 'https://example.com/foo', [
                'headers' => [
                    'Accept-Language' => ['de', 'fr'],
                ],
            ]);
        } finally {
            $this->removeDir($cacheDir);
        }

        self::assertNotNull($capturedHeaders);
        self::assertSame([
            'accept-language: de',
            'accept-language: fr',
        ], $capturedHeaders['accept-language']);
    }

    public function testDoesNotEvaluateResponseBody()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $body = file_get_contents(__DIR__.'/Fixtures/assertion_failure.php');
        $response = $this->runRequest(new MockResponse($body, ['response_headers' => ['X-Body-Eval' => true]]));
        $headers = $response->getHeaders();

        $this->assertSame($body, $response->getContent());
        $this->assertArrayNotHasKey('x-body-eval', $headers);
    }

    public function testDoesNotIncludeFile()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $file = __DIR__.'/Fixtures/assertion_failure.php';

        $response = $this->runRequest(new MockResponse(
            'test', ['response_headers' => [
                'X-Body-Eval' => true,
                'X-Body-File' => $file,
            ]]
        ));
        $headers = $response->getHeaders();

        $this->assertSame('test', $response->getContent());
        $this->assertArrayNotHasKey('x-body-eval', $headers);
        $this->assertArrayNotHasKey('x-body-file', $headers);
    }

    public function testDoesNotReadFile()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $file = __DIR__.'/Fixtures/assertion_failure.php';

        $response = $this->runRequest(new MockResponse(
            'test', ['response_headers' => [
                'X-Body-File' => $file,
            ]]
        ));
        $headers = $response->getHeaders();

        $this->assertSame('test', $response->getContent());
        $this->assertArrayNotHasKey('x-body-file', $headers);
    }

    public function testRemovesXContentDigest()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $response = $this->runRequest(new MockResponse(
            'test', [
                'response_headers' => [
                    'X-Content-Digest' => 'some-hash',
                ],
            ]));
        $headers = $response->getHeaders();

        $this->assertArrayNotHasKey('x-content-digest', $headers);
    }

    public function testTrustedHostsDoNotAlterRequestedUrls()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $requestedUrls = [];

        $mockClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrls) {
            $requestedUrls[] = $url;

            return new MockResponse('hello', ['response_headers' => ['Cache-Control' => 'public, max-age=60']]);
        });

        $cacheDir = sys_get_temp_dir().'/sf_http_cache_'.uniqid('', true);
        $client = new CachingHttpClient($mockClient, new Store($cacheDir));

        Request::setTrustedHosts(['^example\.org$']);

        try {
            $first = $client->request('GET', 'https://example.com/foo')->getContent();
            $second = $client->request('GET', 'https://example.com/foo')->getContent();
        } finally {
            Request::setTrustedHosts([]);
            $this->removeDir($cacheDir);
        }

        self::assertSame(['https://example.com/foo'], $requestedUrls);
        self::assertSame('hello', $first);
        self::assertSame('hello', $second);
    }

    public function testWithOptions()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $mockClient = new MockHttpClient(static fn (string $method, string $url, array $options) => new MockResponse(
            $options['normalized_headers']['authorization'][0] ?? 'anonymous',
            ['response_headers' => ['Cache-Control' => 'max-age=60']],
        ));

        $cacheDir = sys_get_temp_dir().'/sf_http_cache_'.uniqid('', true);
        $client = new CachingHttpClient($mockClient, new Store($cacheDir));

        try {
            $alice = $client->withOptions(['auth_bearer' => 'alice'])->request('GET', 'https://example.com/foo')->getContent();
            $bob = $client->withOptions(['auth_bearer' => 'bob'])->request('GET', 'https://example.com/foo')->getContent();
            $anonymous = $client->request('GET', 'https://example.com/foo')->getContent();
        } finally {
            $this->removeDir($cacheDir);
        }

        self::assertSame('authorization: Bearer alice', $alice);
        self::assertSame('authorization: Bearer bob', $bob);
        self::assertSame('anonymous', $anonymous);
    }

    public function testWithNtlmCredentials()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $mockClient = new MockHttpClient(static fn (string $method, string $url, array $options) => new MockResponse(
            $options['auth_ntlm'] ?? 'anonymous',
            ['response_headers' => ['Cache-Control' => 'max-age=60']],
        ));

        $cacheDir = sys_get_temp_dir().'/sf_http_cache_'.uniqid('', true);
        $client = new CachingHttpClient($mockClient, new Store($cacheDir));

        try {
            $alice = $client->withOptions(['auth_ntlm' => 'alice:secret'])->request('GET', 'https://example.com/foo')->getContent();
            $bob = $client->withOptions(['auth_ntlm' => 'bob:secret'])->request('GET', 'https://example.com/foo')->getContent();
            $anonymous = $client->request('GET', 'https://example.com/foo')->getContent();
        } finally {
            $this->removeDir($cacheDir);
        }

        self::assertSame('alice:secret', $alice);
        self::assertSame('bob:secret', $bob);
        self::assertSame('anonymous', $anonymous);
    }

    #[DataProvider('provideClearedCredentials')]
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $this->expectUserDeprecationMessage('Since symfony/http-client 7.4: Passing a "Symfony\Component\HttpKernel\HttpCache\StoreInterface" as constructor\'s 2nd argument of "Symfony\Component\HttpClient\CachingHttpClient" is deprecated, "Symfony\Contracts\Cache\TagAwareCacheInterface" expected.');

        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return new MockResponse();
        });

        $client = new CachingHttpClient($mockClient->withOptions($defaultOptions), $this->createStub(StoreInterface::class));
        $client->request('GET', 'http://example.com/foo-bar', $options)->getContent();
        $client->request('GET', 'http://example.com/foo-bar', $options + ['extra' => ['no_cache' => true]])->getContent();

        $this->assertSame([[null, null], [null, null]], $requests);
    }

    public static function provideClearedCredentials(): iterable
    {
        yield 'auth_basic' => [['auth_basic' => 'foo:bar'], ['auth_basic' => null]];
        yield 'auth_bearer' => [['auth_bearer' => 'foo'], ['auth_bearer' => null]];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer foo']], ['headers' => ['Authorization' => []]]];
        yield 'Cookie header' => [['headers' => ['Cookie' => 'a=b']], ['headers' => ['Cookie' => []]]];
    }

    private function runRequest(MockResponse $mockResponse): ResponseInterface
    {
        $mockClient = new MockHttpClient($mockResponse);

        $store = new Store(sys_get_temp_dir().'/sf_http-client_'.hash('xxh32', __FILE__));
        $client = new CachingHttpClient($mockClient, $store);

        $response = $client->request('GET', 'http://test');

        return $response;
    }

    private function removeDir(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}
