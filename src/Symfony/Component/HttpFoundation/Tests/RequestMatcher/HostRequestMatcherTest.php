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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HostRequestMatcher;

class HostRequestMatcherTest extends TestCase
{
    #[DataProvider('getData')]
    public function test($pattern, $isMatch)
    {
        $matcher = new HostRequestMatcher($pattern);
        $request = Request::create('', 'get', [], [], [], ['HTTP_HOST' => 'foo.example.com']);
        $this->assertSame($isMatch, $matcher->matches($request));
    }

    public static function getData()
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

    public function testPcreErrorIsNotReadAsNoMatch()
    {
        $matcher = new HostRequestMatcher('^([\w-]+\.)*internal\.example$');
        $request = Request::create('', 'GET', [], [], [], ['HTTP_HOST' => str_repeat('a.', 200).'internal.example']);

        $this->assertTrue($matcher->matches($request));

        $backtrackLimit = ini_set('pcre.backtrack_limit', '100');

        try {
            $this->expectException(BadRequestException::class);
            $this->expectExceptionMessage('Cannot match the host of the request against "^([\w-]+\.)*internal\.example$": "');

            $matcher->matches($request);
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public function testInvalidPatternDoesNotMatch()
    {
        $this->assertFalse(@(new HostRequestMatcher('localhost('))->matches(Request::create('/')));
    }
}
