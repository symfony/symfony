<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\Read;

use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\Read\Decoder;

class DecoderTest extends TestCase
{
    public function testDecode()
    {
        $this->assertDecoded('foo', '"foo"');
    }

    public function testDecodeSubset()
    {
        $this->assertDecoded('bar', '["foo","bar","baz"]', 7, 5);
    }

    public function testDecodeThrowOnInvalidJsonString()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('JSON is not valid: Syntax error');

        Decoder::decodeString('foo"');
    }

    public function testDecodeThrowOnInvalidJsonStream()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('JSON is not valid: Syntax error');

        $resource = fopen('php://temp', 'w');
        fwrite($resource, 'foo"');
        rewind($resource);

        Decoder::decodeStream($resource);
    }

    public function testIsNull()
    {
        $resource = fopen('php://temp', 'w');
        fwrite($resource, '[null,"null",{"n":1},[null]]');
        rewind($resource);

        $this->assertTrue(Decoder::isNull($resource, 1));
        $this->assertFalse(Decoder::isNull($resource, 6));
        $this->assertFalse(Decoder::isNull($resource, 13));
        $this->assertFalse(Decoder::isNull($resource, 21));

        $resource = fopen('php://temp', 'w');
        fwrite($resource, " \n\tnull ");
        rewind($resource);

        $this->assertTrue(Decoder::isNull($resource, 0));
        $this->assertFalse(Decoder::isNull($resource, 5));
    }

    private function assertDecoded(mixed $decoded, string $encoded, int $offset = 0, ?int $length = null): void
    {
        if (0 === $offset && null === $length) {
            $this->assertEquals($decoded, Decoder::decodeString($encoded));
        }

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $encoded);
        rewind($resource);

        $this->assertEquals($decoded, Decoder::decodeStream($resource, $offset, $length));
    }
}
