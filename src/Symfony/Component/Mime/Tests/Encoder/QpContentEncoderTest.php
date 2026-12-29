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
use Symfony\Component\Mime\Encoder\QpContentEncoder;

class QpContentEncoderTest extends TestCase
{
    public function testFailedReadDoesNotProduceAnEmptyBody()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'payload');
        rewind($stream);
        $filter = new class extends \php_user_filter {
            public function filter($in, $out, &$consumed, bool $closing): int
            {
                while ($bucket = stream_bucket_make_writeable($in)) {
                    $consumed += $bucket->datalen;
                }

                return \PSFS_ERR_FATAL;
            }
        };
        stream_filter_register('mime.quoted-printable.failure', $filter::class);
        stream_filter_append($stream, 'mime.quoted-printable.failure', \STREAM_FILTER_READ);

        $this->expectException(\Symfony\Component\Mime\Exception\RuntimeException::class);
        $this->expectExceptionMessage('Unable to read the content stream.');
        iterator_to_array((new QpContentEncoder())->encodeByteStream($stream));
    }

    public function testEmptyReadBeforeTheEndDoesNotCutTheContent()
    {
        $wrapper = new class {
            public $context;
            private array $chunks = ['', 'first ', '', 'last'];

            public function stream_open($path, $mode, $options, &$openedPath): bool
            {
                return true;
            }

            public function stream_read($length): string
            {
                return array_shift($this->chunks);
            }

            public function stream_eof(): bool
            {
                return !$this->chunks;
            }
        };
        stream_wrapper_register('paused', $wrapper::class);

        try {
            $this->assertSame('first last', implode('', iterator_to_array((new QpContentEncoder())->encodeByteStream(fopen('paused://body', 'r')))));
        } finally {
            stream_wrapper_unregister('paused');
        }
    }

    public function testReplaceLastChar()
    {
        $encoder = new QpContentEncoder();

        $this->assertSame('message=09', $encoder->encodeString('message'.\chr(0x09)));
        $this->assertSame('message=20', $encoder->encodeString('message'.\chr(0x20)));
    }

    #[DataProvider('provideLineBreaks')]
    public function testLineBreaksAreTransformedIntoCrlf(string $expected, string $string)
    {
        $this->assertSame($expected, (new QpContentEncoder())->encodeString($string));
    }

    public static function provideLineBreaks(): iterable
    {
        yield ["a\r\nb", "a\nb"];
        yield ["a\r\nb", "a\rb"];
        yield ["a\r\nb", "a\r\nb"];
        yield ["a=20\r\nb", "a \nb"];
        yield ["a=20\r\nb", "a \rb"];
        yield ["a=20\r\nb", "a \r\nb"];
        yield ["a=09\r\nb", "a\t\nb"];
        yield ["a=09\r\nb", "a\t\r\nb"];
        yield ["a=09\r\nb", "a\t\rb"];
        yield ["a=09\r\n\r\nb", "a\t\r\rb"];
        yield ["a=09\r\n", "a\t\r"];
        yield ["a\r\n\r\nb", "a\n\nb"];
        yield ["a\r\n\r\nb", "a\n\rb"];
        yield ["a\r\n\r\nb", "a\r\r\nb"];
        yield ["a =20\r\n b=20\r\n", "a  \n b \n"];
        yield ["\r\n", "\n"];
    }

    public function testLinesEndingWithASpaceAreNotLongerThan76Characters()
    {
        $encoder = new QpContentEncoder();
        $line = str_repeat('word ', 15);
        $encodedLine = rtrim($line)."=\r\n=20";

        $this->assertSame($encodedLine, $encoder->encodeString($line));
        $this->assertSame($encodedLine."\r\nend", $encoder->encodeString($line."\nend"));
        $this->assertSame($encodedLine."\r\nend", $encoder->encodeString($line."\r\nend"));
    }

    public function testLineLengthIsCountedFromTheLastLineEnding()
    {
        $encoder = new QpContentEncoder();
        $lines = array_fill(0, 10, 'A short line');

        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\n", $lines)));
        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\r", $lines)));
        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\r\n", $lines)));
    }

    public function testMixedLineEndings()
    {
        $this->assertSame("a\r\n\r\nb\r\n\r\nc=09\r\n", (new QpContentEncoder())->encodeString("a\n\r\nb\r\rc\t\n"));
    }
}
