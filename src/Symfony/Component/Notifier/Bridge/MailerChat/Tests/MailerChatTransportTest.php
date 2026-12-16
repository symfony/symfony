<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\MailerChat\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Bridge\MailerChat\MailerChatTransportFactory;
use Symfony\Component\Notifier\Exception\MissingRequiredOptionException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport;
use Symfony\Component\Notifier\Transport\Dsn;

final class MailerChatTransportTest extends TestCase
{
    #[TestWith(['default', null])]
    #[TestWith(['mailchimp', 'mailchimp'])]
    public function testSendsEmail(string $host, ?string $expectedHeader)
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send')->with($this->callback(function (Email $email) use ($expectedHeader): bool {
            $this->assertSame('recipient@example.com', $email->getTo()[0]->getAddress());
            $this->assertSame('sender@example.com', $email->getFrom()[0]->getAddress());
            $this->assertSame('New Chat message without specified recipient!', $email->getSubject());
            $this->assertSame('Hello!', $email->getTextBody());
            $this->assertSame($expectedHeader, $email->getHeaders()->get('X-Transport')?->getBodyAsString());

            return true;
        }));

        $dsn = 'mailer://'.$host.'?to=recipient@example.com&from=sender@example.com';
        $factory = new MailerChatTransportFactory($mailer);
        $transport = (new Transport([$factory]))->fromString($dsn);

        $this->assertSame($dsn, (string) $transport);
        $this->assertFalse($factory->supports(new Dsn('logger://default')));
        $this->assertFalse($transport->supports(new SmsMessage('0611223344', 'Hello!')));

        $transport->send(new ChatMessage('Hello!'));
    }

    #[TestWith(['to=recipient@example.com', 'from'])]
    #[TestWith(['from=sender@example.com', 'to'])]
    public function testRequiresBothEmailAddresses(string $query, string $missingOption)
    {
        $factory = new MailerChatTransportFactory($this->createStub(MailerInterface::class));

        $this->expectException(MissingRequiredOptionException::class);
        $this->expectExceptionMessage(\sprintf('"%s"', $missingOption));

        $factory->create(new Dsn('mailer://default?'.$query));
    }
}
