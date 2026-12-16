<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Mailer\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Bridge\Mailer\MailerTransport;
use Symfony\Component\Notifier\Bridge\Mailer\MailerTransportFactory;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Transport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MailerTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $transportName = null): MailerTransport
    {
        return (new MailerTransport(new Mailer(new NullTransport()), 'recipient@example.com', 'sender@example.com'))->setHost($transportName);
    }

    public static function toStringProvider(): iterable
    {
        yield ['mailer://default?to=recipient@example.com&from=sender@example.com', self::createTransport()];
        yield ['mailer://mailchimp?to=recipient@example.com&from=sender@example.com', self::createTransport(null, 'mailchimp')];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new SmsMessage('0611223344', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello!', 'World')];
    }

    #[TestWith(['default', null, new ChatMessage('Hello!'), 'New Chat message without specified recipient!'])]
    #[TestWith(['mailchimp', 'mailchimp', new ChatMessage('Hello!'), 'New Chat message without specified recipient!'])]
    #[TestWith(['default', null, new SmsMessage('0611223344', 'Hello!'), 'New SMS on phone number: 0611223344'])]
    public function testSendsEmail(string $host, ?string $expectedHeader, MessageInterface $message, string $expectedSubject)
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send')->with($this->callback(function (Email $email) use ($expectedHeader, $expectedSubject): bool {
            $this->assertSame('recipient@example.com', $email->getTo()[0]->getAddress());
            $this->assertSame('sender@example.com', $email->getFrom()[0]->getAddress());
            $this->assertSame($expectedSubject, $email->getSubject());
            $this->assertSame('Hello!', $email->getTextBody());
            $this->assertSame($expectedHeader, $email->getHeaders()->get('X-Transport')?->getBodyAsString());

            return true;
        }));

        $transport = (new Transport([new MailerTransportFactory($mailer)]))->fromString('mailer://'.$host.'?to=recipient@example.com&from=sender@example.com');

        $transport->send($message);
    }

    public function testSendsEmailWithTheRecipientInTheSubject()
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send')->with($this->callback(static fn (Email $email): bool => 'New Chat message for recipient: Oskar' === $email->getSubject()));

        $options = $this->createStub(MessageOptionsInterface::class);
        $options->method('getRecipientId')->willReturn('Oskar');

        (new MailerTransport($mailer, 'recipient@example.com', 'sender@example.com'))->send(new ChatMessage('Hello!', $options));
    }
}
