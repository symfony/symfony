<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class RequestTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Request::setAllowedHttpMethodOverride(null);
        Request::setFactory(null);
        \Closure::bind(static function () {
            self::$formats = null;
            self::$trustedHosts = [];
        }, null, Request::class)();
    }

    public function testInitialize()
    {
        $request = new Request();

        $request->initialize(['foo' => 'bar']);
        $this->assertEquals('bar', $request->query->get('foo'), '->initialize() takes an array of query parameters as its first argument');

        $request->initialize([], ['foo' => 'bar']);
        $this->assertEquals('bar', $request->request->get('foo'), '->initialize() takes an array of request parameters as its second argument');

        $request->initialize([], [], ['foo' => 'bar']);
        $this->assertEquals('bar', $request->attributes->get('foo'), '->initialize() takes an array of attributes as its third argument');

        $request->initialize([], [], [], [], [], ['HTTP_FOO' => 'bar']);
        $this->assertEquals('bar', $request->headers->get('FOO'), '->initialize() takes an array of HTTP headers as its sixth argument');
    }

    public function testGetLocale()
    {
        $request = new Request();
        $request->setLocale('pl');
        $locale = $request->getLocale();
        $this->assertEquals('pl', $locale);
    }

    public function testGetUser()
    {
        $request = Request::create('http://user:password@test.com');
        $user = $request->getUser();

        $this->assertEquals('user', $user);
    }

    public function testGetPassword()
    {
        $request = Request::create('http://user:password@test.com');
        $password = $request->getPassword();

        $this->assertEquals('password', $password);
    }

    public function testIsNoCache()
    {
        $request = new Request();
        $isNoCache = $request->isNoCache();

        $this->assertFalse($isNoCache);
    }

    public function testGetContentTypeFormat()
    {
        $request = new Request();
        $this->assertNull($request->getContentTypeFormat());

        $server = ['HTTP_CONTENT_TYPE' => 'application/json'];
        $request = new Request([], [], [], [], [], $server);
        $this->assertEquals('json', $request->getContentTypeFormat());

        $server = ['HTTP_CONTENT_TYPE' => 'text/html'];
        $request = new Request([], [], [], [], [], $server);
        $this->assertEquals('html', $request->getContentTypeFormat());
    }

    public function testSetDefaultLocale()
    {
        $request = new Request();
        $request->setDefaultLocale('pl');
        $locale = $request->getLocale();

        $this->assertEquals('pl', $locale);
    }

    public function testCreate()
    {
        $request = Request::create('http://test.com/foo?bar=baz');
        $this->assertEquals('http://test.com/foo?bar=baz', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('bar=baz', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com/foo', 'GET', ['bar' => 'baz']);
        $this->assertEquals('http://test.com/foo?bar=baz', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('bar=baz', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com/foo?bar=foo', 'GET', ['bar' => 'baz']);
        $this->assertEquals('http://test.com/foo?bar=baz', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('bar=baz', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('https://test.com/foo?foo.bar=baz');
        $this->assertEquals('https://test.com/foo?foo.bar=baz', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('foo.bar=baz', $request->getQueryString());
        $this->assertEquals(443, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertTrue($request->isSecure());
        $this->assertSame(['foo_bar' => 'baz'], $request->query->all());

        $request = Request::create('test.com:90/foo');
        $this->assertEquals('http://test.com:90/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com:90', $request->getHttpHost());
        $this->assertEquals(90, $request->getPort());
        $this->assertFalse($request->isSecure());

        $request = Request::create('https://test.com:90/foo');
        $this->assertEquals('https://test.com:90/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com:90', $request->getHttpHost());
        $this->assertEquals(90, $request->getPort());
        $this->assertTrue($request->isSecure());

        $request = Request::create('https://127.0.0.1:90/foo');
        $this->assertEquals('https://127.0.0.1:90/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('127.0.0.1', $request->getHost());
        $this->assertEquals('127.0.0.1:90', $request->getHttpHost());
        $this->assertEquals(90, $request->getPort());
        $this->assertTrue($request->isSecure());

        $request = Request::create('https://[::1]:90/foo');
        $this->assertEquals('https://[::1]:90/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('[::1]', $request->getHost());
        $this->assertEquals('[::1]:90', $request->getHttpHost());
        $this->assertEquals(90, $request->getPort());
        $this->assertTrue($request->isSecure());

        $request = Request::create('https://[::1]/foo');
        $this->assertEquals('https://[::1]/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('[::1]', $request->getHost());
        $this->assertEquals('[::1]', $request->getHttpHost());
        $this->assertEquals(443, $request->getPort());
        $this->assertTrue($request->isSecure());

        $json = '{"jsonrpc":"2.0","method":"echo","id":7,"params":["Hello World"]}';
        $request = Request::create('http://example.com/jsonrpc', 'POST', [], [], [], [], $json);
        $this->assertEquals($json, $request->getContent());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com');
        $this->assertEquals('http://test.com/', $request->getUri());
        $this->assertEquals('/', $request->getPathInfo());
        $this->assertEquals('', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com?test=1');
        $this->assertEquals('http://test.com/?test=1', $request->getUri());
        $this->assertEquals('/', $request->getPathInfo());
        $this->assertEquals('test=1', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com:90/?test=1');
        $this->assertEquals('http://test.com:90/?test=1', $request->getUri());
        $this->assertEquals('/', $request->getPathInfo());
        $this->assertEquals('test=1', $request->getQueryString());
        $this->assertEquals(90, $request->getPort());
        $this->assertEquals('test.com:90', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://username:password@test.com');
        $this->assertEquals('http://test.com/', $request->getUri());
        $this->assertEquals('/', $request->getPathInfo());
        $this->assertEquals('', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertEquals('username', $request->getUser());
        $this->assertEquals('password', $request->getPassword());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://username@test.com');
        $this->assertEquals('http://test.com/', $request->getUri());
        $this->assertEquals('/', $request->getPathInfo());
        $this->assertEquals('', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertEquals('username', $request->getUser());
        $this->assertSame('', $request->getPassword());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com/?foo');
        $this->assertEquals('/?foo', $request->getRequestUri());
        $this->assertEquals(['foo' => ''], $request->query->all());

        // assume rewrite rule: (.*) --> app/app.php; app/ is a symlink to a symfony web/ directory
        $request = Request::create('http://test.com/apparthotel-1234', 'GET', [], [], [],
            [
                'DOCUMENT_ROOT' => '/var/www/www.test.com',
                'SCRIPT_FILENAME' => '/var/www/www.test.com/app/app.php',
                'SCRIPT_NAME' => '/app/app.php',
                'PHP_SELF' => '/app/app.php/apparthotel-1234',
            ]);
        $this->assertEquals('http://test.com/apparthotel-1234', $request->getUri());
        $this->assertEquals('/apparthotel-1234', $request->getPathInfo());
        $this->assertEquals('', $request->getQueryString());
        $this->assertEquals(80, $request->getPort());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertFalse($request->isSecure());

        // Fragment should not be included in the URI
        $request = Request::create('http://test.com/foo#bar');
        $this->assertEquals('http://test.com/foo', $request->getUri());
    }

    public function testHttpMethodOverrideRespectsAllowedListWithHeader()
    {
        $request = Request::create('http://example.com/', 'POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'PATCH');

        Request::setAllowedHttpMethodOverride(['PUT', 'PATCH']);

        $this->assertSame('PATCH', $request->getMethod());
    }

    public function testHttpMethodOverrideDisallowedSkipsOverrideWithHeader()
    {
        $request = Request::create('http://example.com/', 'POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'DELETE');

        Request::setAllowedHttpMethodOverride(['PUT', 'PATCH']);

        $this->assertSame('POST', $request->getMethod());
    }

    public function testHttpMethodOverrideDisabledWithEmptyAllowedList()
    {
        $request = Request::create('http://example.com/', 'POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'PUT');

        Request::setAllowedHttpMethodOverride([]);

        $this->assertSame('POST', $request->getMethod());
    }

    public function testHttpMethodOverrideRespectsAllowedListWithParameter()
    {
        Request::enableHttpMethodParameterOverride();
        Request::setAllowedHttpMethodOverride(['PUT']);

        try {
            $request = Request::create('http://example.com/', 'POST', ['_method' => 'PUT']);

            $this->assertSame('PUT', $request->getMethod());
        } finally {
            (new \ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
        }
    }

    #[TestWith(['CONNECT'])]
    #[TestWith(['GET'])]
    #[TestWith(['HEAD'])]
    #[TestWith(['TRACE'])]
    public function testHttpMethodOverrideCannotBeAppliedToCertainMethods(string $httpOverrideMethod)
    {
        $this->expectException(\InvalidArgumentException::class);

        Request::setAllowedHttpMethodOverride([$httpOverrideMethod]);
    }

    public function testCreateWithUppercaseScheme()
    {
        $request = Request::create('HTTPS://test.com/foo');
        $this->assertTrue($request->isSecure());
        $this->assertSame(443, $request->getPort());
        $this->assertSame('https://test.com/foo', $request->getUri());

        $request = Request::create('HTTP://test.com/foo', 'GET', [], [], [], ['HTTPS' => 'on']);
        $this->assertFalse($request->isSecure());
        $this->assertSame('http://test.com/foo', $request->getUri());
    }

    public function testCreateWithRequestUri()
    {
        $request = Request::create('http://test.com:80/foo');
        $request->server->set('REQUEST_URI', 'http://test.com:80/foo');
        $this->assertEquals('http://test.com/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com:8080/foo');
        $request->server->set('REQUEST_URI', 'http://test.com:8080/foo');
        $this->assertEquals('http://test.com:8080/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com:8080', $request->getHttpHost());
        $this->assertEquals(8080, $request->getPort());
        $this->assertFalse($request->isSecure());

        $request = Request::create('http://test.com/foo?bar=foo', 'GET', ['bar' => 'baz']);
        $request->server->set('REQUEST_URI', 'http://test.com/foo?bar=foo');
        $this->assertEquals('http://test.com/foo?bar=baz', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('bar=baz', $request->getQueryString());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        $request = Request::create('https://test.com:443/foo');
        $request->server->set('REQUEST_URI', 'https://test.com:443/foo');
        $this->assertEquals('https://test.com/foo', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('test.com', $request->getHost());
        $this->assertEquals('test.com', $request->getHttpHost());
        $this->assertEquals(443, $request->getPort());
        $this->assertTrue($request->isSecure());

        // Fragment should not be included in the URI
        $request = Request::create('http://test.com/foo#bar\\baz');
        $request->server->set('REQUEST_URI', 'http://test.com/foo#bar\\baz');
        $this->assertEquals('http://test.com/foo', $request->getUri());

        $request = Request::create('http://test.com/foo?bar=f\\o');
        $this->assertEquals('http://test.com/foo?bar=f%5Co', $request->getUri());
        $this->assertEquals('/foo', $request->getPathInfo());
        $this->assertEquals('bar=f%5Co', $request->getQueryString());
    }

    #[TestWith(['http://foo.com\bar'])]
    #[TestWith(['\\\foo.com/bar'])]
    #[TestWith(['a
b'])]
    #[TestWith(['a
b'])]
    #[TestWith(['a	b'])]
    #[TestWith([' foo'])]
    #[TestWith(['foo '])]
    #[TestWith([' foo'])]
    #[TestWith(['foo '])]
    #[TestWith(['//'])]
    public function testCreateWithBadRequestUri(string $uri)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid URI');

        Request::create($uri);
    }

    #[DataProvider('getRequestUriData')]
    public function testGetRequestUri($serverRequestUri, $expected, $message)
    {
        $request = new Request();
        $request->server->add([
            'REQUEST_URI' => $serverRequestUri,

            // For having http://test.com
            'SERVER_NAME' => 'test.com',
            'SERVER_PORT' => 80,
        ]);

        $this->assertSame($expected, $request->getRequestUri(), $message);
        $this->assertSame($expected, $request->server->get('REQUEST_URI'), 'Normalize the request URI.');
    }

    public static function getRequestUriData()
    {
        $message = 'Do not modify the path.';
        yield ['/foo', '/foo', $message];
        yield ['//bar/foo', '//bar/foo', $message];
        yield ['///bar/foo', '///bar/foo', $message];

        $message = 'Handle when the scheme, host are on REQUEST_URI.';
        yield ['http://test.com/foo?bar=baz', '/foo?bar=baz', $message];

        $message = 'Handle when the scheme, host and port are on REQUEST_URI.';
        yield ['http://test.com:80/foo', '/foo', $message];
        yield ['https://test.com:8080/foo', '/foo', $message];
        yield ['https://test.com:443/foo', '/foo', $message];

        $message = 'Handle when the scheme and host are on REQUEST_URI without a path.';
        yield ['http://test.com', '/', $message];
        yield ['http://test.com?bar=baz', '/?bar=baz', $message];
        yield ['http://test.com:8080?bar=baz', '/?bar=baz', $message];

        $message = 'Fragment should not be included in the URI';
        yield ['http://test.com/foo#bar', '/foo', $message];
        yield ['/foo#bar', '/foo', $message];
    }

    public function testGetRequestUriWithoutRequiredHeader()
    {
        $expected = '';

        $request = new Request();

        $message = 'Fallback to empty URI when headers are missing.';
        $this->assertSame($expected, $request->getRequestUri(), $message);
        $this->assertSame($expected, $request->server->get('REQUEST_URI'), 'Normalize the request URI.');
    }

    public function testCreateWithHtmlEntitiesInQueryString()
    {
        $request = Request::create('http://test.com/foo?a=1&amp;b=2&amp;c=%26amp%3B');

        $this->assertSame(['a' => '1', 'b' => '2', 'c' => '&amp;'], $request->query->all());
        $this->assertSame('a=1&b=2&c=%26amp%3B', $request->server->get('QUERY_STRING'));
        $this->assertSame('/foo?a=1&b=2&c=%26amp%3B', $request->getRequestUri());
        $this->assertSame(Request::create('http://test.com/foo?a=1&b=2&c=%26amp%3B')->getUri(), $request->getUri());
    }

    public function testCreateCheckPrecedence()
    {
        // server is used by default
        $request = Request::create('/', 'DELETE', [], [], [], [
            'HTTP_HOST' => 'example.com',
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
            'PHP_AUTH_USER' => 'fabien',
            'PHP_AUTH_PW' => 'pa$$',
            'QUERY_STRING' => 'foo=bar',
            'CONTENT_TYPE' => 'application/json',
        ]);
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(443, $request->getPort());
        $this->assertTrue($request->isSecure());
        $this->assertEquals('fabien', $request->getUser());
        $this->assertEquals('pa$$', $request->getPassword());
        $this->assertEquals('', $request->getQueryString());
        $this->assertEquals('application/json', $request->headers->get('CONTENT_TYPE'));

        // URI has precedence over server
        $request = Request::create('http://thomas:pokemon@example.net:8080/?foo=bar', 'GET', [], [], [], [
            'HTTP_HOST' => 'example.com',
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
        ]);
        $this->assertEquals('example.net', $request->getHost());
        $this->assertEquals(8080, $request->getPort());
        $this->assertFalse($request->isSecure());
        $this->assertEquals('thomas', $request->getUser());
        $this->assertEquals('pokemon', $request->getPassword());
        $this->assertEquals('foo=bar', $request->getQueryString());
    }

    public function testDuplicate()
    {
        $request = new Request(['foo' => 'bar'], ['foo' => 'bar'], ['foo' => 'bar'], [], [], ['HTTP_FOO' => 'bar']);
        $dup = $request->duplicate();

        $this->assertEquals($request->query->all(), $dup->query->all(), '->duplicate() duplicates a request an copy the current query parameters');
        $this->assertEquals($request->request->all(), $dup->request->all(), '->duplicate() duplicates a request an copy the current request parameters');
        $this->assertEquals($request->attributes->all(), $dup->attributes->all(), '->duplicate() duplicates a request an copy the current attributes');
        $this->assertEquals($request->headers->all(), $dup->headers->all(), '->duplicate() duplicates a request an copy the current HTTP headers');

        $dup = $request->duplicate(['foo' => 'foobar'], ['foo' => 'foobar'], ['foo' => 'foobar'], [], [], ['HTTP_FOO' => 'foobar']);

        $this->assertEquals(['foo' => 'foobar'], $dup->query->all(), '->duplicate() overrides the query parameters if provided');
        $this->assertEquals(['foo' => 'foobar'], $dup->request->all(), '->duplicate() overrides the request parameters if provided');
        $this->assertEquals(['foo' => 'foobar'], $dup->attributes->all(), '->duplicate() overrides the attributes if provided');
        $this->assertEquals(['foo' => ['foobar']], $dup->headers->all(), '->duplicate() overrides the HTTP header if provided');
    }

    public function testDuplicateWithFormat()
    {
        $request = new Request([], [], ['_format' => 'json']);
        $dup = $request->duplicate();

        $this->assertEquals('json', $dup->getRequestFormat());
        $this->assertEquals('json', $dup->attributes->get('_format'));

        $request = new Request();
        $request->setRequestFormat('xml');
        $dup = $request->duplicate();

        $this->assertEquals('xml', $dup->getRequestFormat());
    }

    public function testGetPreferredFormat()
    {
        $request = new Request();
        $this->assertNull($request->getPreferredFormat(null));
        $this->assertSame('html', $request->getPreferredFormat());
        $this->assertSame('json', $request->getPreferredFormat('json'));

        $request->setRequestFormat('atom');
        $request->headers->set('Accept', 'application/ld+json');
        $this->assertSame('atom', $request->getPreferredFormat());

        $request = new Request();
        $request->headers->set('Accept', 'application/xml');
        $this->assertSame('xml', $request->getPreferredFormat());

        $request = new Request();
        $request->headers->set('Accept', 'application/xml');
        $this->assertSame('xml', $request->getPreferredFormat());

        $request = new Request();
        $request->headers->set('Accept', 'application/json;q=0.8,application/xml;q=0.9');
        $this->assertSame('xml', $request->getPreferredFormat());
    }

    #[DataProvider('provideNegotiateFormat')]
    public function testNegotiateFormat(?string $expected, ?string $accept, array $formats)
    {
        $request = new Request();
        if (null !== $accept) {
            $request->headers->set('Accept', $accept);
        }

        $this->assertSame($expected, $request->negotiateFormat($formats));
    }

    public static function provideNegotiateFormat(): iterable
    {
        yield 'no header accepts the first format' => ['json', null, ['json', 'html']];
        yield 'browser' => ['html', 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', ['json', 'html']];
        yield 'wildcard fallback' => ['json', 'text/html,*/*;q=0.8', ['json', 'xml']];
        yield 'none accepted' => [null, 'application/json', ['html', 'xml']];
        yield 'no formats' => [null, '*/*', []];
        yield 'unknown format' => [null, '*/*', ['unknown']];
        yield 'quality' => ['xml', 'application/json;q=0.8,application/xml;q=0.9', ['json', 'xml']];
        yield 'q=0 excludes' => [null, 'application/json;q=0', ['json']];
        yield 'q=0 beats a wildcard' => ['html', 'application/json;q=0,*/*', ['json', 'html']];
        yield 'type wildcard' => ['json', 'application/*', ['txt', 'json']];
        yield 'most specific range on equal quality' => ['json', '*/*,application/json', ['html', 'json']];
        yield 'order of the formats on equal quality' => ['json', 'text/html,application/json', ['json', 'html']];
        yield 'bare wildcard less specific than a type wildcard' => ['json', '*,application/*', ['txt', 'json']];
        yield 'any mime type of the format' => ['json', 'application/x-json', ['json']];
        yield 'the main mime type decides' => ['xml', 'application/json;q=0.5,application/x-json,application/xml;q=0.8', ['json', 'xml']];
        yield 'another mime type named beats a wildcard on the main one' => ['xml', 'application/xml,*/*;q=0.1', ['json', 'xml']];
        yield 'xhtml named beats a wildcard on html' => ['html', 'application/xhtml+xml,*/*;q=0.5', ['json', 'html']];
        yield 'excluding another mime type keeps the main one' => ['json', 'application/x-json;q=0,*/*', ['json']];
        yield 'excluding the main mime type with a type wildcard' => [null, 'text/*;q=0,*/*', ['html']];
        yield 'a wildcard on another mime type does not raise the format' => ['json', 'text/*;q=0.8,*/*', ['html', 'json']];
        yield 'media range parameters must match' => [null, 'application/json; charset=utf-8', ['json']];
        yield 'a media range with parameters does not apply to a format' => ['json', 'text/plain;format=flowed,application/json;q=0.8,text/plain;q=0.5', ['json', 'txt']];
    }

    public function testNegotiateFormatWithRegisteredMimeTypes()
    {
        $request = new Request();
        $request->setFormat('xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12');
        $request->setFormat('custom', 'application/vnd.foo.api;version=A');

        $request->headers->set('Accept', 'application/vnd.ms-excel.sheet.macroEnabled.12');
        $this->assertSame('xlsm', $request->negotiateFormat(['xlsm']));

        $request->headers->set('Accept', 'application/vnd.ms-excel.sheet.macroenabled.12;q=0,*/*');
        $this->assertNull($request->negotiateFormat(['xlsm']));

        $request->headers->set('Accept', 'application/vnd.foo.api;version=A');
        $this->assertSame('custom', $request->negotiateFormat(['custom']));

        $request->headers->set('Accept', 'application/vnd.foo.api;version=B');
        $this->assertNull($request->negotiateFormat(['custom']));

        $request->headers->set('Accept', 'application/vnd.foo.api;version=A;q=0,application/vnd.foo.api');
        $this->assertNull($request->negotiateFormat(['custom']));
    }

    #[DataProvider('getFormatToMimeTypeMapProvider')]
    public function testGetFormatFromMimeType($format, $mimeTypes)
    {
        $request = new Request();
        foreach ($mimeTypes as $mime) {
            $this->assertEquals($format, $request->getFormat($mime));
        }
        $request->setFormat($format, $mimeTypes);
        foreach ($mimeTypes as $mime) {
            $this->assertEquals($format, $request->getFormat($mime));

            if (null !== $format) {
                $this->assertEquals($mimeTypes[0], $request->getMimeType($format));
            }
        }
    }

    public function testGetFormatFromMimeTypeWithParameters()
    {
        $request = new Request();
        $this->assertEquals('json', $request->getFormat('application/json; charset=utf-8'));
        $this->assertEquals('json', $request->getFormat('application/json;charset=utf-8'));
        $this->assertEquals('json', $request->getFormat('application/json ; charset=utf-8'));
        $this->assertEquals('json', $request->getFormat('application/json ;charset=utf-8'));
    }

    #[DataProvider('getFormatToMimeTypeMapProvider')]
    public function testGetMimeTypeFromFormat($format, $mimeTypes)
    {
        $request = new Request();
        $this->assertEquals($mimeTypes[0], $request->getMimeType($format));
    }

    #[DataProvider('getFormatToMimeTypeMapProvider')]
    public function testGetMimeTypesFromFormat($format, $mimeTypes)
    {
        $this->assertEquals($mimeTypes, Request::getMimeTypes($format));
    }

    public function testGetMimeTypesFromInexistentFormat()
    {
        $request = new Request();
        $this->assertNull($request->getMimeType('foo'));
        $this->assertEquals([], Request::getMimeTypes('foo'));
    }

    public function testGetFormatWithCustomMimeType()
    {
        $request = new Request();
        $request->setFormat('custom', 'application/vnd.foo.api;myversion=2.3');
        $this->assertEquals('custom', $request->getFormat('application/vnd.foo.api;myversion=2.3'));
    }

    public function testGetFormatIgnoresTheCaseOfTheMediaType()
    {
        $request = new Request();
        $this->assertSame('html', $request->getFormat('TEXT/HTML'));
        $this->assertSame('json', $request->getFormat('Application/JSON; charset=utf-8'));
        $this->assertSame('json', $request->getFormat('Application/Vnd.Foo+JSON'));
        $this->assertSame('csv', $request->getFormat('Text/CSV', true));

        $request->setFormat('xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12');
        $this->assertSame('xlsm', $request->getFormat('Application/Vnd.MS-Excel.Sheet.MacroEnabled.12'));

        $request->setFormat('custom', 'application/vnd.foo.api;version=A');
        $this->assertSame('custom', $request->getFormat('Application/Vnd.Foo.Api;version=A'));
        $this->assertNull($request->getFormat('application/vnd.foo.api;version=a'));
    }

    public function testGetFormatReturnsTheLastFormatRegisteredForAMimeType()
    {
        $request = new Request();
        $this->assertSame('json', $request->getFormat('application/json'));

        $request->setFormat('custom', ['Application/JSON', 'text/x-custom']);
        $this->assertSame('custom', $request->getFormat('application/json'));
        $this->assertSame('custom', $request->getFormat('application/json; charset=utf-8'));
        $this->assertSame('json', $request->getFormat('application/x-json'));
    }

    public function testGetFormatUsesTheFormatsOfChildClasses()
    {
        $this->assertSame('json', (new Request())->getFormat('application/json'));

        $request = new class extends Request {
            protected static ?array $formats = null;

            protected static function initializeFormats(): void
            {
                static::$formats = ['custom' => ['application/json']];
            }
        };
        $this->assertSame('custom', $request->getFormat('application/json'));
        $this->assertNull($request->getFormat('text/html'));

        $this->assertSame('json', (new Request())->getFormat('application/json'));
    }

    public static function getFormatToMimeTypeMapProvider()
    {
        return [
            ['txt', ['text/plain']],
            ['js', ['application/javascript', 'application/x-javascript', 'text/javascript']],
            ['css', ['text/css']],
            ['json', ['application/json', 'application/x-json']],
            ['jsonld', ['application/ld+json']],
            ['xml', ['text/xml', 'application/xml', 'application/x-xml']],
            ['rdf', ['application/rdf+xml']],
            ['atom', ['application/atom+xml']],
            ['form', ['application/x-www-form-urlencoded', 'multipart/form-data']],
            ['rss', ['application/rss+xml']],
            ['soap', ['application/soap+xml']],
            ['html', ['text/html', 'application/xhtml+xml']],
            ['problem', ['application/problem+json']],
            ['hal', ['application/hal+json', 'application/hal+xml']],
            ['jsonapi', ['application/vnd.api+json']],
            ['yaml', ['text/yaml', 'application/x-yaml']],
            ['wbxml', ['application/vnd.wap.wbxml']],
        ];
    }

    #[DataProvider('getFormatWithSubtypeFallbackProvider')]
    public function testGetFormatFromMimeTypeWithSubtypeFallback($expectedFormat, $mimeTypes)
    {
        $request = new Request();
        foreach ($mimeTypes as $mime) {
            $this->assertEquals($expectedFormat, $request->getFormat($mime, true));
        }
    }

    public static function getFormatWithSubtypeFallbackProvider()
    {
        return [
            ['cbor', ['application/example+cbor']],
            ['asn1', ['application/ber-stream+ber', 'application/secure-data+der']],
            ['zip', ['application/foobar+zip']],
            ['tlv', ['application/device-config+tlv']],
            ['pdf', ['application/pdf']],
            ['csv', ['text/csv']],
        ];
    }

    #[DataProvider('getStructuredSuffixFormatProvider')]
    public function testGetStructuredSuffixFormat(?string $expectedFormat, ?string $mimeType)
    {
        $this->assertSame($expectedFormat, Request::getStructuredSuffixFormat($mimeType));
    }

    public static function getStructuredSuffixFormatProvider()
    {
        return [
            'registered alias resolves to its suffix format' => ['json', 'application/vnd.api+json'],
            'unregistered media type resolves to its suffix format' => ['json', 'application/vnd.acme.error+json'],
            'xml suffix' => ['xml', 'application/hal+xml'],
            'last suffix wins' => ['xml', 'application/foo+bar+xml'],
            'parameters are ignored' => ['json', 'application/vnd.api+json; charset=utf-8'],
            'mixed case' => ['json', 'Application/Vnd.Api+JSON; charset=utf-8'],
            'no suffix' => [null, 'application/json'],
            'unknown suffix' => [null, 'application/foo+bar'],
            'non-application type' => [null, 'image/svg+xml'],
            'empty mime type' => [null, ''],
            'null mime type' => [null, null],
        ];
    }

    public function testGetUri()
    {
        $server = [];

        // Standard Request on non default PORT
        // http://host:8080/index.php/path/info?query=string

        $server['HTTP_HOST'] = 'host:8080';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '8080';

        $server['QUERY_STRING'] = 'query=string';
        $server['REQUEST_URI'] = '/index.php/path/info?query=string';
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PATH_INFO'] = '/path/info';
        $server['PATH_TRANSLATED'] = 'redirect:/index.php/path/info';
        $server['PHP_SELF'] = '/index_dev.php/path/info';
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';

        $request = new Request();

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host:8080/index.php/path/info?query=string', $request->getUri(), '->getUri() with non default port');

        // Use std port number
        $server['HTTP_HOST'] = 'host';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host/index.php/path/info?query=string', $request->getUri(), '->getUri() with default port');

        // Without HOST HEADER
        unset($server['HTTP_HOST']);
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://servername/index.php/path/info?query=string', $request->getUri(), '->getUri() with default port without HOST_HEADER');

        // Request with URL REWRITING (hide index.php)
        //   RewriteCond %{REQUEST_FILENAME} !-f
        //   RewriteRule ^(.*)$ index.php [QSA,L]
        // http://host:8080/path/info?query=string
        $server = [];
        $server['HTTP_HOST'] = 'host:8080';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '8080';

        $server['REDIRECT_QUERY_STRING'] = 'query=string';
        $server['REDIRECT_URL'] = '/path/info';
        $server['QUERY_STRING'] = 'query=string';
        $server['REQUEST_URI'] = '/path/info?toto=test&1=1';
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PHP_SELF'] = '/index.php';
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';

        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://host:8080/path/info?query=string', $request->getUri(), '->getUri() with rewrite');

        // Use std port number
        //  http://host/path/info?query=string
        $server['HTTP_HOST'] = 'host';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host/path/info?query=string', $request->getUri(), '->getUri() with rewrite and default port');

        // Without HOST HEADER
        unset($server['HTTP_HOST']);
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://servername/path/info?query=string', $request->getUri(), '->getUri() with rewrite, default port without HOST_HEADER');

        // With encoded characters

        $server = [
            'HTTP_HOST' => 'host:8080',
            'SERVER_NAME' => 'servername',
            'SERVER_PORT' => '8080',
            'QUERY_STRING' => 'query=string',
            'REQUEST_URI' => '/ba%20se/index_dev.php/foo%20bar/in+fo?query=string',
            'SCRIPT_NAME' => '/ba se/index_dev.php',
            'PATH_TRANSLATED' => 'redirect:/index.php/foo bar/in+fo',
            'PHP_SELF' => '/ba se/index_dev.php/path/info',
            'SCRIPT_FILENAME' => '/some/where/ba se/index_dev.php',
        ];

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals(
            'http://host:8080/ba%20se/index_dev.php/foo%20bar/in+fo?query=string',
            $request->getUri()
        );

        // with user info

        $server['PHP_AUTH_USER'] = 'fabien';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://host:8080/ba%20se/index_dev.php/foo%20bar/in+fo?query=string', $request->getUri());

        $server['PHP_AUTH_PW'] = 'symfony';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://host:8080/ba%20se/index_dev.php/foo%20bar/in+fo?query=string', $request->getUri());
    }

    public function testGetUriForPath()
    {
        $request = Request::create('http://test.com/foo?bar=baz');
        $this->assertEquals('http://test.com/some/path', $request->getUriForPath('/some/path'));

        $request = Request::create('http://test.com:90/foo?bar=baz');
        $this->assertEquals('http://test.com:90/some/path', $request->getUriForPath('/some/path'));

        $request = Request::create('https://test.com/foo?bar=baz');
        $this->assertEquals('https://test.com/some/path', $request->getUriForPath('/some/path'));

        $request = Request::create('https://test.com:90/foo?bar=baz');
        $this->assertEquals('https://test.com:90/some/path', $request->getUriForPath('/some/path'));

        $server = [];

        // Standard Request on non default PORT
        // http://host:8080/index.php/path/info?query=string

        $server['HTTP_HOST'] = 'host:8080';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '8080';

        $server['QUERY_STRING'] = 'query=string';
        $server['REQUEST_URI'] = '/index.php/path/info?query=string';
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PATH_INFO'] = '/path/info';
        $server['PATH_TRANSLATED'] = 'redirect:/index.php/path/info';
        $server['PHP_SELF'] = '/index_dev.php/path/info';
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';

        $request = new Request();

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host:8080/index.php/some/path', $request->getUriForPath('/some/path'), '->getUriForPath() with non default port');

        // Use std port number
        $server['HTTP_HOST'] = 'host';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host/index.php/some/path', $request->getUriForPath('/some/path'), '->getUriForPath() with default port');

        // Without HOST HEADER
        unset($server['HTTP_HOST']);
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://servername/index.php/some/path', $request->getUriForPath('/some/path'), '->getUriForPath() with default port without HOST_HEADER');

        // Request with URL REWRITING (hide index.php)
        //   RewriteCond %{REQUEST_FILENAME} !-f
        //   RewriteRule ^(.*)$ index.php [QSA,L]
        // http://host:8080/path/info?query=string
        $server = [];
        $server['HTTP_HOST'] = 'host:8080';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '8080';

        $server['REDIRECT_QUERY_STRING'] = 'query=string';
        $server['REDIRECT_URL'] = '/path/info';
        $server['QUERY_STRING'] = 'query=string';
        $server['REQUEST_URI'] = '/path/info?toto=test&1=1';
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PHP_SELF'] = '/index.php';
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';

        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://host:8080/some/path', $request->getUriForPath('/some/path'), '->getUri() with rewrite');

        // Use std port number
        //  http://host/path/info?query=string
        $server['HTTP_HOST'] = 'host';
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://host/some/path', $request->getUriForPath('/some/path'), '->getUriForPath() with rewrite and default port');

        // Without HOST HEADER
        unset($server['HTTP_HOST']);
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '80';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('http://servername/some/path', $request->getUriForPath('/some/path'), '->getUriForPath() with rewrite, default port without HOST_HEADER');
        $this->assertEquals('servername', $request->getHttpHost());

        // with user info

        $server['PHP_AUTH_USER'] = 'fabien';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername/some/path', $request->getUriForPath('/some/path'));

        $server['PHP_AUTH_PW'] = 'symfony';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername/some/path', $request->getUriForPath('/some/path'));
    }

    #[DataProvider('getRelativeUriForPathData')]
    public function testGetRelativeUriForPath($expected, $pathinfo, $path)
    {
        $this->assertEquals($expected, Request::create($pathinfo)->getRelativeUriForPath($path));
    }

    public static function getRelativeUriForPathData()
    {
        return [
            ['me.png', '/foo', '/me.png'],
            ['../me.png', '/foo/bar', '/me.png'],
            ['me.png', '/foo/bar', '/foo/me.png'],
            ['../baz/me.png', '/foo/bar/b', '/foo/baz/me.png'],
            ['../../fooz/baz/me.png', '/foo/bar/b', '/fooz/baz/me.png'],
            ['baz/me.png', '/foo/bar/b', 'baz/me.png'],
            ['./\\\\example.com', '/foo/bar', '/foo/\\\\example.com'],
            ['./\\/example.com', '/foo/bar', '/foo/\\/example.com'],
            ['./ //example.com', '/foo/bar', '/foo/ //example.com'],
            ["./\t//example.com", '/foo/bar', "/foo/\t//example.com"],
        ];
    }

    public function testGetUserInfo()
    {
        $request = new Request();

        $server = ['PHP_AUTH_USER' => 'fabien'];
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('fabien', $request->getUserInfo());

        $server['PHP_AUTH_USER'] = '0';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('0', $request->getUserInfo());

        $server['PHP_AUTH_PW'] = '0';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('0:0', $request->getUserInfo());
    }

    public function testGetSchemeAndHttpHost()
    {
        $request = new Request();

        $server = [];
        $server['SERVER_NAME'] = 'servername';
        $server['SERVER_PORT'] = '90';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername:90', $request->getSchemeAndHttpHost());

        $server['PHP_AUTH_USER'] = 'fabien';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername:90', $request->getSchemeAndHttpHost());

        $server['PHP_AUTH_USER'] = '0';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername:90', $request->getSchemeAndHttpHost());

        $server['PHP_AUTH_PW'] = '0';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('http://servername:90', $request->getSchemeAndHttpHost());
    }

    #[DataProvider('getQueryStringNormalizationData')]
    public function testGetQueryString($query, $expectedQuery, $msg)
    {
        $request = new Request();

        $request->server->set('QUERY_STRING', $query);
        $this->assertSame($expectedQuery, $request->getQueryString(), $msg);
    }

    public static function getQueryStringNormalizationData()
    {
        return [
            ['foo', 'foo=', 'works with valueless parameters'],
            ['foo=', 'foo=', 'includes a dangling equal sign'],
            ['bar=&foo=bar', 'bar=&foo=bar', '->works with empty parameters'],
            ['foo=bar&bar=', 'bar=&foo=bar', 'sorts keys alphabetically'],

            // GET parameters, that are submitted from an HTML form, encode spaces as "+" by default (as defined in enctype application/x-www-form-urlencoded).
            // PHP also converts "+" to spaces when filling the global _GET or when using the function parse_str.
            ['baz=Foo%20Baz&bar=Foo+Bar', 'bar=Foo%20Bar&baz=Foo%20Baz', 'normalizes spaces in both encodings "%20" and "+"'],

            ['foo[]=1&foo[]=2', 'foo%5B0%5D=1&foo%5B1%5D=2', 'allows array notation'],
            ['foo=1&foo=2', 'foo=2', 'merges repeated parameters'],
            ['pa%3Dram=foo%26bar%3Dbaz&test=test', 'pa%3Dram=foo%26bar%3Dbaz&test=test', 'works with encoded delimiters'],
            ['0', '0=', 'allows "0"'],
            ['Foo Bar&Foo%20Baz', 'Foo%20Bar=&Foo%20Baz=', 'normalizes encoding in keys'],
            ['bar=Foo Bar&baz=Foo%20Baz', 'bar=Foo%20Bar&baz=Foo%20Baz', 'normalizes encoding in values'],
            ['foo=bar&&&test&&', 'foo=bar&test=', 'removes unneeded delimiters'],
            ['formula=e=m*c^2', 'formula=e%3Dm%2Ac%5E2', 'correctly treats only the first "=" as delimiter and the next as value'],

            // Ignore pairs with empty key, even if there was a value, e.g. "=value", as such nameless values cannot be retrieved anyway.
            // PHP also does not include them when building _GET.
            ['foo=bar&=a=b&=x=y', 'foo=bar', 'removes params with empty key'],

            // Don't reorder nested query string keys
            ['foo[]=Z&foo[]=A', 'foo%5B0%5D=Z&foo%5B1%5D=A', 'keeps order of values'],
            ['foo[Z]=B&foo[A]=B', 'foo%5BZ%5D=B&foo%5BA%5D=B', 'keeps order of keys'],

            ['utf8=✓', 'utf8=%E2%9C%93', 'encodes UTF-8'],

            ['b=1&a.b=2', 'a.b=2&b=1', 'keeps the dots of names'],
        ];
    }

    #[DataProvider('provideQueryStringsWithNamesThatPhpMerges')]
    public function testGetQueryStringKeepsTheOrderOfNamesThatPhpMerges(string $query, string $expectedQuery)
    {
        $request = new Request();
        $request->server->set('QUERY_STRING', $query);

        $this->assertSame($expectedQuery, $request->getQueryString());

        parse_str($query, $params);
        parse_str($expectedQuery, $expectedParams);
        $this->assertSame($params, $expectedParams);
    }

    public static function provideQueryStringsWithNamesThatPhpMerges(): iterable
    {
        yield ['a.b=1&a_b=2', 'a.b=1&a_b=2'];
        yield ['a_b=2&a.b=1', 'a_b=2&a.b=1'];
        yield ['c=0&a_b=2&a%2Eb=1&a=3', 'c=0&a_b=2&a.b=1&a=3'];
        yield ['a_b=1&a.b=2&a_b=3', 'a_b=1&a.b=2&a_b=3'];
        yield ['a_b=2&a+b=x y', 'a_b=2&a%20b=x%20y'];
        yield ['a_b[]=1&a.b[]=2', 'a_b%5B%5D=1&a.b%5B%5D=2'];
        yield ['a_b=2&a[b=1', 'a_b=2&a%5Bb=1'];
        yield ['a_b=2&&a.b&=x&c="<b>"', 'a_b=2&a.b=&=x&c=%22%3Cb%3E%22'];
    }

    #[DataProvider('provideQueriesWithMorePairsThanMaxInputVars')]
    public function testGetUriDescribesTheParametersPhpReads(string $pair, string $expectedQuery)
    {
        $query = 'lang=xx'.str_repeat('&'.$pair, (int) \ini_get('max_input_vars') - 1).'&lang=fr';

        @parse_str($query, $parameters);
        $request = new Request($parameters, [], [], [], [], ['HTTP_HOST' => 'localhost', 'QUERY_STRING' => $query]);

        $this->assertSame($expectedQuery, http_build_query($parameters));
        $this->assertSame($expectedQuery, @Request::normalizeQueryString($query));
        $this->assertSame($expectedQuery, @$request->getQueryString());
        $this->assertSame('http://localhost/?'.$expectedQuery, @$request->getUri());
    }

    public static function provideQueriesWithMorePairsThanMaxInputVars()
    {
        return [
            'space' => ['+', 'lang=xx'],
            'encoded space' => ['%20', 'lang=xx'],
            'name after a NUL byte' => ['%00x', 'lang=xx'],
            'spaces with a value' => ['+=x', 'lang=xx'],
            'parameter' => ['x=1', 'lang=xx&x=1'],
        ];
    }

    public function testGetQueryStringReturnsNull()
    {
        $request = new Request();

        $this->assertNull($request->getQueryString(), '->getQueryString() returns null for non-existent query string');

        $request->server->set('QUERY_STRING', '');
        $this->assertNull($request->getQueryString(), '->getQueryString() returns null for empty query string');
    }

    public function testGetHost()
    {
        $request = new Request();

        $request->initialize(['foo' => 'bar']);
        $this->assertEquals('', $request->getHost(), '->getHost() return empty string if not initialized');

        $request->initialize([], [], [], [], [], ['HTTP_HOST' => 'www.example.com']);
        $this->assertEquals('www.example.com', $request->getHost(), '->getHost() from Host Header');

        // Host header with port number
        $request->initialize([], [], [], [], [], ['HTTP_HOST' => 'www.example.com:8080']);
        $this->assertEquals('www.example.com', $request->getHost(), '->getHost() from Host Header with port number');

        // Server values
        $request->initialize([], [], [], [], [], ['SERVER_NAME' => 'www.example.com']);
        $this->assertEquals('www.example.com', $request->getHost(), '->getHost() from server name');

        $request->initialize([], [], [], [], [], ['SERVER_NAME' => 'www.example.com', 'HTTP_HOST' => 'www.host.com']);
        $this->assertEquals('www.host.com', $request->getHost(), '->getHost() value from Host header has priority over SERVER_NAME ');
    }

    public function testGetPort()
    {
        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
        ]);
        $port = $request->getPort();

        $this->assertEquals(80, $port, 'Without trusted proxies FORWARDED_PROTO and FORWARDED_PORT are ignored.');

        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '8443',
        ]);
        $this->assertEquals(80, $request->getPort(), 'With PROTO and PORT on untrusted connection server value takes precedence.');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertEquals(8443, $request->getPort(), 'With PROTO and PORT set PORT takes precedence.');

        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $this->assertEquals(80, $request->getPort(), 'With only PROTO set getPort() ignores trusted headers on untrusted connection.');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertEquals(443, $request->getPort(), 'With only PROTO set getPort() defaults to 443.');

        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]);
        $this->assertEquals(80, $request->getPort(), 'If X_FORWARDED_PROTO is set to HTTP getPort() ignores trusted headers on untrusted connection.');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertEquals(80, $request->getPort(), 'If X_FORWARDED_PROTO is set to HTTP getPort() returns port of the original request.');

        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'On',
        ]);
        $this->assertEquals(80, $request->getPort(), 'With only PROTO set and value is On, getPort() ignores trusted headers on untrusted connection.');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertEquals(443, $request->getPort(), 'With only PROTO set and value is On, getPort() defaults to 443.');

        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => '1',
        ]);
        $this->assertEquals(80, $request->getPort(), 'With only PROTO set and value is 1, getPort() ignores trusted headers on untrusted connection.');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertEquals(443, $request->getPort(), 'With only PROTO set and value is 1, getPort() defaults to 443.');

        $request = Request::create('http://example.com', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'something-else',
        ]);
        $port = $request->getPort();
        $this->assertEquals(80, $port, 'With only PROTO set and value is not recognized, getPort() defaults to 80.');
    }

    public function testGetHostWithFakeHttpHostValue()
    {
        $this->expectException(\RuntimeException::class);
        $request = new Request();
        $request->initialize([], [], [], [], [], ['HTTP_HOST' => 'www.host.com?query=string']);
        $request->getHost();
    }

    public function testGetSetMethod()
    {
        $request = new Request();

        $this->assertEquals('GET', $request->getMethod(), '->getMethod() returns GET if no method is defined');

        $request->setMethod('get');
        $this->assertEquals('GET', $request->getMethod(), '->getMethod() returns an uppercased string');

        $request->setMethod('PURGE');
        $this->assertEquals('PURGE', $request->getMethod(), '->getMethod() returns the method even if it is not a standard one');

        $request->setMethod('POST');
        $this->assertEquals('POST', $request->getMethod(), '->getMethod() returns the method POST if no _method is defined');

        $request->setMethod('POST');
        $request->request->set('_method', 'purge');
        $this->assertEquals('POST', $request->getMethod(), '->getMethod() does not return the method from _method if defined and POST but support not enabled');

        $request = new Request();
        $request->setMethod('POST');
        $request->request->set('_method', 'purge');

        $this->assertFalse(Request::getHttpMethodParameterOverride(), 'httpMethodParameterOverride should be disabled by default');

        Request::enableHttpMethodParameterOverride();

        $this->assertTrue(Request::getHttpMethodParameterOverride(), 'httpMethodParameterOverride should be enabled now but it is not');

        $this->assertEquals('PURGE', $request->getMethod(), '->getMethod() returns the method from _method if defined and POST');
        $this->disableHttpMethodParameterOverride();

        $request = new Request();
        $request->setMethod('POST');
        $request->query->set('_method', 'purge');
        $this->assertEquals('POST', $request->getMethod(), '->getMethod() does not return the method from _method if defined and POST but support not enabled');

        $request = new Request();
        $request->setMethod('POST');
        $request->query->set('_method', 'purge');
        Request::enableHttpMethodParameterOverride();
        $this->assertEquals('PURGE', $request->getMethod(), '->getMethod() returns the method from _method if defined and POST');
        $this->disableHttpMethodParameterOverride();

        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'delete');
        $this->assertEquals('DELETE', $request->getMethod(), '->getMethod() returns the method from X-HTTP-Method-Override even though _method is set if defined and POST');

        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'delete');
        $this->assertEquals('DELETE', $request->getMethod(), '->getMethod() returns the method from X-HTTP-Method-Override if defined and POST');

        $request = new Request();
        $request->setMethod('POST');
        $request->query->set('_method', ['delete', 'patch']);
        $this->assertSame('POST', $request->getMethod(), '->getMethod() returns the request method if invalid type is defined in query');
    }

    public function testUnsafeMethodOverride()
    {
        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'get');

        $this->assertSame('POST', $request->getMethod());
    }

    #[TestWith([''])]
    #[TestWith(['PUT '])]
    public function testInvalidMethodOverrideHeader(string $method)
    {
        $request = new Request();
        $request->setMethod('POST');
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', $method);

        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Invalid HTTP method override.');

        $request->getMethod();
    }

    public function testEmptyMethodOverrideParameter()
    {
        $request = new Request();
        $request->setMethod('POST');
        $request->request->set('_method', '');
        Request::enableHttpMethodParameterOverride();

        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Invalid HTTP method override.');

        try {
            $request->getMethod();
        } finally {
            $this->disableHttpMethodParameterOverride();
        }
    }

    #[DataProvider('getClientIpsProvider')]
    public function testGetClientIp($expected, $remoteAddr, $httpForwardedFor, $trustedProxies)
    {
        $request = $this->getRequestInstanceForClientIpTests($remoteAddr, $httpForwardedFor, $trustedProxies);

        $this->assertEquals($expected[0], $request->getClientIp());
    }

    #[DataProvider('getClientIpsProvider')]
    public function testGetClientIps($expected, $remoteAddr, $httpForwardedFor, $trustedProxies)
    {
        $request = $this->getRequestInstanceForClientIpTests($remoteAddr, $httpForwardedFor, $trustedProxies);

        $this->assertEquals($expected, $request->getClientIps());
    }

    #[DataProvider('getClientIpsForwardedProvider')]
    public function testGetClientIpsForwarded($expected, $remoteAddr, $httpForwarded, $trustedProxies)
    {
        $request = $this->getRequestInstanceForClientIpsForwardedTests($remoteAddr, $httpForwarded, $trustedProxies);

        $this->assertEquals($expected, $request->getClientIps());
    }

    public static function getClientIpsForwardedProvider()
    {
        //              $expected                                  $remoteAddr  $httpForwarded                                       $trustedProxies
        return [
            [['127.0.0.1'],                              '127.0.0.1', 'for="_gazonk"',                                      null],
            [['127.0.0.1'],                              '127.0.0.1', 'for="_gazonk"',                                      ['127.0.0.1']],
            [['127.0.0.1'],                              '127.0.0.1', 'for=10.1.2.3, for=unknown',                          ['127.0.0.1']],
            [['127.0.0.1'],                              '127.0.0.1', 'for=10.1.2.3, for="_hidden"',                        ['127.0.0.1']],
            [['88.88.88.88'],                            '127.0.0.1', 'for="88.88.88.88:80"',                               ['127.0.0.1']],
            [['192.0.2.60'],                             '::1',       'for=192.0.2.60;proto=http;by=203.0.113.43',          ['::1']],
            [['2620:0:1cfe:face:b00c::3', '192.0.2.43'], '::1',       'for=192.0.2.43, for="[2620:0:1cfe:face:b00c::3]"',   ['::1']],
            [['2001:db8:cafe::17'],                      '::1',       'for="[2001:db8:cafe::17]:4711"',                     ['::1']],
            [['::1'],                                    '::1',       'for="[2001:db8::1"',                                 ['::1']],
            [['::ffff:8.8.8.8', '192.0.2.43'],           '::1',       'for=192.0.2.43, for="[::ffff:8.8.8.8]"',             ['::1']],
            [['::ffff:8.8.8.8', '192.0.2.43'],           '::1',       'for=192.0.2.43, for="[::ffff:8.8.8.8]:4711"',        ['::1']],
            [['::ffff:8.8.8.8'],                         '::1',       'for="[::ffff:8.8.8.8]"',                             ['::1']],
            [['::ffff:8.8.8.8'],                         '::1',       'for="[::ffff:8.8.8.8]:4711"',                        ['::1']],
        ];
    }

    #[DataProvider('provideForwardedHeadersWithAnUnterminatedQuotedString')]
    public function testGetClientIpsRejectsForwardedHeadersWithAnUnterminatedQuotedString(string $httpForwarded)
    {
        $request = $this->getRequestInstanceForClientIpsForwardedTests('10.0.0.1', $httpForwarded, ['10.0.0.1']);

        try {
            $request->getClientIps();
            $this->fail('A header that cannot be parsed must be rejected.');
        } catch (ConflictingHeadersException $e) {
            $this->assertSame('The request has a trusted "FORWARDED" header that cannot be parsed.', $e->getMessage());
        }

        $this->assertSame(['0.0.0.0', '10.0.0.1'], $request->getClientIps());
        $this->assertSame('0.0.0.0', $request->getClientIp());
    }

    #[DataProvider('provideGettersOfForwardedValues')]
    public function testForwardedHeadersWithAnUnterminatedQuotedStringAreRejectedForAllValues(string $getter, $fallback)
    {
        $request = $this->getRequestInstanceForClientIpsForwardedTests('10.0.0.1', 'for=1.2.3.4;host=foo.example;proto=https;by=", for=5.6.7.8', ['10.0.0.1']);
        $request->headers->set('Host', 'example.com');

        try {
            $request->$getter();
            $this->fail('A header that cannot be parsed must be rejected.');
        } catch (ConflictingHeadersException $e) {
            $this->assertSame('The request has a trusted "FORWARDED" header that cannot be parsed.', $e->getMessage());
        }

        $this->assertSame($fallback, $request->$getter());
    }

    public static function provideGettersOfForwardedValues(): iterable
    {
        yield ['getHost', 'example.com'];
        yield ['isSecure', false];
        yield ['getPort', 80];
    }

    public static function provideForwardedHeadersWithAnUnterminatedQuotedString(): iterable
    {
        yield ['for=6.6.6.6, for=", for=1.2.3.4'];
        yield ['for=6.6.6.6, for="x, for="[2001:db8::1]"'];
        yield ['for=6.6.6.6, for="x\", for=1.2.3.4'];
        yield ['for=6.6.6.6;by="x, for=1.2.3.4'];
        yield ['for=", for=1.2.3.4'];
    }

    public function testGetClientIpsKeepsForwardedHeadersWithClosedQuotedStrings()
    {
        $request = $this->getRequestInstanceForClientIpsForwardedTests('10.0.0.1', 'for="6.6.6.6, \"x", for="[2001:db8::1]"', ['10.0.0.1']);

        $this->assertSame(['2001:db8::1'], $request->getClientIps());
    }

    public function testGetClientIpsKeepsTheLastHopAfterALongQuotedString()
    {
        $request = $this->getRequestInstanceForClientIpsForwardedTests('10.0.0.1', 'for=6.6.6.6, for="_'.str_repeat('a', 10000).'", for=1.2.3.4', ['10.0.0.1']);

        $this->assertSame('1.2.3.4', $request->getClientIp());
    }

    public static function getClientIpsProvider()
    {
        //        $expected                          $remoteAddr                 $httpForwardedFor            $trustedProxies
        return [
            // simple IPv4
            [['88.88.88.88'],              '88.88.88.88',              null,                        null],
            // trust the IPv4 remote addr
            [['88.88.88.88'],              '88.88.88.88',              null,                        ['88.88.88.88']],

            // simple IPv6
            [['::1'],                      '::1',                      null,                        null],
            // trust the IPv6 remote addr
            [['::1'],                      '::1',                      null,                        ['::1']],

            // forwarded for with remote IPv4 addr not trusted
            [['127.0.0.1'],                '127.0.0.1',                '88.88.88.88',               null],
            // forwarded for with remote IPv4 addr trusted + comma
            [['88.88.88.88'],              '127.0.0.1',                '88.88.88.88,',              ['127.0.0.1']],
            // forwarded for with remote IPv4 and all FF addrs trusted
            [['88.88.88.88'],              '127.0.0.1',                '88.88.88.88',               ['127.0.0.1', '88.88.88.88']],
            // forwarded for with remote IPv4 range trusted
            [['88.88.88.88'],              '123.45.67.89',             '88.88.88.88',               ['123.45.67.0/24']],
            // forwarded for with remote IPv4-mapped addr in a trusted IPv4 range
            [['88.88.88.88'],              '::ffff:123.45.67.89',      '88.88.88.88',               ['123.45.67.0/24']],
            // forwarded for with remote IPv4-mapped addr out of the trusted IPv4 range
            [['::ffff:123.45.68.89'],      '::ffff:123.45.68.89',      '88.88.88.88',               ['123.45.67.0/24']],

            // forwarded for with remote IPv6 addr not trusted
            [['1620:0:1cfe:face:b00c::3'], '1620:0:1cfe:face:b00c::3', '2620:0:1cfe:face:b00c::3',  null],
            // forwarded for with remote IPv6 addr trusted
            [['2620:0:1cfe:face:b00c::3'], '1620:0:1cfe:face:b00c::3', '2620:0:1cfe:face:b00c::3',  ['1620:0:1cfe:face:b00c::3']],
            // forwarded for with remote IPv6 range trusted
            [['88.88.88.88'],              '2a01:198:603:0:396e:4789:8e99:890f', '88.88.88.88',     ['2a01:198:603:0::/65']],

            // multiple forwarded for with remote IPv4 addr trusted
            [['88.88.88.88', '87.65.43.21', '127.0.0.1'], '123.45.67.89', '127.0.0.1, 87.65.43.21, 88.88.88.88', ['123.45.67.89']],
            // multiple forwarded for with remote IPv4 addr and some reverse proxies trusted
            [['87.65.43.21', '127.0.0.1'], '123.45.67.89',             '127.0.0.1, 87.65.43.21, 88.88.88.88', ['123.45.67.89', '88.88.88.88']],
            // multiple forwarded for with remote IPv4 addr and some reverse proxies trusted but in the middle
            [['88.88.88.88', '127.0.0.1'], '123.45.67.89',             '127.0.0.1, 87.65.43.21, 88.88.88.88', ['123.45.67.89', '87.65.43.21']],
            // multiple forwarded for with remote IPv4 addr and all reverse proxies trusted
            [['127.0.0.1'],                '123.45.67.89',             '127.0.0.1, 87.65.43.21, 88.88.88.88', ['123.45.67.89', '87.65.43.21', '88.88.88.88', '127.0.0.1']],

            // multiple forwarded for with remote IPv6 addr trusted
            [['2620:0:1cfe:face:b00c::3', '3620:0:1cfe:face:b00c::3'], '1620:0:1cfe:face:b00c::3', '3620:0:1cfe:face:b00c::3,2620:0:1cfe:face:b00c::3', ['1620:0:1cfe:face:b00c::3']],
            // multiple forwarded for with remote IPv6 addr and some reverse proxies trusted
            [['3620:0:1cfe:face:b00c::3'], '1620:0:1cfe:face:b00c::3', '3620:0:1cfe:face:b00c::3,2620:0:1cfe:face:b00c::3', ['1620:0:1cfe:face:b00c::3', '2620:0:1cfe:face:b00c::3']],
            // multiple forwarded for with remote IPv4 addr and some reverse proxies trusted but in the middle
            [['2620:0:1cfe:face:b00c::3', '4620:0:1cfe:face:b00c::3'], '1620:0:1cfe:face:b00c::3', '4620:0:1cfe:face:b00c::3,3620:0:1cfe:face:b00c::3,2620:0:1cfe:face:b00c::3', ['1620:0:1cfe:face:b00c::3', '3620:0:1cfe:face:b00c::3']],

            // client IP with port
            [['88.88.88.88'], '127.0.0.1', '88.88.88.88:12345, 127.0.0.1', ['127.0.0.1']],
            // client IPv6 with brackets and port
            [['2001:db8::1'], '127.0.0.1', '[2001:db8::1]:8080', ['127.0.0.1']],

            // IPv4-mapped IPv6 addresses, with or without brackets and port
            [['::ffff:8.8.8.8', '88.88.88.88'], '127.0.0.1', '88.88.88.88, [::ffff:8.8.8.8]', ['127.0.0.1']],
            [['::ffff:8.8.8.8', '88.88.88.88'], '127.0.0.1', '88.88.88.88, [::ffff:8.8.8.8]:4711', ['127.0.0.1']],
            [['0:0:0:0:0:ffff:8.8.8.8', '88.88.88.88'], '127.0.0.1', '88.88.88.88, 0:0:0:0:0:ffff:8.8.8.8', ['127.0.0.1']],
            [['::ffff:8.8.8.8'], '127.0.0.1', '[::ffff:8.8.8.8]', ['127.0.0.1']],
            [['::ffff:8.8.8.8'], '127.0.0.1', '[::ffff:8.8.8.8]:4711', ['127.0.0.1']],
            [['0:0:0:0:0:ffff:8.8.8.8'], '127.0.0.1', '0:0:0:0:0:ffff:8.8.8.8', ['127.0.0.1']],

            // invalid forwarded IP is ignored
            [['88.88.88.88'], '127.0.0.1', 'unknown,88.88.88.88', ['127.0.0.1']],
            [['88.88.88.88'], '127.0.0.1', '}__test|O:21:&quot;JDatabaseDriverMysqli&quot;:3:{s:2,88.88.88.88', ['127.0.0.1']],

            // a hop that isn't an IP hides the client, so the values on its left are ignored
            [['127.0.0.1'], '127.0.0.1', '10.1.2.3, unknown', ['127.0.0.1']],
            [['127.0.0.1'], '127.0.0.1', '10.1.2.3, _hidden', ['127.0.0.1']],
            [['127.0.0.1'], '127.0.0.1', '10.1.2.3, unix:', ['127.0.0.1']],
            [['127.0.0.1'], '127.0.0.1', '10.1.2.3, [2001:db8::1', ['127.0.0.1']],
            [['127.0.0.1'], '127.0.0.1', '123.45.67.89, unknown', ['127.0.0.1', '123.45.67.89']],
            [['123.45.67.89'], '127.0.0.1', '10.1.2.3, unknown, 123.45.67.89', ['127.0.0.1', '123.45.67.89']],
            [['88.88.88.88', '10.1.2.3'], '127.0.0.1', '10.1.2.3, unknown, 88.88.88.88', ['127.0.0.1']],
        ];
    }

    #[DataProvider('getClientIpsWithConflictingHeadersProvider')]
    public function testGetClientIpsWithConflictingHeaders($httpForwarded, $httpXForwardedFor)
    {
        $this->expectException(ConflictingHeadersException::class);
        $request = new Request();

        $server = [
            'REMOTE_ADDR' => '88.88.88.88',
            'HTTP_FORWARDED' => $httpForwarded,
            'HTTP_X_FORWARDED_FOR' => $httpXForwardedFor,
        ];

        Request::setTrustedProxies(['88.88.88.88'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED);

        $request->initialize([], [], [], [], [], $server);

        $request->getClientIps();
    }

    #[DataProvider('getClientIpsWithConflictingHeadersProvider')]
    public function testGetClientIpsOnlyXHttpForwardedForTrusted($httpForwarded, $httpXForwardedFor)
    {
        $request = new Request();

        $server = [
            'REMOTE_ADDR' => '88.88.88.88',
            'HTTP_FORWARDED' => $httpForwarded,
            'HTTP_X_FORWARDED_FOR' => $httpXForwardedFor,
        ];

        Request::setTrustedProxies(['88.88.88.88'], Request::HEADER_X_FORWARDED_FOR);

        $request->initialize([], [], [], [], [], $server);

        $this->assertSame(array_reverse(explode(',', $httpXForwardedFor)), $request->getClientIps());
    }

    public static function getClientIpsWithConflictingHeadersProvider()
    {
        //        $httpForwarded                   $httpXForwardedFor
        return [
            ['for=87.65.43.21',                 '192.0.2.60'],
            ['for=87.65.43.21, for=192.0.2.60', '192.0.2.60'],
            ['for=192.0.2.60',                  '192.0.2.60,87.65.43.21'],
            ['for="::face", for=192.0.2.60',    '192.0.2.60,192.0.2.43'],
            ['for=87.65.43.21, for=192.0.2.60', '192.0.2.60,87.65.43.21'],
            ['for=", for=192.0.2.60',          '87.65.43.21'],
            ['by=", for=192.0.2.60',           '87.65.43.21'],
        ];
    }

    #[DataProvider('getClientIpsWithAgreeingHeadersProvider')]
    public function testGetClientIpsWithAgreeingHeaders($httpForwarded, $httpXForwardedFor, $expectedIps)
    {
        $request = new Request();

        $server = [
            'REMOTE_ADDR' => '88.88.88.88',
            'HTTP_FORWARDED' => $httpForwarded,
            'HTTP_X_FORWARDED_FOR' => $httpXForwardedFor,
        ];

        Request::setTrustedProxies(['88.88.88.88'], -1);

        $request->initialize([], [], [], [], [], $server);

        $clientIps = $request->getClientIps();

        $this->assertSame($expectedIps, $clientIps);
    }

    public static function getClientIpsWithAgreeingHeadersProvider()
    {
        //        $httpForwarded                               $httpXForwardedFor
        return [
            ['for="192.0.2.60"',                          '192.0.2.60',             ['192.0.2.60']],
            ['for=192.0.2.60, for=87.65.43.21',           '192.0.2.60,87.65.43.21', ['87.65.43.21', '192.0.2.60']],
            ['for="[::face]", for=192.0.2.60',            '::face,192.0.2.60',      ['192.0.2.60', '::face']],
            ['for="192.0.2.60:80"',                       '192.0.2.60',             ['192.0.2.60']],
            ['for=192.0.2.60;proto=http;by=203.0.113.43', '192.0.2.60',             ['192.0.2.60']],
            ['for="[2001:db8:cafe::17]:4711"',            '2001:db8:cafe::17',      ['2001:db8:cafe::17']],
        ];
    }

    #[DataProvider('getClientIpsWithSeveralHeaderLinesProvider')]
    public function testGetClientIpsWithSeveralHeaderLines(string $name, int $trustedHeaderSet, array $lines)
    {
        Request::setTrustedProxies(['10.0.0.2'], $trustedHeaderSet);

        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.2']);
        $request->headers->set($name, $lines);

        $this->assertSame(['203.0.113.9', '192.168.1.10'], $request->getClientIps());

        $lines[1] = str_replace('203.0.113.9', '203.0.113.10', $lines[1]);
        $request->headers->set($name, $lines);

        $this->assertSame(['203.0.113.10', '192.168.1.10'], $request->getClientIps());
    }

    public static function getClientIpsWithSeveralHeaderLinesProvider(): iterable
    {
        yield ['X-Forwarded-For', Request::HEADER_X_FORWARDED_FOR, ['192.168.1.10', '203.0.113.9']];
        yield ['Forwarded', Request::HEADER_FORWARDED, ['for=192.168.1.10', 'for=203.0.113.9']];
    }

    public function testPayloadRejectsStalledRequestStream()
    {
        $wrapper = new class {
            public $context;
            private string $data = '{"quantity":2}';

            public function stream_open(): bool
            {
                return true;
            }

            public function stream_stat(): array
            {
                return [];
            }

            public function stream_seek(): bool
            {
                return true;
            }

            public function stream_tell(): int
            {
                return 0;
            }

            public function stream_read(): string
            {
                [$data, $this->data] = [$this->data, ''];

                return $data;
            }

            public function stream_eof(): bool
            {
                return false;
            }
        };
        stream_wrapper_register('stalled-request', $wrapper::class);

        try {
            $request = new Request([], [], [], [], [], [], fopen('stalled-request://body', 'r'));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unable to read the request body stream.');
            $request->getPayload();
        } finally {
            stream_wrapper_unregister('stalled-request');
        }
    }

    public function testGetContentWorksTwiceInDefaultMode()
    {
        $req = new Request();
        $this->assertEquals('', $req->getContent());
        $this->assertEquals('', $req->getContent());
    }

    public function testGetContentReturnsResource()
    {
        $req = new Request();
        $retval = $req->getContent(true);
        $this->assertIsResource($retval);
        $this->assertEquals('', fread($retval, 1));
        $this->assertTrue(feof($retval));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testIncompleteRequestBodyStreamIsRejected()
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $request = Request::create('/', 'POST', [], [], [], [], str_repeat('a', 3 * 1024 * 1024));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to write the request body');
        $request->getContent(true);
    }

    public function testGetContentReturnsResourceWhenContentSetInConstructor()
    {
        $req = new Request([], [], [], [], [], [], 'MyContent');
        $resource = $req->getContent(true);

        $this->assertIsResource($resource);
        $this->assertEquals('MyContent', stream_get_contents($resource));
    }

    public function testContentAsResource()
    {
        $resource = fopen('php://memory', 'r+');
        fwrite($resource, 'My other content');
        rewind($resource);

        $req = new Request([], [], [], [], [], [], $resource);
        $this->assertEquals('My other content', stream_get_contents($req->getContent(true)));
        $this->assertEquals('My other content', $req->getContent());
    }

    public function getContentCantBeCalledTwiceWithResourcesProvider()
    {
        return [
            'Resource then fetch' => [true, false],
            'Resource then resource' => [true, true],
        ];
    }

    #[DataProvider('getContentCanBeCalledTwiceWithResourcesProvider')]
    public function testGetContentCanBeCalledTwiceWithResources($first, $second)
    {
        $req = new Request();
        $a = $req->getContent($first);
        $b = $req->getContent($second);

        if ($first) {
            $a = stream_get_contents($a);
        }

        if ($second) {
            $b = stream_get_contents($b);
        }

        $this->assertSame($a, $b);
    }

    public static function getContentCanBeCalledTwiceWithResourcesProvider()
    {
        return [
            'Fetch then fetch' => [false, false],
            'Fetch then resource' => [false, true],
            'Resource then fetch' => [true, false],
            'Resource then resource' => [true, true],
        ];
    }

    public function testToArrayEmpty()
    {
        $req = new Request();
        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('Request body is empty.');
        $req->toArray();
    }

    public function testToArrayNonJson()
    {
        $req = new Request([], [], [], [], [], [], 'foobar');
        $this->expectException(JsonException::class);
        $this->expectExceptionMessageMatches('|Could not decode request body.+|');
        $req->toArray();
    }

    public function testToArray()
    {
        $req = new Request([], [], [], [], [], [], json_encode([]));
        $this->assertEquals([], $req->toArray());
        $req = new Request([], [], [], [], [], [], json_encode(['foo' => 'bar']));
        $this->assertEquals(['foo' => 'bar'], $req->toArray());
    }

    public function testGetPayload()
    {
        $req = new Request([], [], [], [], [], [], json_encode(['foo' => 'bar']));
        $this->assertSame(['foo' => 'bar'], $req->getPayload()->all());
        $req->getPayload()->set('new', 'key');
        $this->assertSame(['foo' => 'bar'], $req->getPayload()->all());

        $req = new Request([], ['foo' => 'bar'], [], [], [], [], json_encode(['baz' => 'qux']));
        $this->assertSame(['foo' => 'bar'], $req->getPayload()->all());

        $req = new Request([], [], [], [], [], [], '');
        $this->assertSame([], $req->getPayload()->all());
    }

    public function testCreateFromGlobals()
    {
        $_GET['foo1'] = 'bar1';
        $_POST['foo2'] = 'bar2';
        $_COOKIE['foo3'] = 'bar3';
        $_FILES['foo4'] = ['bar4'];
        $_SERVER['foo5'] = 'bar5';

        $request = Request::createFromGlobals();
        $this->assertEquals('bar1', $request->query->get('foo1'), '::createFromGlobals() uses values from $_GET');
        $this->assertEquals('bar2', $request->request->get('foo2'), '::createFromGlobals() uses values from $_POST');
        $this->assertEquals('bar3', $request->cookies->get('foo3'), '::createFromGlobals() uses values from $_COOKIE');
        $this->assertEquals(['bar4'], $request->files->get('foo4'), '::createFromGlobals() uses values from $_FILES');
        $this->assertEquals('bar5', $request->server->get('foo5'), '::createFromGlobals() uses values from $_SERVER');
    }

    public function testGetRealMethod()
    {
        Request::enableHttpMethodParameterOverride();
        $request = new Request(request: ['_method' => 'PUT'], server: ['REQUEST_METHOD' => 'PoSt']);

        $this->assertEquals('POST', $request->getRealMethod(), '->getRealMethod() returns the uppercased request method, even if it has been overridden');

        $this->disableHttpMethodParameterOverride();
    }

    public function testCreateDoesNotWarnAboutQueryKeysNestedBeyondMaxInputNestingLevel()
    {
        $request = $this->withDisplayErrorsOff(static fn () => Request::create('/?'.self::deeplyNestedKey().'=1&x=2'), $warnings);

        $this->assertSame([], $warnings);
        $this->assertSame(['x' => '2'], $request->query->all());
    }

    private static function deeplyNestedKey(): string
    {
        return 'a'.str_repeat('[b]', (int) \ini_get('max_input_nesting_level') + 1);
    }

    private function withDisplayErrorsOff(callable $callback, ?array &$warnings = null): mixed
    {
        // parse_str() only warns when display_errors is off, which is the case in production
        $displayErrors = ini_set('display_errors', '0');
        // PHPUnit 10+ leaves E_WARNING out of error_reporting() while a test runs
        $errorReporting = error_reporting(-1);
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            if (!(error_reporting() & $type)) {
                return false;
            }

            $warnings[] = $message;

            return true;
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
            ini_set('display_errors', $displayErrors);
        }
    }

    public function testOverrideGlobals()
    {
        $request = new Request();
        $request->initialize(['foo' => 'bar']);

        // as the Request::overrideGlobals really work, it erase $_SERVER, so we must backup it
        $server = $_SERVER;

        $request->overrideGlobals();

        $this->assertEquals(['foo' => 'bar'], $_GET);

        $request->initialize([], ['foo' => 'bar']);
        $request->overrideGlobals();

        $this->assertEquals(['foo' => 'bar'], $_POST);

        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_PROTO', $_SERVER);

        $request->headers->set('X_FORWARDED_PROTO', 'https');

        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_PROTO);
        $this->assertFalse($request->isSecure());
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertTrue($request->isSecure());

        $request->overrideGlobals();

        $this->assertArrayHasKey('HTTP_X_FORWARDED_PROTO', $_SERVER);

        $request->headers->set('CONTENT_TYPE', 'multipart/form-data');
        $request->headers->set('CONTENT_LENGTH', 12345);

        $request->overrideGlobals();

        $this->assertArrayHasKey('CONTENT_TYPE', $_SERVER);
        $this->assertArrayHasKey('CONTENT_LENGTH', $_SERVER);

        $request->initialize(['foo' => 'bar', 'baz' => 'foo']);
        $request->query->remove('baz');

        $request->overrideGlobals();

        $this->assertEquals(['foo' => 'bar'], $_GET);
        $this->assertEquals('foo=bar', $_SERVER['QUERY_STRING']);
        $this->assertEquals('foo=bar', $request->server->get('QUERY_STRING'));

        // restore initial $_SERVER array
        $_SERVER = $server;
    }

    public function testGetScriptName()
    {
        $request = new Request();
        $this->assertEquals('', $request->getScriptName());

        $server = [];
        $server['SCRIPT_NAME'] = '/index.php';

        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/index.php', $request->getScriptName());

        $server = [];
        $server['ORIG_SCRIPT_NAME'] = '/frontend.php';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/frontend.php', $request->getScriptName());

        $server = [];
        $server['SCRIPT_NAME'] = '/index.php';
        $server['ORIG_SCRIPT_NAME'] = '/frontend.php';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/index.php', $request->getScriptName());
    }

    public function testGetBasePath()
    {
        $request = new Request();
        $this->assertEquals('', $request->getBasePath());

        $server = [];
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';
        $request->initialize([], [], [], [], [], $server);
        $this->assertEquals('', $request->getBasePath());

        $server = [];
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';
        $server['SCRIPT_NAME'] = '/index.php';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('', $request->getBasePath());

        $server = [];
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';
        $server['PHP_SELF'] = '/index.php';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('', $request->getBasePath());

        $server = [];
        $server['SCRIPT_FILENAME'] = '/some/where/index.php';
        $server['ORIG_SCRIPT_NAME'] = '/index.php';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('', $request->getBasePath());
    }

    public function testGetPathInfo()
    {
        $request = new Request();
        $this->assertEquals('/', $request->getPathInfo());

        $server = [];
        $server['REQUEST_URI'] = '/path/info';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/path/info', $request->getPathInfo());

        $server = [];
        $server['REQUEST_URI'] = '/path%20test/info';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/path%20test/info', $request->getPathInfo());

        $server = [];
        $server['REQUEST_URI'] = '?a=b';
        $request->initialize([], [], [], [], [], $server);

        $this->assertEquals('/', $request->getPathInfo());
    }

    public function testGetPreferredLanguage()
    {
        $request = new Request();
        $this->assertNull($request->getPreferredLanguage());
    }

    #[DataProvider('providePreferredLanguage')]
    public function testPreferredLanguageWithLocales(?string $expectedLocale, ?string $acceptLanguage, array $locales)
    {
        $request = new Request();
        if ($acceptLanguage) {
            $request->headers->set('Accept-language', $acceptLanguage);
        }
        $this->assertSame($expectedLocale, $request->getPreferredLanguage($locales));
    }

    public static function providePreferredLanguage(): iterable
    {
        yield '"es_PA" is selected as no supported locale is set' => ['es_PA', 'es-pa, en-us; q=0.8, en; q=0.6', []];
        yield 'No supported locales' => [null, null, []];
        yield '"fr" selected as first choice when no header is present' => ['fr', null, ['fr', 'en']];
        yield '"en" selected as first choice when no header is present' => ['en', null, ['en', 'fr']];
        yield '"fr_CH" selected as first choice when no header is present' => ['fr_CH', null, ['fr-ch', 'fr-fr']];
        yield '"en_US" is selected as an exact match is found' => ['en_US', 'zh, en-us; q=0.8, en; q=0.6', ['en', 'en-us']];
        yield '"fr_FR" is selected as it has a higher priority than an exact match' => ['fr_FR', 'ja-JP,fr_CA;q=0.7,fr;q=0.5,en_US;q=0.3', ['en_US', 'fr_FR']];
        yield '"en" is selected as an exact match is found (1)' => ['en', 'zh, en-us; q=0.8, en; q=0.6', ['fr', 'en']];
        yield '"en" is selected as an exact match is found (2)' => ['en', 'zh, en-us; q=0.8, fr-fr; q=0.6, fr; q=0.5', ['fr', 'en']];
        yield '"en" is selected as "en-us" is a similar dialect' => ['en', 'zh, en-us; q=0.8', ['fr', 'en']];
        yield '"fr_FR" is selected as "fr_CA" is a similar dialect (1)' => ['fr_FR', 'ja-JP,fr_CA;q=0.7,fr;q=0.5', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as "fr_CA" is a similar dialect (2)' => ['fr_FR', 'ja-JP,fr_CA;q=0.7', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as "fr" is a similar dialect (1)' => ['fr_FR', 'ja-JP,fr;q=0.5', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as "fr" is a similar dialect (2)' => ['fr_FR', 'ja-JP,fr;q=0.5,en_US;q=0.3', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as "fr_CA" is a similar dialect and has a greater "q" compared to "en_US" (2)' => ['fr_FR', 'ja-JP,fr_CA;q=0.7,ru-ru;q=0.3', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as "fr_CA" is a similar dialect and has a greater "q" compared to "en"' => ['fr_FR', 'ja-JP,fr_CA;q=0.7,en;q=0.5', ['en_US', 'fr_FR']];
        yield '"fr_FR" is selected as it is an exact match as well as "en_US", but with a greater "q" parameter' => ['fr_FR', 'en-us;q=0.5,fr-fr', ['en_US', 'fr_FR']];
        yield '"hi_IN" is selected as "hi_Latn_IN" is a similar dialect' => ['hi_IN', 'fr-fr,hi_Latn_IN;q=0.5', ['hi_IN', 'en_US']];
        yield '"hi_Latn_IN" is selected as "hi_IN" is a similar dialect' => ['hi_Latn_IN', 'fr-fr,hi_IN;q=0.5', ['hi_Latn_IN', 'en_US']];
        yield '"en_US" is selected as "en_Latn_US+variants+extensions" is a similar dialect' => ['en_US', 'en-latn-us-fonapi-u-nu-numerical-x-private,fr;q=0.5', ['fr_FR', 'en_US']];
        yield '"zh_Hans" is selected over "zh_TW" as the script as a greater priority over the region' => ['zh_Hans', 'zh-hans-tw, zh-hant-tw', ['zh_Hans', 'zh_tw']];
        yield '"en" is selected as "fil" is another language than "fi"' => ['en', 'fi', ['en', 'fil']];
        yield '"fil" is selected as "fil_PH" is a similar dialect' => ['fil', 'fi, fil-ph;q=0.5', ['en', 'fil']];
        yield '"es_419" is selected as an exact match is found' => ['es_419', 'es-419,es;q=0.9,en;q=0.8', ['en', 'es', 'es-419']];
        yield '"es" is selected as "es_419" is a similar dialect' => ['es', 'es-419,en;q=0.8', ['en', 'es']];
        yield 'No language is selected as "fr" is not acceptable' => [null, 'fr;q=0', []];
        yield '"en" selected as first choice as "fr" is not acceptable' => ['en', 'de, fr;q=0', ['en', 'fr']];
        yield '"en" selected as first choice when no header is present and locales are not a list' => ['en', null, [1 => 'en', 2 => 'fr']];
        yield '"en" selected as first choice when no locale matches and locales are not a list' => ['en', 'de', [1 => 'en', 2 => 'fr']];
    }

    public function testIsXmlHttpRequest()
    {
        $request = new Request();
        $this->assertFalse($request->isXmlHttpRequest());

        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $this->assertTrue($request->isXmlHttpRequest());

        $request->headers->remove('X-Requested-With');
        $this->assertFalse($request->isXmlHttpRequest());
    }

    #[RequiresPhpExtension('intl')]
    public function testIntlLocale()
    {
        $request = new Request();

        $request->setDefaultLocale('fr');
        $this->assertEquals('fr', $request->getLocale());
        $this->assertEquals('fr', \Locale::getDefault());

        $request->setLocale('en');
        $this->assertEquals('en', $request->getLocale());
        $this->assertEquals('en', \Locale::getDefault());

        $request->setDefaultLocale('de');
        $this->assertEquals('en', $request->getLocale());
        $this->assertEquals('en', \Locale::getDefault());
    }

    public function testGetCharsets()
    {
        $request = new Request();
        $this->assertEquals([], $request->getCharsets());
        $request->headers->set('Accept-Charset', 'ISO-8859-1, US-ASCII, UTF-8; q=0.8, ISO-10646-UCS-2; q=0.6');
        $this->assertEquals([], $request->getCharsets()); // testing caching

        $request = new Request();
        $request->headers->set('Accept-Charset', 'ISO-8859-1, US-ASCII, UTF-8; q=0.8, ISO-10646-UCS-2; q=0.6');
        $this->assertEquals(['ISO-8859-1', 'US-ASCII', 'UTF-8', 'ISO-10646-UCS-2'], $request->getCharsets());

        $request = new Request();
        $request->headers->set('Accept-Charset', 'ISO-8859-1,utf-8;q=0.7,*;q=0.7');
        $this->assertEquals(['ISO-8859-1', 'utf-8', '*'], $request->getCharsets());

        $request = new Request();
        $request->headers->set('Accept-Charset', 'utf-8, ISO-8859-1;q=0');
        $this->assertEquals(['utf-8'], $request->getCharsets());
    }

    public function testGetEncodings()
    {
        $request = new Request();
        $this->assertEquals([], $request->getEncodings());
        $request->headers->set('Accept-Encoding', 'gzip,deflate,sdch');
        $this->assertEquals([], $request->getEncodings()); // testing caching

        $request = new Request();
        $request->headers->set('Accept-Encoding', 'gzip,deflate,sdch');
        $this->assertEquals(['gzip', 'deflate', 'sdch'], $request->getEncodings());

        $request = new Request();
        $request->headers->set('Accept-Encoding', 'gzip;q=0.4,deflate;q=0.9,compress;q=0.7');
        $this->assertEquals(['deflate', 'compress', 'gzip'], $request->getEncodings());

        $request = new Request();
        $request->headers->set('Accept-Encoding', 'gzip, identity;q=0');
        $this->assertEquals(['gzip'], $request->getEncodings());
    }

    public function testGetAcceptableContentTypes()
    {
        $request = new Request();
        $this->assertEquals([], $request->getAcceptableContentTypes());
        $request->headers->set('Accept', 'application/vnd.wap.wmlscriptc, text/vnd.wap.wml, application/vnd.wap.xhtml+xml, application/xhtml+xml, text/html, multipart/mixed, */*');
        $this->assertEquals([], $request->getAcceptableContentTypes()); // testing caching

        $request = new Request();
        $request->headers->set('Accept', 'application/vnd.wap.wmlscriptc, text/vnd.wap.wml, application/vnd.wap.xhtml+xml, application/xhtml+xml, text/html, multipart/mixed, */*');
        $this->assertEquals(['application/vnd.wap.wmlscriptc', 'text/vnd.wap.wml', 'application/vnd.wap.xhtml+xml', 'application/xhtml+xml', 'text/html', 'multipart/mixed', '*/*'], $request->getAcceptableContentTypes());
    }

    #[DataProvider('provideLanguages')]
    public function testGetLanguages(array $expectedLocales, ?string $acceptLanguage)
    {
        $request = new Request();
        if ($acceptLanguage) {
            $request->headers->set('Accept-language', $acceptLanguage);
        }
        $this->assertEquals($expectedLocales, $request->getLanguages());
    }

    public static function provideLanguages(): iterable
    {
        yield 'empty' => [[], null];
        yield [['zh', 'en_US', 'en'], 'zh, en-us; q=0.8, en; q=0.6'];
        yield 'Test out of order qvalues' => [['zh', 'en', 'en_US'], 'zh, en-us; q=0.6, en; q=0.8'];
        yield 'Test equal weighting without qvalues' => [['zh', 'en', 'en_US'], 'zh, en, en-us'];
        yield 'Test equal weighting with qvalues' => [['en', 'zh', 'en_US'], 'zh; q=0.6, en, en-us; q=0.6'];
        yield 'Test irregular locale' => [['zh', 'cherokee'], 'zh, i-cherokee; q=0.6'];
        yield 'Test with variants, unicode extensions and private information' => [['pt_BR', 'hy_Latn_IT', 'zh_Hans_TW'], 'pt-BR-u-ca-gregory-nu-latn, hy-Latn-IT-arevela, zh-Hans-TW-fonapi-u-islamcal-x-AZE-derbend; q=0.6'];
        yield 'Test multiple regions' => [['en_US', 'en_CA', 'en_GB', 'en'], 'en-us, en-ca, en-gb, en'];
        yield 'Test numeric regions' => [['es_419', 'en_001', 'ar_Arab_001'], 'es-419, en-001-u-ca-gregory, ar-arab-001'];
        yield 'Test variants that start with a digit are not regions' => [['de', 'de_DE'], 'de-1996, de-de-1996'];
        yield 'Test quality zero is not acceptable' => [['en'], 'fr;q=0, en'];
        yield 'Test duplicates are removed' => [['en', 'fr'], 'EN, en, fr'];
    }

    public function testGetAcceptHeadersReturnString()
    {
        $request = new Request();
        $request->headers->set('Accept', '123');
        $request->headers->set('Accept-Charset', '123');
        $request->headers->set('Accept-Encoding', '123');
        $request->headers->set('Accept-Language', '123');

        $this->assertSame(['123'], $request->getAcceptableContentTypes());
        $this->assertSame(['123'], $request->getCharsets());
        $this->assertSame(['123'], $request->getEncodings());
        $this->assertSame(['123'], $request->getLanguages());
    }

    public function testGetRequestFormat()
    {
        $request = new Request();
        $this->assertEquals('html', $request->getRequestFormat());

        // Ensure that setting different default values over time is possible,
        // aka. setRequestFormat determines the state.
        $this->assertEquals('json', $request->getRequestFormat('json'));
        $this->assertEquals('html', $request->getRequestFormat('html'));

        $request = new Request();
        $this->assertNull($request->getRequestFormat(null));

        $request = new Request();
        $this->assertNull($request->setRequestFormat('foo'));
        $this->assertEquals('foo', $request->getRequestFormat(null));

        $request = new Request(['_format' => 'foo']);
        $this->assertEquals('html', $request->getRequestFormat());
    }

    public function testHasSession()
    {
        $request = new Request();

        $this->assertFalse($request->hasSession());
        $this->assertFalse($request->hasSession(true));

        $request->setSessionFactory(static function () {});
        $this->assertTrue($request->hasSession());
        $this->assertFalse($request->hasSession(true));

        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->assertTrue($request->hasSession());
        $this->assertTrue($request->hasSession(true));
    }

    public function testGetSession()
    {
        $request = new Request();

        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->assertTrue($request->hasSession());

        $this->assertInstanceOf(Session::class, $request->getSession());
    }

    public function testHasPreviousSession()
    {
        $request = new Request();

        $this->assertFalse($request->hasPreviousSession());
        $request->cookies->set('MOCKSESSID', 'foo');
        $this->assertFalse($request->hasPreviousSession());
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->assertTrue($request->hasPreviousSession());
    }

    public function testHasPreviousSessionDoesNotCreateTheSessionWithoutCookies()
    {
        $request = new Request();
        $request->setSessionFactory(static fn () => new Session(new MockArraySessionStorage()));

        $this->assertFalse($request->hasPreviousSession());
        $this->assertFalse($request->hasSession(true));

        $request->cookies->set('foo', 'bar');
        $this->assertFalse($request->hasPreviousSession());

        $request->cookies->set('MOCKSESSID', 'foo');
        $this->assertTrue($request->hasPreviousSession());
    }

    public function testToString()
    {
        $request = new Request();

        $request->headers->set('Accept-language', 'zh, en-us; q=0.8, en; q=0.6');
        $request->cookies->set('Foo', 'Bar');

        $asString = (string) $request;

        $this->assertStringContainsString('Accept-Language: zh, en-us; q=0.8, en; q=0.6', $asString);
        $this->assertStringContainsString('Cookie: Foo=Bar', $asString);

        $request->cookies->set('Another', 'Cookie');

        $asString = (string) $request;

        $this->assertStringContainsString('Cookie: Foo=Bar; Another=Cookie', $asString);

        $request->cookies->set('foo.bar', [1, 2]);

        $asString = (string) $request;

        $this->assertStringContainsString('foo.bar%5B0%5D=1; foo.bar%5B1%5D=2', $asString);
    }

    public function testIsMethod()
    {
        $request = new Request();
        $request->setMethod('POST');
        $this->assertTrue($request->isMethod('POST'));
        $this->assertTrue($request->isMethod('post'));
        $this->assertFalse($request->isMethod('GET'));
        $this->assertFalse($request->isMethod('get'));

        $request->setMethod('GET');
        $this->assertTrue($request->isMethod('GET'));
        $this->assertTrue($request->isMethod('get'));
        $this->assertFalse($request->isMethod('POST'));
        $this->assertFalse($request->isMethod('post'));
    }

    #[DataProvider('getBaseUrlData')]
    public function testGetBaseUrl($uri, $server, $expectedBaseUrl, $expectedPathInfo)
    {
        $request = Request::create($uri, 'GET', [], [], [], $server);

        $this->assertSame($expectedBaseUrl, $request->getBaseUrl(), 'baseUrl');
        $this->assertSame($expectedPathInfo, $request->getPathInfo(), 'pathInfo');
    }

    public function testGetBaseUrlDoesNotStartWithTwoSlashes()
    {
        foreach (['//evil.example/public/index.php/admin', '/\\evil.example/public/index.php/admin', "/\t/evil.example/public/index.php/admin", "/\r\n\\evil.example/public/index.php/admin"] as $requestUri) {
            $request = new Request([], [], [], [], [], [
                'REQUEST_URI' => $requestUri,
                'SCRIPT_FILENAME' => '/var/www/public/index.php',
                'SCRIPT_NAME' => '/public/index.php',
                'PHP_SELF' => '/public/index.php',
            ]);

            $this->assertSame('', $request->getBaseUrl());
            $this->assertSame('', $request->getBasePath());
            $this->assertSame($requestUri, $request->getPathInfo());
        }
    }

    public function testGetBaseUrlDoesNotStartWithTwoSlashesWhenTheScriptNameIsTheRequestPath()
    {
        foreach (['//evil.example/index.php', '/\\evil.example/index.php', "/\t/evil.example/index.php", "/\n\\evil.example/index.php"] as $requestUri) {
            $request = new Request([], [], [], [], [], [
                'REQUEST_URI' => $requestUri,
                'SCRIPT_FILENAME' => '/var/www/public/index.php',
                'SCRIPT_NAME' => $requestUri,
                'PHP_SELF' => $requestUri,
            ]);

            $this->assertSame('', $request->getBaseUrl());
            $this->assertSame('', $request->getBasePath());
        }
    }

    public static function getBaseUrlData()
    {
        return [
            [
                '/fruit/strawberry/1234index.php/blah',
                [
                    'SCRIPT_FILENAME' => 'E:/Sites/cc-new/public_html/fruit/index.php',
                    'SCRIPT_NAME' => '/fruit/index.php',
                    'PHP_SELF' => '/fruit/index.php',
                ],
                '/fruit',
                '/strawberry/1234index.php/blah',
            ],
            [
                '/fruit/strawberry/1234index.php/blah',
                [
                    'SCRIPT_FILENAME' => 'E:/Sites/cc-new/public_html/index.php',
                    'SCRIPT_NAME' => '/index.php',
                    'PHP_SELF' => '/index.php',
                ],
                '',
                '/fruit/strawberry/1234index.php/blah',
            ],
            [
                '/foo%20bar/',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo bar/app.php',
                    'SCRIPT_NAME' => '/foo bar/app.php',
                    'PHP_SELF' => '/foo bar/app.php',
                ],
                '/foo%20bar',
                '/',
            ],
            [
                '/foo%20bar/home',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo bar/app.php',
                    'SCRIPT_NAME' => '/foo bar/app.php',
                    'PHP_SELF' => '/foo bar/app.php',
                ],
                '/foo%20bar',
                '/home',
            ],
            [
                '/foo%20bar/app.php/home',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo bar/app.php',
                    'SCRIPT_NAME' => '/foo bar/app.php',
                    'PHP_SELF' => '/foo bar/app.php',
                ],
                '/foo%20bar/app.php',
                '/home',
            ],
            [
                '/foo%20bar/app.php/home%3Dbaz',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo bar/app.php',
                    'SCRIPT_NAME' => '/foo bar/app.php',
                    'PHP_SELF' => '/foo bar/app.php',
                ],
                '/foo%20bar/app.php',
                '/home%3Dbaz',
            ],
            [
                '/foo/bar+baz',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo/app.php',
                    'SCRIPT_NAME' => '/foo/app.php',
                    'PHP_SELF' => '/foo/app.php',
                ],
                '/foo',
                '/bar+baz',
            ],
            [
                '/sub/foo/bar',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo/app.php',
                    'SCRIPT_NAME' => '/foo/app.php',
                    'PHP_SELF' => '/foo/app.php',
                ],
                '',
                '/sub/foo/bar',
            ],
            [
                '/sub/foo/app.php/bar',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo/app.php',
                    'SCRIPT_NAME' => '/foo/app.php',
                    'PHP_SELF' => '/foo/app.php',
                ],
                '/sub/foo/app.php',
                '/bar',
            ],
            [
                '/sub/foo/bar/baz',
                [
                    'SCRIPT_FILENAME' => '/home/John Doe/public_html/foo/app2.phpx',
                    'SCRIPT_NAME' => '/foo/app2.phpx',
                    'PHP_SELF' => '/foo/app2.phpx',
                ],
                '',
                '/sub/foo/bar/baz',
            ],
            [
                '/foo/api/bar',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '',
                '/foo/api/bar',
            ],
            [
                '/api/index.phpfoo',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '/api',
                '/index.phpfoo',
            ],
            [
                '/index.phpfoo',
                [
                    'SCRIPT_FILENAME' => '/var/www/index.php',
                    'SCRIPT_NAME' => '/index.php',
                    'PHP_SELF' => '/index.php',
                ],
                '',
                '/index.phpfoo',
            ],
            [
                '/api/index.php?foo=bar',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '/api/index.php',
                '/',
            ],
            [
                '/sub/api/index.phpfoo',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '',
                '/sub/api/index.phpfoo',
            ],
            [
                '/api%2Ffoo',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '/api%2F',
                '/foo',
            ],
            [
                '/x/index.php/foo',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '',
                '/x/index.php/foo',
            ],
            [
                '/sub/index.php?next=/api/index.php',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '',
                '/sub/index.php',
            ],
            [
                '/sub/api/index.php?foo=bar',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '/sub/api/index.php',
                '/',
            ],
            'Percent-encoded script name after a prefix' => [
                '/sub/foo%20bar/app.php/home',
                [
                    'SCRIPT_FILENAME' => '/var/www/foo bar/app.php',
                    'SCRIPT_NAME' => '/foo bar/app.php',
                    'PHP_SELF' => '/foo bar/app.php',
                ],
                '/sub/foo%20bar/app.php',
                '/home',
            ],
            'Script name after a long prefix' => [
                '/'.str_repeat('a', 2000).'/api/index.php/foo',
                [
                    'SCRIPT_FILENAME' => '/var/www/api/index.php',
                    'SCRIPT_NAME' => '/api/index.php',
                    'PHP_SELF' => '/api/index.php',
                ],
                '/'.str_repeat('a', 2000).'/api/index.php',
                '/foo',
            ],
            'Long script name' => [
                '/'.str_repeat('a', 2000).'/index.php/foo',
                [
                    'SCRIPT_FILENAME' => '/var/www/'.str_repeat('a', 2000).'/index.php',
                    'SCRIPT_NAME' => '/'.str_repeat('a', 2000).'/index.php',
                    'PHP_SELF' => '/'.str_repeat('a', 2000).'/index.php/foo',
                ],
                '/'.str_repeat('a', 2000).'/index.php',
                '/foo',
            ],
            'Script name taken from the request path' => [
                '/x/index.php/foo',
                [
                    'SCRIPT_FILENAME' => '/var/www/app/index.php',
                    'SCRIPT_NAME' => '/x/index.php/foo',
                    'PHP_SELF' => '/x/index.php/foo',
                ],
                '',
                '/x/index.php/foo',
            ],
        ];
    }

    #[DataProvider('baseUriDetectionOnIisWithRewriteData')]
    public function testBaseUriDetectionOnIisWithRewrite(array $server, string $expectedBaseUrl, string $expectedPathInfo)
    {
        $request = new Request([], [], [], [], [], $server);

        self::assertSame($expectedBaseUrl, $request->getBaseUrl());
        self::assertSame($expectedPathInfo, $request->getPathInfo());
    }

    public static function baseUriDetectionOnIisWithRewriteData(): \Generator
    {
        yield 'No rewrite' => [
            [
                'PATH_INFO' => '/foo/bar',
                'PHP_SELF' => '/routingtest/index.php/foo/bar',
                'REQUEST_URI' => '/routingtest/index.php/foo/bar',
                'SCRIPT_FILENAME' => 'C:/Users/derrabus/Projects/routing-test/public/index.php',
                'SCRIPT_NAME' => '/routingtest/index.php',
            ],
            '/routingtest/index.php',
            '/foo/bar',
        ];

        yield 'Rewrite with correct case' => [
            [
                'IIS_WasUrlRewritten' => '1',
                'PATH_INFO' => '/foo/bar',
                'PHP_SELF' => '/routingtest/index.php/foo/bar',
                'REQUEST_URI' => '/routingtest/foo/bar',
                'SCRIPT_FILENAME' => 'C:/Users/derrabus/Projects/routing-test/public/index.php',
                'SCRIPT_NAME' => '/routingtest/index.php',
                'UNENCODED_URL' => '/routingtest/foo/bar',
            ],
            '/routingtest',
            '/foo/bar',
        ];

        // ISS with UrlRewriteModule might report SCRIPT_NAME/PHP_SELF with wrong case
        // see https://github.com/php/php-src/issues/11981
        yield 'Rewrite with case mismatch' => [
            [
                'IIS_WasUrlRewritten' => '1',
                'PATH_INFO' => '/foo/bar',
                'PHP_SELF' => '/routingtest/index.php/foo/bar',
                'REQUEST_URI' => '/RoutingTest/foo/bar',
                'SCRIPT_FILENAME' => 'C:/Users/derrabus/Projects/routing-test/public/index.php',
                'SCRIPT_NAME' => '/routingtest/index.php',
                'UNENCODED_URL' => '/RoutingTest/foo/bar',
            ],
            '/RoutingTest',
            '/foo/bar',
        ];

        yield 'Rewrite with case mismatch after a prefix' => [
            [
                'IIS_WasUrlRewritten' => '1',
                'PATH_INFO' => '/foo/bar',
                'PHP_SELF' => '/routingtest/index.php/foo/bar',
                'REQUEST_URI' => '/Sub/RoutingTest/Index.php/foo/bar',
                'SCRIPT_FILENAME' => 'C:/Users/derrabus/Projects/routing-test/public/index.php',
                'SCRIPT_NAME' => '/routingtest/index.php',
                'UNENCODED_URL' => '/Sub/RoutingTest/Index.php/foo/bar',
            ],
            '/Sub/RoutingTest/Index.php',
            '/foo/bar',
        ];
    }

    #[DataProvider('urlencodedStringPrefixData')]
    public function testUrlencodedStringPrefix($string, $prefix, $expect)
    {
        $request = new Request();

        $me = new \ReflectionMethod($request, 'getUrlencodedPrefix');

        $this->assertSame($expect, $me->invoke($request, $string, $prefix));
    }

    public static function urlencodedStringPrefixData()
    {
        return [
            ['foo', 'foo', 'foo'],
            ['fo%6f', 'foo', 'fo%6f'],
            ['foo/bar', 'foo', 'foo'],
            ['fo%6f/bar', 'foo', 'fo%6f'],
            ['f%6f%6f/bar', 'foo', 'f%6f%6f'],
            ['%66%6F%6F/bar', 'foo', '%66%6F%6F'],
            ['fo+o/bar', 'fo+o', 'fo+o'],
            ['fo%2Bo/bar', 'fo+o', 'fo%2Bo'],
        ];
    }

    private function disableHttpMethodParameterOverride()
    {
        $class = new \ReflectionClass(Request::class);
        $property = $class->getProperty('httpMethodParameterOverride');
        $property->setValue(null, false);
    }

    private function getRequestInstanceForClientIpTests(string $remoteAddr, ?string $httpForwardedFor, ?array $trustedProxies): Request
    {
        $request = new Request();

        $server = ['REMOTE_ADDR' => $remoteAddr];
        if (null !== $httpForwardedFor) {
            $server['HTTP_X_FORWARDED_FOR'] = $httpForwardedFor;
        }

        if ($trustedProxies) {
            Request::setTrustedProxies($trustedProxies, Request::HEADER_X_FORWARDED_FOR);
        }

        $request->initialize([], [], [], [], [], $server);

        return $request;
    }

    private function getRequestInstanceForClientIpsForwardedTests(string $remoteAddr, ?string $httpForwarded, ?array $trustedProxies): Request
    {
        $request = new Request();

        $server = ['REMOTE_ADDR' => $remoteAddr];

        if (null !== $httpForwarded) {
            $server['HTTP_FORWARDED'] = $httpForwarded;
        }

        if ($trustedProxies) {
            Request::setTrustedProxies($trustedProxies, Request::HEADER_FORWARDED);
        }

        $request->initialize([], [], [], [], [], $server);

        return $request;
    }

    public function testTrustedProxiesXForwardedFor()
    {
        $request = Request::create('http://example.com/');
        $request->server->set('REMOTE_ADDR', '3.3.3.3');
        $request->headers->set('X_FORWARDED_FOR', '1.1.1.1, 2.2.2.2');
        $request->headers->set('X_FORWARDED_HOST', 'foo.example.com:1234, real.example.com:8080');
        $request->headers->set('X_FORWARDED_PROTO', 'https');
        $request->headers->set('X_FORWARDED_PORT', 443);

        // no trusted proxies
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // disabling proxy trusting
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // request is forwarded by a non-trusted proxy
        Request::setTrustedProxies(['2.2.2.2'], Request::HEADER_X_FORWARDED_FOR);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // trusted proxy via setTrustedProxies()
        Request::setTrustedProxies(['3.3.3.3', '2.2.2.2'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        $this->assertEquals('1.1.1.1', $request->getClientIp());
        $this->assertEquals('foo.example.com', $request->getHost());
        $this->assertEquals(443, $request->getPort());
        $this->assertTrue($request->isSecure());

        // trusted proxy via setTrustedProxies()
        Request::setTrustedProxies(['3.3.3.4', '2.2.2.2'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // check various X_FORWARDED_PROTO header values
        Request::setTrustedProxies(['3.3.3.3', '2.2.2.2'], Request::HEADER_X_FORWARDED_PROTO);
        $request->headers->set('X_FORWARDED_PROTO', 'ssl');
        $this->assertTrue($request->isSecure());

        $request->headers->set('X_FORWARDED_PROTO', 'https, http');
        $this->assertTrue($request->isSecure());
    }

    public function testTrustedProxiesForwarded()
    {
        $request = Request::create('http://example.com/');
        $request->server->set('REMOTE_ADDR', '3.3.3.3');
        $request->headers->set('FORWARDED', 'for=1.1.1.1, host=foo.example.com:8080, proto=https, for=2.2.2.2, host=real.example.com:8080');

        // no trusted proxies
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // disabling proxy trusting
        Request::setTrustedProxies([], Request::HEADER_FORWARDED);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // request is forwarded by a non-trusted proxy
        Request::setTrustedProxies(['2.2.2.2'], Request::HEADER_FORWARDED);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // trusted proxy via setTrustedProxies()
        Request::setTrustedProxies(['3.3.3.3', '2.2.2.2'], Request::HEADER_FORWARDED);
        $this->assertEquals('1.1.1.1', $request->getClientIp());
        $this->assertEquals('foo.example.com', $request->getHost());
        $this->assertEquals(8080, $request->getPort());
        $this->assertTrue($request->isSecure());

        // trusted proxy via setTrustedProxies()
        Request::setTrustedProxies(['3.3.3.4', '2.2.2.2'], Request::HEADER_FORWARDED);
        $this->assertEquals('3.3.3.3', $request->getClientIp());
        $this->assertEquals('example.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());
        $this->assertFalse($request->isSecure());

        // check various X_FORWARDED_PROTO header values
        Request::setTrustedProxies(['3.3.3.3', '2.2.2.2'], Request::HEADER_FORWARDED);
        $request->headers->set('FORWARDED', 'proto=ssl');
        $this->assertTrue($request->isSecure());

        $request->headers->set('FORWARDED', 'proto=https, proto=http');
        $this->assertTrue($request->isSecure());
    }

    #[DataProvider('iisRequestUriProvider')]
    public function testIISRequestUri($headers, $server, $expectedRequestUri)
    {
        $request = new Request();
        $request->headers->replace($headers);
        $request->server->replace($server);

        $this->assertEquals($expectedRequestUri, $request->getRequestUri(), '->getRequestUri() is correct');

        $subRequestUri = '/bar/foo';
        $subRequest = Request::create($subRequestUri, 'get', [], [], [], $request->server->all());
        $this->assertEquals($subRequestUri, $subRequest->getRequestUri(), '->getRequestUri() is correct in sub request');
    }

    public static function iisRequestUriProvider()
    {
        return [
            [
                [],
                [
                    'IIS_WasUrlRewritten' => '1',
                    'UNENCODED_URL' => '/foo/bar',
                ],
                '/foo/bar',
            ],
            [
                [],
                [
                    'ORIG_PATH_INFO' => '/foo/bar',
                ],
                '/foo/bar',
            ],
            [
                [],
                [
                    'ORIG_PATH_INFO' => '/foo/bar',
                    'QUERY_STRING' => 'foo=bar',
                ],
                '/foo/bar?foo=bar',
            ],
        ];
    }

    public function testTrustedHosts()
    {
        // create a request
        $request = Request::create('/');

        // no trusted host set -> no host check
        $request->headers->set('host', 'evil.com');
        $this->assertEquals('evil.com', $request->getHost());

        // add a trusted domain and all its subdomains
        Request::setTrustedHosts(['^([a-z]{9}\.)?trusted\.com$']);

        // untrusted host
        $request->headers->set('host', 'evil.com');
        try {
            $request->getHost();
            $this->fail('Request::getHost() should throw an exception when host is not trusted.');
        } catch (SuspiciousOperationException $e) {
            $this->assertEquals('Untrusted Host "evil.com".', $e->getMessage());
        }

        // trusted hosts
        $request->headers->set('host', 'trusted.com');
        $this->assertEquals('trusted.com', $request->getHost());
        $this->assertEquals(80, $request->getPort());

        $request->server->set('HTTPS', true);
        $request->headers->set('host', 'trusted.com');
        $this->assertEquals('trusted.com', $request->getHost());
        $this->assertEquals(443, $request->getPort());
        $request->server->set('HTTPS', false);

        $request->headers->set('host', 'trusted.com:8000');
        $this->assertEquals('trusted.com', $request->getHost());
        $this->assertEquals(8000, $request->getPort());

        $request->headers->set('host', 'subdomain.trusted.com');
        $this->assertEquals('subdomain.trusted.com', $request->getHost());
    }

    public function testSetTrustedHostsDoesNotBreakOnSpecialCharacters()
    {
        Request::setTrustedHosts(['localhost(\.local){0,1}#,example.com', 'localhost']);

        $request = Request::create('/');
        $request->headers->set('host', 'localhost');
        $this->assertSame('localhost', $request->getHost());
    }

    public function testSetTrustedHostsKeepsPatternsIndependent()
    {
        Request::setTrustedHosts(['^(a)\.example\.com$', '^(b)\.\1\.example\.com$']);

        $request = Request::create('/');
        $request->headers->set('host', 'b.b.example.com');
        $this->assertSame('b.b.example.com', $request->getHost());
    }

    public function testTrustedHostsAreNotAccumulated()
    {
        Request::setTrustedHosts(['^[a-z]+\.example\.com$']);

        $request = Request::create('/');
        $request->headers->set('host', 'a.example.com');
        $this->assertSame('a.example.com', $request->getHost());
        $request->headers->set('host', 'b.example.com');
        $this->assertSame('b.example.com', $request->getHost());

        $this->assertSame([], (new \ReflectionProperty(Request::class, 'trustedHosts'))->getValue());
    }

    public function testTrustedHostsAreNotMatchedLoosely()
    {
        Request::setTrustedHosts(['^123$']);

        $request = Request::create('/');
        $request->headers->set('host', '123');
        $this->assertSame('123', $request->getHost());

        $request = Request::create('/');
        $request->headers->set('host', '0123');

        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Untrusted Host "0123".');

        $request->getHost();
    }

    public function testTrustedHostsWithManyPatterns()
    {
        $hostPatterns = [];
        for ($i = 0; $i < 5000; ++$i) {
            $hostPatterns[] = '^customer-'.$i.'\.[a-z]+\.example\.com$';
        }
        Request::setTrustedHosts($hostPatterns);

        $request = Request::create('/');
        $request->headers->set('host', 'customer-0.eu.example.com');
        $this->assertSame('customer-0.eu.example.com', $request->getHost());
        $request->headers->set('host', 'customer-4999.eu.example.com');
        $this->assertSame('customer-4999.eu.example.com', $request->getHost());

        $request = Request::create('/');
        $request->headers->set('host', 'evil.com');

        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Untrusted Host "evil.com".');

        $request->getHost();
    }

    public function testTrustedHostsWithManyConstantPatterns()
    {
        $hostPatterns = [];
        for ($i = 0; $i < 5000; ++$i) {
            $hostPatterns[] = '^customer-'.$i.'\.example\.com$';
        }
        Request::setTrustedHosts($hostPatterns);

        $trustedHostsRegexps = new \ReflectionProperty(Request::class, 'trustedHostsRegexps');
        $this->assertSame([], $trustedHostsRegexps->getValue());

        $request = Request::create('/');
        $request->headers->set('host', 'customer-0.example.com');
        $this->assertSame('customer-0.example.com', $request->getHost());
        $request->headers->set('host', 'CUSTOMER-4999.EXAMPLE.COM');
        $this->assertSame('customer-4999.example.com', $request->getHost());

        $request = Request::create('/');
        $request->headers->set('host', 'evil.com');

        $this->expectException(SuspiciousOperationException::class);
        $this->expectExceptionMessage('Untrusted Host "evil.com".');

        $request->getHost();
    }

    public function testTrustedHostsWithMetaCharactersAreMatchedAsRegexps()
    {
        Request::setTrustedHosts(['^a.example\.com$', '^customer-\d+\.example\.org$']);

        $request = Request::create('/');
        $request->headers->set('host', 'axexample.com');
        $this->assertSame('axexample.com', $request->getHost());
        $request->headers->set('host', 'customer-42.example.org');
        $this->assertSame('customer-42.example.org', $request->getHost());
    }

    public function testFactory()
    {
        Request::setFactory(static fn (array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null) => new NewRequest());

        $this->assertEquals('foo', Request::create('/')->getFoo());

        Request::setFactory(null);
    }

    public function testFactoryCallable()
    {
        $requestFactory = new class {
            public function createRequest(): Request
            {
                return new NewRequest();
            }
        };

        Request::setFactory([$requestFactory, 'createRequest']);

        $this->assertEquals('foo', Request::create('/')->getFoo());

        Request::setFactory(null);
    }

    public function testVeryLongHosts()
    {
        $host = 'a'.str_repeat('.a', 40000);
        $start = microtime(true);

        $request = Request::create('/');
        $request->headers->set('host', $host);
        $this->assertEquals($host, $request->getHost());
        $this->assertLessThan(5, microtime(true) - $start);
    }

    #[DataProvider('getHostValidities')]
    public function testHostValidity($host, $isValid, $expectedHost = null, $expectedPort = null)
    {
        $request = Request::create('/');
        $request->headers->set('host', $host);

        if ($isValid) {
            $this->assertSame($expectedHost ?: $host, $request->getHost());
            if ($expectedPort) {
                $this->assertSame($expectedPort, $request->getPort());
            }
        } else {
            $this->expectException(SuspiciousOperationException::class);
            $this->expectExceptionMessage('Invalid Host');

            $request->getHost();
        }
    }

    public static function getHostValidities()
    {
        return [
            ['.a', false],
            ['a..', false],
            ['a.', true],
            ["\xE9", false],
            ['[::1]', true],
            ['[::1]:80', true, '[::1]', 80],
            [str_repeat('.', 101), false],
        ];
    }

    #[DataProvider('methodIdempotentProvider')]
    public function testMethodIdempotent($method, $idempotent)
    {
        $request = new Request();
        $request->setMethod($method);
        $this->assertEquals($idempotent, $request->isMethodIdempotent());
    }

    public static function methodIdempotentProvider()
    {
        return [
            ['HEAD', true],
            ['GET', true],
            ['POST', false],
            ['PUT', true],
            ['PATCH', false],
            ['DELETE', true],
            ['PURGE', true],
            ['OPTIONS', true],
            ['TRACE', true],
            ['CONNECT', false],
            ['QUERY', true],
        ];
    }

    #[DataProvider('methodSafeProvider')]
    public function testMethodSafe($method, $safe)
    {
        $request = new Request();
        $request->setMethod($method);
        $this->assertEquals($safe, $request->isMethodSafe());
    }

    public static function methodSafeProvider()
    {
        return [
            ['HEAD', true],
            ['GET', true],
            ['POST', false],
            ['PUT', false],
            ['PATCH', false],
            ['DELETE', false],
            ['PURGE', false],
            ['OPTIONS', true],
            ['TRACE', true],
            ['CONNECT', false],
            ['QUERY', true],
        ];
    }

    #[DataProvider('methodCacheableProvider')]
    public function testMethodCacheable($method, $cacheable)
    {
        $request = new Request();
        $request->setMethod($method);
        $this->assertEquals($cacheable, $request->isMethodCacheable());
    }

    public static function methodCacheableProvider()
    {
        return [
            ['HEAD', true],
            ['GET', true],
            ['POST', false],
            ['PUT', false],
            ['PATCH', false],
            ['DELETE', false],
            ['PURGE', false],
            ['OPTIONS', false],
            ['TRACE', false],
            ['CONNECT', false],
            ['QUERY', true],
        ];
    }

    #[DataProvider('protocolVersionProvider')]
    public function testProtocolVersion($serverProtocol, $trustedProxy, $via, $expected)
    {
        if ($trustedProxy) {
            Request::setTrustedProxies(['1.1.1.1'], -1);
        }

        $request = new Request();
        $request->server->set('SERVER_PROTOCOL', $serverProtocol);
        $request->server->set('REMOTE_ADDR', '1.1.1.1');

        if (null !== $via) {
            $request->headers->set('Via', $via);
        }

        $this->assertSame($expected, $request->getProtocolVersion());
    }

    public static function protocolVersionProvider()
    {
        return [
            'untrusted with empty via' => ['HTTP/2.0', false, '', 'HTTP/2.0'],
            'untrusted without via' => ['HTTP/2.0', false, null, 'HTTP/2.0'],
            'untrusted with via' => ['HTTP/2.0', false, '1.0 fred, 1.1 nowhere.com (Apache/1.1)', 'HTTP/2.0'],
            'trusted with empty via' => ['HTTP/2.0', true, '', 'HTTP/2.0'],
            'trusted without via' => ['HTTP/2.0', true, null, 'HTTP/2.0'],
            'trusted with via' => ['HTTP/2.0', true, '1.0 fred, 1.1 nowhere.com (Apache/1.1)', 'HTTP/1.0'],
            'trusted with via and protocol name' => ['HTTP/2.0', true, 'HTTP/1.0 fred, HTTP/1.1 nowhere.com (Apache/1.1)', 'HTTP/1.0'],
            'trusted with broken via' => ['HTTP/2.0', true, 'HTTP/1^0 foo', 'HTTP/2.0'],
            'trusted with partially-broken via' => ['HTTP/2.0', true, '1.0 fred, foo', 'HTTP/1.0'],
            'trusted with simple via' => ['HTTP/2.0', true, 'HTTP/1.0', 'HTTP/1.0'],
            'trusted with only version via' => ['HTTP/2.0', true, '1.0', 'HTTP/1.0'],
        ];
    }

    public static function nonstandardRequestsData()
    {
        return [
            ['',  '', '/', 'http://host:8080/', ''],
            ['/', '', '/', 'http://host:8080/', ''],

            ['hello/app.php/x',  '', '/x', 'http://host:8080/hello/app.php/x', '/hello', '/hello/app.php'],
            ['/hello/app.php/x', '', '/x', 'http://host:8080/hello/app.php/x', '/hello', '/hello/app.php'],

            ['',      'a=b', '/', 'http://host:8080/?a=b'],
            ['?a=b',  'a=b', '/', 'http://host:8080/?a=b'],
            ['/?a=b', 'a=b', '/', 'http://host:8080/?a=b'],

            ['x',      'a=b', '/x', 'http://host:8080/x?a=b'],
            ['x?a=b',  'a=b', '/x', 'http://host:8080/x?a=b'],
            ['/x?a=b', 'a=b', '/x', 'http://host:8080/x?a=b'],

            ['hello/x',  '', '/x', 'http://host:8080/hello/x', '/hello'],
            ['/hello/x', '', '/x', 'http://host:8080/hello/x', '/hello'],

            ['hello/app.php/x',      'a=b', '/x', 'http://host:8080/hello/app.php/x?a=b', '/hello', '/hello/app.php'],
            ['hello/app.php/x?a=b',  'a=b', '/x', 'http://host:8080/hello/app.php/x?a=b', '/hello', '/hello/app.php'],
            ['/hello/app.php/x?a=b', 'a=b', '/x', 'http://host:8080/hello/app.php/x?a=b', '/hello', '/hello/app.php'],
        ];
    }

    #[DataProvider('nonstandardRequestsData')]
    public function testNonstandardRequests($requestUri, $queryString, $expectedPathInfo, $expectedUri, $expectedBasePath = '', $expectedBaseUrl = null)
    {
        $expectedBaseUrl ??= $expectedBasePath;

        $server = [
            'HTTP_HOST' => 'host:8080',
            'SERVER_PORT' => '8080',
            'QUERY_STRING' => $queryString,
            'PHP_SELF' => '/hello/app.php',
            'SCRIPT_FILENAME' => '/some/path/app.php',
            'REQUEST_URI' => $requestUri,
        ];

        $request = new Request([], [], [], [], [], $server);

        $this->assertEquals($expectedPathInfo, $request->getPathInfo());
        $this->assertEquals($expectedUri, $request->getUri());
        $this->assertEquals($queryString, $request->getQueryString());
        $this->assertEquals(8080, $request->getPort());
        $this->assertEquals('host:8080', $request->getHttpHost());
        $this->assertEquals($expectedBaseUrl, $request->getBaseUrl());
        $this->assertEquals($expectedBasePath, $request->getBasePath());
    }

    public function testTrustedHost()
    {
        Request::setTrustedProxies(['1.1.1.1'], -1);

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('Forwarded', 'host=localhost:8080');
        $request->headers->set('X-Forwarded-Host', 'localhost:8080');

        $this->assertSame('localhost:8080', $request->getHttpHost());
        $this->assertSame(8080, $request->getPort());

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('Forwarded', 'host="[::1]:443"');
        $request->headers->set('X-Forwarded-Host', '[::1]:443');
        $request->headers->set('X-Forwarded-Port', 443);

        $this->assertSame('[::1]:443', $request->getHttpHost());
        $this->assertSame(443, $request->getPort());
    }

    public function testTrustedPrefix()
    {
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_TRAEFIK);

        // test with index deployed under root
        $request = Request::create('/method');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('X-Forwarded-Prefix', '/myprefix');
        $request->headers->set('Forwarded', 'host=localhost:8080');

        $this->assertSame('/myprefix', $request->getBaseUrl());
        $this->assertSame('/myprefix', $request->getBasePath());
        $this->assertSame('/method', $request->getPathInfo());
    }

    public function testTrustedPrefixWithSubdir()
    {
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_TRAEFIK);

        $server = [
            'SCRIPT_FILENAME' => '/var/hidden/app/public/public/index.php',
            'SCRIPT_NAME' => '/public/index.php',
            'PHP_SELF' => '/public/index.php',
        ];

        // test with index file deployed in subdir, i.e. local dev server (insecure!!)
        $request = Request::create('/public/method', 'GET', [], [], [], $server);
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('X-Forwarded-Prefix', '/prefix');
        $request->headers->set('Forwarded', 'host=localhost:8080');

        $this->assertSame('/prefix/public', $request->getBaseUrl());
        $this->assertSame('/prefix/public', $request->getBasePath());
        $this->assertSame('/method', $request->getPathInfo());
    }

    public function testTrustedPrefixEmpty()
    {
        // check that there is no error, if no prefix is provided
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_TRAEFIK);
        $request = Request::create('/method');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $this->assertSame('', $request->getBaseUrl());
    }

    #[DataProvider('provideTrustedPrefixesThatAreNotPaths')]
    public function testTrustedPrefixThatIsNotAPathIsIgnored(string $prefix)
    {
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_PREFIX);

        $request = Request::create('http://example.com/method');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('X-Forwarded-Prefix', $prefix);

        $this->assertSame('', $request->getBaseUrl());
        $this->assertSame('', $request->getBasePath());
        $this->assertSame('/method', $request->getPathInfo());
        $this->assertSame('http://example.com/method', $request->getUri());
        $this->assertSame('http://example.com/other', $request->getUriForPath('/other'));
    }

    public static function provideTrustedPrefixesThatAreNotPaths(): iterable
    {
        yield ['prefix'];
        yield ['.example.net'];
        yield ['@example.net'];
        yield [':8080'];
        yield ['https://example.net'];
        yield ['//example.net'];
        yield ['\\example.net'];
        yield ['/\\example.net'];
        yield ["/\t/example.net"];
        yield ['/prefix?a=b'];
        yield ['/prefix#a'];
    }

    public function testTrustedPrefixThatIsAPath()
    {
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_PREFIX);

        $request = Request::create('http://example.com/method');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('X-Forwarded-Prefix', '/my%20prefix/@v1:2/');

        $this->assertSame('/my%20prefix/@v1:2', $request->getBaseUrl());
        $this->assertSame('http://example.com/my%20prefix/@v1:2/method', $request->getUri());
    }

    public function testTrustedPort()
    {
        Request::setTrustedProxies(['1.1.1.1'], -1);

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('Forwarded', 'host=localhost:8080');
        $request->headers->set('X-Forwarded-Port', 8080);

        $this->assertSame(8080, $request->getPort());

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('Forwarded', 'host=localhost');
        $request->headers->set('X-Forwarded-Port', 80);

        $this->assertSame(80, $request->getPort());

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('Forwarded', 'host="[::1]"');
        $request->headers->set('X-Forwarded-Proto', 'https');
        $request->headers->set('X-Forwarded-Port', 443);

        $this->assertSame(443, $request->getPort());
    }

    public function testTrustedPortDoesNotDefaultToZero()
    {
        Request::setTrustedProxies(['1.1.1.1'], Request::HEADER_X_FORWARDED_FOR);

        $request = Request::create('/');
        $request->server->set('REMOTE_ADDR', '1.1.1.1');
        $request->headers->set('X-Forwarded-Host', 'test.example.com');
        $request->headers->set('X-Forwarded-Port', '');

        $this->assertSame(80, $request->getPort());
    }

    #[DataProvider('trustedProxiesRemoteAddr')]
    public function testTrustedProxiesRemoteAddr($serverRemoteAddr, $trustedProxies, $result)
    {
        $_SERVER['REMOTE_ADDR'] = $serverRemoteAddr;
        Request::setTrustedProxies($trustedProxies, Request::HEADER_X_FORWARDED_FOR);
        $this->assertSame($result, Request::getTrustedProxies());
    }

    public static function trustedProxiesRemoteAddr()
    {
        return [
            ['1.1.1.1', ['REMOTE_ADDR'], ['1.1.1.1']],
            ['1.1.1.1', ['REMOTE_ADDR', '2.2.2.2'], ['1.1.1.1', '2.2.2.2']],
            [null, ['REMOTE_ADDR'], []],
            [null, ['REMOTE_ADDR', '2.2.2.2'], ['2.2.2.2']],
        ];
    }

    #[TestWith(['PRIVATE_SUBNETS'])]
    #[TestWith(['private_ranges'])]
    public function testTrustedProxiesPrivateSubnets(string $key)
    {
        Request::setTrustedProxies([$key], Request::HEADER_X_FORWARDED_FOR);
        $this->assertSame(IpUtils::PRIVATE_RANGES, Request::getTrustedProxies());
    }

    public function testPrivateRangesDoNotTrustAddressesEmbeddingARemoteIpv4()
    {
        Request::setTrustedProxies(['private_ranges'], Request::HEADER_X_FORWARDED_FOR);

        foreach (['::ffff:8.8.8.8', '::8.8.8.8', '2002:808:808::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '64:ff9b::8.8.8.8'] as $remoteAddr) {
            $request = Request::create('/');
            $request->server->set('REMOTE_ADDR', $remoteAddr);
            $request->headers->set('X-Forwarded-For', '1.2.3.4');

            $this->assertFalse($request->isFromTrustedProxy(), $remoteAddr);
            $this->assertSame($remoteAddr, $request->getClientIp());
        }

        foreach (['10.0.0.5', '::ffff:10.0.0.5', '::ffff:127.0.0.1', 'fd00::1'] as $remoteAddr) {
            $request = Request::create('/');
            $request->server->set('REMOTE_ADDR', $remoteAddr);
            $request->headers->set('X-Forwarded-For', '1.2.3.4');

            $this->assertTrue($request->isFromTrustedProxy(), $remoteAddr);
            $this->assertSame('1.2.3.4', $request->getClientIp());
        }
    }

    public function testTrustedValuesCache()
    {
        $request = Request::create('http://example.com/');
        $request->server->set('REMOTE_ADDR', '3.3.3.3');
        $request->headers->set('X_FORWARDED_FOR', '1.1.1.1, 2.2.2.2');
        $request->headers->set('X_FORWARDED_PROTO', 'https');

        $this->assertFalse($request->isSecure());

        Request::setTrustedProxies(['3.3.3.3', '2.2.2.2'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        $this->assertTrue($request->isSecure());

        // Header is changed, cache must not be hit now
        $request->headers->set('X_FORWARDED_PROTO', 'http');
        $this->assertFalse($request->isSecure());
    }

    #[DataProvider('preferSafeContentData')]
    public function testPreferSafeContent($server, bool $safePreferenceExpected)
    {
        $request = new Request([], [], [], [], [], $server);

        $this->assertEquals($safePreferenceExpected, $request->preferSafeContent());
    }

    public static function preferSafeContentData()
    {
        return [
            [[], false],
            [
                [
                    'HTTPS' => 'on',
                ],
                false,
            ],
            [
                [
                    'HTTPS' => 'off',
                    'HTTP_PREFER' => 'safe',
                ],
                false,
            ],
            [
                [
                    'HTTPS' => 'on',
                    'HTTP_PREFER' => 'safe',
                ],
                true,
            ],
            [
                [
                    'HTTPS' => 'on',
                    'HTTP_PREFER' => 'unknown-preference',
                ],
                false,
            ],
            [
                [
                    'HTTPS' => 'on',
                    'HTTP_PREFER' => 'unknown-preference=42, safe',
                ],
                true,
            ],
            [
                [
                    'HTTPS' => 'on',
                    'HTTP_PREFER' => 'safe, unknown-preference=42',
                ],
                true,
            ],
            [
                [
                    'HTTPS' => 'on',
                    'HTTP_PREFER' => 'Safe',
                ],
                true,
            ],
        ];
    }

    public function testReservedFlags()
    {
        foreach ((new \ReflectionClass(Request::class))->getConstants() as $constant => $value) {
            $this->assertNotSame(0b10000000, $value, \sprintf('The constant "%s" should not use the reserved value "0b10000000".', $constant));
        }
    }

    #[DataProvider('provideMalformedUrls')]
    public function testMalformedUrls(string $url, string $expectedException)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage($expectedException);

        Request::create($url);
    }

    public static function provideMalformedUrls(): array
    {
        return [
            ['http://normal.com[@vulndetector.com/', 'Invalid URI: Userinfo is malformed.'],
            ['http://[normal.com@vulndetector.com/', 'Invalid URI: Userinfo is malformed.'],
            ['http://normal.com@[vulndetector.com/', 'Invalid URI: Host is malformed.'],
            ['http://[[normal.com@][vulndetector.com/', 'Invalid URI: Userinfo is malformed.'],
            ['http://[vulndetector.com]', 'Invalid URI: Host is malformed.'],
            ['http://[0:0::vulndetector.com]:80', 'Invalid URI: Host is malformed.'],
            ['http://[2001:db8::vulndetector.com]', 'Invalid URI: Host is malformed.'],
            ['http://[malicious.com]', 'Invalid URI: Host is malformed.'],
            ['http://[evil.org]', 'Invalid URI: Host is malformed.'],
            ['http://[internal.server]', 'Invalid URI: Host is malformed.'],
            ['http://[192.168.1.1]', 'Invalid URI: Host is malformed.'],
            ['http://192.abc.1.1', 'Invalid URI: Host is malformed.'],
            ['http://[localhost]', 'Invalid URI: Host is malformed.'],
            ["\x80https://example.com", 'Invalid URI: Scheme is malformed.'],
            ['>https://example.com', 'Invalid URI: Scheme is malformed.'],
            ["http\x0b://example.com", 'Invalid URI: Scheme is malformed.'],
            ["https\x80://example.com", 'Invalid URI: Scheme is malformed.'],
            ['http>://example.com', 'Invalid URI: Scheme is malformed.'],
            ['0http://example.com', 'Invalid URI: Scheme is malformed.'],
            [':path', 'Invalid URI: Path is malformed.'],
            ['http:example.com/path', 'Invalid URI: Host is missing.'],
            ['http:/example.com/path', 'Invalid URI: Host is missing.'],
            ['HTTPS:/example.com/path', 'Invalid URI: Host is missing.'],
            ['http:@example.com/path', 'Invalid URI: Host is missing.'],
            ['Https:example.com/path', 'Invalid URI: Host is missing.'],
            ['http:', 'Invalid URI: Host is missing.'],
            ['http:?foo=bar', 'Invalid URI: Host is missing.'],
        ];
    }

    #[DataProvider('provideLegitimateUrls')]
    public function testLegitimateUrls(string $url)
    {
        $request = Request::create($url);

        $this->assertInstanceOf(Request::class, $request);
    }

    public static function provideLegitimateUrls(): array
    {
        return [
            ['http://example.com'],
            ['https://example.com'],
            ['http://example.com:8080'],
            ['https://example.com:8443'],
            ['http://user:pass@example.com'],
            ['http://user:pass@example.com:8080'],
            ['http://user:pass@example.com/path'],
            ['http://[2001:db8::1]'],
            ['http://[2001:db8::1]:8080'],
            ['http://[2001:db8::1]/path'],
            ['http://[::1]'],
            ['http://example.com/path'],
        ];
    }

    #[DataProvider('provideAcceptableContentTypesRfc9110')]
    public function testGetAcceptableContentTypesRfc9110(string $acceptHeader, array $expectedContentTypes)
    {
        $request = new Request();
        $request->headers->set('Accept', $acceptHeader);
        $this->assertSame($expectedContentTypes, $request->getAcceptableContentTypes());
    }

    public static function provideAcceptableContentTypesRfc9110(): iterable
    {
        // Basic sorting by quality
        yield 'quality sorting' => [
            'text/html;q=0.9, application/json;q=0.8, text/plain;q=1.0',
            ['text/plain', 'text/html', 'application/json'],
        ];

        // Parameters with RFC9110 canonical key generation (parameters normalized to lowercase)
        yield 'parameters with canonical keys' => [
            'text/plain, text/plain;format=flowed',
            ['text/plain', 'text/plain;format=flowed'],
        ];

        yield 'parameters with quality and order' => [
            'text/*;q=0.3, text/plain;q=0.7, text/plain;format=flowed, text/plain;format=fixed;q=0.4, */*;q=0.5',
            ['text/plain;format=flowed', 'text/plain', '*/*', 'text/plain;format=fixed', 'text/*'],
        ];

        yield 'multiple parameters with order' => [
            'text/html;level=1, text/html;level=2;q=0.4, text/html;q=0.7, text/*;q=0.3',
            ['text/html;level=1', 'text/html', 'text/html;level=2', 'text/*'],
        ];

        // Case insensitivity for parameters - parameter names normalized to lowercase in canonical keys
        yield 'case-insensitive param names normalized' => [
            'text/plain;format=flowed;q=0.8, text/plain;Format=fixed',
            ['text/plain;format=fixed', 'text/plain;format=flowed'],
        ];

        yield 'case-insensitive charset normalized' => [
            'text/plain;Charset=utf-8, text/plain;charset=iso-8859-1;q=0.8',
            ['text/plain;charset=utf-8', 'text/plain;charset=iso-8859-1'],
        ];

        // Quoted values with spaces
        yield 'quoted value with space' => [
            'text/plain;param="value with space"',
            ['text/plain;param="value with space"'],
        ];

        yield 'quoted value with special chars' => [
            'text/plain;param="value;with=special,chars"',
            ['text/plain;param="value;with=special,chars"'],
        ];

        // Wildcards with parameters
        yield 'wildcard type with parameter' => [
            'text/*;format=flowed, text/plain',
            ['text/*;format=flowed', 'text/plain'],
        ];

        yield 'wildcard all with parameter' => [
            '*/*;q=0.5, text/html;q=0.9',
            ['text/html', '*/*'],
        ];

        // Stability - original order when quality is equal
        yield 'order preserved for equal quality' => [
            'application/json, application/xml, text/html',
            ['application/json', 'application/xml', 'text/html'],
        ];

        yield 'order preserved for equal quality with params' => [
            'text/plain;format=flowed;q=0.8, text/plain;format=fixed;q=0.8',
            ['text/plain;format=flowed', 'text/plain;format=fixed'],
        ];

        // Complex scenarios
        yield 'complex with wildcards and params' => [
            'text/html, application/xhtml+xml, application/xml;q=0.9, text/*;q=0.8, */*;q=0.7',
            ['text/html', 'application/xhtml+xml', 'application/xml', 'text/*', '*/*'],
        ];

        yield 'charset parameter order' => [
            'text/plain, text/plain;charset=utf-8',
            ['text/plain', 'text/plain;charset=utf-8'],
        ];

        yield 'multiple params on same type' => [
            'text/plain;charset=utf-8;format=flowed, text/plain;charset=utf-8, text/plain',
            ['text/plain;charset=utf-8;format=flowed', 'text/plain;charset=utf-8', 'text/plain'],
        ];

        // Edge cases
        yield 'single wildcard' => [
            '*/*',
            ['*/*'],
        ];

        yield 'type wildcard only' => [
            'text/*',
            ['text/*'],
        ];

        yield 'mixed case media types' => [
            'Text/HTML, Application/JSON',
            ['Text/HTML', 'Application/JSON'],
        ];

        // Quality zero means not acceptable
        yield 'quality zero excluded' => [
            'text/html;q=0, application/json, text/plain;q=0.000',
            ['application/json'],
        ];
    }

    #[DataProvider('providePreferredFormatRfc9110')]
    public function testGetPreferredFormatRfc9110(string $acceptHeader, ?string $expectedFormat, ?string $default = 'html')
    {
        $request = new Request();
        $request->headers->set('Accept', $acceptHeader);
        $this->assertSame($expectedFormat, $request->getPreferredFormat($default));
    }

    public static function providePreferredFormatRfc9110(): iterable
    {
        // Basic format detection with parameters
        yield 'json with charset parameter' => [
            'application/json;charset=utf-8',
            'json',
            'html',
        ];

        yield 'xml with version parameter' => [
            'application/xml;version=1.0',
            'xml',
            'html',
        ];

        // Quality-based preference
        yield 'json preferred over xml by quality' => [
            'application/json;q=0.9, application/xml;q=0.8',
            'json',
            'html',
        ];

        yield 'xml preferred over json by quality' => [
            'application/xml;q=0.9, application/json;q=0.8',
            'xml',
            'html',
        ];

        // Specificity affects format selection
        yield 'more specific parameter wins with equal quality' => [
            'application/json, application/json;charset=utf-8',
            'json',
            'html',
        ];

        yield 'text/html with level parameter' => [
            'text/html;level=1, application/json',
            'html',
            null,
        ];

        // Wildcards
        yield 'wildcard type matches first known format' => [
            'text/*',
            'html',
            'html',
        ];

        yield 'wildcard all matches default' => [
            '*/*',
            'html',
            'html',
        ];

        yield 'wildcard with quality lower than specific' => [
            'application/json;q=0.9, */*;q=0.5',
            'json',
            'html',
        ];

        // Multiple content types with RFC9110 parameter handling
        yield 'complex accept with parameters' => [
            'text/html;q=0.9, application/xhtml+xml, application/xml;q=0.8, text/*;q=0.7',
            'html',
            'html',
        ];

        yield 'json with multiple parameters' => [
            'application/json;charset=utf-8;profile=strict, text/html',
            'json',
            'html',
        ];

        // Media types are case-insensitive
        yield 'mixed case content type for format matching' => [
            'TEXT/HTML, application/json;q=0.9',
            'html',
            null,
        ];

        yield 'lowercase content type for format matching' => [
            'application/json',
            'json',
            'html',
        ];

        yield 'lowercase with parameters for format matching' => [
            'application/json;charset=utf-8',
            'json',
            'html',
        ];

        // Quoted parameter values
        yield 'quoted parameter value' => [
            'application/json;profile="http://example.com/schema"',
            'json',
            'html',
        ];

        // Order preservation with equal quality and specificity
        yield 'first match wins with equal priority' => [
            'application/json;q=0.9, application/xml;q=0.9',
            'json',
            'html',
        ];

        // No match scenarios
        yield 'unknown content type returns default' => [
            'application/vnd.custom+unknown',
            'html',
            'html',
        ];

        yield 'unknown with null default' => [
            'application/vnd.custom+unknown',
            null,
            null,
        ];

        // Empty or malformed
        yield 'empty accept header' => [
            '',
            'html',
            'html',
        ];

        // Real-world examples
        yield 'browser-like accept header' => [
            'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
            'html',
            'html',
        ];

        yield 'api client prefer json' => [
            'application/json, text/plain, */*',
            'json',
            'html',
        ];

        yield 'rss/atom feeds' => [
            'application/atom+xml;q=0.9, application/rss+xml;q=0.8',
            'atom',
            'html',
        ];

        // Quality zero means not acceptable
        yield 'json with quality zero returns default' => [
            'application/json;q=0',
            'html',
            'html',
        ];
    }

    /**
     * @return iterable<string, array{0: string, 1: object, 2: string}>
     */
    public static function provideDirectPropertyWrites(): iterable
    {
        yield 'attributes' => ['attributes', new ParameterBag(['k' => 'v']), 'pass attributes as a constructor argument or call "initialize()" instead.'];
        yield 'request' => ['request', new InputBag(['k' => 'v']), 'pass the POST data as a constructor argument or call "initialize()" instead.'];
        yield 'query' => ['query', new InputBag(['k' => 'v']), 'pass query parameters as a constructor argument or call "initialize()" instead.'];
        yield 'server' => ['server', new ServerBag(['k' => 'v']), 'pass server parameters as a constructor argument or call "initialize()" instead.'];
        yield 'files' => ['files', new FileBag(), 'pass files as a constructor argument or call "initialize()" instead.'];
        yield 'cookies' => ['cookies', new InputBag(['k' => 'v']), 'pass cookies as a constructor argument or call "initialize()" instead.'];
        yield 'headers' => ['headers', new HeaderBag(['k' => 'v']), 'pass header parameters as a constructor argument or call "initialize()" instead.'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('provideDirectPropertyWrites')]
    public function testDirectPropertyWriteIsDeprecated(string $property, object $value, string $extra)
    {
        $request = new Request();

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/http-foundation 8.1: Directly setting property "%s" of "Symfony\Component\HttpFoundation\Request" is deprecated; %s', $property, $extra));

        $request->{$property} = $value;
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDirectPropertyWriteIsDeprecatedAfterFailedInitialize()
    {
        $request = new Request();

        try {
            $request->initialize([], [], [], [], ['file' => 'not an uploaded file']);
            $this->fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException) {
        }

        $this->expectUserDeprecationMessage('Since symfony/http-foundation 8.1: Directly setting property "query" of "Symfony\Component\HttpFoundation\Request" is deprecated; pass query parameters as a constructor argument or call "initialize()" instead.');

        $request->query = new InputBag(['k' => 'v']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDirectPropertyWriteFromSubclassReportsSubclass()
    {
        $request = new NewRequest();

        $this->expectUserDeprecationMessage('Since symfony/http-foundation 8.1: Directly setting property "query" of "Symfony\Component\HttpFoundation\Tests\NewRequest" is deprecated; pass query parameters as a constructor argument or call "initialize()" instead.');

        $request->query = new InputBag(['k' => 'v']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testPopulatingTrustedHostsIsDeprecated()
    {
        Request::setTrustedHosts(['^trusted\.com$']);
        \Closure::bind(static fn () => self::$trustedHosts = ['untrusted.com'], null, Request::class)();

        $request = Request::create('/');
        $request->headers->set('host', 'trusted.com');

        $this->expectUserDeprecationMessage('Since symfony/http-foundation 8.2: Populating the "Symfony\Component\HttpFoundation\Request::$trustedHosts" property is deprecated; it has no effect anymore.');

        $this->assertSame('trusted.com', $request->getHost());
    }
}

class NewRequest extends Request
{
    public function getFoo()
    {
        return 'foo';
    }
}
