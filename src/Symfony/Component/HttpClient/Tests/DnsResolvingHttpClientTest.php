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
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\DnsResolvingHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\UriTemplateHttpClient;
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

    public function testResolverIsCalledOnRedirect()
    {
        $resolvedHosts = [];
        $responses = [
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/target']),
            function (string $method, string $url, array $options) {
                $this->assertSame('http://other.example.com/target', $url);
                $this->assertSame('10.0.0.2', $options['resolve']['other.example.com'] ?? null);

                return new MockResponse('Redirected');
            },
        ];

        $client = new DnsResolvingHttpClient(new MockHttpClient($responses), static function (string $host) use (&$resolvedHosts): ?string {
            $resolvedHosts[] = $host;

            return '10.0.0.'.\count($resolvedHosts);
        });
        $response = $client->request('GET', 'http://example.com/');

        $this->assertSame('Redirected', $response->getContent());
        $this->assertSame(['example.com', 'other.example.com'], $resolvedHosts);
    }

    public function testPostBecomesGetOnRedirect()
    {
        $responses = [
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://example.com/target']),
            function (string $method, string $url, array $options) {
                $this->assertSame('GET', $method);

                return new MockResponse('Redirected');
            },
        ];

        $client = new DnsResolvingHttpClient(new MockHttpClient($responses), static fn (string $host): ?string => '1.2.3.4');

        $this->assertSame('Redirected', $client->request('POST', 'http://example.com/', ['body' => 'foo'])->getContent());
    }

    public function testRedirectToAnotherOriginDropsDefaultCredentials()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null, $options['auth_ntlm'] ?? null];

            return match (\count($requests) % 3) {
                1 => new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://other.example.com/']),
                2 => new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://example.com/back']),
                default => new MockResponse('OK'),
            };
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions([
            'auth_basic' => 'foo:bar',
            'headers' => ['Cookie' => 'a=b'],
            'auth_ntlm' => 'foo:bar',
        ]), $resolver);
        $client->request('GET', 'https://example.com/')->getContent();

        $client = (new DnsResolvingHttpClient($mockClient, $resolver))->withOptions([
            'base_uri' => 'https://example.com/',
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
        ]);
        $client->request('GET', 'https://example.com/')->getContent();

        $this->assertSame([
            ['https://example.com/', 'Authorization: Basic Zm9vOmJhcg==', 'Cookie: a=b', 'foo:bar'],
            ['https://other.example.com/', null, null, null],
            ['https://example.com/back', 'Authorization: Basic Zm9vOmJhcg==', 'Cookie: a=b', 'foo:bar'],
            ['https://example.com/', 'Authorization: Bearer foo', 'Cookie: a=b', null],
            ['https://other.example.com/', null, null, null],
            ['https://example.com/back', 'Authorization: Bearer foo', 'Cookie: a=b', null],
        ], $requests);
    }

    public function testDecoratedClientAppliesItsDefaultOptions()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['cafile'] ?? null, $options['proxy'] ?? null, $options['timeout'], $options['max_redirects'], $options['normalized_headers']['accept']];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']) : new MockResponse('OK');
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

        $progress = false;
        $client = (new DnsResolvingHttpClient($mockClient, $resolver))->withOptions([
            'max_redirects' => 0,
            'user_data' => 'foo',
            'on_progress' => static function () use (&$progress) { $progress = true; },
        ]);
        $response = $client->request('GET', 'https://104.26.14.6/');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('foo', $response->getInfo('user_data'));
        $this->assertTrue($progress);

        $this->assertSame([
            ['https://104.26.14.6/', '/path/to/ca.pem', 'http://proxy.example:3128', 7.0, 0, ['Accept: application/json']],
            ['https://104.26.14.7/', '/path/to/ca.pem', 'http://proxy.example:3128', 7.0, 0, ['Accept: application/json']],
            ['https://104.26.14.6/', '/path/to/ca.pem', null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
            ['https://104.26.14.7/', null, null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
            ['https://104.26.14.6/', null, null, (float) \ini_get('default_socket_timeout'), 0, ['Accept: */*']],
        ], $requests);
    }

    public function testDecoratedClientAppliesItsDefaultMaxRedirects()
    {
        $requests = 0;
        $mockClient = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']);
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 0]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(1, $requests);

        $requests = 0;
        $client = new DnsResolvingHttpClient(ScopingHttpClient::forBaseUri($mockClient->withOptions(['max_redirects' => 0]), 'https://104.26.14.6/', ['max_redirects' => 2]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(3, $requests);

        $requests = 0;
        $client = (new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 0]), $resolver))->withOptions(['max_redirects' => 1]);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(2, $requests);

        $requests = 0;
        $client = new DnsResolvingHttpClient($mockClient->withOptions(['max_redirects' => 3]), $resolver);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 1])->getStatusCode());
        $this->assertSame(2, $requests);
    }

    public function testCrossOriginRedirectsCanBeDisabled()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://example.com/' === $url ? 'https://example.com/foo' : 'https://example.com:8443/']);
        });
        $client = new DnsResolvingHttpClient($mockClient, static fn (string $host): ?string => null);

        $response = $client->request('GET', 'https://example.com/', ['follow_cross_origin_redirects' => false]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com:8443/', $response->getInfo('redirect_url'));
        $this->assertSame(1, $response->getInfo('redirect_count'));
        $this->assertSame(['https://example.com/', 'https://example.com/foo'], $requests);
    }

    public function testRedirectsAreFollowedHereInFrontOfNoPrivateNetworkHttpClient()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['max_redirects'], $options['extra']['pre_connect_max_redirects'] ?? null, $options['resolve'] ?? []];

            return 1 === \count($requests) ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://other.example.com/']) : new MockResponse('OK');
        });
        $resolver = static fn (string $host): ?string => 'other.example.com' === $host ? '104.26.14.7' : '104.26.14.6';

        $client = new DnsResolvingHttpClient(new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 5])), $resolver);

        $this->assertSame('OK', $client->request('GET', 'http://example.com/')->getContent());
        $this->assertSame([
            ['http://example.com/', 0, null, ['example.com' => '104.26.14.6']],
            ['http://other.example.com/', 0, 0, ['example.com' => '104.26.14.6', 'other.example.com' => '104.26.14.7']],
        ], $requests);
    }

    public function testRedirectToAnotherOriginDropsDefaultCredentialsBehindOtherDecorators()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://other.example.com/']) : new MockResponse('OK');
        });
        $mockClient = $mockClient->withOptions([
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
        ]);

        $decorators = [
            new ScopingHttpClient($mockClient, ['https://other\.example\.com/' => []]),
            new CachingHttpClient($mockClient, new TagAwareAdapter(new ArrayAdapter())),
        ];

        foreach ($decorators as $decorator) {
            $client = new DnsResolvingHttpClient($decorator, static fn (string $host): ?string => null);
            $client->request('GET', 'https://example.com/', ['extra' => ['no_cache' => true]])->getContent();
        }

        $this->assertSame(array_merge(...array_fill(0, 2, [
            ['https://example.com/', 'Authorization: Bearer foo', 'Cookie: a=b'],
            ['https://other.example.com/', null, null],
        ])), $requests);
    }

    public function testRedirectTargetsAreNotExpandedAsUriTemplates()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return 1 === \count($requests) ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://other.example.com/{secret}']) : new MockResponse('OK');
        });
        $expander = static fn (string $url, array $vars): string => strtr($url, ['{secret}' => $vars['secret']]);
        $client = new DnsResolvingHttpClient(new UriTemplateHttpClient($mockClient, $expander, ['secret' => 'secret-token']), static fn (string $host): ?string => null);

        $client->request('GET', 'https://example.com/{secret}')->getContent();

        $this->assertSame(['https://example.com/secret-token', 'https://other.example.com/%7Bsecret%7D'], $requests);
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

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://example.com/same-origin']) : new MockResponse('OK');
        });
        $resolver = static fn (string $host): ?string => null;

        $client = new DnsResolvingHttpClient($mockClient->withOptions($defaultOptions), $resolver);
        $client->request('GET', 'https://example.com/', $options)->getContent();

        $client = (new DnsResolvingHttpClient($mockClient, $resolver))->withOptions($defaultOptions);
        $client->request('GET', 'https://example.com/', $options)->getContent();

        $this->assertSame(array_merge(...array_fill(0, 2, [
            ['https://example.com/', null, null],
            ['https://example.com/same-origin', null, null],
        ])), $requests);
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

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $resolver = new class implements ResetInterface {
            public array $resets = [];

            public function __invoke(string $host): ?string
            {
                return null;
            }

            public function reset(): void
            {
                $this->resets[] = \func_get_args();
            }
        };

        $client = new DnsResolvingHttpClient($inner = new ShutdownAwareClient(), $resolver);
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);
        $this->assertSame([[], []], $resolver->resets);
    }
}
