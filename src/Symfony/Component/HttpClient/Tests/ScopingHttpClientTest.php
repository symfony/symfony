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
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ResettableClient;
use Symfony\Component\HttpClient\Tests\Fixtures\ShutdownAwareClient;

class ScopingHttpClientTest extends TestCase
{
    public function testRelativeUrl()
    {
        $mockClient = new MockHttpClient();
        $client = new ScopingHttpClient($mockClient, []);

        $this->expectException(InvalidArgumentException::class);
        $client->request('GET', '/foo');
    }

    public function testRelativeUrlWithDefaultRegexp()
    {
        $mockClient = new MockHttpClient();
        $client = new ScopingHttpClient($mockClient, ['.*' => ['base_uri' => 'http://example.com', 'query' => ['a' => 'b']]], '.*');

        $this->assertSame('http://example.com/foo?f=g&a=b', $client->request('GET', '/foo?f=g')->getInfo('url'));
    }

    public function testQueryPairs()
    {
        $mockClient = new MockHttpClient();
        $client = new ScopingHttpClient($mockClient, ['.*' => ['base_uri' => 'http://example.com', 'query' => ['a' => 'b']]], '.*');

        $this->assertSame('http://example.com/foo?tag=c&tag=d&a=b', $client->request('GET', '/foo', ['query' => [['tag' => 'c'], ['tag' => 'd']]])->getInfo('url'));
    }

    #[DataProvider('provideMatchingUrls')]
    public function testMatchingUrls(string $regexp, string $url, array $options)
    {
        $mockClient = new MockHttpClient();
        $client = new ScopingHttpClient($mockClient, $options);

        $response = $client->request('GET', $url);
        $requestedOptions = $response->getRequestOptions();

        $this->assertSame($options[$regexp]['case'], $requestedOptions['case']);
    }

    public static function provideMatchingUrls(): iterable
    {
        $defaultOptions = [
            '.*/foo-bar' => ['case' => 1],
            '.*' => ['case' => 2],
        ];

        yield ['regexp' => '.*/foo-bar', 'url' => 'http://example.com/foo-bar', 'options' => $defaultOptions];
        yield ['regexp' => '.*', 'url' => 'http://example.com/bar-foo', 'options' => $defaultOptions];
        yield ['regexp' => '.*', 'url' => 'http://example.com/foobar', 'options' => $defaultOptions];
    }

    public function testMatchingUrlsAndOptions()
    {
        $defaultOptions = [
            '.*/foo-bar' => ['headers' => ['X-FooBar' => 'unit-test-foo-bar']],
            '.*' => ['headers' => ['Content-Type' => 'text/html']],
        ];

        $mockClient = new MockHttpClient();
        $client = new ScopingHttpClient($mockClient, $defaultOptions);

        $response = $client->request('GET', 'http://example.com/foo-bar', ['json' => ['url' => 'http://example.com']]);
        $requestOptions = $response->getRequestOptions();
        $this->assertSame('Content-Type: application/json', $requestOptions['headers'][1]);
        $requestJson = json_decode($requestOptions['body'], true);
        $this->assertSame('http://example.com', $requestJson['url']);
        $this->assertSame('X-FooBar: '.$defaultOptions['.*/foo-bar']['headers']['X-FooBar'], $requestOptions['headers'][0]);

        $response = $client->request('GET', 'http://example.com/bar-foo', ['headers' => ['X-FooBar' => 'unit-test']]);
        $requestOptions = $response->getRequestOptions();
        $this->assertSame('X-FooBar: unit-test', $requestOptions['headers'][0]);
        $this->assertSame('Content-Type: text/html', $requestOptions['headers'][1]);

        $response = $client->request('GET', 'http://example.com/foobar-foo', ['headers' => ['X-FooBar' => 'unit-test']]);
        $requestOptions = $response->getRequestOptions();
        $this->assertSame('X-FooBar: unit-test', $requestOptions['headers'][0]);
        $this->assertSame('Content-Type: text/html', $requestOptions['headers'][1]);
    }

    public function testForBaseUri()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(null, null), 'http://example.com/foo');

        $response = $client->request('GET', '/bar');
        $this->assertSame('http://example.com/bar', $response->getInfo('url'));

        $response = $client->request('GET', 'http://foo.bar/');
        $this->assertSame('http://foo.bar/', $response->getInfo('url'));
    }

    public function testForBaseUris()
    {
        $client = ScopingHttpClient::forBaseUris(new MockHttpClient(null, null), ['http://a.example.com/foo', 'http://b.example.com/']);

        $response = $client->request('GET', '/bar');
        $this->assertSame('http://a.example.com/bar', $response->getInfo('url'), 'the first URI is the default one');

        $response = $client->request('GET', '/bar', ['base_uri' => 'http://b.example.com/']);
        $this->assertSame('http://b.example.com/bar', $response->getInfo('url'));
    }

    public function testForBaseUrisScopesEveryUri()
    {
        $client = ScopingHttpClient::forBaseUris(
            new MockHttpClient(null, null),
            ['http://a.example.com/', 'http://b.example.com/'],
            ['headers' => ['X-Scoped' => 'yes']],
        );

        foreach (['http://a.example.com/', 'http://b.example.com/'] as $baseUri) {
            $response = $client->request('GET', '/bar', ['base_uri' => $baseUri]);
            $this->assertContains('X-Scoped: yes', $response->getRequestOptions()['headers'], $baseUri.' is in scope');
        }

        $response = $client->request('GET', 'http://c.example.com/bar');
        $this->assertNotContains('X-Scoped: yes', $response->getRequestOptions()['headers'], 'an unlisted host is out of scope');
    }

    public function testForBaseUrisAppliesAllOptionsWhicheverUriIsUsed()
    {
        $requests = [];
        $client = new RetryableHttpClient(
            ScopingHttpClient::forBaseUris(
                new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
                    $requests[] = [$url, $options['normalized_headers']['authorization'] ?? null];

                    return new MockResponse('', ['http_code' => 1 === \count($requests) % 2 ? 503 : 200]);
                }),
                ['https://a.example.com/v1/', 'https://b.example.com/v1/'],
                ['query' => ['key' => 'secret'], 'auth_bearer' => 'token'],
            ),
            new GenericRetryStrategy(GenericRetryStrategy::DEFAULT_RETRY_STATUS_CODES, 0),
        );
        $client = $client->withOptions(['base_uri' => ['https://a.example.com/v1/', 'https://b.example.com/v1/']]);

        $client->request('GET', 'users')->getStatusCode();
        $client->request('GET', '/v2/users?page=2')->getStatusCode();

        $this->assertSame([
            ['https://a.example.com/v1/users?key=secret', ['Authorization: Bearer token']],
            ['https://b.example.com/v1/users?key=secret', ['Authorization: Bearer token']],
            ['https://a.example.com/v2/users?page=2&key=secret', ['Authorization: Bearer token']],
            ['https://b.example.com/v2/users?page=2&key=secret', ['Authorization: Bearer token']],
        ], $requests);
    }

    public function testForBaseUrisRejectsAnEmptyList()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one base URI must be provided.');

        ScopingHttpClient::forBaseUris(new MockHttpClient(), []);
    }

    public function testRetryableHttpClientIntegration()
    {
        $responses = [
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse(),
        ];

        $client = ScopingHttpClient::forBaseUri(
            new RetryableHttpClient(
                new MockHttpClient($responses),
                new GenericRetryStrategy(GenericRetryStrategy::DEFAULT_RETRY_STATUS_CODES, 0)
            ),
            'https://foo.example.com/app/',
        );

        $response = $client->request('GET', 'santysisi');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('https://foo.example.com/app/santysisi', $response->getInfo('url'));
    }

    public function testResetForwardsTheShutdownFlagToShutdownAwareClientsOnly()
    {
        $client = new ScopingHttpClient($inner = new ShutdownAwareClient(), []);
        $client->reset();
        $client->reset(true);

        $this->assertSame([false, true], $inner->resets);

        $client = new ScopingHttpClient($inner = new ResettableClient(), []);
        $client->reset(true);

        $this->assertSame([[]], $inner->resets);
    }

    #[DataProvider('provideUrlsOnTheBaseUriOrigin')]
    public function testForBaseUriAppliesOptionsOnTheBaseUriOrigin(string $url, string $expectedUrl)
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(null, null), 'https://safe.example/api/', [
            'auth_bearer' => 'scope-secret',
            'headers' => ['X-Api-Key' => 'scope-secret'],
            'local_cert' => '/scope/client.pem',
        ]);

        $response = $client->request('GET', $url);
        $requestOptions = $response->getRequestOptions();

        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer scope-secret', $requestOptions['headers']);
        $this->assertContains('X-Api-Key: scope-secret', $requestOptions['headers']);
        $this->assertSame('/scope/client.pem', $requestOptions['local_cert']);
    }

    public static function provideUrlsOnTheBaseUriOrigin(): iterable
    {
        yield 'relative path' => ['users/1', 'https://safe.example/api/users/1'];
        yield 'absolute path outside the base path' => ['/outside-scope', 'https://safe.example/outside-scope'];
        yield 'dot segments outside the base path' => ['../escape', 'https://safe.example/escape'];
        yield 'network-path reference' => ['//safe.example/api/users/1', 'https://safe.example/api/users/1'];
        yield 'network-path reference with the default port' => ['//safe.example:443/api/users/1', 'https://safe.example/api/users/1'];
        yield 'network-path reference with an uppercase host' => ['//SAFE.Example/api/users/1', 'https://safe.example/api/users/1'];
        yield 'network-path reference with userinfo' => ['//user@safe.example/api/users/1', 'https://safe.example/api/users/1'];
        yield 'absolute URL' => ['https://safe.example/api/users/1', 'https://safe.example/api/users/1'];
    }

    #[DataProvider('provideUrlsOutsideTheBaseUriOrigin')]
    public function testForBaseUriDoesNotApplyOptionsOutsideTheBaseUriOrigin(string $url, string $expectedUrl)
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(null, null), 'https://safe.example/api/', [
            'auth_bearer' => 'scope-secret',
            'headers' => ['X-Api-Key' => 'scope-secret'],
            'local_cert' => '/scope/client.pem',
        ]);

        $response = $client->request('GET', $url);
        $requestOptions = $response->getRequestOptions();

        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertNotContains('Authorization: Bearer scope-secret', $requestOptions['headers']);
        $this->assertNotContains('X-Api-Key: scope-secret', $requestOptions['headers']);
        $this->assertNull($requestOptions['local_cert'] ?? null);
    }

    public static function provideUrlsOutsideTheBaseUriOrigin(): iterable
    {
        yield 'absolute URL' => ['https://evil.example/steal', 'https://evil.example/steal'];
        yield 'network-path reference' => ['//evil.example/steal', 'https://evil.example/steal'];
        yield 'network-path reference with userinfo naming the base host' => ['//safe.example@evil.example/steal', 'https://evil.example/steal'];
        yield 'network-path reference with another port' => ['//safe.example:8443/api/users/1', 'https://safe.example:8443/api/users/1'];
        yield 'network-path reference with the default port of another scheme' => ['//safe.example:80/api/users/1', 'https://safe.example:80/api/users/1'];
    }

    #[DataProvider('provideUrlsOnABaseUriWithUserinfo')]
    public function testForBaseUriWithUserinfoAppliesOptionsOnItsHost(string $url, string $expectedUrl, bool $withUserinfo)
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(null, null), 'https://user:pass@safe.example/api/', [
            'headers' => ['X-Api-Key' => 'scope-secret'],
        ]);

        $response = $client->request('GET', $url);

        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertSame($withUserinfo, \in_array('Authorization: Basic '.base64_encode('user:pass'), $response->getRequestOptions()['headers'], true));
        $this->assertContains('X-Api-Key: scope-secret', $response->getRequestOptions()['headers']);
    }

    public static function provideUrlsOnABaseUriWithUserinfo(): iterable
    {
        yield 'relative path' => ['users/1', 'https://safe.example/api/users/1', true];
        yield 'absolute URL' => ['https://safe.example/api/users/1', 'https://safe.example/api/users/1', false];
        yield 'absolute URL with the userinfo of the base URI' => ['https://user:pass@safe.example/api/users/1', 'https://safe.example/api/users/1', true];
    }

    #[DataProvider('provideUrlsWithUserinfo')]
    public function testScopesAreMatchedAgainstTheUrlWithoutItsUserinfo(string $url, bool $inScope)
    {
        $client = new ScopingHttpClient(new MockHttpClient(), [
            'https://api\.github\.com' => ['auth_bearer' => 'scope-secret'],
        ]);

        $response = $client->request('GET', $url);

        $this->assertSame($inScope ? 'https://api.github.com/' : 'https://evil.example/', $response->getInfo('url'));
        $this->assertSame($inScope, \in_array('Authorization: Bearer scope-secret', $response->getRequestOptions()['headers'], true));
    }

    public static function provideUrlsWithUserinfo(): iterable
    {
        yield 'userinfo naming the host of the scope' => ['https://api.github.com@evil.example/', false];
        yield 'userinfo naming the host of the scope and a port' => ['https://api.github.com:443@evil.example/', false];
        yield 'userinfo naming the host of the scope after an @' => ['https://user@api.github.com@evil.example/', false];
        yield 'userinfo on the host of the scope' => ['https://user:pass@api.github.com/', true];
        yield 'userinfo with an @ on the host of the scope' => ['https://user@evil.example@api.github.com/', true];
    }

    public function testNetworkPathReferenceGetsTheOptionsOfTheScopeItResolvesTo()
    {
        $client = new ScopingHttpClient(new MockHttpClient(), [
            'https://safe\.example/' => [
                'base_uri' => 'https://safe.example/api/',
                'auth_bearer' => 'safe-secret',
                'headers' => ['X-Api-Key' => 'safe-secret'],
            ],
            'https://other\.example/' => [
                'auth_bearer' => 'other-secret',
            ],
        ], 'https://safe\.example/');

        $response = $client->request('GET', '//other.example/users/1');
        $requestOptions = $response->getRequestOptions();

        $this->assertSame('https://other.example/users/1', $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer other-secret', $requestOptions['headers']);
        $this->assertNotContains('X-Api-Key: safe-secret', $requestOptions['headers']);
    }

    public function testNetworkPathReferenceGetsTheDefaultOptionsWhenTheDefaultRegexpMatches()
    {
        $client = new ScopingHttpClient(new MockHttpClient(), [
            'https://(safe|mirror)\.example/' => [
                'base_uri' => 'https://safe.example/api/',
                'auth_bearer' => 'safe-secret',
            ],
        ], 'https://(safe|mirror)\.example/');

        $response = $client->request('GET', '//mirror.example/api/users/1');

        $this->assertSame('https://mirror.example/api/users/1', $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer safe-secret', $response->getRequestOptions()['headers']);
    }

    public function testHeadersRemovedByTheRequestOrTheScopeAreNotAddedBackByTheDecoratedClient()
    {
        $mockClient = (new MockHttpClient())->withOptions(['headers' => ['Authorization' => 'Bearer foo', 'Cookie' => 'a=b']]);
        $client = new ScopingHttpClient($mockClient, ['https://example\.com/' => ['headers' => ['Cookie' => []]]]);

        $headers = $client->request('GET', 'https://example.com/', ['headers' => ['Authorization' => []]])->getRequestOptions()['headers'];
        $this->assertSame(['Accept: */*'], $headers);

        $headers = $client->withOptions(['headers' => ['X-Foo' => 'bar']])->request('GET', 'https://example.com/', ['headers' => ['Authorization' => null]])->getRequestOptions()['headers'];
        $this->assertSame(['X-Foo: bar', 'Accept: */*'], $headers);
    }

    public function testHeadersWithSeveralValues()
    {
        $client = new ScopingHttpClient(new MockHttpClient(), ['https://example\.com/' => ['headers' => ['X-Scope' => ['a', 'b']]]]);

        $headers = $client->withOptions(['headers' => ['X-Foo' => ['c', 'd']]])->request('GET', 'https://example.com/', ['headers' => ['X-Bar' => ['e', 'f']]])->getRequestOptions()['headers'];
        $this->assertSame(['X-Bar: e', 'X-Bar: f', 'X-Foo: c', 'X-Foo: d', 'X-Scope: a', 'X-Scope: b', 'Accept: */*'], $headers);
    }

    public function testWithOptionsTakesPrecedenceOverTheScope()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/', [
            'auth_bearer' => 'scope-secret',
            'headers' => ['X-Api-Key' => 'scope-key', 'X-Scope' => 'scope'],
        ]);

        $headers = $client->withOptions(['auth_bearer' => 'user-token', 'headers' => ['X-Api-Key' => 'user-key']])->request('GET', 'foo')->getRequestOptions()['headers'];
        $this->assertContains('Authorization: Bearer user-token', $headers);
        $this->assertContains('X-Api-Key: user-key', $headers);
        $this->assertContains('X-Scope: scope', $headers);
        $this->assertNotContains('X-Api-Key: scope-key', $headers);

        $headers = $client->withOptions(['auth_bearer' => null, 'headers' => ['X-Api-Key' => []]])->request('GET', 'foo')->getRequestOptions()['headers'];
        $this->assertSame(['X-Scope: scope', 'Accept: */*'], $headers);

        $headers = $client->withOptions(['auth_bearer' => 'user-token'])->withOptions(['headers' => ['X-Api-Key' => 'user-key']])->request('GET', 'foo')->getRequestOptions()['headers'];
        $this->assertContains('Authorization: Bearer user-token', $headers);
        $this->assertContains('X-Api-Key: user-key', $headers);

        $headers = $client->withOptions(['auth_bearer' => 'user-token'])->request('GET', 'foo', ['auth_bearer' => 'request-token'])->getRequestOptions()['headers'];
        $this->assertContains('Authorization: Bearer request-token', $headers);

        $this->assertContains('Authorization: Bearer scope-secret', $client->request('GET', 'foo')->getRequestOptions()['headers']);
    }

    public function testWithOptionsBaseUriTakesPrecedenceOverTheDefaultScope()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/', ['auth_bearer' => 'scope-secret']);

        $response = $client->withOptions(['base_uri' => 'https://other.example/', 'auth_bearer' => 'other-token'])->request('GET', 'foo');
        $this->assertSame('https://other.example/foo', $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer other-token', $response->getRequestOptions()['headers']);

        $response = $client->withOptions(['base_uri' => 'https://other.example/'])->request('GET', 'foo');
        $this->assertSame('https://other.example/foo', $response->getInfo('url'));
        $this->assertNotContains('Authorization: Bearer scope-secret', $response->getRequestOptions()['headers']);

        $response = $client->withOptions(['base_uri' => 'https://other.example/'])->request('GET', 'https://safe.example/foo');
        $this->assertSame('https://safe.example/foo', $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer scope-secret', $response->getRequestOptions()['headers']);

        $response = $client->withOptions(['base_uri' => 'https://other.example/'])->withOptions(['base_uri' => null])->request('GET', 'foo');
        $this->assertSame('https://safe.example/foo', $response->getInfo('url'));
        $this->assertContains('Authorization: Bearer scope-secret', $response->getRequestOptions()['headers']);
    }

    public function testWithOptionsCredentialsSentToTheOriginOfTheBaseUri()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/api/');

        $this->assertContains('Authorization: Bearer user-token', $client->withOptions(['auth_bearer' => 'user-token'])->request('GET', 'https://safe.example/foo')->getRequestOptions()['headers']);
        $this->assertContains('Cookie: a=b', $client->withOptions(['headers' => ['Cookie' => 'a=b']])->request('GET', 'foo')->getRequestOptions()['headers']);
        $this->assertContains('Authorization: Bearer user-token', $client->withOptions(['base_uri' => 'https://other.example/', 'auth_bearer' => 'user-token'])->request('GET', 'https://other.example/foo')->getRequestOptions()['headers']);
    }

    public function testWithOptionsCredentialsSentToTheOriginsOfTheBaseUris()
    {
        $client = ScopingHttpClient::forBaseUris(new MockHttpClient(), ['https://a.example/api/', 'https://b.example/api/'])->withOptions(['auth_bearer' => 'user-token']);

        $this->assertContains('Authorization: Bearer user-token', $client->request('GET', 'foo')->getRequestOptions()['headers']);
        $this->assertContains('Authorization: Bearer user-token', $client->request('GET', 'foo', ['base_uri' => 'https://b.example/api/'])->getRequestOptions()['headers']);
        $this->assertContains('Authorization: Bearer user-token', $client->request('GET', 'https://b.example/foo')->getRequestOptions()['headers']);
    }

    public function testWithOptionsCredentialsReplacedByTheRequest()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/api/')->withOptions(['auth_bearer' => 'user-token']);

        $this->assertContains('Authorization: Bearer request-token', $client->request('GET', 'https://other.example/foo', ['auth_bearer' => 'request-token'])->getRequestOptions()['headers']);
        $this->assertContains('Authorization: Custom request-token', $client->request('GET', 'https://other.example/foo', ['headers' => ['Authorization' => 'Custom request-token']])->getRequestOptions()['headers']);
        $this->assertNotContains('Authorization: Bearer user-token', $client->request('GET', 'https://other.example/foo', ['auth_bearer' => null])->getRequestOptions()['headers']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testWithOptionsCredentialsSentToAnotherOrigin()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/api/')->withOptions(['auth_bearer' => 'user-token']);

        $this->expectUserDeprecationMessage('Since symfony/http-client 8.3: Sending credentials from the default options ("auth_bearer") to "https://other.example" is deprecated, as it\'s not the origin of the default "base_uri" option ("https://safe.example"). They won\'t be sent in 9.0: set "base_uri" to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use "Symfony\Component\HttpClient\ScopingHttpClient::forBaseUris()".');

        $this->assertContains('Authorization: Bearer user-token', $client->request('GET', 'https://other.example/foo')->getRequestOptions()['headers']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testWithOptionsCredentialsSentWithoutBaseUri()
    {
        $client = (new ScopingHttpClient(new MockHttpClient(), ['https://safe\.example/' => ['headers' => ['X-Scope' => 'scope']]]))->withOptions(['headers' => ['Cookie' => 'a=b']]);

        $this->expectUserDeprecationMessage('Since symfony/http-client 8.3: Sending credentials from the default options ("Cookie" header) to "https://safe.example" without a default "base_uri" option is deprecated. They won\'t be sent in 9.0: set "base_uri" to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use "Symfony\Component\HttpClient\ScopingHttpClient::forBaseUris()".');

        $this->assertContains('Cookie: a=b', $client->request('GET', 'https://safe.example/foo')->getRequestOptions()['headers']);
    }

    public function testWithOptionsQueryTakesPrecedenceOverTheDefaultScope()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/', ['query' => ['api_key' => 'scope-key', 'scope' => 'scope']]);

        $this->assertSame('https://safe.example/foo?api_key=user-key&scope=scope', $client->withOptions(['query' => ['api_key' => 'user-key']])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?scope=scope', $client->withOptions(['query' => ['api_key' => null]])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?page=2&api_key=user-key&scope=scope', $client->withOptions(['query' => ['api_key' => 'user-key']])->withOptions(['query' => ['page' => 2]])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?api_key=user-key&scope=scope', $client->withOptions(['query' => ['api_key' => 'user-key']])->withOptions(['timeout' => 1])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?api_key=request-key&scope=scope', $client->withOptions(['query' => ['api_key' => 'user-key']])->request('GET', 'foo', ['query' => ['api_key' => 'request-key']])->getInfo('url'));
        $this->assertSame('https://other.example/foo?page=2', $client->withOptions(['base_uri' => 'https://other.example/', 'query' => ['page' => 2]])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?api_key=scope-key&scope=scope', $client->request('GET', 'foo')->getInfo('url'));
    }

    public function testWithOptionsQueryPairs()
    {
        $client = ScopingHttpClient::forBaseUri(new MockHttpClient(), 'https://safe.example/', ['query' => [['tag' => 'a'], ['tag' => 'b'], ['scope' => 'scope']]]);

        $this->assertSame('https://safe.example/foo?tag=c&tag=d&scope=scope', $client->withOptions(['query' => [['tag' => 'c'], ['tag' => 'd']]])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?tag=c&scope=scope&page=2', $client->withOptions(['query' => ['tag' => 'c']])->withOptions(['query' => [['page' => 2]]])->request('GET', 'foo')->getInfo('url'));
        $this->assertSame('https://safe.example/foo?scope=scope', $client->withOptions(['query' => [['tag' => null]]])->request('GET', 'foo')->getInfo('url'));
    }

    #[DataProvider('provideUrlsWithDotSegments')]
    public function testScopesAreMatchedAgainstTheRequestedPath(string $url, string $expectedUrl, bool $inScope)
    {
        $client = new ScopingHttpClient(new MockHttpClient(), [
            'https://safe\.example/public/' => ['auth_bearer' => 'scope-secret'],
        ]);

        $response = $client->request('GET', $url);

        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertSame($inScope, \in_array('Authorization: Bearer scope-secret', $response->getRequestOptions()['headers'], true));
    }

    public static function provideUrlsWithDotSegments(): iterable
    {
        yield 'dot segments' => ['https://safe.example/public/../admin', 'https://safe.example/admin', false];
        yield 'encoded dot segments' => ['https://safe.example/public/%2e%2E/admin', 'https://safe.example/admin', false];
        yield 'dots encoded twice' => ['https://safe.example/public/%252e%252e/admin', 'https://safe.example/public/%252e%252e/admin', true];
        yield 'encoded dots after a literal %' => ['https://safe.example/public/%%32%65%%32%65/admin', 'https://safe.example/public/%%32e%%32e/admin', true];
        yield 'encoded digit inside a triplet' => ['https://safe.example/public/%2%65%2%65/admin', 'https://safe.example/public/%2%65%2%65/admin', true];
        yield 'encoded digit after a literal %' => ['https://safe.example/public/%%32e%%32e/admin', 'https://safe.example/public/%%32e%%32e/admin', true];
        yield 'nested literal %' => ['https://safe.example/public/%%%33%32%%36%35%%%33%32%%36%35/admin', 'https://safe.example/public/%%%332%%365%%%332%%365/admin', true];
    }
}
