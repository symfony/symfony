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
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\Response;

class AttributesRequestMatcherTest extends TestCase
{
    #[DataProvider('getData')]
    public function test(string $key, string $regexp, bool $expected)
    {
        $matcher = new AttributesRequestMatcher([$key => $regexp]);
        $request = Request::create('/admin/foo');
        $request->attributes->set('foo', 'foo_bar');
        $request->attributes->set('_controller', static fn (): Response => new Response('foo'));
        $this->assertSame($expected, $matcher->matches($request));
    }

    public static function getData(): array
    {
        return [
            ['foo', 'foo_.*', true],
            ['foo', 'foo', true],
            ['foo', '^foo_bar$', true],
            ['foo', 'babar', false],
            'with-closure' => ['_controller', 'babar', false],
        ];
    }

    public function testWithNewLines()
    {
        $request = Request::create('/');

        $request->attributes->set('foo', "foo\n");
        $matcher = new AttributesRequestMatcher(['foo' => '^foo$']);
        $this->assertFalse($matcher->matches($request));

        $request->attributes->set('foo', "foo\nbar");
        $matcher = new AttributesRequestMatcher(['foo' => '^foo.*$']);
        $this->assertTrue($matcher->matches($request));
    }

    public function testPcreErrorIsNotReadAsNoMatch()
    {
        $matcher = new AttributesRequestMatcher(['slug' => '^\w+(-\w+)*$']);
        $request = Request::create('/reports/42');
        $request->attributes->set('slug', 'q3'.str_repeat('-a', 200));

        $this->assertTrue($matcher->matches($request));

        $backtrackLimit = ini_set('pcre.backtrack_limit', '100');

        try {
            $this->expectException(BadRequestException::class);
            $this->expectExceptionMessage('Cannot match the "slug" attribute of the request against "^\w+(-\w+)*$": ');

            $matcher->matches($request);
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    public function testInvalidPatternDoesNotMatch()
    {
        $request = Request::create('/admin');
        $request->attributes->set('slug', 'admin');

        $this->assertFalse(@(new AttributesRequestMatcher(['slug' => 'admin(']))->matches($request));
    }
}
