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
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\DnsResolvingHttpClient;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;
use Symfony\Component\HttpClient\UriTemplateHttpClient;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class NoPrivateNetworkHttpClientTest extends TestCase
{
    use TestServerPortTrait;

    public static function getExcludeIpData(): array
    {
        return [
            // private
            ['0.0.0.1',     null,          true],
            ['169.254.0.1', null,          true],
            ['127.0.0.1',   null,          true],
            ['240.0.0.1',   null,          true],
            ['10.0.0.1',    null,          true],
            ['172.16.0.1',  null,          true],
            ['192.168.0.1', null,          true],
            ['::1',         null,          true],
            ['::ffff:0:1',  null,          true],
            ['fe80::1',     null,          true],
            ['fc00::1',     null,          true],
            ['fd00::1',     null,          true],
            ['10.0.0.1',    '10.0.0.0/24', true],
            ['10.0.0.1',    '10.0.0.1',    true],
            ['fc00::1',     'fc00::1/120', true],
            ['fc00::1',     'fc00::1',     true],
            ['::ffff:127.0.0.1', ['127.0.0.0/8', '::1/128'], true],
            ['::ffff:7f00:1',    ['127.0.0.0/8', '::1/128'], true],

            ['172.16.0.1',  ['10.0.0.0/8', '192.168.0.0/16'], false],
            ['fc00::1',     ['fe80::/10', '::ffff:0:0/96'],   false],
            ['::ffff:172.16.0.1', ['127.0.0.0/8', '::1/128'], false],

            // public
            ['104.26.14.6',            null,                false],
            ['104.26.14.6',            '104.26.14.0/24',    true],
            ['2606:4700:20::681a:e06', null,                false],
            ['2606:4700:20::681a:e06', '2606:4700:20::/43', true],
        ];
    }

    public static function getExcludeHostData(): iterable
    {
        yield from self::getExcludeIpData();

        // no ipv4/ipv6 at all
        yield ['2606:4700:20::681a:e06', '::/0',      true];
        yield ['104.26.14.6',            '0.0.0.0/0', true];

        // weird scenarios (e.g.: when trying to match ipv4 address on ipv6 subnet)
        yield ['10.0.0.1', 'fc00::/7',   true];
        yield ['fc00::1',  '10.0.0.0/8', true];
        yield ['::ffff:10.0.0.1',    'fc00::/7',              true];
        yield ['::ffff:104.26.14.6', ['fc00::/7', '::1/128'], true];
    }

    #[DataProvider('getExcludeIpData')]
    #[Group('dns-sensitive')]
    public function testExcludeByIp(string $ipAddr, $subnets, bool $mustThrow)
    {
        $host = strtr($ipAddr, '.:', '--');
        DnsMock::withMockedHosts([
            $host => [
                str_contains($ipAddr, ':') ? [
                    'type' => 'AAAA',
                    'ipv6' => '3706:5700:20::ac43:4826',
                ] : [
                    'type' => 'A',
                    'ip' => '105.26.14.6',
                ],
            ],
        ]);

        $content = 'foo';
        $url = \sprintf('http://%s/', $host);

        if ($mustThrow) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(\sprintf('IP "%s" is blocked for "%s".', $ipAddr, $url));
        }

        $previousHttpClient = $this->getMockHttpClient($ipAddr, $content);
        $client = new NoPrivateNetworkHttpClient($previousHttpClient, $subnets);
        $response = $client->request('GET', $url);

        if (!$mustThrow) {
            $this->assertEquals($content, $response->getContent());
            $this->assertEquals(200, $response->getStatusCode());
        }
    }

    #[DataProvider('getExcludeHostData')]
    #[Group('dns-sensitive')]
    public function testExcludeByHost(string $ipAddr, $subnets, bool $mustThrow)
    {
        $host = strtr($ipAddr, '.:', '--');
        DnsMock::withMockedHosts([
            $host => [
                str_contains($ipAddr, ':') ? [
                    'type' => 'AAAA',
                    'ipv6' => $ipAddr,
                ] : [
                    'type' => 'A',
                    'ip' => $ipAddr,
                ],
            ],
        ]);

        $content = 'foo';
        $url = \sprintf('http://%s/', $host);

        if ($mustThrow) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(\sprintf('Host "%s" is blocked for "%s".', $host, $url));
        }

        $previousHttpClient = $this->getMockHttpClient($ipAddr, $content);
        $client = new NoPrivateNetworkHttpClient($previousHttpClient, $subnets);
        $response = $client->request('GET', $url);

        if (!$mustThrow) {
            $this->assertEquals($content, $response->getContent());
            $this->assertEquals(200, $response->getStatusCode());
        }
    }

    public static function getAllowListData(): iterable
    {
        // private IPs that match the allow-list -> request is allowed
        yield 'private IPv4 explicitly allowed (single IP)' => ['10.0.0.1', null,                  '10.0.0.1',         false];
        yield 'private IPv4 explicitly allowed (CIDR)' => ['10.0.0.42', null,                 '10.0.0.0/24',      false];
        yield 'private IPv4 explicitly allowed (array)' => ['10.0.0.1', null,                  ['10.0.0.1'],       false];
        yield 'private IPv6 explicitly allowed (single IP)' => ['fc00::1',  null,                  'fc00::1',          false];
        yield 'private IPv6 explicitly allowed (CIDR)' => ['fc00::1',  null,                  'fc00::/7',         false];

        // private IPs that don't match the allow-list -> request is still blocked
        yield 'private IPv4 not in allow-list still blocked' => ['10.0.0.1', null,                  '192.168.0.0/24',   true];
        yield 'private IPv6 not in allow-list still blocked' => ['fc00::1',  null,                  'fd00::/8',         true];

        // allow-list combined with a custom $subnets list
        yield 'private IPv4 allowed via allow-list against custom subnets' => ['10.0.0.1', '10.0.0.0/8',          '10.0.0.1',         false];
        yield 'public IPv4 keeps being allowed regardless of allow-list' => ['104.26.14.6', null,               '10.0.0.0/8',       false];
        yield 'IPv6 still blocked by IPv4 subnets despite an IPv6 allow-list entry' => ['::1',      '10.0.0.0/8',          'fd00::1',          true];
    }

    #[DataProvider('getAllowListData')]
    #[Group('dns-sensitive')]
    public function testAllowList(string $ipAddr, string|array|null $subnets, string|array $allowList, bool $mustThrow)
    {
        $host = strtr($ipAddr, '.:', '--');
        DnsMock::withMockedHosts([
            $host => [
                str_contains($ipAddr, ':') ? [
                    'type' => 'AAAA',
                    'ipv6' => $ipAddr,
                ] : [
                    'type' => 'A',
                    'ip' => $ipAddr,
                ],
            ],
        ]);

        $content = 'foo';
        $url = \sprintf('http://%s/', $host);

        if ($mustThrow) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(\sprintf('Host "%s" is blocked for "%s".', $host, $url));
        }

        $previousHttpClient = $this->getMockHttpClient($ipAddr, $content);
        $client = new NoPrivateNetworkHttpClient($previousHttpClient, $subnets, $allowList);
        $response = $client->request('GET', $url);

        if (!$mustThrow) {
            $this->assertEquals($content, $response->getContent());
            $this->assertEquals(200, $response->getStatusCode());
        }
    }

    public static function getAllowListAddressFamilyData(): iterable
    {
        yield ['fd00::1', '10.0.0.0/8', 'fd00::1', false];
        yield ['::1', '10.0.0.0/8', 'fd00::1', true];
        yield ['2606:4700:20::681a:e06', '10.0.0.0/8', 'fd00::1', true];
        yield ['10.0.0.1', 'fc00::/7', '10.0.0.1', false];
        yield ['127.0.0.1', 'fc00::/7', '10.0.0.1', true];
    }

    #[DataProvider('getAllowListAddressFamilyData')]
    public function testAllowListDoesNotLetItsAddressFamilyThrough(string $ipAddr, string $subnets, string $allowList, bool $mustThrow)
    {
        $host = str_contains($ipAddr, ':') ? '['.$ipAddr.']' : $ipAddr;
        $url = \sprintf('http://%s/', $host);

        if ($mustThrow) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage(\sprintf('Host "%s" is blocked for "%s".', $host, $url));
        }

        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(), $subnets, $allowList);

        $this->assertSame(200, $client->request('GET', $url)->getStatusCode());
    }

    #[Group('dns-sensitive')]
    public function testFirstAddressThatIsNotBlockedIsUsed()
    {
        TestHttpServer::start();
        DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '10.0.0.5'], ['type' => 'A', 'ip' => '127.0.0.1']]]);

        $clients = ['native' => new NativeHttpClient()];
        if (\extension_loaded('curl')) {
            $clients['curl'] = new CurlHttpClient();
        }

        foreach ($clients as $type => $client) {
            $client = new NoPrivateNetworkHttpClient($client, '10.0.0.0/8');

            $this->assertSame(200, $client->request('GET', 'http://example.com:'.self::port().'/')->getStatusCode(), $type);
        }
    }

    #[Group('dns-sensitive')]
    public function testResolvedHostIsRememberedWhileAResponseIsOpen()
    {
        TestHttpServer::start();

        $clients = ['native' => new NativeHttpClient()];
        if (\extension_loaded('curl')) {
            $clients['curl'] = new CurlHttpClient();
        }

        foreach ($clients as $type => $client) {
            $client = new NoPrivateNetworkHttpClient($client, '10.0.0.0/8');

            DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '127.0.0.1']]]);
            $response = $client->request('GET', 'http://example.com:'.self::port().'/');
            $this->assertSame(200, $response->getStatusCode(), $type);

            DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '10.0.0.5']]]);
            $this->assertSame(200, $client->request('GET', 'http://example.com:'.self::port().'/')->getStatusCode(), $type);
        }
    }

    #[Group('dns-sensitive')]
    public function testHostThatDoesNotResolve()
    {
        DnsMock::withMockedHosts([]);
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not resolve host "symfony.invalid".');

        $client->request('GET', 'http://symfony.invalid/');
    }

    #[Group('dns-sensitive')]
    public function testIpv6AddressIsUsedWhenOnlyIpv6SubnetsAreGiven()
    {
        if (!\defined('STREAM_PF_INET6')) {
            $this->markTestSkipped('IPv6 is not supported.');
        }

        DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '104.26.14.6'], ['type' => 'AAAA', 'ipv6' => '2606:4700::6810:e06']]]);

        $ips = [];
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse('foo')), 'fc00::/7');
        $response = $client->request('GET', 'http://example.com/', ['extra' => ['pre_connect' => static function (string $ip) use (&$ips) {
            $ips[] = $ip;
        }]]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['2606:4700::6810:e06'], $ips);
    }

    #[DataProvider('getIpv4MappedRequestData')]
    public function testIpv4MappedAddressIsCheckedAgainstCustomIpv4Subnets(string $url, array $options, string $message)
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://[::ffff:127.0.0.1]/']),
            new MockResponse('internal'),
        ]), ['10.0.0.0/8', '127.0.0.0/8', 'fc00::/7', '::1/128']);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($message);

        $client->request('GET', $url, $options)->getContent();
    }

    public static function getIpv4MappedRequestData(): iterable
    {
        yield 'url' => ['http://[::ffff:127.0.0.1]/', [], 'Host "[::ffff:127.0.0.1]" is blocked for "http://[::ffff:127.0.0.1]/".'];
        yield 'resolve option' => ['http://example.com/', ['resolve' => ['example.com' => '::ffff:127.0.0.1']], 'Host "example.com" is blocked for "http://example.com/".'];
        yield 'redirect' => ['http://104.26.14.6/', [], 'Host "[::ffff:127.0.0.1]" is blocked for "http://[::ffff:127.0.0.1]/".'];
    }

    public function testCustomOnProgressCallback()
    {
        $ipAddr = '104.26.14.6';
        $url = \sprintf('http://%s/', $ipAddr);
        $content = 'foo';

        $executionCount = 0;
        $customCallback = static function (int $dlNow, int $dlSize, array $info) use (&$executionCount): void {
            ++$executionCount;
        };

        $previousHttpClient = $this->getMockHttpClient($ipAddr, $content);
        $client = new NoPrivateNetworkHttpClient($previousHttpClient);
        $response = $client->request('GET', $url, ['on_progress' => $customCallback]);

        $this->assertEquals(1, $executionCount);
        $this->assertEquals($content, $response->getContent());
        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testNonCallableOnProgressCallback()
    {
        $ipAddr = '104.26.14.6';
        $url = \sprintf('http://%s/', $ipAddr);
        $customCallback = \sprintf('cb_%s', microtime(true));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "on_progress" must be callable, "string" given.');

        $client = new NoPrivateNetworkHttpClient(new MockHttpClient());
        $client->request('GET', $url, ['on_progress' => $customCallback]);
    }

    #[RequiresPhpExtension('openssl')]
    public function testRedirectFromHttpsToHttpIsNotFollowed()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '10.0.0.0/8');

        $response = $client->request('GET', 'https://127.0.0.1:'.self::port(8059).'/', [
            'verify_peer' => false,
            'verify_host' => false,
        ]);

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://127.0.0.1:'.self::port(8059).'/', $response->getInfo('url'));
        $this->assertSame('http://127.0.0.1:'.self::port(8059).'/', $response->getInfo('redirect_url'));
    }

    #[RequiresPhpExtension('openssl')]
    public function testRedirectToADifferentSchemeDropsCredentials()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '10.0.0.0/8');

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

    #[RequiresPhpExtension('openssl')]
    public function testRedirectToADifferentSchemeDropsTheDefaultCredentialsOfTheDecoratedClient()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient([
            'base_uri' => 'http://127.0.0.1:'.self::port(8059).'/',
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b', 'X-Custom' => 'kept'],
        ]), '10.0.0.0/8');

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port(8059).'/upgrade', [
            'verify_peer' => false,
            'verify_host' => false,
        ]);
        $headers = $response->toArray();

        $this->assertSame('https://127.0.0.1:'.self::port(8059).'/echo', $response->getInfo('url'));
        $this->assertSame('kept', $headers['x-custom']);
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('cookie', $headers);
    }

    public function testRedirectToAnotherOriginDropsDefaultCredentials()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null, $options['auth_ntlm'] ?? null];

            switch (\count($requests) % 4) {
                case 1: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/same-origin']);
                case 2: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/other-origin']);
                case 3: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/back']);
                default: return new MockResponse('OK');
            }
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions([
            'base_uri' => 'https://104.26.14.6/',
            'auth_basic' => 'foo:bar',
            'headers' => ['Cookie' => 'a=b'],
            'auth_ntlm' => 'foo:bar',
        ]));
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = (new NoPrivateNetworkHttpClient($mockClient))->withOptions([
            'base_uri' => 'https://104.26.14.6/',
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
        ]);
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = new NoPrivateNetworkHttpClient(new TraceableHttpClient($mockClient->withOptions(['base_uri' => 'https://104.26.14.6/', 'headers' => ['Authorization' => 'Bearer foo']])));
        $client->request('GET', 'https://104.26.14.6/', ['auth_ntlm' => 'foo:bar'])->getContent();

        $this->assertSame([
            ['https://104.26.14.6/', 'Authorization: Basic Zm9vOmJhcg==', 'Cookie: a=b', 'foo:bar'],
            ['https://104.26.14.6/same-origin', 'Authorization: Basic Zm9vOmJhcg==', 'Cookie: a=b', 'foo:bar'],
            ['https://104.26.14.7/other-origin', null, null, null],
            ['https://104.26.14.6/back', 'Authorization: Basic Zm9vOmJhcg==', 'Cookie: a=b', 'foo:bar'],
            ['https://104.26.14.6/', 'Authorization: Bearer foo', 'Cookie: a=b', null],
            ['https://104.26.14.6/same-origin', 'Authorization: Bearer foo', 'Cookie: a=b', null],
            ['https://104.26.14.7/other-origin', null, null, null],
            ['https://104.26.14.6/back', 'Authorization: Bearer foo', 'Cookie: a=b', null],
            ['https://104.26.14.6/', 'Authorization: Bearer foo', null, 'foo:bar'],
            ['https://104.26.14.6/same-origin', 'Authorization: Bearer foo', null, 'foo:bar'],
            ['https://104.26.14.7/other-origin', null, null, null],
            ['https://104.26.14.6/back', 'Authorization: Bearer foo', null, 'foo:bar'],
        ], $requests);
    }

    public function testRedirectToAnotherOriginDropsDefaultCredentialsBehindOtherDecorators()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null, $options['auth_ntlm'] ?? null];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/other-origin']) : new MockResponse('OK');
        });
        $mockClient = $mockClient->withOptions([
            'base_uri' => 'https://104.26.14.6/',
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
            'auth_ntlm' => 'foo:bar',
        ]);

        $decorators = [
            new ScopingHttpClient($mockClient, ['https://104\.26\.14\.7/' => ['headers' => ['X-Scope' => 'b']]]),
            new CachingHttpClient($mockClient, new TagAwareAdapter(new ArrayAdapter())),
            new NoPrivateNetworkHttpClient($mockClient),
            new NoPrivateNetworkHttpClient(new ScopingHttpClient($mockClient, ['https://104\.26\.14\.7/' => []])),
            new DnsResolvingHttpClient($mockClient, static fn (string $host): ?string => null),
        ];

        foreach ($decorators as $decorator) {
            $client = new NoPrivateNetworkHttpClient($decorator);
            $client->request('GET', 'https://104.26.14.6/', ['extra' => ['no_cache' => true]])->getContent();
        }

        $this->assertSame(array_merge(...array_fill(0, 5, [
            ['https://104.26.14.6/', 'Authorization: Bearer foo', 'Cookie: a=b', 'foo:bar'],
            ['https://104.26.14.7/other-origin', null, null, null],
        ])), $requests);
    }

    public function testWithOptionsKeepsTheQueryOfPreviousCalls()
    {
        $client = (new NoPrivateNetworkHttpClient(new MockHttpClient()))->withOptions(['base_uri' => 'https://104.26.14.6/', 'query' => ['a' => 'a', 'b' => 'b']]);
        $client = $client->withOptions(['query' => ['b' => 'c']])->withOptions(['timeout' => 5]);

        $this->assertSame('https://104.26.14.6/foo?b=c&a=a', $client->request('GET', 'foo')->getInfo('url'));
    }

    #[DataProvider('provideClearedCredentials')]
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/same-origin']) : new MockResponse('OK');
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions($defaultOptions));
        $client->request('GET', 'https://104.26.14.6/', $options)->getContent();

        $client = (new NoPrivateNetworkHttpClient($mockClient))->withOptions($defaultOptions);
        $client->request('GET', 'https://104.26.14.6/', $options)->getContent();

        $this->assertSame(array_merge(...array_fill(0, 2, [
            ['https://104.26.14.6/', null, null],
            ['https://104.26.14.6/same-origin', null, null],
        ])), $requests);
    }

    public static function provideClearedCredentials(): iterable
    {
        yield 'auth_basic' => [['auth_basic' => 'foo:bar'], ['auth_basic' => null]];
        yield 'auth_bearer' => [['auth_bearer' => 'foo'], ['auth_bearer' => null]];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer foo']], ['headers' => ['Authorization' => []]]];
        yield 'Cookie header' => [['headers' => ['Cookie' => 'a=b']], ['headers' => ['Cookie' => null]]];
    }

    public function testRedirectTargetsAreNotExpandedAsUriTemplates()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null];

            switch (\count($requests)) {
                case 1: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/{secret}?id={id}']);
                case 3: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7{+base}@104.26.14.6/']);
                default: return new MockResponse('OK');
            }
        });
        $expander = static fn (string $url, array $vars): string => strtr($url, ['{secret}' => $vars['secret'], '{+base}' => $vars['base'], '{id}' => $vars['id'] ?? '']);
        $client = new NoPrivateNetworkHttpClient(new UriTemplateHttpClient($mockClient, $expander, ['secret' => 'secret-token', 'base' => '/v2']));

        $client->request('GET', 'https://104.26.14.6/{id}', ['vars' => ['id' => '123']])->getContent();
        $client->request('GET', 'https://104.26.14.6/', ['auth_bearer' => 'foo'])->getContent();

        $this->assertSame([
            ['https://104.26.14.6/123', null],
            ['https://104.26.14.7/%7Bsecret%7D?id=%7Bid%7D', null],
            ['https://104.26.14.6/', 'Authorization: Bearer foo'],
            ['https://104.26.14.6/', 'Authorization: Bearer foo'],
        ], $requests);
    }

    public function testRedirectDoesNotRepeatTheQueryOption()
    {
        TestHttpServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '10.0.0.0/8');

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302', [
            'query' => ['location' => 'http://127.0.0.1:'.self::port().'/', 'foo' => 'bar'],
        ]);

        $this->assertSame('/', $response->toArray()['REQUEST_URI']);
    }

    public function testRedirectSendsTheStreamBodyAgain()
    {
        TestHttpServer::start();

        $clients = ['native' => new NativeHttpClient()];
        if (\extension_loaded('curl')) {
            $clients['curl'] = new CurlHttpClient();
        }

        foreach ($clients as $type => $client) {
            $body = fopen('php://temp', 'r+');
            fwrite($body, 'skipped foo=0123456789');
            fseek($body, 8);

            $client = new NoPrivateNetworkHttpClient($client, '10.0.0.0/8');
            $response = $client->request('POST', 'http://localhost:'.self::port().'/307', ['body' => $body]);

            $this->assertSame(['foo' => '0123456789', 'REQUEST_METHOD' => 'POST'], $response->toArray(), $type);
        }
    }

    public function testRedirectFailsWhenTheBodyCannotBeReadAgain()
    {
        [$stream, $h] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($h, 'foo=bar');
        fclose($h);

        $chunks = ['foo=bar'];
        $bodies = [
            'stream' => $stream,
            'closure' => static function () use (&$chunks) {
                return array_shift($chunks) ?? '';
            },
        ];

        foreach ($bodies as $type => $body) {
            $requests = 0;
            $client = new NoPrivateNetworkHttpClient(new MockHttpClient(static function () use (&$requests) {
                ++$requests;

                return new MockResponse('', ['http_code' => 307, 'redirect_url' => 'https://104.26.14.7/?token=secret']);
            }));
            $response = $client->request('POST', 'https://104.26.14.6/', ['body' => $body]);

            try {
                $response->getStatusCode();
                $this->fail(\sprintf('%s expected with a %s.', TransportException::class, $type));
            } catch (TransportException $e) {
                $this->assertSame('Cannot follow the redirect to "https://104.26.14.7/?token=REDACTED": the request body cannot be read again.', $e->getMessage(), $type);
            }

            $this->assertSame(1, $requests, $type);
        }
    }

    public function testRedirectsOfStreamBodiesAreLeftToTheDecorator()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$options['max_redirects'], $options['extra']['pre_connect_max_redirects'] ?? null];

            return new MockResponse('', ['http_code' => 307, 'redirect_url' => 'https://104.26.14.7/']);
        });

        foreach ([[$mockClient, ['max_redirects' => 2]], [$mockClient->withOptions(['max_redirects' => 2]), []]] as [$client, $options]) {
            $requests = [];
            $options['body'] = fopen('php://temp', 'r+');
            fwrite($options['body'], 'foo=bar');
            rewind($options['body']);

            $client = new NoPrivateNetworkHttpClient($client);
            $this->assertSame(307, $client->request('POST', 'https://104.26.14.6/', $options)->getStatusCode());
            $this->assertSame([[0, null], [0, 0], [0, 0]], $requests);
        }
    }

    #[RequiresPhpExtension('openssl')]
    public function testDecoratedClientAppliesItsDefaultPeerFingerprint()
    {
        TestSocketServer::start('tls/redirect-server.php', self::port(8059));
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(['peer_fingerprint' => ['sha256' => str_repeat('0', 64)]]), '10.0.0.0/8');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('peer_fingerprint match failure');

        $client->request('GET', 'https://127.0.0.1:'.self::port(8059).'/', ['verify_peer' => false, 'verify_host' => false])->getHeaders();
    }

    public function testDecoratedClientAppliesItsDefaultOptions()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['cafile'] ?? null, $options['proxy'] ?? null, $options['timeout'], $options['max_redirects'], $options['normalized_headers']['accept']];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']) : new MockResponse('OK');
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions([
            'cafile' => '/path/to/ca.pem',
            'proxy' => 'http://proxy.example:3128',
            'timeout' => 7,
            'headers' => ['Accept' => 'application/json'],
        ]));
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = new NoPrivateNetworkHttpClient(ScopingHttpClient::forBaseUri($mockClient, 'https://104.26.14.6/', ['cafile' => '/path/to/ca.pem']));
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $progress = false;
        $client = (new NoPrivateNetworkHttpClient($mockClient))->withOptions([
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
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$options['max_redirects'], $options['extra']['pre_connect_max_redirects']];

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']);
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 0]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame([[0, 0]], $requests);

        $requests = [];
        $client = new NoPrivateNetworkHttpClient(ScopingHttpClient::forBaseUri($mockClient->withOptions(['max_redirects' => 0]), 'https://104.26.14.6/', ['max_redirects' => 2]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame([[0, 2], [0, 0], [0, 0]], $requests);

        $requests = [];
        $client = (new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 0])))->withOptions(['max_redirects' => 1]);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame([[0, 1], [0, 0]], $requests);

        $requests = [];
        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 3]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 1])->getStatusCode());
        $this->assertSame([[0, 1], [0, 0]], $requests);

        $requests = [];
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame([[0, 3], [0, 0], [0, 0], [0, 0]], $requests);
    }

    public function testDecoratedClientAppliesItsDefaultFollowCrossOriginRedirects()
    {
        $requests = [];
        $mockClient = new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/' === $url ? 'https://104.26.14.6/foo' : 'https://104.26.14.7/']);
        });
        $sameOriginClient = $mockClient->withOptions(['follow_cross_origin_redirects' => false]);

        $client = new NoPrivateNetworkHttpClient($sameOriginClient);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(['https://104.26.14.6/', 'https://104.26.14.6/foo'], $requests);

        $requests = [];
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['follow_cross_origin_redirects' => true, 'max_redirects' => 2])->getStatusCode());
        $this->assertSame(['https://104.26.14.6/', 'https://104.26.14.6/foo', 'https://104.26.14.7/'], $requests);

        $requests = [];
        $client = new NoPrivateNetworkHttpClient(ScopingHttpClient::forBaseUri($mockClient, 'https://104.26.14.6/', ['follow_cross_origin_redirects' => false]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(['https://104.26.14.6/', 'https://104.26.14.6/foo'], $requests);

        $requests = [];
        $client = new NoPrivateNetworkHttpClient(ScopingHttpClient::forBaseUri($sameOriginClient, 'https://104.26.14.6/', ['follow_cross_origin_redirects' => true]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 2])->getStatusCode());
        $this->assertSame(['https://104.26.14.6/', 'https://104.26.14.6/foo', 'https://104.26.14.7/'], $requests);

        $requests = [];
        $client = new NoPrivateNetworkHttpClient(new ScopingHttpClient($mockClient, ['https://104.26.14.7/' => ['follow_cross_origin_redirects' => false]]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 3])->getStatusCode());
        $this->assertSame(['https://104.26.14.6/', 'https://104.26.14.6/foo', 'https://104.26.14.7/', 'https://104.26.14.7/'], $requests);
    }

    #[RequiresPhpExtension('curl')]
    #[Group('dns-sensitive')]
    public function testPercentEncodedHostDoesNotReachPrivateAddress()
    {
        // curl decodes the host to "localhost", which is not the name that is checked and pinned
        DnsMock::withMockedHosts(['%6cocalhost' => [['type' => 'AAAA', 'ipv6' => '3fff::1111']]]);

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = parse_url('tcp://'.stream_socket_get_name($server, false), \PHP_URL_PORT);
        $client = new NoPrivateNetworkHttpClient(new CurlHttpClient());

        try {
            $client->request('GET', "http://%6cocalhost:$port/", ['timeout' => 1])->getStatusCode();
            $this->fail('The request should be refused.');
        } catch (InvalidArgumentException|TransportException) {
        }

        $this->assertFalse(@stream_socket_accept($server, 0), 'A connection reached 127.0.0.1.');
    }

    #[Group('dns-sensitive')]
    public function testRedirectToPercentEncodedHostIsNotFollowed()
    {
        DnsMock::withMockedHosts(['%6cocalhost' => [['type' => 'AAAA', 'ipv6' => '3fff::1111']]]);

        $client = new NoPrivateNetworkHttpClient(new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://%6cocalhost/']]),
            new MockResponse('followed'),
        ]));
        $response = $client->request('GET', 'http://104.26.14.6/');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
    }

    #[Group('dns-sensitive')]
    public function testIpv6ZoneIdentifierDoesNotHideAPrivateAddress()
    {
        DnsMock::withMockedHosts(['[::1%25x.example.com]' => [['type' => 'AAAA', 'ipv6' => '3fff::1111']]]);

        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse('reached')));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "[::1%25x.example.com]" is blocked for "http://[::1%25x.example.com]/".');

        $client->request('GET', 'http://[::1%25x.example.com]/');
    }

    public function testHeadersArePassedOnRedirect()
    {
        $ipAddr = '104.26.14.6';
        $url = \sprintf('http://%s/', $ipAddr);
        $content = 'foo';

        $callback = function ($method, $url, $options) use ($content): MockResponse {
            $this->assertArrayHasKey('headers', $options);
            $this->assertNotContains('content-type: application/json', $options['headers']);
            $this->assertContains('foo: bar', $options['headers']);

            return new MockResponse($content);
        };
        $responses = [
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://104.26.14.7']),
            $callback,
        ];
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient($responses));
        $response = $client->request('POST', $url, ['headers' => ['foo' => 'bar', 'content-type' => 'application/json']]);
        $this->assertEquals($content, $response->getContent());
    }

    public function testRedirectsAreReturnedWhenTheyShouldNotBeFollowed()
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']),
            new MockResponse('', ['http_code' => 304]),
        ]));

        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 0])->getStatusCode());
        $this->assertSame(304, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
    }

    public function testRedirectsFollowedByTheClientAreReturnedAsIs()
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) {
            // Like the transports that support "pre_connect", call it before connecting
            $options['extra']['pre_connect']('104.26.14.6', '104.26.14.6', 443, $url);

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.8/', 'redirect_count' => 3]);
        }));

        $response = $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 3]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(3, $response->getInfo('redirect_count'));
    }

    public function testHostIsCheckedBehindAProxy()
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "127.0.0.1" is blocked for "http://127.0.0.1/".');

        $client->request('GET', 'http://127.0.0.1/', ['proxy' => 'http://104.26.14.6:3128']);
    }

    public function testPrivateProxyIsBlocked()
    {
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "127.0.0.1" is blocked for "http://example.com/".');

        $client->request('GET', 'http://example.com/', [
            'proxy' => 'http://127.0.0.1:'.self::port(),
            'resolve' => ['example.com' => '104.26.14.6'],
        ])->getStatusCode();
    }

    public function testProxyIsCheckedAtRedirects()
    {
        TestHttpServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '127.0.0.2/32');

        $response = $client->request('GET', 'http://127.0.0.1:'.self::port().'/302?location=http://localhost:'.self::port().'/', [
            'proxy' => 'http://127.0.0.2:'.self::port(),
            'no_proxy' => '127.0.0.1',
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Host "127.0.0.2" is blocked for "http://localhost:'.self::port().'/".');

        $response->getStatusCode();
    }

    public function testRedirectTargetsAreCheckedBehindAProxy()
    {
        TestHttpServer::start();

        $clients = ['native' => new NativeHttpClient()];
        if (\extension_loaded('curl')) {
            $clients['curl'] = new CurlHttpClient();
        }

        foreach ($clients as $type => $client) {
            $client = new NoPrivateNetworkHttpClient($client, '10.0.0.0/8');
            $options = ['proxy' => 'http://127.0.0.1:'.self::port()];

            $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://127.0.0.1:'.self::port().'/', $options);
            $this->assertSame(200, $response->getStatusCode(), $type);
            $this->assertSame(1, $response->getInfo('redirect_count'), $type);

            $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://10.0.0.5:'.self::port().'/', $options);

            try {
                $response->getStatusCode();
                $this->fail(\sprintf('%s expected with %s.', TransportException::class, $type));
            } catch (TransportException $e) {
                $this->assertSame('Host "10.0.0.5" is blocked for "http://10.0.0.5:'.self::port().'/".', $e->getMessage(), $type);
            }
        }
    }

    #[RequiresPhpExtension('curl')]
    public function testEmptyProxyIsNoProxyWithCurl()
    {
        TestHttpServer::start();
        $client = new NoPrivateNetworkHttpClient(new CurlHttpClient(), '10.0.0.0/8');

        $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://127.0.0.1:'.self::port().'/', ['proxy' => '']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getInfo('redirect_count'));
    }

    public function testIpOfTheProxyIsChecked()
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse('OK', ['primary_ip' => '10.0.0.5'])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('IP "10.0.0.5" is blocked for "http://104.26.14.6/".');

        $client->request('GET', 'http://104.26.14.6/', ['proxy' => 'http://10.0.0.5:3128'])->getContent();
    }

    public function testRedirectHostsAreResolvedByTheDecoratedDnsResolvingHttpClient()
    {
        TestHttpServer::start();

        $clients = ['native' => new NativeHttpClient()];
        if (\extension_loaded('curl')) {
            $clients['curl'] = new CurlHttpClient();
        }

        foreach ($clients as $type => $client) {
            $resolvedHosts = [];
            $client = new NoPrivateNetworkHttpClient(new DnsResolvingHttpClient($client, static function (string $host) use (&$resolvedHosts): string {
                $resolvedHosts[] = $host;

                return 'private.test' === $host ? '10.0.0.5' : '127.0.0.1';
            }), '10.0.0.0/8');

            $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://public.test:'.self::port().'/');
            $this->assertSame(200, $response->getStatusCode(), $type);
            $this->assertSame(1, $response->getInfo('redirect_count'), $type);
            $this->assertSame(['localhost', 'public.test'], $resolvedHosts, $type);

            $response = $client->request('GET', 'http://localhost:'.self::port().'/302?location=http://private.test:'.self::port().'/');

            try {
                $response->getStatusCode();
                $this->fail(\sprintf('%s expected with %s.', TransportException::class, $type));
            } catch (TransportException $e) {
                $this->assertSame('Host "private.test" is blocked for "http://private.test:'.self::port().'/".', $e->getMessage(), $type);
            }
        }
    }

    private function getMockHttpClient(string $ipAddr, string $content)
    {
        return new MockHttpClient(new MockResponse($content, ['primary_ip' => $ipAddr]));
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new NoPrivateNetworkHttpClient($inner = new ShutdownAwareClient());
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new NoPrivateNetworkHttpClient($inner = new ResettableClient());
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }
}
