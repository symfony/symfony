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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\Group;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\Multipart\RelatedPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\Test\Constraint\EmailHeaderSame;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\MimeMessageNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;

class EmailTestToStringGadget
{
    public static bool $fired = false;

    public function __toString(): string
    {
        self::$fired = true;

        return '';
    }
}

class EmailTest extends TestCase
{
    #[DataProvider('provideTrampolineSlots')]
    public function testUnserializeRejectsObjectInTypedCharsetProperty(int $slot)
    {
        $email = new Email();
        $email->text('text body');
        $email->html('html body');
        $data = $email->__serialize();
        $data[$slot] = new EmailTestToStringGadget();
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(Email::class), Email::class, \count($data));
        foreach ($data as $key => $value) {
            $payload .= serialize($key).serialize($value);
        }
        $payload .= '}';
        EmailTestToStringGadget::$fired = false;

        try {
            unserialize($payload);
            $this->fail('Expected BadMethodCallException.');
        } catch (\BadMethodCallException $e) {
        }

        $this->assertFalse(EmailTestToStringGadget::$fired, '__toString gadget must not fire during unserialize');
    }

    public static function provideTrampolineSlots(): iterable
    {
        // [text, textCharset, html, htmlCharset, attachments, parentData]
        yield 'textCharset' => [1];
        yield 'htmlCharset' => [3];
    }

    #[DataProvider('provideNonStringCharsets')]
    public function testUnserializeRejectsNonStringCharset(int $slot, mixed $value)
    {
        $email = new Email();
        $email->text('text body');
        $email->html('html body');
        $data = $email->__serialize();
        $data[$slot] = $value;
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(Email::class), Email::class, \count($data));
        foreach ($data as $key => $v) {
            $payload .= serialize($key).serialize($v);
        }

        $this->expectException(\BadMethodCallException::class);

        unserialize($payload.'}');
    }

    public static function provideNonStringCharsets(): iterable
    {
        foreach (['textCharset' => 1, 'htmlCharset' => 3] as $name => $slot) {
            yield $name.' int' => [$slot, 123];
            yield $name.' object' => [$slot, new \stdClass()];
        }
    }

    public function testSubject()
    {
        $e = new Email();
        $e->subject('Subject');
        $this->assertEquals('Subject', $e->getSubject());
    }

    public function testDate()
    {
        $e = new Email();
        $e->date($d = new \DateTimeImmutable());
        $this->assertEquals($d, $e->getDate());
    }

    public function testReturnPath()
    {
        $e = new Email();
        $e->returnPath('fabien@symfony.com');
        $this->assertEquals(new Address('fabien@symfony.com'), $e->getReturnPath());
    }

    public function testSender()
    {
        $e = new Email();
        $e->sender('fabien@symfony.com');
        $this->assertEquals(new Address('fabien@symfony.com'), $e->getSender());

        $e->sender($fabien = new Address('fabien@symfony.com'));
        $this->assertSame($fabien, $e->getSender());
    }

    public function testFromWithNoAddress()
    {
        $e = new Email();
        $this->expectException(LogicException::class);
        $e->from();
    }

    public function testFrom()
    {
        $e = new Email();
        $helene = new Address('helene@symfony.com');
        $thomas = new Address('thomas@symfony.com', 'Thomas');
        $caramel = new Address('caramel@symfony.com');

        $this->assertSame($e, $e->from('fabien@symfony.com', $helene, $thomas));
        $v = $e->getFrom();
        $this->assertCount(3, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);

        $this->assertSame($e, $e->addFrom('lucas@symfony.com', $caramel));
        $v = $e->getFrom();
        $this->assertCount(5, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);
        $this->assertEquals(new Address('lucas@symfony.com'), $v[3]);
        $this->assertSame($caramel, $v[4]);

        $e = new Email();
        $e->addFrom('lucas@symfony.com', $caramel);
        $this->assertCount(2, $e->getFrom());

        $e = new Email();
        $e->from('lucas@symfony.com');
        $e->from($caramel);
        $this->assertSame([$caramel], $e->getFrom());
    }

    public function testReplyTo()
    {
        $e = new Email();
        $helene = new Address('helene@symfony.com');
        $thomas = new Address('thomas@symfony.com', 'Thomas');
        $caramel = new Address('caramel@symfony.com');

        $this->assertSame($e, $e->replyTo('fabien@symfony.com', $helene, $thomas));
        $v = $e->getReplyTo();
        $this->assertCount(3, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);

        $this->assertSame($e, $e->addReplyTo('lucas@symfony.com', $caramel));
        $v = $e->getReplyTo();
        $this->assertCount(5, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);
        $this->assertEquals(new Address('lucas@symfony.com'), $v[3]);
        $this->assertSame($caramel, $v[4]);

        $e = new Email();
        $e->addReplyTo('lucas@symfony.com', $caramel);
        $this->assertCount(2, $e->getReplyTo());

        $e = new Email();
        $e->replyTo('lucas@symfony.com');
        $e->replyTo($caramel);
        $this->assertSame([$caramel], $e->getReplyTo());
    }

    public function testToWithAnEmptyGroup()
    {
        $e = (new Email())->from('fabien@symfony.com')->bcc('helene@symfony.com')->text('content');
        $e->getHeaders()->addMailboxListHeader('To', [$group = new Group('undisclosed-recipients')]);

        $this->assertSame([], $e->getTo());
        $this->assertSame([$group], $e->getHeaders()->get('To')->getAddressList());
        $this->assertSame('To: undisclosed-recipients:;', $e->getHeaders()->get('To')->toString());

        $e->ensureValidity();
    }

    public function testGetToFlattensTheGroups()
    {
        $e = (new Email())->from('fabien@symfony.com');
        $e->getHeaders()->addMailboxListHeader('To', [new Group('Board', [$chair = new Address('chair@symfony.com')]), $observer = new Address('observer@symfony.com')]);

        $this->assertSame([$chair, $observer], $e->getTo());
        $this->assertSame('To: Board: chair@symfony.com;, observer@symfony.com', $e->getHeaders()->get('To')->toString());
    }

    public function testTo()
    {
        $e = new Email();
        $helene = new Address('helene@symfony.com');
        $thomas = new Address('thomas@symfony.com', 'Thomas');
        $caramel = new Address('caramel@symfony.com');

        $this->assertSame($e, $e->to('fabien@symfony.com', $helene, $thomas));
        $v = $e->getTo();
        $this->assertCount(3, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);

        $this->assertSame($e, $e->addTo('lucas@symfony.com', $caramel));
        $v = $e->getTo();
        $this->assertCount(5, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);
        $this->assertEquals(new Address('lucas@symfony.com'), $v[3]);
        $this->assertSame($caramel, $v[4]);

        $e = new Email();
        $e->addTo('lucas@symfony.com', $caramel);
        $this->assertCount(2, $e->getTo());

        $e = new Email();
        $e->to('lucas@symfony.com');
        $e->to($caramel);
        $this->assertSame([$caramel], $e->getTo());
    }

    public function testCc()
    {
        $e = new Email();
        $helene = new Address('helene@symfony.com');
        $thomas = new Address('thomas@symfony.com', 'Thomas');
        $caramel = new Address('caramel@symfony.com');

        $this->assertSame($e, $e->cc('fabien@symfony.com', $helene, $thomas));
        $v = $e->getCc();
        $this->assertCount(3, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);

        $this->assertSame($e, $e->addCc('lucas@symfony.com', $caramel));
        $v = $e->getCc();
        $this->assertCount(5, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);
        $this->assertEquals(new Address('lucas@symfony.com'), $v[3]);
        $this->assertSame($caramel, $v[4]);

        $e = new Email();
        $e->addCc('lucas@symfony.com', $caramel);
        $this->assertCount(2, $e->getCc());

        $e = new Email();
        $e->cc('lucas@symfony.com');
        $e->cc($caramel);
        $this->assertSame([$caramel], $e->getCc());
    }

    public function testBcc()
    {
        $e = new Email();
        $helene = new Address('helene@symfony.com');
        $thomas = new Address('thomas@symfony.com', 'Thomas');
        $caramel = new Address('caramel@symfony.com');

        $this->assertSame($e, $e->bcc('fabien@symfony.com', $helene, $thomas));
        $v = $e->getBcc();
        $this->assertCount(3, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);

        $this->assertSame($e, $e->addBcc('lucas@symfony.com', $caramel));
        $v = $e->getBcc();
        $this->assertCount(5, $v);
        $this->assertEquals(new Address('fabien@symfony.com'), $v[0]);
        $this->assertSame($helene, $v[1]);
        $this->assertSame($thomas, $v[2]);
        $this->assertEquals(new Address('lucas@symfony.com'), $v[3]);
        $this->assertSame($caramel, $v[4]);

        $e = new Email();
        $e->addBcc('lucas@symfony.com', $caramel);
        $this->assertCount(2, $e->getBcc());

        $e = new Email();
        $e->bcc('lucas@symfony.com');
        $e->bcc($caramel);
        $this->assertSame([$caramel], $e->getBcc());
    }

    public function testPriority()
    {
        $e = new Email();
        $this->assertEquals(3, $e->getPriority());

        $e->priority(1);
        $this->assertEquals(1, $e->getPriority());
        $e->priority(10);
        $this->assertEquals(5, $e->getPriority());
        $e->priority(-10);
        $this->assertEquals(1, $e->getPriority());
    }

    public function testGenerateBodyThrowsWhenEmptyBody()
    {
        $this->expectException(\LogicException::class);
        (new Email())->getBody();
    }

    public function testGetBody()
    {
        $e = new Email();
        $e->setBody($text = new TextPart('text content'));
        $this->assertEquals($text, $e->getBody());
    }

    public function testGenerateBodyWithTextOnly()
    {
        $text = new TextPart('text content');
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->text('text content');
        $this->assertEquals($text, $e->getBody());
        $this->assertEquals('text content', $e->getTextBody());
    }

    public function testGenerateBodyWithHtmlOnly()
    {
        $html = new TextPart('html content', 'utf-8', 'html');
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content');
        $this->assertEquals($html, $e->getBody());
        $this->assertEquals('html content', $e->getHtmlBody());
    }

    public function testGenerateBodyWithTextAndHtml()
    {
        $text = new TextPart('text content');
        $html = new TextPart('html content', 'utf-8', 'html');
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content');
        $e->text('text content');
        $this->assertEquals(new AlternativePart($text, $html), $e->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlNotUtf8()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content', 'iso-8859-1');
        $e->text('text content', 'iso-8859-1');
        $this->assertEquals('iso-8859-1', $e->getTextCharset());
        $this->assertEquals('iso-8859-1', $e->getHtmlCharset());
        $this->assertEquals(new AlternativePart(new TextPart('text content', 'iso-8859-1'), new TextPart('html content', 'iso-8859-1', 'html')), $e->getBody());
    }

    public function testGenerateBodyWithTextContentAndAttachedFile()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart(new DataPart($file));
        $e->text('text content');
        $this->assertEquals(new MixedPart($text, $filePart), $e->getBody());
    }

    public function testGenerateBodyWithHtmlContentAndAttachedFile()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart(new DataPart($file));
        $e->html('html content');
        $this->assertEquals(new MixedPart($html, $filePart), $e->getBody());
    }

    public function testGenerateBodyWithHtmlContentAndInlineImageNotreferenced()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $imagePart = new DataPart($image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'));
        $imagePart->asInline();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart((new DataPart($image))->asInline());
        $e->html('html content');
        $this->assertEquals(new MixedPart($html, $imagePart), $e->getBody());
    }

    public function testGenerateBodyWithAttachedFileOnly()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart(new DataPart($file));
        $this->assertEquals(new MixedPart($filePart), $e->getBody());
    }

    public function testGenerateBodyWithInlineImageOnly()
    {
        $imagePart = new DataPart($image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'));
        $imagePart->asInline();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart((new DataPart($image))->asInline());
        $this->assertEquals(new MixedPart($imagePart), $e->getBody());
    }

    public function testGenerateBodyWithEmbeddedImageOnly()
    {
        $imagePart = new DataPart($image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'));
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->addPart((new DataPart($image))->asInline());
        $imagePart->asInline();
        $this->assertEquals(new MixedPart($imagePart), $e->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlContentAndAttachedFile()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $this->assertEquals(new MixedPart(new AlternativePart($text, $html), $filePart), $e->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlAndAttachedFileAndAttachedImageNotReferenced()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $e->addPart(new DataPart($image, 'test.gif'));
        $this->assertEquals(new MixedPart(new AlternativePart($text, $html), $filePart, $imagePart), $e->getBody());
    }

    public function testGenerateBodyWithTextAndAttachedFileAndAttachedImageNotReferenced()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $e->addPart(new DataPart($image, 'test.gif'));
        $this->assertEquals(new MixedPart($text, $filePart, $imagePart), $e->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlAndAttachedFileAndAttachedImageNotReferencedViaCid()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html($content = 'html content <img src="test.gif">');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $e->addPart(new DataPart($image, 'test.gif'));
        $fullhtml = new TextPart($content, 'utf-8', 'html');
        $this->assertEquals(new MixedPart(new AlternativePart($text, $fullhtml), $filePart, $imagePart), $e->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlAndAttachedFileAndAttachedImageReferencedViaCid()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html($content = 'html content <img src="cid:test.gif">');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $e->addPart(new DataPart($image, 'test.gif'));
        $body = $e->getBody();
        $this->assertInstanceOf(MixedPart::class, $body);
        $this->assertCount(2, $related = $body->getParts());
        $this->assertInstanceOf(RelatedPart::class, $related[0]);
        $this->assertEquals($filePart, $related[1]);
        $this->assertCount(2, $parts = $related[0]->getParts());
        $this->assertInstanceOf(AlternativePart::class, $parts[0]);
        $generatedHtml = $parts[0]->getParts()[1];
        $this->assertStringContainsString('cid:'.$parts[1]->getContentId(), $generatedHtml->getBody());
    }

    public function testGenerateBodyWithTextAndHtmlAndAttachedFileAndAttachedImageReferencedViaCidAndContentId()
    {
        [$text, $html, $filePart, $file, $imagePart, $image] = $this->generateSomeParts();
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->text('text content');
        $e->addPart(new DataPart($file));
        $img = new DataPart($image, 'test.gif');
        $e->addPart($img);
        $e->html($content = 'html content <img src="cid:'.$img->getContentId().'">');
        $body = $e->getBody();
        $this->assertInstanceOf(MixedPart::class, $body);
        $this->assertCount(2, $related = $body->getParts());
        $this->assertInstanceOf(RelatedPart::class, $related[0]);
        $this->assertEquals($filePart, $related[1]);
        $this->assertCount(2, $parts = $related[0]->getParts());
        $this->assertInstanceOf(AlternativePart::class, $parts[0]);
    }

    public function testGenerateBodyWithHtmlAndInlinedImageTwiceReferencedViaCid()
    {
        // inline image (twice) referenced in the HTML content
        $content = 'html content <img src="cid:test.gif">';
        $r = fopen('php://memory', 'r+', false);
        fwrite($r, $content);
        rewind($r);

        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html($r);
        // embedding the same image twice results in one image only in the email
        $image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r');
        $e->addPart((new DataPart($image, 'test.gif'))->asInline());
        $e->addPart((new DataPart($image, 'test.gif'))->asInline());
        $body = $e->getBody();
        $this->assertInstanceOf(RelatedPart::class, $body);
        // 2 parts only, not 3 (text + embedded image once)
        $this->assertCount(2, $parts = $body->getParts());
        $this->assertStringMatchesFormat('html content <img src=3D"cid:%s@symfony">', $parts[0]->bodyToString());

        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('<div background="cid:test.gif"></div>');
        $e->addPart((new DataPart($image, 'test.gif'))->asInline());
        $body = $e->getBody();
        $this->assertInstanceOf(RelatedPart::class, $body);
        $this->assertCount(2, $parts = $body->getParts());
        $this->assertStringMatchesFormat('<div background=3D"cid:%s@symfony"></div>', $parts[0]->bodyToString());
    }

    public function testInlinedPartReferencedViaCidPreservesFilename()
    {
        $image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r');
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:logo-image.gif">');
        $e->addPart((new DataPart($image, 'logo-image.gif'))->asInline());

        $body = $e->getBody();
        $this->assertInstanceOf(RelatedPart::class, $body);
        $parts = $body->getParts();
        $inlinePart = $parts[1];

        $this->assertSame('logo-image.gif', $inlinePart->getName());
        $headers = $inlinePart->getPreparedHeaders()->toString();
        $this->assertStringContainsString('name=logo-image.gif', $headers);
        $this->assertStringNotContainsString('name='.$inlinePart->getContentId(), $headers);
    }

    public function testInlinedPartWithZeroName()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('<img src="cid:0">');
        $part = new DataPart('content', '0', 'image/gif');
        $e->addPart($part->asInline());

        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 1);
        $this->assertSame('0', $part->getName());
    }

    public function testGenerateBodyWithInlinedImagesWhoseCidNamesArePrefixesOfEachOther()
    {
        // "logo" is a strict prefix of "logo_2", the shorter one is added first
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:logo"> <img src="cid:logo_2">');
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo_2'))->asInline());
        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 2);

        // same pair, the longer one is added first
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:logo"> <img src="cid:logo_2">');
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo_2'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo'))->asInline());
        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 2);
    }

    public function testGenerateBodyWithInlinedImagesWhoseCidNamesAreNested()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:logo"> <img src="cid:logo_2"> <img src="cid:logo_2_3">');
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo_2'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo_2_3'))->asInline());
        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 3);
    }

    public function testGenerateBodyWithInlinedImagesWhoseCidNamesDoNotCollide()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:one.gif"> <img src="cid:two.gif">');
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'one.gif'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'two.gif'))->asInline());
        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 2);
    }

    public function testGenerateBodyWithInlinedImageReferencedByAContentIdPrefixedByAnotherName()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('html content <img src="cid:logo"> <img src="cid:logo@example.com">');
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'logo'))->asInline());
        $e->addPart((new DataPart(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r')))->setContentId('logo@example.com')->asInline());
        $this->assertInlinedImagesAreReferencedViaTheirContentId($e, 2);
    }

    private function assertInlinedImagesAreReferencedViaTheirContentId(Email $e, int $expectedImages): void
    {
        $body = $e->getBody();
        $this->assertInstanceOf(RelatedPart::class, $body);
        $parts = $body->getParts();
        $htmlPart = array_shift($parts);
        $this->assertCount($expectedImages, $parts);

        $contentIds = \array_map(static fn (DataPart $part) => $part->getContentId(), $parts);
        $this->assertSame($expectedImages, preg_match_all('/cid:([^"\s>]++)/', $htmlPart->getBody(), $matches));
        foreach ($matches[1] as $contentId) {
            $this->assertContains($contentId, $contentIds, \sprintf('"cid:%s" does not reference any related part.', $contentId));
        }
        $this->assertCount($expectedImages, array_unique($matches[1]), 'Several references point to the same related part.');
    }

    public function testGenerateBodyWithLongWhiteSpaceAfterATagName()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html('<img'.str_repeat("\n", 100000).'alt="logo: ours"><img src="cid:test.gif"><div background="cid:background.gif"></div>');
        $e->embed(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'test.gif');
        $e->embed(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'background.gif');

        // a low backtrack limit makes this test fail fast if looking for references backtracks over the white space
        $backtrackLimit = ini_set('pcre.backtrack_limit', '10000');
        try {
            $body = $e->getBody();
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }

        $this->assertInstanceOf(RelatedPart::class, $body);
        $this->assertCount(3, $parts = $body->getParts());
        $this->assertStringContainsString('<img src="cid:'.$parts[1]->getContentId().'">', $parts[0]->getBody());
        $this->assertStringContainsString('<div background="cid:'.$parts[2]->getContentId().'">', $parts[0]->getBody());
    }

    #[RunInSeparateProcess]
    public function testGenerateBodyWithManyUnclosedTags()
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html(str_repeat('<img ', 20000).'><img src="cid:test.gif">');
        $e->embed(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'test.gif');

        // regexes compiled before this line keep using the JIT, hence the separate process
        $jit = ini_set('pcre.jit', '0');
        try {
            $time = microtime(true);
            $body = $e->getBody();
            $time = microtime(true) - $time;
        } finally {
            ini_set('pcre.jit', $jit);
        }

        $this->assertLessThan(1, $time);
        $this->assertInstanceOf(RelatedPart::class, $body);
        $this->assertCount(2, $parts = $body->getParts());
        $this->assertStringEndsWith('><img src="cid:'.$parts[1]->getContentId().'">', $parts[0]->getBody());
    }

    public function testInlinedImageWithMixedCaseCidSchemes()
    {
        $email = (new Email())->html('<img src="CID:logo"><div background=Cid:logo></div>');
        $email->embed('image', 'logo', 'image/png');

        $parts = $email->getBody()->getParts();
        $cid = 'cid:'.$parts[1]->getContentId();

        $this->assertSame('<img src="'.$cid.'"><div background='.$cid.'></div>', $parts[0]->getBody());
    }

    #[DataProvider('provideHtmlReferencingAnEmbeddedImage')]
    public function testGenerateBodyWithHtmlReferencingAnEmbeddedImage(string $html)
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html($html);
        $e->embed(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'test.gif');

        $body = $e->getBody();

        $this->assertInstanceOf(RelatedPart::class, $body);
        $this->assertCount(2, $parts = $body->getParts());
        $this->assertSame(str_ireplace('cid:test.gif', 'cid:'.$parts[1]->getContentId(), $html), $parts[0]->getBody());
    }

    public static function provideHtmlReferencingAnEmbeddedImage(): iterable
    {
        yield 'double quotes' => ['<img src="cid:test.gif">'];
        yield 'single quotes' => ["<img src='cid:test.gif'>"];
        yield 'no quotes' => ['<img src=cid:test.gif>'];
        yield 'no quotes before a slash' => ['<img src=cid:test.gif />'];
        yield 'mixed case scheme' => ['<img src="CiD:test.gif">'];
        yield 'upper case' => ['<IMG SRC="cid:test.gif">'];
        yield 'other attributes' => ['<img alt="logo" src="cid:test.gif" width="10">'];
        yield 'white space' => ["<img\n  alt=\"logo\"\n  src = \"cid:test.gif\"\n>"];
        yield 'surrounding tags' => ['<p>Hello</p><img src="cid:test.gif"><p>Bye</p>'];
        yield 'several references' => ['<img src="cid:test.gif"><br><img src="cid:test.gif">'];
        yield 'angle bracket after the reference' => ['<img src="cid:test.gif" alt="a > b">'];
        yield 'angle bracket before the reference' => ['<img alt="a < b" src="cid:test.gif">'];
    }

    #[DataProvider('provideHtmlNotReferencingAnEmbeddedImage')]
    public function testGenerateBodyWithHtmlNotReferencingAnEmbeddedImage(string $html)
    {
        $e = (new Email())->from('me@example.com')->to('you@example.com');
        $e->html($html);
        $e->embed(fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'test.gif');

        $body = $e->getBody();

        $this->assertInstanceOf(MixedPart::class, $body);
        $this->assertCount(2, $parts = $body->getParts());
        $this->assertSame($html, $parts[0]->getBody());
    }

    public static function provideHtmlNotReferencingAnEmbeddedImage(): iterable
    {
        yield 'no cid' => ['<img src="test.gif">'];
        yield 'other attribute' => ['<img alt="cid:test.gif" src="logo.gif">'];
        yield 'other tag' => ['<a href="cid:test.gif">logo</a>'];
        yield 'text' => ['<p>cid:test.gif</p>'];
    }

    private function generateSomeParts(): array
    {
        $text = new TextPart('text content');
        $html = new TextPart('html content', 'utf-8', 'html');
        $filePart = new DataPart($file = fopen(__DIR__.'/Fixtures/mimetypes/test', 'r'));
        $imagePart = new DataPart($image = fopen(__DIR__.'/Fixtures/mimetypes/test.gif', 'r'), 'test.gif');

        return [$text, $html, $filePart, $file, $imagePart, $image];
    }

    public function testAttachments()
    {
        // inline part
        $contents = file_get_contents($name = __DIR__.'/Fixtures/mimetypes/test');
        $att = new DataPart($file = fopen($name, 'r'), 'test');
        $inline = (new DataPart($contents, 'test'))->asInline();
        $e = new Email();
        $e->addPart(new DataPart($file, 'test'));
        $e->addPart((new DataPart($contents, 'test'))->asInline());
        $this->assertEquals([$att, $inline], $e->getAttachments());

        // inline part from path
        $att = DataPart::fromPath($name, 'test');
        $inline = DataPart::fromPath($name, 'test')->asInline();
        $e = new Email();
        $e->addPart(new DataPart(new File($name)));
        $e->addPart((new DataPart(new File($name)))->asInline());
        $this->assertEquals([$att->bodyToString(), $inline->bodyToString()], \array_map(static fn (DataPart $a) => $a->bodyToString(), $e->getAttachments()));
        $this->assertEquals([$att->getPreparedHeaders(), $inline->getPreparedHeaders()], \array_map(static fn (DataPart $a) => $a->getPreparedHeaders(), $e->getAttachments()));
    }

    public function testSerializationPreservesRenderedBodiesFromPipes()
    {
        if (!\function_exists('popen')) {
            $this->markTestSkipped('popen is required.');
        }

        $email = (new Email())
            ->from('sender@example.org')
            ->to('receiver@example.org')
            ->text(popen('echo plain', 'r'))
            ->html(popen('echo html', 'r'));

        $email->toString();
        $queued = unserialize(serialize($email));

        $this->assertSame('plain', trim($queued->getTextBody()));
        $this->assertSame('html', trim($queued->getHtmlBody()));
    }

    public function testSerialize()
    {
        $r = fopen('php://memory', 'r+', false);
        fwrite($r, 'Text content');
        rewind($r);

        $e = new Email();
        $e->from('fabien@symfony.com');
        $e->to('you@example.com');
        $e->text($r);
        $e->html($r);
        $name = __DIR__.'/Fixtures/mimetypes/test';
        $file = fopen($name, 'r');
        $e->addPart(new DataPart($file, 'test'));
        $e->attachFromPath($name, 'same_test');
        $expected = clone $e;
        $n = unserialize(serialize($e));
        $this->assertEquals($expected->getHeaders(), $n->getHeaders());
        $a = preg_replace(["{boundary=.+\r\n}", "{^\-\-.+\r\n}m"], ['boundary=x', '--x'], $e->getBody()->toString());
        $b = preg_replace(["{boundary=.+\r\n}", "{^\-\-.+\r\n}m"], ['boundary=x', '--x'], $n->getBody()->toString());
        $this->assertSame($a, $b);
    }

    public function testSymfonySerialize()
    {
        // we don't add from/sender to check that validation is not triggered to serialize an email
        $e = new Email();
        $e->to('you@example.com');
        $e->text('Text content');
        $e->html('HTML <b>content</b>');
        $e->addPart(new DataPart('Some Text file', 'test.txt'));
        $expected = clone $e;

        $expectedJson = <<<EOF
            {
                "text": "Text content",
                "textCharset": "utf-8",
                "html": "HTML <b>content</b>",
                "htmlCharset": "utf-8",
                "attachments": [
                    {
                        "filename": "test.txt",
                        "mediaType": "application",
                        "body": "Some Text file",
                        "charset": null,
                        "subtype": "octet-stream",
                        "disposition": "attachment",
                        "name": "test.txt",
                        "encoding": null,
                        "headers": [],
                        "class": "Symfony\\\Component\\\Mime\\\Part\\\DataPart"
                    }
                ],
                "headers": {
                    "to": [
                        {
                            "addresses": [
                                {
                                    "address": "you@example.com",
                                    "name": ""
                                }
                            ],
                            "name": "To",
                            "lineLength": 76,
                            "lang": null,
                            "charset": "utf-8"
                        }
                    ]
                },
                "body": null,
                "class": "Symfony\\\Component\\\Mime\\\Email"
            }
            EOF;

        $extractor = new PhpDocExtractor();
        $propertyNormalizer = new PropertyNormalizer(null, null, $extractor);
        $serializer = new Serializer([
            new ArrayDenormalizer(),
            new MimeMessageNormalizer($propertyNormalizer),
            new ObjectNormalizer(null, null, null, $extractor),
            $propertyNormalizer,
        ], [new JsonEncoder()]);

        $serialized = $serializer->serialize($e, 'json', [ObjectNormalizer::IGNORED_ATTRIBUTES => ['cachedBody']]);
        $this->assertSame($expectedJson, json_encode(json_decode($serialized), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        $n = $serializer->deserialize($serialized, Email::class, 'json');
        $serialized = $serializer->serialize($e, 'json', [ObjectNormalizer::IGNORED_ATTRIBUTES => ['cachedBody']]);
        $this->assertSame($expectedJson, json_encode(json_decode($serialized), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        $n->from('fabien@symfony.com');
        $expected->from('fabien@symfony.com');
        $this->assertEquals($expected->getHeaders(), $n->getHeaders());
        $this->assertEquals($expected->getBody(), $n->getBody());
    }

    public function testSymfonySerializeKeepsDefaultEncodingInForms()
    {
        $e = new Email();
        $e->to('you@example.com');
        $e->text('Text content');
        $e->addPart(new DataPart('Some Text file', 'default.txt'));
        $e->addPart(new DataPart('Some Text file', 'explicit.txt', null, 'base64'));

        $serializer = self::createMimeSerializer();
        $n = $serializer->deserialize($serializer->serialize($e, 'json'), Email::class, 'json');
        [$default, $explicit] = (new FormDataPart($n->getAttachments()))->getParts();

        $this->assertSame('8bit', $default->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
        $this->assertSame('base64', $explicit->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
    }

    public function testSymfonyDeserializeKeepsEncodingOfPayloadNormalizedBeforeSymfony82()
    {
        $e = new Email();
        $e->to('you@example.com');
        $e->text('Text content');
        $e->addPart(new DataPart('Some Text file', 'default.txt'));

        $serializer = self::createMimeSerializer();
        // payloads normalized before Symfony 8.2 contain the resolved encoding, which cannot be told apart from an explicit one
        $json = str_replace('"encoding":null', '"encoding":"base64"', $serializer->serialize($e, 'json'), $count);
        $this->assertSame(1, $count);

        $n = $serializer->deserialize($json, Email::class, 'json');
        [$part] = (new FormDataPart($n->getAttachments()))->getParts();

        $this->assertSame('base64', $part->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
    }

    private static function createMimeSerializer(): Serializer
    {
        $extractor = new PhpDocExtractor();
        $propertyNormalizer = new PropertyNormalizer(null, null, $extractor);

        return new Serializer([
            new ArrayDenormalizer(),
            new MimeMessageNormalizer($propertyNormalizer),
            new ObjectNormalizer(null, null, null, $extractor),
            $propertyNormalizer,
        ], [new JsonEncoder()]);
    }

    public function testMissingHeaderDoesNotThrowError()
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Failed asserting that the Email has header "foo" with value "bar" (value is null).');

        $e = new Email();
        $emailHeaderSame = new EmailHeaderSame('foo', 'bar');
        $emailHeaderSame->evaluate($e);
    }

    public function testHtmlBodyExpectStringOrResourceOrNull()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The body must be a string, a resource or null (got "bool").');

        (new Email())->html(false);
    }

    public function testHtmlBodyAcceptedTypes()
    {
        $email = new Email();

        $email->html('foo');
        $this->assertSame('foo', $email->getHtmlBody());

        $email->html(null);
        $this->assertNull($email->getHtmlBody());

        $contents = file_get_contents(__DIR__.'/Fixtures/mimetypes/test');
        $email->html($contents);
        $this->assertSame($contents, $email->getHtmlBody());
    }

    public function testTextBodyExpectStringOrResourceOrNull()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The body must be a string, a resource or null (got "bool").');

        (new Email())->text(false);
    }

    public function testTextBodyAcceptedTypes()
    {
        $email = new Email();

        $email->text('foo');
        $this->assertSame('foo', $email->getTextBody());

        $email->text(null);
        $this->assertNull($email->getTextBody());

        $contents = file_get_contents(__DIR__.'/Fixtures/mimetypes/test');
        $email->text($contents);
        $this->assertSame($contents, $email->getTextBody());
    }

    public function testBodyCache()
    {
        $email = new Email();
        $email->from('fabien@symfony.com');
        $email->to('fabien@symfony.com');
        $email->text('foo');
        $body1 = $email->getBody();
        $body2 = $email->getBody();
        $this->assertSame($body1, $body2, 'The two bodies must reference the same object, so the body cache ensures that the hash for the DKIM signature is unique.');

        $email = new Email();
        $email->from('fabien@symfony.com');
        $email->to('fabien@symfony.com');
        $email->text('foo');
        $body1 = $email->getBody();
        $email->html('<b>bar</b>'); // We change a part to reset the body cache.
        $body2 = $email->getBody();
        $this->assertNotSame($body1, $body2, 'The two bodies must not reference the same object, so the body cache does not ensure that the hash for the DKIM signature is unique.');
    }

    public function testAttachmentBodyIsPartOfTheSerializationEmailPayloadWhenUsingAttachMethod()
    {
        $email = new Email();
        $email->attach(file_get_contents(__DIR__.\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR.'foo_attachment.txt') ?: '');

        $this->assertStringContainsString('foo_bar_xyz_123', serialize($email));
    }

    public function testAttachmentBodyIsNotPartOfTheSerializationEmailPayloadWhenUsingAttachFromPathMethod()
    {
        $email = new Email();
        $email->attachFromPath(__DIR__.\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR.'foo_attachment.txt');

        $this->assertStringNotContainsString('foo_bar_xyz_123', serialize($email));
    }

    public function testEmailsWithAttachmentsWhichAreAFileInstanceCanBeUnserialized()
    {
        $email = new Email();
        $email->attachFromPath(__DIR__.\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR.'foo_attachment.txt');

        $email = unserialize(serialize($email));
        $this->assertInstanceOf(Email::class, $email);

        $attachments = $email->getAttachments();

        $this->assertCount(1, $attachments);
        $this->assertStringContainsString('foo_bar_xyz_123', $attachments[0]->getBody());
    }

    public function testInvalidBodyWithEmptyEmail()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A message must have a text or an HTML part or attachments.');

        (new Email())->ensureValidity();
    }

    public function testBodyWithTextIsValid()
    {
        $email = new Email();
        $email->to('test@example.com')
            ->from('test@example.com')
            ->text('foo');

        $email->ensureValidity();

        $this->expectNotToPerformAssertions();
    }

    public function testBodyWithHtmlIsValid()
    {
        $email = new Email();
        $email->to('test@example.com')
            ->from('test@example.com')
            ->html('foo');

        $email->ensureValidity();

        $this->expectNotToPerformAssertions();
    }

    public function testEmptyBodyWithAttachmentsIsValid()
    {
        $email = new Email();
        $email->to('test@example.com')
            ->from('test@example.com')
            ->addPart(new DataPart('foo'));

        $email->ensureValidity();

        $this->expectNotToPerformAssertions();
    }

    public function testSetBodyIsValid()
    {
        $email = new Email();
        $email->to('test@example.com')
            ->from('test@example.com')
            ->setBody(new TextPart('foo'));

        $email->ensureValidity();

        $this->expectNotToPerformAssertions();
    }
}
