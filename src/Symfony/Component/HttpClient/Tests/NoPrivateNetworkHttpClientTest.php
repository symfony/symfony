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
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

class NoPrivateNetworkHttpClientTest extends TestCase
{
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
            ['100.64.0.1',  null,          true],
            ['192.0.2.1',   null,          true],
            ['198.51.100.1', null,         true],
            ['203.0.113.1', null,          true],
            ['198.18.0.1',  null,          true],
            ['::1',         null,          true],
            ['::ffff:0:1',  null,          true],
            ['fe80::1',     null,          true],
            ['fc00::1',     null,          true],
            ['fd00::1',     null,          true],
            ['fec0::1',     null,          true],
            ['::7f00:1',          null,    true],
            ['2002:7f00:1::',     null,    true],
            ['2001::1',           null,    true],
            ['64:ff9b::7f00:1',   null,    true],
            ['64:ff9b:1::7f00:1', null,    true],
            ['2001:db8::1',       null,    true],
            ['2001:2::1',         null,    true],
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
            ['100.128.0.1',            null,                false],
            ['198.20.0.1',             null,                false],
            ['2001:2:1::1',            null,                false],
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

    /**
     * @dataProvider getExcludeIpData
     * @group dns-sensitive
     */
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

    /**
     * @dataProvider getExcludeHostData
     * @group dns-sensitive
     */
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

    /**
     * @group dns-sensitive
     */
    public function testCachedHostIsResolvedToTheCheckedIp()
    {
        DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '104.26.14.6']]]);

        $resolved = [];
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient(function (string $method, string $url, array $options) use (&$resolved) {
            $resolved[] = $options['resolve'] ?? [];

            return new MockResponse('foo', ['primary_ip' => '104.26.14.6']);
        }));

        $client->request('GET', 'http://example.com/')->getContent();

        DnsMock::withMockedHosts(['example.com' => [['type' => 'A', 'ip' => '127.0.0.1']]]);

        $client->request('GET', 'http://example.com/')->getContent();

        $this->assertSame([['example.com' => '104.26.14.6'], ['example.com' => '104.26.14.6']], $resolved);
    }

    /**
     * @dataProvider getIpv4MappedRequestData
     */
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
        $url = sprintf('http://%s/', $ipAddr);
        $content = 'foo';

        $executionCount = 0;
        $customCallback = function (int $dlNow, int $dlSize, array $info) use (&$executionCount): void {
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
        $url = sprintf('http://%s/', $ipAddr);
        $customCallback = sprintf('cb_%s', microtime(true));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "on_progress" must be callable, "string" given.');

        $client = new NoPrivateNetworkHttpClient(new MockHttpClient());
        $client->request('GET', $url, ['on_progress' => $customCallback]);
    }

    /**
     * @requires extension openssl
     */
    public function testRedirectToADifferentSchemeDropsCredentials()
    {
        TestRedirectServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '10.0.0.0/8');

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

    /**
     * @requires extension openssl
     */
    public function testRedirectToADifferentSchemeDropsTheDefaultCredentialsOfTheDecoratedClient()
    {
        TestRedirectServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient([
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b', 'X-Custom' => 'kept'],
        ]), '10.0.0.0/8');

        $response = $client->request('GET', 'https://127.0.0.1:8059/', [
            'verify_peer' => false,
            'verify_host' => false,
        ]);
        $headers = $response->toArray();

        $this->assertSame('http://127.0.0.1:8059/', $response->getInfo('url'));
        $this->assertSame('kept', $headers['x-custom']);
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('cookie', $headers);
    }

    public function testRedirectToAnotherOriginDropsDefaultCredentials()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null, $options['auth_ntlm'] ?? null];

            switch (\count($requests) % 4) {
                case 1: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/same-origin']);
                case 2: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/other-origin']);
                case 3: return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.6/back']);
                default: return new MockResponse('OK');
            }
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions([
            'auth_basic' => 'foo:bar',
            'headers' => ['Cookie' => 'a=b'],
            'auth_ntlm' => 'foo:bar',
        ]));
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = (new NoPrivateNetworkHttpClient($mockClient))->withOptions([
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
        ]);
        $client->request('GET', 'https://104.26.14.6/')->getContent();

        $client = new NoPrivateNetworkHttpClient(new TraceableHttpClient($mockClient->withOptions(['headers' => ['Authorization' => 'Bearer foo']])));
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
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null, $options['normalized_headers']['cookie'][0] ?? null, $options['auth_ntlm'] ?? null];

            return 1 === \count($requests) % 2 ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/other-origin']) : new MockResponse('OK');
        });
        $mockClient = $mockClient->withOptions([
            'auth_bearer' => 'foo',
            'headers' => ['Cookie' => 'a=b'],
            'auth_ntlm' => 'foo:bar',
        ]);

        $decorators = [
            new ScopingHttpClient($mockClient, ['https://104\.26\.14\.7/' => ['headers' => ['X-Scope' => 'b']]]),
            new CachingHttpClient($mockClient, $this->createMock(StoreInterface::class)),
            new NoPrivateNetworkHttpClient($mockClient),
            new NoPrivateNetworkHttpClient(new ScopingHttpClient($mockClient, ['https://104\.26\.14\.7/' => []])),
        ];

        foreach ($decorators as $decorator) {
            $client = new NoPrivateNetworkHttpClient($decorator);
            $client->request('GET', 'https://104.26.14.6/', ['extra' => ['no_cache' => true]])->getContent();
        }

        $this->assertSame(array_merge(...array_fill(0, 4, [
            ['https://104.26.14.6/', 'Authorization: Bearer foo', 'Cookie: a=b', 'foo:bar'],
            ['https://104.26.14.7/other-origin', null, null, null],
        ])), $requests);
    }

    /**
     * @dataProvider provideClearedCredentials
     */
    public function testClearedCredentialsAreNotAddedBackByTheDecoratedClient(array $defaultOptions, array $options)
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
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

    public function testRedirectDoesNotRepeatTheQueryOption()
    {
        TestHttpServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(), '10.0.0.0/8');

        $response = $client->request('GET', 'http://localhost:8057/302', [
            'query' => ['location' => 'http://127.0.0.1:8057/', 'foo' => 'bar'],
        ]);

        $this->assertSame('/', $response->toArray()['REQUEST_URI']);
    }

    /**
     * @requires extension openssl
     */
    public function testDecoratedClientAppliesItsDefaultPeerFingerprint()
    {
        TestRedirectServer::start();
        $client = new NoPrivateNetworkHttpClient(new NativeHttpClient(['peer_fingerprint' => ['sha256' => str_repeat('0', 64)]]), '10.0.0.0/8');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('peer_fingerprint match failure');

        $client->request('GET', 'https://127.0.0.1:8059/', ['verify_peer' => false, 'verify_host' => false])->getHeaders();
    }

    public function testDecoratedClientAppliesItsDefaultOptions()
    {
        $requests = [];
        $mockClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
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
        $requests = 0;
        $mockClient = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://104.26.14.7/']);
        });

        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 0]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(1, $requests);

        $requests = 0;
        $client = new NoPrivateNetworkHttpClient(ScopingHttpClient::forBaseUri($mockClient->withOptions(['max_redirects' => 0]), 'https://104.26.14.6/', ['max_redirects' => 2]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(3, $requests);

        $requests = 0;
        $client = (new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 0])))->withOptions(['max_redirects' => 1]);
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/')->getStatusCode());
        $this->assertSame(2, $requests);

        $requests = 0;
        $client = new NoPrivateNetworkHttpClient($mockClient->withOptions(['max_redirects' => 3]));
        $this->assertSame(302, $client->request('GET', 'https://104.26.14.6/', ['max_redirects' => 1])->getStatusCode());
        $this->assertSame(2, $requests);
    }

    /**
     * @requires extension curl
     * @group dns-sensitive
     */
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
        } catch (InvalidArgumentException $e) {
        } catch (TransportException $e) {
        }

        $this->assertFalse(@stream_socket_accept($server, 0), 'A connection reached 127.0.0.1.');
    }

    /**
     * @group dns-sensitive
     */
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
        $url = sprintf('http://%s/', $ipAddr);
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

    public function testConstructor()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Argument 2 passed to "Symfony\Component\HttpClient\NoPrivateNetworkHttpClient::__construct()" must be of the type array, string or null. "int" given.');

        new NoPrivateNetworkHttpClient(new MockHttpClient(), 3);
    }

    private function getMockHttpClient(string $ipAddr, string $content)
    {
        return new MockHttpClient(new MockResponse($content, ['primary_ip' => $ipAddr]));
    }
}
