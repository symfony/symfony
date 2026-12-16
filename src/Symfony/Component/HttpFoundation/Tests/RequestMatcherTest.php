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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher;

class RequestMatcherTest extends TestCase
{
    private const TRUSTED_HEADER_SET = Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;

    /**
     * @dataProvider getMethodData
     */
    public function testMethod($requestMethod, $matcherMethod, $isMatch)
    {
        $matcher = new RequestMatcher();
        $matcher->matchMethod($matcherMethod);
        $request = Request::create('', $requestMethod);
        $this->assertSame($isMatch, $matcher->matches($request));

        $matcher = new RequestMatcher(null, null, $matcherMethod);
        $request = Request::create('', $requestMethod);
        $this->assertSame($isMatch, $matcher->matches($request));
    }

    public static function getMethodData()
    {
        return [
            ['get', 'get', true],
            ['get', ['get', 'post'], true],
            ['get', 'post', false],
            ['get', 'GET', true],
            ['get', ['GET', 'POST'], true],
            ['get', 'POST', false],
            // HEAD requests are served by the GET handler
            ['head', 'get', true],
            ['head', ['get', 'post'], true],
            ['head', 'GET', true],
            ['head', 'head', true],
            ['head', ['post', 'head'], true],
            ['head', 'post', false],
            ['get', 'head', false],
            ['post', 'get', false],
        ];
    }

    public function testScheme()
    {
        $httpRequest = $request = $request = Request::create('');
        $httpsRequest = $request = $request = Request::create('', 'get', [], [], [], ['HTTPS' => 'on']);

        $matcher = new RequestMatcher();
        $matcher->matchScheme('https');
        $this->assertFalse($matcher->matches($httpRequest));
        $this->assertTrue($matcher->matches($httpsRequest));

        $matcher->matchScheme('http');
        $this->assertFalse($matcher->matches($httpsRequest));
        $this->assertTrue($matcher->matches($httpRequest));

        $matcher = new RequestMatcher();
        $this->assertTrue($matcher->matches($httpsRequest));
        $this->assertTrue($matcher->matches($httpRequest));
    }

    /**
     * @dataProvider getHostData
     */
    public function testHost($pattern, $isMatch)
    {
        $matcher = new RequestMatcher();
        $request = Request::create('', 'get', [], [], [], ['HTTP_HOST' => 'foo.example.com']);

        $matcher->matchHost($pattern);
        $this->assertSame($isMatch, $matcher->matches($request));

        $matcher = new RequestMatcher(null, $pattern);
        $this->assertSame($isMatch, $matcher->matches($request));
    }

    public function testPort()
    {
        $matcher = new RequestMatcher();
        $request = Request::create('', 'get', [], [], [], ['HTTP_HOST' => null, 'SERVER_PORT' => 8000]);

        $matcher->matchPort(8000);
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPort(9000);
        $this->assertFalse($matcher->matches($request));

        $matcher = new RequestMatcher(null, null, null, null, [], null, 8000);
        $this->assertTrue($matcher->matches($request));
    }

    /**
     * @dataProvider providePortData
     */
    public function testPortIsTheOneTheRequestWasReceivedOn(int $port, array $server, bool $isMatch)
    {
        Request::setTrustedProxies(['10.0.0.1'], self::TRUSTED_HEADER_SET);

        try {
            $request = new Request([], [], [], [], [], $server + ['REMOTE_ADDR' => '203.0.113.7']);

            $this->assertSame($isMatch, (new RequestMatcher(null, null, null, null, [], null, $port))->matches($request));
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public static function providePortData(): iterable
    {
        // web servers give SERVER_PORT as a string
        yield 'port of the server' => [8080, ['SERVER_PORT' => '8080', 'HTTP_HOST' => 'example.com:8080'], true];
        yield 'port of the server, not in the Host header' => [8080, ['SERVER_PORT' => '8080', 'HTTP_HOST' => 'example.com'], true];
        yield 'port of the server, without Host header' => [8080, ['SERVER_PORT' => '8080'], true];
        yield 'port of the Host header' => [8080, ['SERVER_PORT' => '80', 'HTTP_HOST' => 'example.com:8080'], false];
        yield 'port of an IPv6 Host header' => [8080, ['SERVER_PORT' => '80', 'HTTP_HOST' => '[::1]:8080'], false];
        yield 'default port of the scheme' => [443, ['SERVER_PORT' => '8443', 'HTTPS' => 'on', 'HTTP_HOST' => 'example.com'], false];
        yield 'port of the Host header without SERVER_PORT' => [8080, ['HTTP_HOST' => 'example.com:8080'], true];
        yield 'X-Forwarded-Port of a client' => [8080, ['SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PORT' => '8080'], false];

        $proxy = ['REMOTE_ADDR' => '10.0.0.1', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'example.com:8080'];

        yield 'X-Forwarded-Port of a trusted proxy' => [8443, ['HTTP_X_FORWARDED_PORT' => '8443'] + $proxy, true];
        yield 'X-Forwarded-Port and Forwarded of a trusted proxy' => [8443, ['HTTP_X_FORWARDED_PORT' => '8443', 'HTTP_FORWARDED' => 'for="203.0.113.7";host="example.com:8443"'] + $proxy, true];
        yield 'port of the server behind a trusted proxy' => [80, $proxy, true];
        yield 'port of the Host header behind a trusted proxy' => [8080, $proxy, false];
        yield 'X-Forwarded-Host of a trusted proxy' => [8080, ['HTTP_X_FORWARDED_HOST' => 'example.com:8080'] + $proxy, false];
        yield 'Forwarded host of a trusted proxy' => [8080, ['HTTP_FORWARDED' => 'for="203.0.113.7";host="example.com:8080"'] + $proxy, false];

        // as HttpKernel's SubRequestHandler forwards a request that HttpCache can't serve
        yield 'request forwarded by HttpCache' => [8080, [
            'REMOTE_ADDR' => '127.0.0.1',
            Request::SUB_REQUEST_TRUSTED_HEADER_SET => self::TRUSTED_HEADER_SET,
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'example.com:8080',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_FORWARDED' => 'for="203.0.113.7";host="example.com:8080";proto=http',
        ], false];
    }

    public static function getHostData()
    {
        return [
            ['.*\.example\.com', true],
            ['\.example\.com$', true],
            ['^.*\.example\.com$', true],
            ['.*\.sensio\.com', false],
            ['.*\.example\.COM', true],
            ['\.example\.COM$', true],
            ['^.*\.example\.COM$', true],
            ['.*\.sensio\.COM', false],
        ];
    }

    public function testPath()
    {
        $matcher = new RequestMatcher();

        $request = Request::create('/admin/foo');

        $matcher->matchPath('/admin/.*');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPath('/admin');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPath('^/admin/.*$');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchMethod('/blog/.*');
        $this->assertFalse($matcher->matches($request));
    }

    public function testPathWithLocaleIsNotSupported()
    {
        $matcher = new RequestMatcher();
        $request = Request::create('/en/login');
        $request->setLocale('en');

        $matcher->matchPath('^/{_locale}/login$');
        $this->assertFalse($matcher->matches($request));
    }

    public function testPathWithEncodedCharacters()
    {
        $matcher = new RequestMatcher();
        $request = Request::create('/admin/fo%20o');
        $matcher->matchPath('^/admin/fo o*$');
        $this->assertTrue($matcher->matches($request));
    }

    public function testPathWithEncodedControlCharacters()
    {
        $matcher = new RequestMatcher();
        $request = Request::create('/admin/fo%0Ao');

        $matcher->matchPath('^.*$');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPath('^/.*$');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPath('^/admin/.*$');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchPath('^/blog/.*$');
        $this->assertFalse($matcher->matches($request));
    }

    public function testPathDoesNotMatchBeforeATrailingNewLine()
    {
        $matcher = new RequestMatcher();

        $matcher->matchPath('^/admin$');
        $this->assertTrue($matcher->matches(Request::create('/admin')));
        $this->assertFalse($matcher->matches(Request::create('/admin%0A')));

        $matcher->matchPath('^/(?!admin$)');
        $this->assertFalse($matcher->matches(Request::create('/admin')));
        $this->assertTrue($matcher->matches(Request::create('/admin%0A')));
    }

    public function testAttributes()
    {
        $matcher = new RequestMatcher();

        $request = Request::create('/admin/foo');
        $request->attributes->set('foo', 'foo_bar');

        $matcher->matchAttribute('foo', 'foo_.*');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchAttribute('foo', 'foo');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchAttribute('foo', '^foo_bar$');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchAttribute('foo', 'babar');
        $this->assertFalse($matcher->matches($request));
    }

    public function testAttributesWithNewLines()
    {
        $matcher = new RequestMatcher();
        $request = Request::create('/');

        $request->attributes->set('foo', "foo\n");
        $matcher->matchAttribute('foo', '^foo$');
        $this->assertFalse($matcher->matches($request));

        $request->attributes->set('foo', "foo\nbar");
        $matcher->matchAttribute('foo', '^foo.*$');
        $this->assertTrue($matcher->matches($request));
    }

    /**
     * @dataProvider providePcreErrors
     */
    public function testPcreErrorIsNotReadAsNoMatch(RequestMatcher $matcher, string $message)
    {
        $request = Request::create('/reports/42/q3'.str_repeat('-a', 200), 'GET', [], [], [], ['HTTP_HOST' => str_repeat('a.', 200).'internal.example']);
        $request->attributes->set('slug', 'q3'.str_repeat('-a', 200));

        $this->assertTrue($matcher->matches($request));

        $backtrackLimit = ini_set('pcre.backtrack_limit', '100');

        try {
            $this->expectException(BadRequestException::class);
            $this->expectExceptionMessage($message);

            $matcher->matches($request);
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public static function providePcreErrors(): iterable
    {
        yield 'path' => [new RequestMatcher('^/reports/\d+/\w+(-\w+)*$'), 'Cannot match the path of the request against "^/reports/\d+/\w+(-\w+)*$": '];
        yield 'host' => [new RequestMatcher(null, '^([\w-]+\.)*internal\.example$'), 'Cannot match the host of the request against "^([\w-]+\.)*internal\.example$": '];
        yield 'attribute' => [new RequestMatcher(null, null, null, null, ['slug' => '^\w+(-\w+)*$']), 'Cannot match the "slug" attribute of the request against "^\w+(-\w+)*$": '];
    }

    /**
     * @dataProvider provideInvalidPatterns
     */
    public function testInvalidPatternDoesNotMatch(RequestMatcher $matcher)
    {
        $request = Request::create('/admin');
        $request->attributes->set('slug', 'admin');

        $this->assertFalse(@$matcher->matches($request));
    }

    public static function provideInvalidPatterns(): iterable
    {
        yield 'path' => [new RequestMatcher('^/admin(')];
        yield 'host' => [new RequestMatcher(null, 'localhost(')];
        yield 'attribute' => [new RequestMatcher(null, null, null, null, ['slug' => 'admin('])];
    }

    public function testAttributesWithClosure()
    {
        $matcher = new RequestMatcher();

        $request = Request::create('/admin/foo');
        $request->attributes->set('_controller', function () {
            return new Response('foo');
        });

        $matcher->matchAttribute('_controller', 'babar');
        $this->assertFalse($matcher->matches($request));
    }

    public function testIps()
    {
        $matcher = new RequestMatcher();

        $request = Request::create('', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $matcher->matchIp('127.0.0.1');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchIp('192.168.0.1');
        $this->assertFalse($matcher->matches($request));

        $matcher->matchIps('127.0.0.1');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchIps('127.0.0.1, ::1');
        $this->assertTrue($matcher->matches($request));

        $matcher->matchIps('192.168.0.1, ::1');
        $this->assertFalse($matcher->matches($request));

        $matcher->matchIps(['127.0.0.1', '::1']);
        $this->assertTrue($matcher->matches($request));

        $matcher->matchIps(['192.168.0.1', '::1']);
        $this->assertFalse($matcher->matches($request));

        $matcher->matchIps(['1.1.1.1', '2.2.2.2', '127.0.0.1, ::1']);
        $this->assertTrue($matcher->matches($request));

        $matcher->matchIps(['1.1.1.1', '2.2.2.2', '192.168.0.1, ::1']);
        $this->assertFalse($matcher->matches($request));
    }
}
