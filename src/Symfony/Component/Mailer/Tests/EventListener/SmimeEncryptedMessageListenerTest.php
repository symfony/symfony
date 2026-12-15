<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\EventListener\SmimeCertificateRepositoryInterface;
use Symfony\Component\Mailer\EventListener\SmimeEncryptedMessageListener;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\SMimePart;
use Symfony\Component\Mime\Part\TextPart;

class SmimeEncryptedMessageListenerTest extends TestCase
{
    #[RequiresPhpExtension('openssl')]
    public function testSmimeMessageEncryptionProcess()
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = new Message(
            new Headers(
                new MailboxListHeader('From', [new Address('sender@example.com')]),
                new UnstructuredHeader('X-SMime-Encrypt', 'true'),
            ),
            new TextPart('hello')
        );
        $envelope = new Envelope(new Address('sender@example.com'), [new Address('r1@example.com')]);
        $event = new MessageEvent($message, $envelope, 'default');

        $listener->onMessage($event);
        $this->assertNotSame($message, $event->getMessage());
        $this->assertInstanceOf(TextPart::class, $message->getBody());
        $this->assertInstanceOf(SMimePart::class, $event->getMessage()->getBody());
        $this->assertFalse($event->getMessage()->getHeaders()->has('X-SMime-Encrypt'));
    }

    #[RequiresPhpExtension('openssl')]
    public function testMessageNotEncryptedWhenOneRecipientCertificateIsMissing()
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturnOnConsecutiveCalls(\dirname(__DIR__).'/Fixtures/sign.crt', null);
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = new Message(
            new Headers(
                new MailboxListHeader('From', [new Address('sender@example.com')]),
                new UnstructuredHeader('X-SMime-Encrypt', 'true'),
            ),
            new TextPart('hello')
        );
        $envelope = new Envelope(new Address('sender@example.com'), [
            new Address('r1@example.com'),
            new Address('r2@example.com'),
        ]);
        $event = new MessageEvent($message, $envelope, 'default');

        $listener->onMessage($event);
        $this->assertSame($message, $event->getMessage());
        $this->assertInstanceOf(TextPart::class, $message->getBody());
        $this->assertInstanceOf(TextPart::class, $event->getMessage()->getBody());
    }

    #[RequiresPhpExtension('openssl')]
    public function testMessageNotExplicitlyAskedForNonEncryption()
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = new Message(
            new Headers(
                new MailboxListHeader('From', [new Address('sender@example.com')]),
            ),
            new TextPart('hello')
        );
        $envelope = new Envelope(new Address('sender@example.com'), [
            new Address('r1@example.com'),
            new Address('r2@example.com'),
        ]);
        $event = new MessageEvent($message, $envelope, 'default');

        $listener->onMessage($event);
        $this->assertSame($message, $event->getMessage());
        $this->assertInstanceOf(TextPart::class, $message->getBody());
        $this->assertInstanceOf(TextPart::class, $event->getMessage()->getBody());
    }

    #[DataProvider('provideBlindCopiesSharedWithOtherRecipients')]
    #[RequiresPhpExtension('openssl')]
    public function testMessageWithABlindCopyAndOtherRecipientsIsRejected(array $to, array $bcc)
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = (new Email())->from('sender@example.com')->to(...$to)->bcc(...$bcc)->text('hello');
        $message->getHeaders()->addTextHeader('X-SMime-Encrypt', 'true');
        $event = new MessageEvent($message, Envelope::create($message), 'default');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to encrypt the message for the Bcc recipient(s) "hidden@example.com"');

        $listener->onMessage($event);
    }

    public static function provideBlindCopiesSharedWithOtherRecipients(): iterable
    {
        yield 'with a To recipient' => [['r1@example.com'], ['hidden@example.com']];
        yield 'with another blind copy' => [[], ['hidden@example.com', 'r1@example.com']];
        yield 'with a blind copy to the sender' => [['r1@example.com'], ['sender@example.com', 'hidden@example.com']];
    }

    #[RequiresPhpExtension('openssl')]
    public function testMessageWithABlindCopyIsRejectedAfterItsBccHeaderWasRemoved()
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = (new Email())->from('sender@example.com')->to('r1@example.com')->bcc('hidden@example.com')->text('hello');
        $message->getHeaders()->addTextHeader('X-SMime-Encrypt', 'true');
        $envelope = Envelope::create($message);
        // DKIM signing prepares the headers and removes Bcc.
        $event = new MessageEvent(new Message($message->getPreparedHeaders(), $message->getBody()), $envelope, 'default');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"hidden@example.com"');

        $listener->onMessage($event);
    }

    #[RequiresPhpExtension('openssl')]
    public function testMessageWithARecipientOfTheEnvelopeOnlyIsRejected()
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = (new Email())->from('sender@example.com')->to('r1@example.com')->text('hello');
        $message->getHeaders()->addTextHeader('X-SMime-Encrypt', 'true');
        $envelope = new Envelope(new Address('sender@example.com'), [new Address('r1@example.com'), new Address('hidden@example.com')]);
        $event = new MessageEvent($message, $envelope, 'default');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"hidden@example.com"');

        $listener->onMessage($event);
    }

    #[DataProvider('provideBlindCopiesThatAreNotDisclosed')]
    #[RequiresPhpExtension('openssl')]
    public function testMessageWithABlindCopyThatIsNotDisclosedIsEncrypted(array $to, array $bcc)
    {
        $repository = $this->createStub(SmimeCertificateRepositoryInterface::class);
        $repository->method('findCertificatePathFor')->willReturn(\dirname(__DIR__).'/Fixtures/sign.crt');
        $listener = new SmimeEncryptedMessageListener($repository);
        $message = (new Email())->from('sender@example.com')->to(...$to)->bcc(...$bcc)->text('hello');
        $message->getHeaders()->addTextHeader('X-SMime-Encrypt', 'true');
        $event = new MessageEvent($message, Envelope::create($message), 'default');

        $listener->onMessage($event);

        $this->assertInstanceOf(SMimePart::class, $event->getMessage()->getBody());
    }

    public static function provideBlindCopiesThatAreNotDisclosed(): iterable
    {
        yield 'a single recipient' => [[], ['hidden@example.com']];
        yield 'a recipient that is also in To' => [['r1@example.com', 'r2@example.com'], ['R2@example.com']];
        yield 'the sender' => [['r1@example.com'], ['sender@example.com']];
    }
}
