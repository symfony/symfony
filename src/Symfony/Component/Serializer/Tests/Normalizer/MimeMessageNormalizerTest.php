<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use Egulias\EmailValidator\EmailValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\ParameterizedHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\Multipart\RelatedPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\MimeMessageNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;

class MimeMessageNormalizerTestForeignClass
{
    public string $marker = '';
}

class MimeMessageNormalizerTest extends TestCase
{
    public function testDenormalizePartRoundTrip()
    {
        $serializer = $this->createMimeSerializer();

        $part = new TextPart('Text content');
        $part->getHeaders()->addHeader('foo', 'bar');

        $normalized = $serializer->normalize($part);
        $this->assertSame(TextPart::class, $normalized['class']);

        $this->assertEquals($part, $serializer->denormalize($normalized, AbstractPart::class));
    }

    public function testDenormalizeRejectsForeignClassInPart()
    {
        $serializer = $this->createMimeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Expected a subclass of "Symfony\Component\Mime\Part\AbstractPart", got "Symfony\Component\Serializer\Tests\Normalizer\MimeMessageNormalizerTestForeignClass".');

        $serializer->denormalize(['class' => MimeMessageNormalizerTestForeignClass::class, 'marker' => 'foo', 'headers' => []], AbstractPart::class);
    }

    public function testDenormalizeRejectsNonStringClassInPart()
    {
        $serializer = $this->createMimeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Expected a subclass of "Symfony\Component\Mime\Part\AbstractPart", got "array".');

        $serializer->denormalize(['class' => [], 'headers' => []], AbstractPart::class);
    }

    public function testNormalizeAddsTheMessageClass()
    {
        $serializer = $this->createMimeSerializer();

        $this->assertSame(Email::class, $serializer->normalize(new Email())['class']);
        $this->assertSame(RawMessage::class, $serializer->normalize(new RawMessage('Raw content'))['class']);
    }

    public function testDenormalizeMessageFromRawMessageType()
    {
        $serializer = $this->createMimeSerializer();

        // no addresses: egulias/email-validator is not installed on low-deps
        $email = (new Email())->subject('Text subject')->text('Text content');

        $denormalized = $serializer->denormalize($serializer->normalize($email), RawMessage::class);

        $this->assertInstanceOf(Email::class, $denormalized);
        $this->assertSame('Text content', $denormalized->getTextBody());
        $this->assertEquals($email->getHeaders(), $denormalized->getHeaders());
    }

    public function testDenormalizeRawMessageFromRawMessageType()
    {
        $serializer = $this->createMimeSerializer();

        $denormalized = $serializer->denormalize($serializer->normalize(new RawMessage('Raw content')), RawMessage::class);

        $this->assertSame(RawMessage::class, $denormalized::class);
        $this->assertSame('Raw content', $denormalized->toString());
    }

    public function testDenormalizeRejectsForeignClassInMessage()
    {
        $serializer = $this->createMimeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Expected a subclass of "Symfony\Component\Mime\RawMessage", got "Symfony\Component\Serializer\Tests\Normalizer\MimeMessageNormalizerTestForeignClass".');

        $serializer->denormalize(['class' => MimeMessageNormalizerTestForeignClass::class, 'marker' => 'foo'], RawMessage::class);
    }

    public function testDenormalizeRejectsNonArrayDataInPart()
    {
        $serializer = $this->createMimeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Expected a subclass of "Symfony\Component\Mime\Part\AbstractPart", got "null".');

        $serializer->denormalize('a string', AbstractPart::class);
    }

    public function testDenormalizeNonArrayDataAsMessage()
    {
        $serializer = $this->createMimeSerializer();

        $message = $serializer->denormalize('a string', RawMessage::class);
        $this->assertSame(RawMessage::class, $message::class);
        $this->assertSame('a string', $message->toString());
        $this->assertInstanceOf(Email::class, $serializer->denormalize('a string', Email::class));
    }

    #[DataProvider('provideHeaders')]
    public function testHeadersRoundTrip(HeaderInterface $header)
    {
        $serializer = $this->createMimeSerializer();

        $email = (new Email())->text('Text content');
        $email->getHeaders()->add($header);

        $denormalized = $serializer->deserialize($serializer->serialize($email, 'json'), Email::class, 'json');

        $this->assertEquals($email->getHeaders(), $denormalized->getHeaders());
    }

    public static function provideHeaders(): iterable
    {
        yield [new DateHeader('Date', new \DateTimeImmutable('2026-01-02 03:04:05 +02:00'))];
        yield [new UnstructuredHeader('In-Reply-To', '<original@example.com>')];
        yield [new UnstructuredHeader('References', '<original@example.com> <reply@example.com>')];
        yield [new DateHeader('Expires', new \DateTimeImmutable('2026-01-02 03:04:05 +02:00'))];
        yield [new ParameterizedHeader('X-Campaign', 'welcome', ['variant' => 'b'])];
    }

    #[DataProvider('provideAttachments')]
    public function testAttachmentsRoundTrip(DataPart $attachment)
    {
        $serializer = $this->createMimeSerializer();

        $email = (new Email())->text('Text content')->addPart($attachment);

        $denormalized = $serializer->deserialize($serializer->serialize($email, 'json'), Email::class, 'json');

        $this->assertEquals($email->getAttachments(), $denormalized->getAttachments());
    }

    public static function provideAttachments(): iterable
    {
        yield 'media type' => [new DataPart('a;b', 'report.csv', 'text/csv')];
        yield 'binary content' => [new DataPart("%PDF-1.7\n%\xE2\xE3\xCF\xD3", 'invoice.pdf', 'application/pdf')];
        yield 'content id' => [(new DataPart('GIF89a', 'logo.gif', 'image/gif'))->setContentId('logo@example.com')->asInline()];
        yield 'file with another media type' => [new DataPart(new File(__FILE__), 'source.txt', 'text/plain')];
    }

    #[DataProvider('provideInvalidFiles')]
    public function testDenormalizeRejectsInvalidFileInPart(array $file)
    {
        $serializer = $this->createMimeSerializer();

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The body of a part must be a string, or an array with a "path" string and an optional "filename" string.');

        $serializer->denormalize(['class' => DataPart::class, 'headers' => [], 'body' => $file], AbstractPart::class);
    }

    public static function provideInvalidFiles(): iterable
    {
        yield 'no path' => [['filename' => 'source.txt']];
        yield 'invalid path' => [['path' => ['source.txt']]];
        yield 'invalid filename' => [['path' => __FILE__, 'filename' => ['source.txt']]];
    }

    public function testDenormalizeAttachmentWithoutClass()
    {
        $data = ['attachments' => [['body' => 'a;b', 'filename' => 'report.csv', 'contentType' => 'text/csv']]];

        $this->assertEquals([new DataPart('a;b', 'report.csv', 'text/csv')], $this->createMimeSerializer()->denormalize($data, Email::class)->getAttachments());
    }

    #[DataProvider('provideBodies')]
    public function testBodyRoundTrip(AbstractPart $body)
    {
        $serializer = $this->createMimeSerializer();

        $email = (new Email())->setBody($body);

        $denormalized = $serializer->deserialize($serializer->serialize($email, 'json'), Email::class, 'json');

        $this->assertEquals($body, $denormalized->getBody());
    }

    public static function provideBodies(): iterable
    {
        yield 'text' => [new TextPart('Text content')];
        yield 'text in another charset' => [new TextPart("caf\xE9", 'iso-8859-1')];
        yield 'mixed' => [new MixedPart(new AlternativePart(new TextPart('Text'), new TextPart('<p>HTML</p>', 'utf-8', 'html')), new DataPart('a;b', 'report.csv', 'text/csv'))];

        // content ids are addresses: egulias/email-validator is not installed on low-deps
        if (class_exists(EmailValidator::class)) {
            yield 'related' => [new RelatedPart(new TextPart('<img src="cid:logo@example.com">', 'utf-8', 'html'), (new DataPart('GIF89a', 'logo.gif', 'image/gif'))->setContentId('logo@example.com'))];
        }
    }

    public function testTextInAnotherCharsetRoundTrip()
    {
        $serializer = $this->createMimeSerializer();

        $email = (new Email())->text("caf\xE9", 'iso-8859-1')->html("<p>caf\xE9</p>", 'iso-8859-1');

        $this->assertEquals($email, $serializer->deserialize($serializer->serialize($email, 'json'), Email::class, 'json'));
    }

    private function createMimeSerializer(): Serializer
    {
        $extractor = new PropertyInfoExtractor([], [new PhpStanExtractor(), new ReflectionExtractor()]);
        $propertyNormalizer = new PropertyNormalizer(null, null, $extractor);

        return new Serializer([
            new ArrayDenormalizer(),
            new DateTimeNormalizer(),
            new MimeMessageNormalizer($propertyNormalizer),
            new ObjectNormalizer(null, null, null, $extractor),
            $propertyNormalizer,
        ], [new JsonEncoder()]);
    }
}
