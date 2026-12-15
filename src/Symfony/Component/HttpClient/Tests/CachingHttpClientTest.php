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
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class CachingHttpClientTest extends TestCase
{
    public function testRequestHeaders()
    {
        $options = [
            'headers' => [
                'Application-Name' => 'test1234',
                'Test-Name-Header' => 'test12345',
            ],
        ];

        $mockClient = new MockHttpClient();
        $store = new Store(sys_get_temp_dir().'/sf_http_cache');
        $client = new CachingHttpClient($mockClient, $store, $options);

        $response = $client->request('GET', 'http://example.com/foo-bar');

        rmdir(sys_get_temp_dir().'/sf_http_cache');
        self::assertInstanceOf(MockResponse::class, $response);
        self::assertSame($response->getRequestOptions()['normalized_headers']['application-name'][0], 'Application-Name: test1234');
        self::assertSame($response->getRequestOptions()['normalized_headers']['test-name-header'][0], 'Test-Name-Header: test12345');
    }

    public function testDoesNotEvaluateResponseBody()
    {
        $body = file_get_contents(__DIR__.'/Fixtures/assertion_failure.php');
        $response = $this->runRequest(new MockResponse($body, ['response_headers' => ['X-Body-Eval' => true]]));
        $headers = $response->getHeaders();

        $this->assertSame($body, $response->getContent());
        $this->assertArrayNotHasKey('x-body-eval', $headers);
    }

    public function testDoesNotIncludeFile()
    {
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
        $response = $this->runRequest(new MockResponse(
            'test', [
            'response_headers' => [
                'X-Content-Digest' => 'some-hash',
            ],
        ]));
        $headers = $response->getHeaders();

        $this->assertArrayNotHasKey('x-content-digest', $headers);
    }

    /**
     * @dataProvider provideClearedCredentials
     */
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return new MockResponse();
        });

        $client = new CachingHttpClient($mockClient->withOptions($defaultOptions), $this->createMock(StoreInterface::class));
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

    public function testDefaultOptionsOfTheDecoratedClientApply()
    {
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

        $client = new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http_cache'));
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
        $requestOptions = null;
        $mockClient = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        }))->withOptions(['max_duration' => 2.5, 'proxy' => 'http://proxy.example.com:3128']);

        $client = new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http_cache'), ['max_duration' => 5.5]);
        $client->request('GET', 'http://example.com/foo-bar')->getContent();

        $this->assertSame(5.5, $requestOptions['max_duration']);
        $this->assertSame('http://proxy.example.com:3128', $requestOptions['proxy']);
    }

    public function testOptionsSetWithWithOptionsReachTheDecoratedClient()
    {
        $requestOptions = null;
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestOptions) {
            $requestOptions = $options;

            return new MockResponse();
        });

        $client = (new CachingHttpClient($mockClient, new Store(sys_get_temp_dir().'/sf_http_cache'), ['max_duration' => 5.5]))->withOptions([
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

    private function runRequest(MockResponse $mockResponse): ResponseInterface
    {
        $mockClient = new MockHttpClient($mockResponse);

        $store = new Store(sys_get_temp_dir().'/sf_http_cache');
        $client = new CachingHttpClient($mockClient, $store);

        $response = $client->request('GET', 'http://test');

        return $response;
    }
}
