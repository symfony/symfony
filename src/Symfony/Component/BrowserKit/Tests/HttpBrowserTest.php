<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\BrowserKit\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\Exception\LogicException;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class HttpBrowserTest extends AbstractBrowserTest
{
    public function testDoesNotReplayCookiesExpiredAtTheUnixEpochAfterRedirect()
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => [
                'Location: https://example.com/next',
                'Set-Cookie: sid=value; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Path=/',
            ]]),
            function ($method, $url, $options) {
                $this->assertArrayNotHasKey('cookie', $options['normalized_headers']);

                return new MockResponse();
            },
        ]);
        $browser = new HttpBrowser($client);
        $browser->getCookieJar()->updateFromSetCookie(['sid=old'], 'https://example.com/');
        $browser->request('GET', 'https://example.com/');
    }

    public function testCookieDomainsWithNullBytesDoNotThrow()
    {
        $client = new MockHttpClient([
            new MockResponse('', ['response_headers' => ["Set-Cookie: sid=value; Domain=[x:\0y]"]]),
            function ($method, $url, $options) {
                $this->assertArrayNotHasKey('cookie', $options['normalized_headers']);

                return new MockResponse();
            },
        ]);
        $browser = new HttpBrowser($client);
        $browser->request('GET', 'https://[::1]/');
        $browser->request('GET', 'https://[::1]/');
    }

    public function testReplaysCookiesAfterRedirectToEquivalentIpv6Host()
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => [
                'Location: https://[::1]/next',
                'Set-Cookie: sid=value; Path=/',
            ]]),
            function ($method, $url, $options) {
                $this->assertSame(['cookie: sid=value'], $options['normalized_headers']['cookie'] ?? []);

                return new MockResponse();
            },
        ]);
        $browser = new HttpBrowser($client);
        $browser->request('GET', 'https://[0:0:0:0:0:0:0:1]/');
    }

    public function testUrlsAreNotUriTemplates()
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            $requests[] = $url;

            return 1 === \count($requests) ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://example.org/{secret}']]) : new MockResponse();
        });
        $browser = new HttpBrowser($client);
        $browser->request('GET', 'https://example.com/?token={secret}');

        $this->assertSame(['https://example.com/?token=%7Bsecret%7D', 'https://example.org/%7Bsecret%7D'], $requests);
    }

    public function testSendsDuplicateCookieNamesInPathAndCreationOrder()
    {
        $client = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame(['cookie: sid=deep%3Dvalue; first=old; sid=root; later=value'], $options['normalized_headers']['cookie']);

            return new MockResponse();
        });
        $browser = new HttpBrowser($client);
        $cookieJar = $browser->getCookieJar();
        $cookieJar->updateFromSetCookie(['first=old; Path=/'], 'https://www.example.com/');
        $cookieJar->updateFromSetCookie(['sid=root; Domain=example.com; Path=/'], 'https://www.example.com/');
        $cookieJar->updateFromSetCookie(['sid=deep%3Dvalue; Path=/login'], 'https://www.example.com/');
        $cookieJar->updateFromSetCookie(['later=value; Path=/'], 'https://www.example.com/');
        $browser->request('GET', 'https://www.example.com/login');
    }

    public function testSendsNamelessCookiesWithoutAnEqualsSign()
    {
        $client = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame(['cookie: raw'], $options['normalized_headers']['cookie']);

            return new MockResponse();
        });
        $browser = new HttpBrowser($client);
        $browser->getCookieJar()->updateFromSetCookie(['=raw'], 'https://example.com/');
        $browser->request('GET', 'https://example.com/');
    }

    public function getBrowser(array $server = [], ?History $history = null, ?CookieJar $cookieJar = null)
    {
        return new TestHttpClient($server, $history, $cookieJar);
    }

    #[DataProvider('validContentTypes')]
    public function testRequestHeaders(array $requestArguments, array $expectedArguments)
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client
            ->expects($this->once())
            ->method('request')
            ->with(...$expectedArguments)
            ->willReturn($this->createStub(ResponseInterface::class));

        $browser = new HttpBrowser($client);
        $browser->request(...$requestArguments);
    }

    public static function validContentTypes()
    {
        $defaultHeaders = ['user-agent' => 'Symfony BrowserKit', 'host' => 'example.com'];
        yield 'GET/HEAD' => [
            ['GET', 'http://example.com/', ['key' => 'value']],
            ['GET', 'http://example.com/', ['headers' => $defaultHeaders, 'body' => '', 'max_redirects' => 0]],
        ];
        yield 'empty form' => [
            ['POST', 'http://example.com/'],
            ['POST', 'http://example.com/', ['headers' => $defaultHeaders, 'body' => '', 'max_redirects' => 0]],
        ];
        yield 'form' => [
            ['POST', 'http://example.com/', ['key' => 'value', 'key2' => 'value']],
            ['POST', 'http://example.com/', ['headers' => $defaultHeaders + ['Content-Type' => 'application/x-www-form-urlencoded'], 'body' => 'key=value&key2=value', 'max_redirects' => 0]],
        ];
        yield 'content' => [
            ['POST', 'http://example.com/', [], [], [], 'content'],
            ['POST', 'http://example.com/', ['headers' => $defaultHeaders + ['Content-Type: text/plain; charset=utf-8', 'Content-Transfer-Encoding: 8bit'], 'body' => 'content', 'max_redirects' => 0]],
        ];
        yield 'POST JSON' => [
            ['POST', 'http://example.com/', [], [], ['CONTENT_TYPE' => 'application/json'], '["content"]'],
            ['POST', 'http://example.com/', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
        yield 'custom header with HTTP_ prefix' => [
            ['PUT', 'http://example.com/', [], [], ['HTTP_CONTENT_TYPE' => 'application/json'], '["content"]'],
            ['PUT', 'http://example.com/', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
        yield 'modify notation of custom header with HTTP_ prefix' => [
            ['PUT', 'http://example.com/', [], [], ['HTTP_Content-Type' => 'application/json'], '["content"]'],
            ['PUT', 'http://example.com/', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
        yield 'modify notation of custom header' => [
            ['PUT', 'http://example.com/', [], [], ['Content-Type' => 'application/json'], '["content"]'],
            ['PUT', 'http://example.com/', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
        yield 'GET JSON' => [
            ['GET', 'http://example.com/jsonrpc', [], [], ['CONTENT_TYPE' => 'application/json'], '["content"]'],
            ['GET', 'http://example.com/jsonrpc', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
        yield 'HEAD JSON' => [
            ['HEAD', 'http://example.com/jsonrpc', [], [], ['CONTENT_TYPE' => 'application/json'], '["content"]'],
            ['HEAD', 'http://example.com/jsonrpc', ['headers' => $defaultHeaders + ['content-type' => 'application/json'], 'body' => '["content"]', 'max_redirects' => 0]],
        ];
    }

    public function testMultiPartRequestWithSingleFile()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client
            ->expects($this->once())
            ->method('request')
            ->with('POST', 'http://example.com/', $this->callback(function ($options) {
                $this->assertStringContainsString('Content-Type: multipart/form-data', implode('', $options['headers']));
                $this->assertInstanceOf(\Generator::class, $options['body']);
                $values = implode('', iterator_to_array($options['body'], false));
                $this->assertStringContainsString('name="foo[file]"', $values);
                $this->assertStringContainsString('my_file', $values);
                $this->assertStringContainsString('name="foo[bar]"', $values);
                $this->assertStringContainsString('foo2', $values);

                return true;
            }))
            ->willReturn($this->createStub(ResponseInterface::class));

        $browser = new HttpBrowser($client);
        $path = tempnam(sys_get_temp_dir(), 'http');
        file_put_contents($path, 'my_file');
        $browser->request('POST', 'http://example.com/', ['foo' => ['bar' => 'foo2']], ['foo' => ['file' => ['tmp_name' => $path, 'name' => 'foo']]]);
    }

    public function testMultiPartRequestWithNormalFlatArray()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file1_content', 'file2_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], [
            'file1' => $this->getUploadedFile('file1'),
            'file2' => $this->getUploadedFile('file2'),
        ]);
    }

    public function testMultiPartRequestWithNormalNestedArray()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file1_content', 'file2_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], [
            'level1' => [
                'level2' => [
                    'file1' => $this->getUploadedFile('file1'),
                    'file2' => $this->getUploadedFile('file2'),
                ],
            ],
        ]);
    }

    public function testMultiPartRequestWithBracketedArray()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file1_content', 'file2_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], [
            'form[file1]' => $this->getUploadedFile('file1'),
            'form[file2]' => $this->getUploadedFile('file2'),
        ]);
    }

    public function testMultiPartRequestWithInvalidItem()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file1_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], [
            'file1' => $this->getUploadedFile('file1'),
            'file2' => 'INVALID',
        ]);
    }

    public function testMultiPartRequestWithInvalidItemFirst()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file2_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], [
            'file1' => 'INVALID',
            'file2' => $this->getUploadedFile('file2'),
        ]);
    }

    public function testMultiPartRequestWithUploadedFileObject()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['Content-Type: text/csv', 'name="foo[file]"; filename="file1_name"', 'file1_content']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], ['foo' => ['file' => new UploadedFile($this->uploadFile('file1_content'), 'file1_name', 'text/csv')]]);
    }

    public function testMultiPartRequestWithAdditionalParameters()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['file1_content', 'baz']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', ['bar' => 'baz'], [
            'file1' => $this->getUploadedFile('file1'),
        ]);
    }

    public function testMultiPartRequestWithAdditionalParametersOfTheSameName()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToNotSendRequestWithFiles($client, ['baz']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', ['file1' => 'baz'], [
            'file1' => $this->getUploadedFile('file1'),
        ]);
    }

    #[DataProvider('forwardSlashesRequestPathProvider')]
    public function testMultipleForwardSlashesRequestPath(string $requestPath)
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client
            ->expects($this->once())
            ->method('request')
            ->with('GET', 'http://localhost'.$requestPath)
            ->willReturn($this->createStub(ResponseInterface::class));
        $browser = new HttpBrowser($client);
        $browser->request('GET', $requestPath);
    }

    public static function forwardSlashesRequestPathProvider()
    {
        return [
            'one slash' => ['/'],
            'two slashes' => ['//'],
            'multiple slashes' => ['////'],
        ];
    }

    public function testEmptyUpload()
    {
        $client = new MockHttpClient(function ($method, $url, $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('http://localhost/', $url);
            $this->assertStringStartsWith('Content-Type: multipart/form-data; boundary=', $options['normalized_headers']['content-type'][0]);

            $body = '';
            while ('' !== $data = $options['body'](1024)) {
                $body .= $data;
            }

            $expected = <<<EOTXT
                --%s\r
                Content-Type: application/octet-stream\r
                Content-Transfer-Encoding: 8bit\r
                Content-Disposition: form-data; name="file"; filename=""\r
                \r
                \r
                --%s--\r

                EOTXT;
            $this->assertStringMatchesFormat($expected, $body);

            return new MockResponse();
        });

        $browser = new HttpBrowser($client);
        $browser->request('POST', '/', [], ['file' => ['tmp_name' => '', 'name' => 'file']]);
    }

    public function testEmptyUploadWithUploadedFileObject()
    {
        $client = $this->createMock(HttpClientInterface::class);
        $this->expectClientToSendRequestWithFiles($client, ['name="file"; filename=""']);

        $browser = new HttpBrowser($client);
        $browser->request('POST', 'http://example.com/', [], ['file' => new UploadedFile('', 'file', null, \UPLOAD_ERR_NO_FILE)]);
    }

    public function testMultiPartRequestSendsContentLength()
    {
        $client = new MockHttpClient(function ($method, $url, $options) {
            $body = '';
            while ('' !== $data = $options['body'](1024)) {
                $body .= $data;
            }

            $this->assertArrayHasKey('content-length', $options['normalized_headers']);
            $this->assertSame(['Content-Length: '.\strlen($body)], $options['normalized_headers']['content-length']);
            $this->assertStringContainsString('file1_content', $body);

            return new MockResponse();
        });

        $browser = new HttpBrowser($client);
        $browser->request('POST', '/', ['foo' => 'bar'], ['file1' => $this->getUploadedFile('file1')]);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideDefaultCredentials')]
    public function testRedirectToAnotherOriginDropsTheDefaultCredentialsOfTheClient(array $defaultOptions, string $header)
    {
        $locations = ['http://example.org/a', '/b', 'http://example.com/c', null];
        $credentials = [];
        $client = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$locations, &$credentials, $header) {
            $credentials[$url] = (bool) ($options['normalized_headers'][$header] ?? []);
            $location = array_shift($locations);

            return new MockResponse('', $location ? ['http_code' => 302, 'response_headers' => ['Location: '.$location]] : []);
        }))->withOptions($defaultOptions);

        $browser = new HttpBrowser($client);
        $browser->request('GET', 'http://example.com/');
        $browser->request('GET', 'http://example.org/');

        $this->assertSame([
            'http://example.com/' => true,
            'http://example.org/a' => false,
            'http://example.org/b' => false,
            'http://example.com/c' => true,
            'http://example.org/' => true,
        ], $credentials);
    }

    public static function provideDefaultCredentials(): iterable
    {
        yield 'auth_bearer' => [['auth_bearer' => 'foo'], 'authorization'];
        yield 'auth_basic' => [['auth_basic' => ['foo', 'bar']], 'authorization'];
        yield 'Authorization header' => [['headers' => ['Authorization' => 'Bearer foo']], 'authorization'];
        yield 'Cookie header' => [['headers' => ['Cookie' => 'foo=bar']], 'cookie'];
    }

    #[TestWith([0, ['/start']])]
    #[TestWith([1, ['/start', '/target1']])]
    #[TestWith([2, ['/start', '/target1', '/target2']])]
    public function testMaxRedirectsIsTheNumberOfFollowedRedirects(int $maxRedirects, array $expectedPaths)
    {
        $paths = [];
        $client = new HttpBrowser(new MockHttpClient(static function (string $method, string $url) use (&$paths) {
            $paths[] = parse_url($url, \PHP_URL_PATH);

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: /target'.\count($paths)]]);
        }));
        $client->setMaxRedirects($maxRedirects);

        try {
            $client->request('GET', 'http://www.example.com/start');
            $this->fail('The maximum number of redirections should be reached.');
        } catch (LogicException) {
            $this->assertSame($expectedPaths, $paths);
        }
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testRequestAfterAFailedRedirectGetsTheDefaultCredentialsOfTheClient()
    {
        $credentials = [];
        $client = (new MockHttpClient(static function (string $method, string $url, array $options) use (&$credentials) {
            $credentials[$url] = (bool) ($options['normalized_headers']['authorization'] ?? []);

            return new MockResponse('', 'http://example.org/' === $url ? [] : ['http_code' => 302, 'response_headers' => ['Location: /redirected']]);
        }))->withOptions(['auth_bearer' => 'foo']);

        $browser = new HttpBrowser($client);
        $browser->setMaxRedirects(1);

        try {
            $browser->request('GET', 'http://example.com/');
            $this->fail('The maximum number of redirections should be reached.');
        } catch (\LogicException $e) {
        }

        $browser->request('GET', 'http://example.org/');

        $this->assertTrue($credentials['http://example.org/']);
    }

    #[DataProvider('provideServerCredentials')]
    public function testRedirectToAnotherOriginDropsTheCredentialsOfTheBrowser(string $serverParameter, string $header)
    {
        $locations = ['http://example.org/a', '/b', 'http://example.com/c', null];
        $credentials = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$locations, &$credentials, $header) {
            $credentials[$url] = (bool) ($options['normalized_headers'][$header] ?? []);
            $location = array_shift($locations);

            return new MockResponse('', $location ? ['http_code' => 302, 'response_headers' => ['Location: '.$location]] : []);
        });

        $browser = new HttpBrowser($client);
        $browser->setServerParameter($serverParameter, 'foo');
        $browser->request('GET', 'http://example.com/');
        $browser->request('GET', 'http://example.org/');

        $this->assertSame([
            'http://example.com/' => true,
            'http://example.org/a' => false,
            'http://example.org/b' => false,
            'http://example.com/c' => true,
            'http://example.org/' => true,
        ], $credentials);
    }

    public static function provideServerCredentials(): iterable
    {
        yield 'Authorization' => ['HTTP_AUTHORIZATION', 'authorization'];
        yield 'Cookie' => ['HTTP_COOKIE', 'cookie'];
    }

    public function testRedirectToAnotherOriginSendsTheCookiesOfTheJarForThatOrigin()
    {
        $cookies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$cookies) {
            $cookies[$url] = $options['normalized_headers']['cookie'] ?? [];

            return new MockResponse('', 'http://example.com/' === $url ? ['http_code' => 302, 'response_headers' => ['Location: http://example.org/']] : []);
        });

        $browser = new HttpBrowser($client);
        $browser->setServerParameter('HTTP_COOKIE', 'foo=bar');
        $browser->getCookieJar()->set(new Cookie('baz', 'qux', null, '/', 'example.org'));
        $browser->request('GET', 'http://example.com/');

        $this->assertSame(['cookie: foo=bar'], $cookies['http://example.com/']);
        $this->assertSame(['cookie: baz=qux'], $cookies['http://example.org/']);
    }

    private function uploadFile(string $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'http');
        file_put_contents($path, $data);

        return $path;
    }

    private function getUploadedFile(string $name): array
    {
        return [
            'tmp_name' => $this->uploadFile($name.'_content'),
            'name' => $name.'_name',
        ];
    }

    protected function expectClientToSendRequestWithFiles(HttpClientInterface $client, $fileContents)
    {
        $client
            ->expects($this->once())
            ->method('request')
            ->with('POST', 'http://example.com/', $this->callback(function ($options) use ($fileContents) {
                $this->assertStringContainsString('Content-Type: multipart/form-data', implode('', $options['headers']));
                $this->assertInstanceOf(\Generator::class, $options['body']);
                $body = implode('', iterator_to_array($options['body'], false));
                foreach ($fileContents as $content) {
                    $this->assertStringContainsString($content, $body);
                }

                return true;
            }))
            ->willReturn($this->createStub(ResponseInterface::class));
    }

    protected function expectClientToNotSendRequestWithFiles(HttpClientInterface $client, $fileContents)
    {
        $client
            ->expects($this->once())
            ->method('request')
            ->with('POST', 'http://example.com/', $this->callback(function ($options) use ($fileContents) {
                $this->assertStringContainsString('Content-Type: multipart/form-data', implode('', $options['headers']));
                $this->assertInstanceOf(\Generator::class, $options['body']);
                $body = implode('', iterator_to_array($options['body'], false));
                foreach ($fileContents as $content) {
                    $this->assertStringNotContainsString($content, $body);
                }

                return true;
            }))
            ->willReturn($this->createStub(ResponseInterface::class));
    }
}
