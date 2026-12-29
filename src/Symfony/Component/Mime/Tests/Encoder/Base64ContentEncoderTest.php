<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Encoder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Encoder\Base64ContentEncoder;

class Base64ContentEncoderTest extends TestCase
{
    public function testEncodeByteStreamAgainAfterPartialRead()
    {
        $content = str_repeat('content ', 10000);
        $stream = $this->createStream($content);
        $encoder = new Base64ContentEncoder();

        $chunks = $encoder->encodeByteStream($stream);
        $chunks->current();

        rewind($stream);
        $this->assertSame($encoder->encodeString($content), implode('', iterator_to_array($encoder->encodeByteStream($stream))));

        rewind($stream);
        $this->assertSame($content, stream_get_contents($stream));
    }

    #[DataProvider('provideContents')]
    public function testEncodeByteStream(string $content, int $maxLineLength, int $expectedLineLength)
    {
        $chunks = (new Base64ContentEncoder())->encodeByteStream($this->createStream($content), $maxLineLength);

        $this->assertSame(rtrim(chunk_split(base64_encode($content), $expectedLineLength, "\r\n")), implode('', iterator_to_array($chunks)));
    }

    public static function provideContents(): iterable
    {
        yield 'empty' => ['', 0, 76];
        yield 'one byte' => ['a', 0, 76];
        yield 'one full line' => [str_repeat('a', 57), 0, 76];
        yield 'one byte short' => [str_repeat('a', 56), 0, 76];
        yield 'one byte on next line' => [str_repeat('a', 58), 0, 76];
        yield 'two bytes on next line' => [str_repeat('a', 59), 0, 76];
        yield 'full lines only' => [str_repeat('a', 57 * 1000), 0, 76];
        yield 'several chunks' => [str_repeat('0123456789', 10000), 0, 76];
        yield 'negative line length' => [str_repeat('0123456789', 10000), -10, 76];
        yield 'too long line length' => [str_repeat('0123456789', 10000), 100, 76];
        yield 'short line length' => [str_repeat('0123456789', 10000), 40, 40];
    }

    private function createStream(string $content)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
