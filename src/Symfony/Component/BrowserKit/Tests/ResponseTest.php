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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Exception\JsonException;
use Symfony\Component\BrowserKit\Response;

class ResponseTest extends TestCase
{
    public function testGetUri()
    {
        $response = new Response('foo');
        $this->assertEquals('foo', $response->getContent(), '->getContent() returns the content of the response');
    }

    public function testGetStatusCode()
    {
        $response = new Response('foo', 304);
        $this->assertEquals('304', $response->getStatusCode(), '->getStatusCode() returns the status of the response');
    }

    public function testGetHeaders()
    {
        $response = new Response('foo', 200, ['foo' => 'bar']);
        $this->assertEquals(['foo' => 'bar'], $response->getHeaders(), '->getHeaders() returns the headers of the response');
    }

    public function testGetHeader()
    {
        $response = new Response('foo', 200, [
            'Content-Type' => 'text/html',
            'Set-Cookie' => ['foo=bar', 'bar=foo'],
        ]);

        $this->assertEquals('text/html', $response->getHeader('Content-Type'), '->getHeader() returns a header of the response');
        $this->assertEquals('text/html', $response->getHeader('content-type'), '->getHeader() returns a header of the response');
        $this->assertEquals('text/html', $response->getHeader('content_type'), '->getHeader() returns a header of the response');
        $this->assertEquals('foo=bar', $response->getHeader('Set-Cookie'), '->getHeader() returns the first header value');
        $this->assertEquals(['foo=bar', 'bar=foo'], $response->getHeader('Set-Cookie', false), '->getHeader() returns all header values if first is false');

        $this->assertNull($response->getHeader('foo'), '->getHeader() returns null if the header is not defined');
        $this->assertEquals([], $response->getHeader('foo', false), '->getHeader() returns an empty array if the header is not defined and first is set to false');
    }

    #[DataProvider('provideHeaderValues')]
    public function testHeaderValues(string|array $value, string $first, array $all)
    {
        $response = new Response('', 200, ['X-Test' => $value]);

        $this->assertSame($first, $response->getHeader('X-Test'));
        $this->assertSame($all, $response->getHeader('X-Test', false));
    }

    public static function provideHeaderValues(): iterable
    {
        yield 'empty list' => [[], '', []];
        yield 'empty string' => ['', '', ['']];
        yield 'zero' => ['0', '0', ['0']];
        yield 'empty first value' => [['', 'second'], '', ['', 'second']];
    }

    public function testMagicToString()
    {
        $response = new Response('foo', 304, ['foo' => 'bar']);

        $this->assertEquals("foo: bar\n\nfoo", $response->__toString(), '->__toString() returns the headers and the content as a string');
    }

    public function testMagicToStringWithMultipleSetCookieHeader()
    {
        $headers = [
            'content-type' => 'text/html; charset=utf-8',
            'set-cookie' => ['foo=bar', 'bar=foo'],
        ];

        $expected = 'content-type: text/html; charset=utf-8'."\n";
        $expected .= 'set-cookie: foo=bar'."\n";
        $expected .= 'set-cookie: bar=foo'."\n\n";
        $expected .= 'foo';

        $response = new Response('foo', 304, $headers);

        $this->assertEquals($expected, $response->__toString(), '->__toString() returns the headers and the content as a string');
    }

    public function testToArray()
    {
        $response = new Response('{"foo":"foo","bar":{"baz":"baz","qux":33,"quux":12345678901234567890}}');

        $this->assertSame([
            'foo' => 'foo',
            'bar' => [
                'baz' => 'baz',
                'qux' => 33,
                'quux' => '12345678901234567890',
            ],
        ], $response->toArray(), '->toArray returns an array representation of json content');
    }

    #[DataProvider('provideInvalidJson')]
    public function testToArrayThrowsErrorOnInvalidJson(string $data)
    {
        $response = new Response($data);

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('Syntax error');

        $response->toArray();
    }

    public static function provideInvalidJson(): iterable
    {
        yield 'Empty string' => [''];
        yield 'Not json' => ['freferfrefer'];
        yield 'Malformed json' => ['{"foo", "bar", "baz"}'];
    }

    #[TestWith(['"foo"'])]
    #[TestWith(['null'])]
    #[TestWith(['false'])]
    #[TestWith(['0'])]
    public function testToArrayThrowsErrorOnNonArray(string $json)
    {
        $response = new Response($json);

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('JSON content was expected to decode to an array');

        $response->toArray();
    }
}
