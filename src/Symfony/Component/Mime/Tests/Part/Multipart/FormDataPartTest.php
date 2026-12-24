<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Part\Multipart;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Component\Mime\Part\TextPart;

class FormDataPartTest extends TestCase
{
    public function testConstructor()
    {
        $b = new TextPart('content');
        $c = DataPart::fromPath($file = __DIR__.'/../../Fixtures/mimetypes/test.gif');
        $f = new FormDataPart([
            'foo' => $content = 'very very long content that will not be cut even if the length is way more than 76 characters, ok?',
            'bar' => clone $b,
            'baz' => clone $c,
        ]);
        $this->assertEquals('multipart', $f->getMediaType());
        $this->assertEquals('form-data', $f->getMediaSubtype());
        $t = new TextPart($content, 'utf-8', 'plain', '8bit');
        $t->setDisposition('form-data');
        $t->setName('foo');
        $t->getHeaders()->setMaxLineLength(\PHP_INT_MAX);
        $b->setDisposition('form-data');
        $b->setName('bar');
        $b->getHeaders()->setMaxLineLength(\PHP_INT_MAX);
        $c->setDisposition('form-data');
        $c->setName('baz');
        $c->getHeaders()->setMaxLineLength(\PHP_INT_MAX);
        $this->assertEquals([$t, $b, $c], $f->getParts());
    }

    public function testReusedDataPartKeepsBothFieldNames()
    {
        $file = new DataPart('contents', 'scan.pdf');
        $form = new FormDataPart(['front' => $file, 'back' => $file]);

        $body = $form->bodyToString();

        $this->assertStringContainsString("Content-Disposition: form-data; name=\"front\"; filename=\"scan.pdf\"\r\n\r\ncontents\r\n", $body);
        $this->assertStringContainsString("Content-Disposition: form-data; name=\"back\"; filename=\"scan.pdf\"\r\n\r\ncontents\r\n", $body);
    }

    public function testGivenPartsAreNotModified()
    {
        $file = new DataPart("\x00\xff", 'scan.bin');
        $expected = $file->toString();

        (new FormDataPart(['front' => $file]))->bodyToString();

        $this->assertSame($expected, $file->toString());
    }

    public function testNonSeekableResourceIsStreamed()
    {
        $resource = popen(escapeshellarg(\PHP_BINARY).' -r "echo str_repeat(chr(97), 20000);"', 'r');
        [$part] = (new FormDataPart(['file' => new DataPart($resource)]))->getParts();

        $length = 0;
        foreach ($part->bodyToIterable() as $chunk) {
            if (0 === $length) {
                $this->assertFalse(feof($resource));
            }
            $length += \strlen($chunk);
        }

        $this->assertSame(20000, $length);
    }

    public function testNestedArrayParts()
    {
        $p1 = new TextPart('content', 'utf-8', 'plain', '8bit');
        $f = new FormDataPart([
            'foo' => clone $p1,
            'bar' => [
                'baz' => [
                    clone $p1,
                    'qux' => clone $p1,
                ],
            ],
            'quux' => [
                clone $p1,
                clone $p1,
            ],
            'quuz' => [
                'corge' => [
                    clone $p1,
                    clone $p1,
                ],
            ],
            '2' => clone $p1,
            '0' => clone $p1,

            'bar2' => [
                ['baz' => clone $p1],
                'baz' => [
                    'qux' => clone $p1,
                ],
            ],
            ['quux2' => clone $p1],
            ['quux2' => [clone $p1]],
            'quuz2' => [
                ['corge' => clone $p1],
                ['corge' => clone $p1],
            ],
            ['2' => clone $p1],
            ['2' => clone $p1],
            ['0' => clone $p1],
            ['0' => clone $p1],

            ['2[0]' => clone $p1],
            ['2[1]' => clone $p1],
            ['0[0]' => clone $p1],
            ['0[1]' => clone $p1],

            'qux' => [
                [
                    'foo' => clone $p1,
                    'bar' => clone $p1,
                ],
                [
                    'foo' => clone $p1,
                    'bar' => clone $p1,
                ],
            ],
        ]);

        $this->assertEquals('multipart', $f->getMediaType());
        $this->assertEquals('form-data', $f->getMediaSubtype());

        $parts = [];

        $parts[] = $p1;
        $p1->setName('foo');
        $p1->setDisposition('form-data');

        $parts[] = $p2 = clone $p1;
        $p2->setName('bar[baz][0]');

        $parts[] = $p3 = clone $p1;
        $p3->setName('bar[baz][qux]');

        $parts[] = $p4 = clone $p1;
        $p4->setName('quux[0]');
        $parts[] = $p5 = clone $p1;
        $p5->setName('quux[1]');

        $parts[] = $p6 = clone $p1;
        $p6->setName('quuz[corge][0]');
        $parts[] = $p7 = clone $p1;
        $p7->setName('quuz[corge][1]');

        $parts[] = $p8 = clone $p1;
        $p8->setName('2');

        $parts[] = $p9 = clone $p1;
        $p9->setName('0');

        $parts[] = $p10 = clone $p1;
        $p10->setName('bar2[0][baz]');

        $parts[] = $p11 = clone $p1;
        $p11->setName('bar2[baz][qux]');

        $parts[] = $p12 = clone $p1;
        $p12->setName('quux2');
        $parts[] = $p13 = clone $p1;
        $p13->setName('quux2[0]');

        $parts[] = $p14 = clone $p1;
        $p14->setName('quuz2[0][corge]');
        $parts[] = $p15 = clone $p1;
        $p15->setName('quuz2[1][corge]');

        $parts[] = $p16 = clone $p1;
        $p16->setName('2');
        $parts[] = $p17 = clone $p1;
        $p17->setName('2');

        $parts[] = $p18 = clone $p1;
        $p18->setName('0');
        $parts[] = $p19 = clone $p1;
        $p19->setName('0');

        $parts[] = $p16 = clone $p1;
        $p16->setName('2[0]');
        $parts[] = $p17 = clone $p1;
        $p17->setName('2[1]');

        $parts[] = $p18 = clone $p1;
        $p18->setName('0[0]');
        $parts[] = $p19 = clone $p1;
        $p19->setName('0[1]');

        $parts[] = $p20 = clone $p1;
        $p20->setName('qux[0][foo]');
        $parts[] = $p21 = clone $p1;
        $p21->setName('qux[0][bar]');
        $parts[] = $p22 = clone $p1;
        $p22->setName('qux[1][foo]');
        $parts[] = $p23 = clone $p1;
        $p23->setName('qux[1][bar]');

        $this->assertEquals($parts, $f->getParts());
    }

    public function testExceptionOnFormFieldsWithIntegerKeysAndMultipleValues()
    {
        $p1 = new TextPart('content', 'utf-8', 'plain', '8bit');
        $f = new FormDataPart([
            [
                clone $p1,
                clone $p1,
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Form field values with integer keys can only have one array element, the key being the field name and the value being the field value, 2 provided.');
        $f->getParts();
    }

    public function testExceptionOnFormFieldsWithDisallowedTypesInsideArray()
    {
        $f = new FormDataPart([
            'foo' => [
                'bar' => 'baz',
                'qux' => [
                    'quux' => 1,
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the form field "foo[qux][quux]" can only be a string, an array, or an instance of TextPart, "int" given.');
        $f->getParts();
    }

    public function testToString()
    {
        $p = DataPart::fromPath($file = __DIR__.'/../../Fixtures/mimetypes/test.gif');
        $this->assertEquals(base64_encode(file_get_contents($file)), $p->bodyToString());
    }

    public function testContentLineLength()
    {
        $f = new FormDataPart([
            'foo' => new DataPart($foo = str_repeat('foo', 1000), 'foo.txt', 'text/plain'),
            'bar' => $bar = str_repeat('bar', 1000),
        ]);
        $parts = $f->getParts();
        $this->assertEquals($foo, $parts[0]->bodyToString());
        $this->assertEquals($bar, $parts[1]->bodyToString());
    }

    public function testBoundaryContentTypeHeader()
    {
        $f = new FormDataPart([
            'file' => new DataPart('data.csv', 'data.csv', 'text/csv'),
        ]);
        $headers = $f->getPreparedHeaders()->toArray();
        $this->assertMatchesRegularExpression(
            '/^Content-Type: multipart\/form-data; boundary=[a-zA-Z0-9\-_]{8}$/',
            $headers[0]
        );
    }

    public function testSerialize()
    {
        $part = new FormDataPart([
            'foo' => 'bar',
            'baz' => ['qux' => 'quux'],
            'file' => new DataPart('data', 'data.csv', 'text/csv'),
        ]);
        $expected = $part->bodyToString();

        $unserialized = unserialize(serialize($part));

        $this->assertEquals($part->getParts(), $unserialized->getParts());
        $this->assertSame($expected, $unserialized->bodyToString());
    }

    public function testUnserializeNativePayload()
    {
        $data = [
            "\0".AbstractPart::class."\0headers" => new Headers(),
            "\0".AbstractMultipartPart::class."\0boundary" => 'native-boundary',
            "\0".AbstractMultipartPart::class."\0parts" => [],
            "\0".FormDataPart::class."\0fields" => ['foo' => 'bar'],
        ];
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(FormDataPart::class), FormDataPart::class, \count($data));
        foreach ($data as $key => $value) {
            $payload .= serialize($key).serialize($value);
        }

        $part = unserialize($payload.'}');

        $this->assertEquals((new FormDataPart(['foo' => 'bar']))->getParts(), $part->getParts());
        $this->assertStringStartsWith("--native-boundary\r\n", $part->bodyToString());
    }

    public function testGetPartsThrowsOnUnexpectedFieldType()
    {
        $dataPart = new FormDataPart(['foo' => new \stdClass()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the form field "foo" can only be a string, an array, or an instance of TextPart, "stdClass" given.');

        $dataPart->getParts();
    }

    public function testExplicitEncodingIsKept()
    {
        $f = new FormDataPart([
            'file' => new DataPart('Hello World', 'hello.txt', 'text/plain', 'base64'),
            'text' => new TextPart("\u{e9}t\u{e9}", 'utf-8', 'plain', 'quoted-printable'),
            'default' => new DataPart('Hello World', 'default.txt', 'text/plain'),
            'field' => 'value',
        ]);

        $boundary = $f->getPreparedHeaders()->getHeaderParameter('Content-Type', 'boundary');
        $expected = <<<EOF
            --$boundary\r
            Content-Type: text/plain\r
            Content-Transfer-Encoding: base64\r
            Content-Disposition: form-data; name="file"; filename="hello.txt"\r
            \r
            SGVsbG8gV29ybGQ=\r
            --$boundary\r
            Content-Type: text/plain; charset=utf-8\r
            Content-Transfer-Encoding: quoted-printable\r
            Content-Disposition: form-data; name="text"\r
            \r
            =C3=A9t=C3=A9\r
            --$boundary\r
            Content-Type: text/plain\r
            Content-Transfer-Encoding: 8bit\r
            Content-Disposition: form-data; name="default"; filename="default.txt"\r
            \r
            Hello World\r
            --$boundary\r
            Content-Type: text/plain; charset=utf-8\r
            Content-Transfer-Encoding: 8bit\r
            Content-Disposition: form-data; name="field"\r
            \r
            value\r
            --$boundary--\r

            EOF;

        $this->assertSame($expected, $f->bodyToString());
        // rendering twice must not change the outcome
        $this->assertSame($expected, $f->bodyToString());
    }

    public function testFromPathWithExplicitEncodingIsKept()
    {
        $f = new FormDataPart(['file' => DataPart::fromPath($file = __DIR__.'/../../Fixtures/mimetypes/test.gif', null, null, 'base64')]);

        [$part] = $f->getParts();
        $this->assertSame('base64', $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame(base64_encode(file_get_contents($file)), str_replace("\r\n", '', implode('', iterator_to_array($part->bodyToIterable(), false))));
    }

    public function testBinaryEncodingIsKept()
    {
        $f = new FormDataPart(['file' => new DataPart("\xFF\x00raw", 'raw.bin', 'application/octet-stream', 'binary')]);

        [$part] = $f->getParts();
        $this->assertSame('binary', $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame("\xFF\x00raw", $part->bodyToString());
    }

    public function testDefaultEncodingIsRestoredOutsideTheForm()
    {
        $part = new DataPart('Hello World', 'hello.txt', 'text/plain');
        (new FormDataPart(['file' => $part]))->getParts();

        $this->assertSame('base64', $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));

        $part->setDisposition('attachment');

        $this->assertSame('base64', $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
    }

    public function testExplicitEncodingSurvivesSerialization()
    {
        // "base64" is also the default encoding of a DataPart, only the explicit one is kept in a form
        $f = new FormDataPart([
            'explicit' => unserialize(serialize(new DataPart('Hello World', 'explicit.txt', 'text/plain', 'base64'))),
            'default' => unserialize(serialize(new DataPart('Hello World', 'default.txt', 'text/plain'))),
        ]);

        [$explicit, $default] = $f->getParts();
        $this->assertSame('base64', $explicit->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame('SGVsbG8gV29ybGQ=', $explicit->bodyToString());
        $this->assertSame('8bit', $default->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame('Hello World', $default->bodyToString());
    }

    public function testPayloadSerializedBeforeSymfony82IsStillForcedTo8bit()
    {
        // payloads serialized before Symfony 8.2 have no "explicitEncoding" key
        $data = (new DataPart('Hello World', 'hello.txt', 'text/plain', 'base64'))->__serialize();
        unset($data['_parent']['explicitEncoding']);
        $part = (new \ReflectionClass(DataPart::class))->newInstanceWithoutConstructor();
        $part->__unserialize($data);

        $f = new FormDataPart(['file' => $part]);

        $this->assertSame('8bit', $f->getParts()[0]->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
    }

    public function testLongInvalidUtf8FileName()
    {
        $part = new FormDataPart(['file' => new DataPart('content', str_repeat("\xE9", 25600))]);

        $start = microtime(true);
        $part->toString();
        $shortDuration = microtime(true) - $start;

        $part = new FormDataPart(['file' => new DataPart('content', str_repeat("\xE9", 256000))]);

        $start = microtime(true);
        $string = $part->toString();
        $duration = microtime(true) - $start;

        // Ten times more bytes should take about ten times longer, not a hundred
        $this->assertTrue($duration < 1 || $duration < 25 * $shortDuration);
        $this->assertStringContainsString("filename*=utf-8''", $string);
    }
}
