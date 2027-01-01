<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Part;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Encoder\ContentEncoderInterface;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\RuntimeException;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\TextPart;

class TextPartTestToStringGadget
{
    public static bool $fired = false;

    public function __toString(): string
    {
        self::$fired = true;

        return '';
    }
}

class TextPartTest extends TestCase
{
    #[DataProvider('provideTrampolineKeys')]
    public function testUnserializeRejectsObjectInTypedStringProperty(string $key)
    {
        $template = (new TextPart('body content'))->__serialize();
        $template[$key] = new TextPartTestToStringGadget();
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(TextPart::class), TextPart::class, \count($template));
        foreach ($template as $k => $v) {
            $payload .= serialize($k).serialize($v);
        }
        $payload .= '}';
        TextPartTestToStringGadget::$fired = false;

        try {
            unserialize($payload);
            $this->fail('Expected BadMethodCallException.');
        } catch (\BadMethodCallException $e) {
        }

        $this->assertFalse(TextPartTestToStringGadget::$fired, '__toString gadget must not fire during unserialize');
    }

    public static function provideTrampolineKeys(): iterable
    {
        yield ['charset'];
        yield ['subtype'];
        yield ['disposition'];
        yield ['name'];
        yield ['encoding'];
    }

    #[DataProvider('provideLegacyEncodings')]
    public function testUnserializePayloadWithoutExplicitEncodingKeepsEncoding(?string $encoding, string $expected)
    {
        // payloads serialized before Symfony 8.2 have no "explicitEncoding" key
        $original = new TextPart('content', 'utf-8', 'plain', $encoding);
        $data = $original->__serialize();
        unset($data['explicitEncoding']);
        $part = (new \ReflectionClass(TextPart::class))->newInstanceWithoutConstructor();
        $part->__unserialize($data);

        $this->assertSame($expected, $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame($original->bodyToString(), $part->bodyToString());
    }

    public static function provideLegacyEncodings(): iterable
    {
        yield 'default' => [null, 'quoted-printable'];
        yield 'explicit default' => ['quoted-printable', 'quoted-printable'];
        yield 'explicit other' => ['base64', 'base64'];
    }

    #[DataProvider('provideNonStringValues')]
    public function testUnserializeRejectsNonStringValue(string $key, mixed $value)
    {
        $template = (new TextPart('body content'))->__serialize();
        $template[$key] = $value;
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(TextPart::class), TextPart::class, \count($template));
        foreach ($template as $k => $v) {
            $payload .= serialize($k).serialize($v);
        }

        $this->expectException(\BadMethodCallException::class);

        unserialize($payload.'}');
    }

    public static function provideNonStringValues(): iterable
    {
        foreach (['charset', 'subtype', 'disposition', 'name', 'encoding'] as $key) {
            yield $key.' int' => [$key, 123];
            yield $key.' object' => [$key, new \stdClass()];
        }

        yield 'subtype null' => ['subtype', null];
        yield 'encoding null' => ['encoding', null];
    }

    public function testFormDataBodyCannotEndBeforeEof()
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $part = new TextPart($reader);
        $part->setDisposition('form-data');

        $this->expectException(RuntimeException::class);
        $part->getBody();
    }

    public function testConstructor()
    {
        $p = new TextPart('content');
        $this->assertEquals('content', $p->getBody());
        $this->assertEquals('content', $p->bodyToString());
        $this->assertEquals('content', implode('', iterator_to_array($p->bodyToIterable())));
        // bodyToIterable() can be called several times
        $this->assertEquals('content', implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertEquals('text', $p->getMediaType());
        $this->assertEquals('plain', $p->getMediaSubType());

        $p = new TextPart('content', null, 'html');
        $this->assertEquals('html', $p->getMediaSubType());
    }

    public function testConstructorWithResource()
    {
        $f = fopen('php://memory', 'r+', false);
        fwrite($f, 'content');
        rewind($f);
        $p = new TextPart($f);
        $this->assertEquals('content', $p->getBody());
        $this->assertEquals('content', $p->bodyToString());
        $this->assertEquals('content', implode('', iterator_to_array($p->bodyToIterable())));
        fclose($f);
    }

    public function testBodyReadFailsWhenRewindFails()
    {
        $wrapper = new class {
            public $context;
            private bool $seekable = true;

            public function stream_open($path, $mode, $options, &$openedPath): bool
            {
                return true;
            }

            public function stream_seek($offset, $whence): bool
            {
                if (!$this->seekable) {
                    return false;
                }
                $this->seekable = false;

                return true;
            }

            public function stream_tell(): int
            {
                return 7;
            }

            public function stream_read($length): string
            {
                return '';
            }

            public function stream_eof(): bool
            {
                return true;
            }
        };
        stream_wrapper_register('failedrewind', $wrapper::class);
        try {
            $part = new TextPart(fopen('failedrewind://body', 'r'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Unable to rewind the content stream.');
            $part->getBody();
        } finally {
            stream_wrapper_unregister('failedrewind');
        }
    }

    public function testNonSeekableBodyReadFailureIsReported()
    {
        $stream = popen(escapeshellarg(\PHP_BINARY).' -r "echo 123;"', 'r');
        $filter = new class extends \php_user_filter {
            public function filter($in, $out, &$consumed, bool $closing): int
            {
                while ($bucket = stream_bucket_make_writeable($in)) {
                    $consumed += $bucket->datalen;
                }

                return \PSFS_ERR_FATAL;
            }
        };
        stream_filter_register('mime.body.failure', $filter::class);
        stream_filter_append($stream, 'mime.body.failure', \STREAM_FILTER_READ);

        $part = new TextPart($stream);
        $failures = 0;

        for ($i = 0; $i < 2; ++$i) {
            try {
                $part->getBody();
            } catch (RuntimeException) {
                ++$failures;
            }
        }
        pclose($stream);

        $this->assertSame(2, $failures);
    }

    public function testNonSeekableResourceCanBeReadSeveralTimes()
    {
        $open = static fn () => popen(escapeshellarg(\PHP_BINARY).' -r "echo str_repeat(chr(97), 20000);"', 'r');
        $body = str_repeat('a', 20000);

        $p = new TextPart($open(), 'utf-8', 'plain', '8bit');
        $this->assertSame($body, $p->getBody());
        $this->assertSame($body, $p->bodyToString());
        $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));

        $p = new TextPart($open(), 'utf-8', 'plain', '8bit');
        $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertSame($body, $p->getBody());
    }

    #[DataProvider('provideResourceBodies')]
    public function testResourceBody(string $body)
    {
        $f = fopen('php://memory', 'r+', false);

        try {
            fwrite($f, $body);
            rewind($f);
            $p = new TextPart($f);

            $this->assertSame($body, $p->getBody());
            $this->assertSame($body, $p->bodyToString());
            $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));
            $this->assertSame($body, unserialize(serialize($p))->getBody());
        } finally {
            fclose($f);
        }
    }

    public static function provideResourceBodies(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'multiple zeros' => ['00'];
        yield 'non-empty' => ['content'];
    }

    public function testConstructorWithFile()
    {
        $p = new TextPart(new File(\dirname(__DIR__).'/Fixtures/content.txt'));
        $this->assertSame('content', $p->getBody());
        $this->assertSame('content', $p->bodyToString());
        $this->assertSame('content', implode('', iterator_to_array($p->bodyToIterable())));
    }

    public function testConstructorWithUnknownFile()
    {
        $p = new TextPart(new File(\dirname(__DIR__).'/Fixtures/unknown.txt'));

        // Exception should be thrown only when the body is accessed
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('{Failed to open stream}');
        $p->getBody();
    }

    public function testConstructorWithNonStringOrResource()
    {
        $this->expectException(\TypeError::class);
        new TextPart(new \stdClass());
    }

    #[TestWith([0])]
    #[TestWith([57])]
    #[TestWith([100])]
    #[TestWith([16416])]
    #[TestWith([16417])]
    #[TestWith([100000])]
    public function testLargeBase64StringsAreEncodedByChunks(int $length)
    {
        $part = new TextPart(substr(str_repeat('Symfony', 15000), 0, $length), null, 'plain', 'base64');
        $chunks = iterator_to_array($part->bodyToIterable(), false);

        $this->assertSame($part->bodyToString(), implode('', $chunks));
        $this->assertLessThan(25000, max([0, ...\array_map('strlen', $chunks)]));
    }

    public function testHeaders()
    {
        $p = new TextPart('content');
        $this->assertEquals(new Headers(
            new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']),
            new UnstructuredHeader('Content-Transfer-Encoding', 'quoted-printable')
        ), $p->getPreparedHeaders());

        $p = new TextPart('content', 'iso-8859-1');
        $this->assertEquals(new Headers(
            new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'iso-8859-1']),
            new UnstructuredHeader('Content-Transfer-Encoding', 'quoted-printable')
        ), $p->getPreparedHeaders());
    }

    public function testZeroName()
    {
        $p = (new TextPart('content'))->setName('0')->setDisposition('attachment');
        $headers = $p->getPreparedHeaders();

        $this->assertSame('0', $headers->getHeaderParameter('Content-Type', 'name'));
        $this->assertSame('0', $headers->getHeaderParameter('Content-Disposition', 'name'));

        $p->setDisposition('form-data');
        $headers = $p->getPreparedHeaders();

        $this->assertSame('', $headers->getHeaderParameter('Content-Type', 'name'));
        $this->assertSame('0', $headers->getHeaderParameter('Content-Disposition', 'name'));
    }

    #[DataProvider('provideStreamEncodings')]
    public function testStreamReadFailure(string $encoding)
    {
        $stream = $this->createFailingStream($encoding);
        $part = new TextPart($stream, null, 'plain', $encoding);
        $this->expectException(RuntimeException::class);
        iterator_to_array($part->bodyToIterable());
    }

    public static function provideStreamEncodings(): iterable
    {
        yield ['base64'];
        yield ['8bit'];
    }

    public function testSerializationFailsWhenTheBodyCannotBeRead()
    {
        $part = new TextPart($this->createFailingStream('serialization'));
        $this->expectException(RuntimeException::class);
        serialize($part);
    }

    public function testEncoding()
    {
        $p = new TextPart('content', 'utf-8', 'plain', 'base64');
        $this->assertEquals(base64_encode('content'), $p->bodyToString());
        $this->assertEquals(base64_encode('content'), implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertEquals(new Headers(
            new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']),
            new UnstructuredHeader('Content-Transfer-Encoding', 'base64')
        ), $p->getPreparedHeaders());
    }

    public function testBinaryEncoding()
    {
        $body = "raw\x00binary\x01payload";
        $p = new TextPart($body, null, 'plain', 'binary');
        $this->assertSame($body, $p->bodyToString());
        $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertEquals(new Headers(
            new ParameterizedHeader('Content-Type', 'text/plain'),
            new UnstructuredHeader('Content-Transfer-Encoding', 'binary')
        ), $p->getPreparedHeaders());
    }

    public function testBinaryEncodingWithResourceContainingHighBytes()
    {
        $body = "\xFF\xFE\x80\x00\x7F\xC3\xA9";
        $f = fopen('php://memory', 'r+', false);
        fwrite($f, $body);
        rewind($f);

        $p = new TextPart($f, null, 'plain', 'binary');
        $this->assertSame($body, $p->bodyToString());
        $this->assertSame($body, implode('', iterator_to_array($p->bodyToIterable())));
        fclose($f);
    }

    public function testCustomEncoderNeedsToRegisterFirst()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The encoding must be one of "quoted-printable", "base64", "8bit", "binary", "upper_encoder" ("this_encoding_does_not_exist" given).');

        $upperEncoder = $this->createStub(ContentEncoderInterface::class);
        $upperEncoder->method('getName')->willReturn('upper_encoder');

        TextPart::addEncoder($upperEncoder);
        new TextPart('content', 'utf-8', 'plain', 'this_encoding_does_not_exist');
    }

    public function testOverwriteDefaultEncoder()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('You are not allowed to change the default encoders ("quoted-printable", "base64", and "8bit").');

        $base64Encoder = $this->createStub(ContentEncoderInterface::class);
        $base64Encoder->method('getName')->willReturn('base64');

        TextPart::addEncoder($base64Encoder);
    }

    public function testCustomEncoding()
    {
        TextPart::addEncoder(new class implements ContentEncoderInterface {
            public function encodeByteStream($stream, int $maxLineLength = 0): iterable
            {
                $filter = stream_filter_append($stream, 'string.toupper', \STREAM_FILTER_READ);
                if (!\is_resource($filter)) {
                    throw new RuntimeException('Unable to set the upper content encoder to the filter.');
                }

                while (!feof($stream)) {
                    yield fread($stream, 16372);
                }
                stream_filter_remove($filter);
            }

            public function getName(): string
            {
                return 'upper_encoder';
            }

            public function encodeString(string $string, ?string $charset = 'utf-8', int $firstLineOffset = 0, int $maxLineLength = 0): string
            {
                return strtoupper($string);
            }
        });

        $p = new TextPart('content', 'utf-8', 'plain', 'upper_encoder');
        $this->assertEquals('CONTENT', $p->bodyToString());
        $this->assertEquals('CONTENT', implode('', iterator_to_array($p->bodyToIterable())));
        $this->assertEquals(new Headers(
            new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']),
            new UnstructuredHeader('Content-Transfer-Encoding', 'upper_encoder')
        ), $p->getPreparedHeaders());
    }

    public function testSerialize()
    {
        $r = fopen('php://memory', 'r+', false);
        fwrite($r, 'Text content');
        rewind($r);

        $p = new TextPart($r);
        $p->getHeaders()->addTextHeader('foo', 'bar');
        $expected = clone $p;
        $n = unserialize(serialize($p));
        $this->assertEquals($expected->toString(), $p->toString());
        $this->assertEquals($expected->toString(), $n->toString());
    }

    public function testSetContentTypeParameter()
    {
        $p = (new TextPart('BEGIN:VCALENDAR', 'utf-8', 'calendar', '8bit'))
            ->setContentTypeParameter('method', 'REQUEST')
            ->setContentTypeParameter('component', 'VEVENT');

        $this->assertSame('calendar', $p->getMediaSubtype());
        $this->assertSame(
            'Content-Type: text/calendar; method=REQUEST; component=VEVENT; charset=utf-8',
            $p->getPreparedHeaders()->get('Content-Type')->toString()
        );
    }

    public function testSetContentTypeParameterOverwritesAndSurvivesSerialization()
    {
        $p = (new TextPart('content'))->setContentTypeParameter('method', 'PUBLISH');
        $p->setContentTypeParameter('method', 'REQUEST');

        $n = unserialize(serialize($p));

        $this->assertStringContainsString('method=REQUEST', $n->getPreparedHeaders()->get('Content-Type')->toString());
        $this->assertStringNotContainsString('PUBLISH', $n->getPreparedHeaders()->get('Content-Type')->toString());
    }

    private function createFailingStream(string $encoding)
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
        stream_filter_register('mime.encoder.'.$encoding, $filter::class);
        stream_filter_append($stream, 'mime.encoder.'.$encoding, \STREAM_FILTER_READ);

        return $stream;
    }
}
