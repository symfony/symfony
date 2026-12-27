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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\Exception\RuntimeException;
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStalledStreamIsNotTreatedAsEndOfMessage(bool $stream)
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $this->expectException(RuntimeException::class);
        $message = new RawMessage($reader);
        if ($stream) {
            iterator_to_array($message->toIterable());
        } else {
            $message->toString();
        }
    }

    public function testToIterableOnResourceRewindsAndYieldsLines()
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

    public function testDestructClosesResource()
    {
        $handle = fopen('php://memory', 'r+');

        $message = new RawMessage($handle);
        unset($message);

        $this->assertIsClosedResource($handle);
    }

    public function testIterationRejectsFailedStreamRead()
    {
        $this->expectException(RuntimeException::class);
        iterator_to_array((new RawMessage($this->createFailingStream('iterate')))->toIterable());
    }

    public function testSerializationRejectsFailedStreamRead()
    {
        $this->expectException(RuntimeException::class);
        serialize(new RawMessage($this->createFailingStream('read')));
    }

    public function testCloneRejectsStalledStream()
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $message = new RawMessage($reader);
        $this->expectException(RuntimeException::class);
        clone $message;
    }

    public function testCloneCopiesTheWholeStreamOfAFile()
    {
        $message = new RawMessage(fopen(__FILE__, 'r'));

        $this->assertStringEqualsFile(__FILE__, (clone $message)->toString());
    }

    public function testCloneRejectsFailedStreamCopy()
    {
        $stream = $this->createFailingStream('copy');
        $message = new RawMessage($stream);
        $this->expectException(RuntimeException::class);
        clone $message;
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

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testIncompleteGeneratorCopyIsRejected()
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $message = new RawMessage((static function () {
            yield str_repeat('a', 3 * 1024 * 1024);
        })());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to buffer the raw message');
        iterator_to_array($message->toIterable());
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

    private function createFailingStream(string $operation)
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'data');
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
        stream_filter_register('mime.raw.failure.'.$operation, $filter::class);
        stream_filter_append($stream, 'mime.raw.failure.'.$operation, \STREAM_FILTER_READ);

        return $stream;
    }
}
