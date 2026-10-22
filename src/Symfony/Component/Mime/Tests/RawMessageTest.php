<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\RawMessage;

class RawMessageTest extends TestCase
{
    #[DataProvider('provideMessages')]
    public function testToString(mixed $messageParameter, bool $supportReuse)
    {
        $message = new RawMessage($messageParameter);
        $this->assertEquals('some string', $message->toString());
        $this->assertEquals('some string', implode('', iterator_to_array($message->toIterable())));

        if ($supportReuse) {
            // calling methods more than once work
            $this->assertEquals('some string', $message->toString());
            $this->assertEquals('some string', implode('', iterator_to_array($message->toIterable())));
        }
    }

    #[DataProvider('provideMessages')]
    public function testSerialization(mixed $messageParameter, bool $supportReuse)
    {
        $message = new RawMessage($messageParameter);
        $this->assertEquals('some string', unserialize(serialize($message))->toString());

        if ($supportReuse) {
            // calling methods more than once work
            $this->assertEquals('some string', unserialize(serialize($message))->toString());
        }
    }

    #[DataProvider('provideMessages')]
    public function testToIterable(mixed $messageParameter, bool $supportReuse)
    {
        $message = new RawMessage($messageParameter);
        $this->assertEquals('some string', implode('', iterator_to_array($message->toIterable())));

        if ($supportReuse) {
            // calling methods more than once work
            $this->assertEquals('some string', implode('', iterator_to_array($message->toIterable())));
        }
    }

    #[DataProvider('provideMessages')]
    public function testToIterableLegacy(mixed $messageParameter, bool $supportReuse)
    {
        $message = new RawMessage($messageParameter);
        $this->assertEquals('some string', implode('', iterator_to_array($message->toIterable())));

        if (!$supportReuse) {
            $this->expectException(LogicException::class);
            iterator_to_array($message->toIterable());
        }
    }

    public function testToIterableOnResourceRewinds()
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, "line1\nline2\nline3\n");

        $message = new RawMessage($handle);
        $this->assertSame("line1\nline2\nline3\n", implode('', iterator_to_array($message->toIterable())));
    }

    public function testToIterableOnResourceYieldsAFinalFalsyLine()
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, "line1\n0");

        $message = new RawMessage($handle);
        $this->assertSame("line1\n0", implode('', iterator_to_array($message->toIterable())));
    }

    public function testToIterableOnResourceYieldsChunksOfBoundedSize()
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content = str_repeat("line\r\n", 8192).'0');

        $chunks = iterator_to_array((new RawMessage($handle))->toIterable(), false);

        $this->assertSame($content, implode('', $chunks));
        $this->assertSame([8192, 8192, 8192, 8192, 8192, 8192, 1], array_map('strlen', $chunks));
    }

    #[DataProvider('provideSizes')]
    public function testGetSize(mixed $messageParameter, ?int $size)
    {
        $message = new RawMessage($messageParameter);

        $this->assertSame($size, $message->getSize());
        $this->assertSame('some string', implode('', iterator_to_array($message->toIterable())));
    }

    public static function provideSizes(): iterable
    {
        yield 'string' => ['some string', 11];
        yield 'array' => [['some', ' ', 'string'], null];
        yield 'traversable' => [new \ArrayObject(['some', ' ', 'string']), null];
        yield 'generator' => [(static function () {
            yield 'some';
            yield ' ';
            yield 'string';
        })(), 11];

        $handle = fopen('php://memory', 'r+');
        fwrite($handle, 'some string');
        yield 'resource' => [$handle, 11];
    }

    public function testGetSizeKeepsAGeneratorMessageReusable()
    {
        $message = new RawMessage((static function () {
            yield 'some';
            yield ' ';
            yield 'string';
        })());

        $this->assertSame(11, $message->getSize());
        $this->assertSame(11, $message->getSize());
        $this->assertSame('some string', implode('', iterator_to_array($message->toIterable())));
        $this->assertSame('some string', implode('', iterator_to_array($message->toIterable())));
        $this->assertSame('some string', $message->toString());
    }

    public function testGetSizeOfANonSeekableResourceIsUnknown()
    {
        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        fwrite($writer, 'some string');

        $this->assertNull((new RawMessage($reader))->getSize());
    }

    public function testDestructClosesResource()
    {
        $handle = fopen('php://memory', 'r+');

        $message = new RawMessage($handle);
        unset($message);

        $this->assertIsClosedResource($handle);
    }

    public function testDestructingACloneKeepsTheResourceOfTheOriginal()
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, "Subject: raw\r\n\r\nbody\r\n");

        $message = new RawMessage($handle);
        $clone = clone $message;
        $this->assertSame("Subject: raw\r\n\r\nbody\r\n", implode('', iterator_to_array($clone->toIterable(), false)));
        unset($clone);

        $this->assertSame("Subject: raw\r\n\r\nbody\r\n", implode('', iterator_to_array($message->toIterable(), false)));
        $this->assertSame("Subject: raw\r\n\r\nbody\r\n", $message->toString());
    }

    public function testDestructingACloneKeepsTheStreamOfAConsumedGenerator()
    {
        $message = new RawMessage((static function () {
            yield 'some ';
            yield 'string';
        })());
        $this->assertSame('some string', implode('', iterator_to_array($message->toIterable(), false)));

        $clone = clone $message;
        unset($clone);

        $this->assertSame('some string', $message->toString());
    }

    public static function provideMessages(): array
    {
        return [
            'string' => ['some string', true],
            'traversable' => [new \ArrayObject(['some', ' ', 'string']), true],
            'array' => [['some', ' ', 'string'], true],
            'generator' => [(static function () {
                yield 'some';
                yield ' ';
                yield 'string';
            })(), false],
        ];
    }
}
