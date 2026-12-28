<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwaySmtpTransport;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;

class MailwaySmtpTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(MailwaySmtpTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
        $this->assertTrue($transport->isTlsRequired());
    }

    public static function getTransportData(): iterable
    {
        yield 'TLS from the start' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD'), 'smtps://smtp.mailway.net'];
        yield 'TLS from the start on the alternative port' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD', null, 2465), 'smtps://smtp.mailway.net:2465'];
        yield 'STARTTLS' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD', null, 587), 'smtp://smtp.mailway.net:587'];
        yield 'another host' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD', 'smtp.example.com'), 'smtps://smtp.example.com'];
        yield 'sandbox' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD', null, null, null, null, null, true), 'smtps://smtp.mailway.dev'];
        yield 'EU' => [new MailwaySmtpTransport('USERNAME', 'PASSWORD', null, null, null, null, 'eu'), 'smtps://smtp.eu.mailway.net'];
    }

    public function testCredentials()
    {
        $transport = new MailwaySmtpTransport('USERNAME', 'PASSWORD');

        $this->assertSame('USERNAME', $transport->getUsername());
        $this->assertSame('PASSWORD', $transport->getPassword());
    }

    public function testOptionsThatTheRelayIgnoresAreRefused()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Mailway-Paused', 'true');

        $transport = $this->createTransport();

        try {
            $transport->send($email);
            $this->fail('The email must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The SMTP relay of Mailway does not support the "X-Mailway-Paused" header, use the "mailway+https" scheme instead.', $e->getMessage());
        }

        $this->assertStringNotContainsString('DATA', $transport->getStream()->written);
    }

    public function testAScheduleStaysInTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Mailway-Scheduled-At', '2027-01-04T09:00:00+01:00');

        $this->assertStringContainsString("X-Mailway-Scheduled-At: 2027-01-04T09:00:00+01:00\r\n", $this->createTransport()->send($email)->toString());
    }

    public function testTagsMetadataAndCategory()
    {
        $email = $this->createEmail();
        $email->getHeaders()
            ->add(new TagHeader('invoice'))
            ->add(new TagHeader('paid'))
            ->add(new MetadataHeader('user_id', '42'))
            ->add(new MetadataHeader('name', 'Árpád'))
            ->addTextHeader('X-Mailway-Category', 'Invoices');

        $sent = $this->createTransport()->send($email)->toString();

        $this->assertStringContainsString("X-Mailway-Tag: invoice\r\n", $sent);
        $this->assertStringContainsString("X-Mailway-Tag: paid\r\n", $sent);
        $this->assertStringContainsString("X-Mailway-Metadata-user_id: 42\r\n", $sent);
        $this->assertStringContainsString("X-Mailway-Metadata-name: =?utf-8?Q?=C3=81rp=C3=A1d?=\r\n", $sent);
        $this->assertStringContainsString("X-Mailway-Category: Invoices\r\n", $sent);
        $this->assertStringNotContainsString("\r\nX-Tag:", $sent);
        $this->assertStringNotContainsString("\r\nX-Metadata-", $sent);
        $this->assertTrue($email->getHeaders()->has('X-Tag'), 'The email of the application must not change.');
    }

    public function testTagsOfASignedEmailStayInTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()
            ->addTextHeader('DKIM-Signature', 'v=1; a=rsa-sha256; h=from:x-tag; b=x')
            ->add(new TagHeader('invoice'));

        $sent = $this->createTransport()->send($email)->toString();

        $this->assertStringContainsString("\r\nX-Tag: invoice\r\n", $sent);
        $this->assertStringContainsString("\r\nX-Mailway-Tag: invoice\r\n", $sent);
    }

    public function testTheTrackingHeaderStaysInTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TrackingHeader(false, false));

        $this->assertStringContainsString("\r\nX-Track: opens=false; clicks=false\r\n", $this->createTransport()->send($email)->toString());
    }

    public function testTheMessageIdIsTheMailIdOfMailway()
    {
        $sentMessage = $this->createTransport('250 2.0.0 Received as m.01kx0q6v8b5q2c7m3n4p5r6s7t, safe with Mailway')->send($this->createEmail());

        $this->assertSame('m.01kx0q6v8b5q2c7m3n4p5r6s7t', $sentMessage->getMessageId());
    }

    public function testAReplyWithoutAMailIdKeepsTheMessageId()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addIdHeader('Message-ID', 'invoice-2041@example.com');

        $this->assertSame('invoice-2041@example.com', $this->createTransport('250 2.0.0 OK')->send($email)->getMessageId());
    }

    private function createEmail(): Email
    {
        return (new Email())->from('billing@example.com')->to('jane@example.com')->subject('Hello')->text('Hi.');
    }

    private function createTransport(string $dataReply = '250 2.0.0 OK'): MailwaySmtpTransport
    {
        $stream = new class($dataReply) extends AbstractStream {
            public string $written = '';
            private string $reply;

            public function __construct(private readonly string $dataReply)
            {
            }

            public function initialize(): void
            {
                $this->reply = '220 smtp.mailway.net ESMTP';
            }

            public function write(string $bytes, bool $debug = true): void
            {
                $this->written .= $bytes;
                $this->reply = match (true) {
                    str_starts_with($bytes, 'DATA') => '354 Go ahead',
                    "\r\n.\r\n" === $bytes => $this->dataReply,
                    default => '250 OK',
                };
            }

            public function readLine(): string
            {
                return $this->reply."\r\n";
            }

            public function flush(): void
            {
            }

            public function isTLS(): bool
            {
                return true;
            }

            protected function getReadConnectionDescription(): string
            {
                return 'smtp.mailway.net';
            }
        };
        $transport = new MailwaySmtpTransport('USERNAME', 'PASSWORD');
        (new \ReflectionProperty(SmtpTransport::class, 'stream'))->setValue($transport, $stream);

        return $transport;
    }
}
