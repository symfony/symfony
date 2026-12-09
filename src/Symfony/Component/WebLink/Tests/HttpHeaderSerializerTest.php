<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\WebLink\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\WebLink\HttpHeaderSerializer;
use Symfony\Component\WebLink\Link;

class HttpHeaderSerializerTest extends TestCase
{
    private HttpHeaderSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new HttpHeaderSerializer();
    }

    public function testSerialize()
    {
        $links = [
            new Link('prerender', '/1'),
            (new Link('dns-prefetch', '/2'))->withAttribute('pr', 0.7),
            (new Link('preload', '/3'))->withAttribute('as', 'script')->withAttribute('nopush', false),
            (new Link('preload', '/4'))->withAttribute('as', 'image')->withAttribute('nopush', true),
            (new Link('alternate', '/5'))->withRel('next')->withAttribute('hreflang', ['fr', 'de'])->withAttribute('title', 'Hello'),
        ];

        $this->assertEquals('</1>; rel="prerender",</2>; rel="dns-prefetch"; pr="0.7",</3>; rel="preload"; as="script",</4>; rel="preload"; as="image"; nopush,</5>; rel="alternate next"; hreflang="fr"; hreflang="de"; title="Hello"', $this->serializer->serialize($links));
    }

    public function testSerializeEmpty()
    {
        $this->assertNull($this->serializer->serialize([]));
    }

    public function testSerializeDoubleQuotesInAttributeValue()
    {
        $this->assertSame('</foo>; rel="alternate"; title="\"escape me\" \\\\\"already escaped\\\\\" \"\"\\\\\""', $this->serializer->serialize([
            (new Link('alternate', '/foo'))
                ->withAttribute('title', '"escape me" \"already escaped\" ""\"'),
        ]));
    }

    #[DataProvider('provideValuesToEscape')]
    public function testSerializeEscapesRelsAndAttributeValues(string $value, string $expected)
    {
        $this->assertSame('</foo>; rel="'.$expected.'"; title="'.$expected.'"; hreflang="'.$expected.'"; hreflang="en"', $this->serializer->serialize([
            (new Link($value, '/foo'))
                ->withAttribute('title', $value)
                ->withAttribute('hreflang', [$value, 'en']),
        ]));
    }

    public static function provideValuesToEscape(): iterable
    {
        yield 'quote' => ['a", </evil>; rel="stylesheet', 'a\", </evil>; rel=\"stylesheet'];
        yield 'escaped quote' => ['a\", </evil>; rel=\"stylesheet', 'a\\\\\", </evil>; rel=\\\\\"stylesheet'];
        yield 'quote after two backslashes' => ['a\\\\", </evil>; rel="stylesheet', 'a\\\\\\\\\", </evil>; rel=\"stylesheet'];
        yield 'trailing backslash' => ['a\\', 'a\\\\'];
        yield 'path' => ['C:\\dir', 'C:\\\\dir'];
    }

    public function testSerializeEncodesAngleBracketsInHref()
    {
        $this->assertSame('</foo%3E; rel="stylesheet",%3C/bar>; rel="preload"', $this->serializer->serialize([
            new Link('preload', '/foo>; rel="stylesheet",</bar'),
        ]));
    }
}
