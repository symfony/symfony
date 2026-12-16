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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\DnsResolvingHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Contracts\Service\ResetInterface;

class DnsResolvingHttpClientTest extends TestCase
{
    public function testResolverIsCalledOnRequest()
    {
        $resolvedHosts = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('1.2.3.4', $options['resolve']['example.com'] ?? null);

            return new MockResponse('OK');
        });

        $client = new DnsResolvingHttpClient($mockClient, static function (string $host) use (&$resolvedHosts): ?string {
            $resolvedHosts[] = $host;

            return '1.2.3.4';
        });
        $response = $client->request('GET', 'http://example.com/');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('OK', $response->getContent());
        $this->assertSame(['example.com'], $resolvedHosts);
    }

    public function testResolverReturningNullFallsBackToTransport()
    {
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertArrayNotHasKey('example.com', $options['resolve']);

            return new MockResponse('OK');
        });

        $client = new DnsResolvingHttpClient($mockClient, static fn (string $host): ?string => null);

        $this->assertSame(200, $client->request('GET', 'http://example.com/')->getStatusCode());
    }

    public function testRedirectsNeedAClientThatSupportsPreConnectResolver()
    {
        $requests = [];
        $client = new DnsResolvingHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['max_redirects'], $options['extra']['pre_connect_max_redirects'], $options['extra']['pre_connect_resolver']('other.example.com')];

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/target']);
        }), static fn (string $host): ?string => 'other.example.com' === $host ? '10.0.0.2' : '10.0.0.1');

        $response = $client->request('GET', 'http://example.com/', ['max_redirects' => 3]);

        try {
            $response->getStatusCode();
            $this->fail(TransportException::class.' expected');
        } catch (TransportException $e) {
            $this->assertSame('The client decorated by "Symfony\Component\HttpClient\DnsResolvingHttpClient" must support the "pre_connect_resolver" option to follow the redirect to "http://other.example.com/target".', $e->getMessage());
        }

        $this->assertSame([['http://example.com/', 0, 3, '10.0.0.2']], $requests);
    }

    public function testRedirectsAreReturnedWhenTheyShouldNotBeFollowed()
    {
        $client = new DnsResolvingHttpClient(new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/target']),
            new MockResponse('', ['http_code' => 304]),
        ]), static fn (string $host): ?string => '10.0.0.1');

        $this->assertSame(302, $client->request('GET', 'http://example.com/', ['max_redirects' => 0])->getStatusCode());
        $this->assertSame(304, $client->request('GET', 'http://example.com/')->getStatusCode());
    }

    public function testRedirectsFollowedByTheClientAreReturnedAsIs()
    {
        $client = new DnsResolvingHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) {
            // Like the transports that support "pre_connect_resolver", call "pre_connect" before connecting
            $options['extra']['pre_connect']('10.0.0.1', 'example.com', 80, $url);

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/target', 'redirect_count' => 3]);
        }), static fn (string $host): ?string => '10.0.0.1');

        $response = $client->request('GET', 'http://example.com/', ['max_redirects' => 3]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(3, $response->getInfo('redirect_count'));
    }

    public function testRedirectsFollowedOnPooledConnectionsAreReturnedAsIs()
    {
        // AmpHttpClient doesn't call "pre_connect" when the connections come from the pool
        $client = new DnsResolvingHttpClient(new MockHttpClient(new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/target', 'redirect_count' => 3])), static fn (string $host): ?string => '10.0.0.1');

        $response = $client->request('GET', 'http://example.com/', ['max_redirects' => 3]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(3, $response->getInfo('redirect_count'));
    }

    public function testResolverOfTheOuterDecoratorComesFirst()
    {
        $resolved = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$resolved) {
            $resolved = array_map($options['extra']['pre_connect_resolver'], ['a.example.com', 'b.example.com', 'c.example.com']);

            return new MockResponse('OK');
        });
        $client = new DnsResolvingHttpClient($client, static fn (string $host): ?string => ['a.example.com' => '10.0.0.2', 'b.example.com' => '10.0.0.2'][$host] ?? null);
        $client = new DnsResolvingHttpClient($client, static fn (string $host): ?string => ['a.example.com' => '10.0.0.1'][$host] ?? null);

        $this->assertSame('OK', $client->request('GET', 'http://example.com/')->getContent());
        $this->assertSame(['10.0.0.1', '10.0.0.2', null], $resolved);
    }

    public function testDecoratedClientAppliesItsDefaultOptions()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['cafile'] ?? null, $options['proxy'] ?? null, $options['timeout'], $options['max_redirects'], $options['normalized_headers']['accept']];

            return new MockResponse('OK');
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions([
            'cafile' => '/path/to/ca.pem',
            'proxy' => 'http://proxy.example:3128',
            'timeout' => 7,
            'headers' => ['Accept' => 'application/json'],
        ]), $resolver);
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = new DnsResolvingHttpClient(ScopingHttpClient::forBaseUri($mockClient, 'https://104.26.14.6/', ['cafile' => '/path/to/ca.pem']), $resolver);
        $client->request('GET', 'https://104.26.14.6/')->getContent();
        $client->request('GET', 'https://104.26.14.7/')->getContent();

        $progress = false;
        $client = (new DnsResolvingHttpClient($mockClient, $resolver))->withOptions([
            'max_redirects' => 0,
            'user_data' => 'foo',
            'on_progress' => static function () use (&$progress) { $progress = true; },
        ]);
        $response = $client->request('GET', 'https://104.26.14.6/');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('foo', $response->getInfo('user_data'));
        $this->assertTrue($progress);

        $this->assertSame([
            ['https://104.26.14.6/', '/path/to/ca.pem', 'http://proxy.example:3128', 7.0, 0, ['Accept: application/json']],
            ['https://104.26.14.6/', '/path/to/ca.pem', null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
            ['https://104.26.14.7/', null, null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
            ['https://104.26.14.6/', null, null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
        ], $requests);
    }

    public function testDecoratedClientAppliesItsDefaultMaxRedirects()
    {
        $limits = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$limits) {
            // Like the transports that support "pre_connect_resolver", call "pre_connect" before connecting
            $options['extra']['pre_connect']('104.26.14.6', '104.26.14.6', 443, $url);
            $limits[] = [$options['max_redirects'], $options['extra']['pre_connect_max_redirects']];

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']);
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 0]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());

        $client = new DnsResolvingHttpClient(ScopingHttpClient::forBaseUri($mockClient->withOptions(['max_redirects' => 0]), 'https://104.26.14.6/', ['max_redirects' => 2]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());

        $client = (new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 0]), $resolver))->withOptions(['max_redirects' => 1]);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());

        $client = new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 3]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 1])->getStatusCode());
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());

        $this->assertSame([[0, 0], [0, 2], [0, 1], [0, 1], [0, 3]], $limits);

        $mockClient = new MockHttpClient(new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']));
        $client = new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 0]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
    }

    #[TestWith([['auth_basic' => 'foo:bar'], ['auth_basic' => null]])]
    #[TestWith([['auth_bearer' => 'foo'], ['auth_bearer' => null]])]
    #[TestWith([['headers' => ['Authorization' => 'Bearer foo']], ['headers' => ['Authorization' => []]]])]
    #[TestWith([['headers' => ['Cookie' => 'a=b']], ['headers' => ['Cookie' => null]]])]
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return new MockResponse('OK');
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions($defaultOptions), $resolver);
        $client->request('GET', 'https://example.com/', $options)->getContent();

        $client = (new DnsResolvingHttpClient($mockClient, $resolver))->withOptions($defaultOptions);
        $client->request('GET', 'https://example.com/', $options)->getContent();

        $this->assertSame(array_fill(0, 2, ['https://example.com/', null, null]), $requests);
    }

    #[TestWith(['http://93.184.216.34/'])]
    #[TestWith(['http://[2606:2800:220:1:248:1893:25c8:1946]/'])]
    public function testIpHostsAreNotResolved(string $url)
    {
        $resolverCalled = false;
        $client = new DnsResolvingHttpClient(new MockHttpClient(new MockResponse('OK')), static function () use (&$resolverCalled): ?string {
            $resolverCalled = true;

            return null;
        });

        $this->assertSame(200, $client->request('GET', $url)->getStatusCode());
        $this->assertFalse($resolverCalled);
    }

    public function testExplicitResolveOptionIsNotOverridden()
    {
        $resolverCalled = false;
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('5.5.5.5', $options['resolve']['example.com'] ?? null);

            return new MockResponse('OK');
        });

        $client = new DnsResolvingHttpClient($mockClient, static function () use (&$resolverCalled): ?string {
            $resolverCalled = true;

            return '9.9.9.9';
        });
        $client->request('GET', 'http://example.com/', ['resolve' => ['example.com' => '5.5.5.5']]);

        $this->assertFalse($resolverCalled);
    }

    public function testWithOptions()
    {
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('1.2.3.4', $options['resolve']['example.com'] ?? null);
            $this->assertContains('x-foo: bar', $options['headers']);

            return new MockResponse('OK');
        });

        $client = (new DnsResolvingHttpClient($mockClient, static fn (string $host): ?string => '1.2.3.4'))
            ->withOptions(['headers' => ['x-foo' => 'bar']]);

        $this->assertSame(200, $client->request('GET', 'http://example.com/')->getStatusCode());
    }

    public function testWithOptionsKeepsTheQueryOfPreviousCalls()
    {
        $client = (new DnsResolvingHttpClient(new MockHttpClient(), static fn (string $host): ?string => '1.2.3.4'))->withOptions(['base_uri' => 'http://example.com/', 'query' => ['a' => 'a', 'b' => 'b']]);
        $client = $client->withOptions(['query' => ['b' => 'c']])->withOptions(['timeout' => 5]);

        $this->assertSame('http://example.com/foo?b=c&a=a', $client->request('GET', 'foo')->getInfo('url'));
    }

    public function testResetIsForwardedToResolver()
    {
        $resolver = new class implements ResetInterface {
            public int $resetCount = 0;

            public function __invoke(string $host): ?string
            {
                return null;
            }

            public function reset(): void
            {
                ++$this->resetCount;
            }
        };

        $client = new DnsResolvingHttpClient(new MockHttpClient(), $resolver);
        $client->reset();

        $this->assertSame(1, $resolver->resetCount);
    }
}
