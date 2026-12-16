<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\RequestMatcher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PortRequestMatcher;

class PortRequestMatcherTest extends TestCase
{
    private const TRUSTED_HEADER_SET = Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;

    #[DataProvider('getData')]
    public function test(int $port, bool $expected)
    {
        $matcher = new PortRequestMatcher($port);
        $request = Request::create('', 'get', [], [], [], ['HTTP_HOST' => null, 'SERVER_PORT' => 8000]);
        $this->assertSame($expected, $matcher->matches($request));
    }

    public static function getData()
    {
        return [
            [8000, true],
            [9000, false],
        ];
    }

    #[DataProvider('providePortData')]
    public function testPortIsTheOneTheRequestWasReceivedOn(int $port, array $server, bool $isMatch)
    {
        Request::setTrustedProxies(['10.0.0.1'], self::TRUSTED_HEADER_SET);

        try {
            $request = new Request([], [], [], [], [], $server + ['REMOTE_ADDR' => '203.0.113.7']);

            $this->assertSame($isMatch, (new PortRequestMatcher($port))->matches($request));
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
}
