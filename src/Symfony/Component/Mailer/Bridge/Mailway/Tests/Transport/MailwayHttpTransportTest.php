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
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwayHttpTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\EventListener\EnvelopeListener;
use Symfony\Component\Mailer\EventListener\MessageListener;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailwayHttpTransportTest extends TestCase
{
    private const MAIL_ID = 'm.01kx0q6v8b5q2c7m3n4p5r6s7t';

    private array $requests = [];

    #[DataProvider('getTransportData')]
    public function testToString(MailwayHttpTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): iterable
    {
        yield [
            new MailwayHttpTransport('mw_live_KEY'),
            'mailway+https://api.mailway.net',
        ];

        yield 'a test key selects the sandbox' => [
            new MailwayHttpTransport('mw_test_KEY'),
            'mailway+https://api.mailway.dev',
        ];

        yield 'sandbox' => [
            new MailwayHttpTransport('mw_live_KEY', null, null, null, null, true),
            'mailway+https://api.mailway.dev',
        ];

        yield 'EU' => [
            new MailwayHttpTransport('mw_live_KEY', null, null, null, 'eu'),
            'mailway+https://api.eu.mailway.net',
        ];

        yield 'a test key selects the sandbox in the EU' => [
            new MailwayHttpTransport('mw_test_KEY', null, null, null, 'eu'),
            'mailway+https://api.eu.mailway.dev',
        ];

        yield [
            (new MailwayHttpTransport('mw_test_KEY'))->setHost('example.com')->setPort(8443),
            'mailway+https://example.com:8443',
        ];
    }

    public function testSend()
    {
        $email = (new Email())
            ->from(new Address('billing@example.com', 'Acme Billing'))
            ->to(new Address('jane@example.com', 'Jane Doe'))
            ->cc('accounts@example.com')
            ->bcc('archive@example.com')
            ->subject('Your invoice')
            ->text('Your invoice is attached.')
            ->html('<img src="cid:logo.png"> Your invoice is attached.')
            ->embed('PNG', 'logo.png', 'image/png')
            ->attach('%PDF', 'invoice.pdf', 'application/pdf');

        $sentMessage = $this->createTransport()->send($email);

        $this->assertSame(self::MAIL_ID, $sentMessage->getMessageId());
        $this->assertCount(1, $this->requests);
        [$method, $url, $headers, $mime, $meta] = $this->requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://api.mailway.net/v1/send/mime', $url);
        $this->assertContains('Authorization: Bearer mw_live_KEY', $headers);
        $this->assertStringNotContainsString('Idempotency-Key', implode("\n", $headers));
        $this->assertSame($sentMessage->toString(), $mime);
        $this->assertStringNotContainsString('archive@example.com', $mime);
        $this->assertSame([
            'recipients' => ['jane@example.com', 'accounts@example.com', 'archive@example.com'],
            'sender' => 'billing@example.com',
        ], $meta);
    }

    public function testSendRawMessage()
    {
        $raw = "From: billing@example.com\r\nSubject: Hello\r\nX-Tag: kept\r\n\r\nHi.\r\n";

        $this->createTransport()->send(new RawMessage($raw), new Envelope(new Address('billing@example.com'), [new Address('jane@example.com')]));

        $this->assertSame($raw, $this->requests[0][3]);
        $this->assertSame(['recipients' => ['jane@example.com'], 'sender' => 'billing@example.com'], $this->requests[0][4]);
    }

    public function testRedirectedRecipientsReplaceToCcAndBcc()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new EnvelopeListener('bounces@example.com', ['dev@example.com']));

        $this->createTransport($dispatcher)->send($this->createEmail()->cc('cc@example.com')->bcc('bcc@example.com'));

        $this->assertSame(['recipients' => ['dev@example.com'], 'sender' => 'bounces@example.com'], $this->requests[0][4]);
    }

    #[DataProvider('getMessagesWithoutTo')]
    public function testSendWithoutTo(Email $email, array $recipients)
    {
        $this->createTransport()->send($email->from('billing@example.com')->subject('Hello')->text('Hi.'));

        $this->assertSame($recipients, $this->requests[0][4]['recipients']);
    }

    public static function getMessagesWithoutTo(): iterable
    {
        yield 'Cc only' => [(new Email())->cc('a@example.com', 'b@example.com'), ['a@example.com', 'b@example.com']];
        yield 'Bcc only' => [(new Email())->bcc('a@example.com', 'b@example.com'), ['a@example.com', 'b@example.com']];
    }

    public function testInternationalizedDomainsAreEncoded()
    {
        $this->createTransport()->send($this->createEmail()->from('billing@bücher.example')->to('jane@bücher.example'));

        $this->assertSame(['recipients' => ['jane@xn--bcher-kva.example'], 'sender' => 'billing@xn--bcher-kva.example'], $this->requests[0][4]);
    }

    public function testOptionsAreSentBesideTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()
            ->add(new TagHeader('invoice'))
            ->add(new TagHeader('first-order'))
            ->add(new MetadataHeader('orderId', '84412'))
            ->add(new MetadataHeader('customer+note', $note = str_repeat('Rechnung für Müller ', 10)))
            ->addTextHeader('X-Mailway-Category', 'Rechnungen für Kunden')
            ->addTextHeader('X-Mailway-Idempotency-Key', 'order-84412-receipt')
            ->addTextHeader('X-Mailway-Paused', 'true')
            ->addTextHeader('X-Mailway-Provider', 'amazon-ses, postmark')
            ->addTextHeader('X-Mailway-Scheduled-At', '2027-01-04T09:00:00+01:00')
            ->addTextHeader('X-Mailway-Strategy', 'fallback')
            ->addTextHeader('X-Tagged', 'by the application')
            ->addTextHeader('Old-X-Tag', 'spring');

        $sentMessage = $this->createTransport()->send($email);

        [, , $headers, $mime, $meta] = $this->requests[0];
        $this->assertContains('Idempotency-Key: order-84412-receipt', $headers);
        $this->assertSame([
            'recipients' => ['jane@example.com'],
            'sender' => 'billing@example.com',
            'tags' => ['invoice', 'first-order'],
            'metadata' => ['orderId' => '84412', 'customer+note' => $note],
            'category' => 'Rechnungen für Kunden',
            'paused' => true,
            'routing' => ['provider' => ['amazon-ses', 'postmark'], 'strategy' => 'fallback'],
            'scheduled_at' => '2027-01-04T09:00:00+01:00',
        ], $meta);

        [$mimeHeaders, $mimeBody] = explode("\r\n\r\n", $mime, 2);
        $names = array_map(static fn (string $line): string => strstr($line, ':', true), explode("\r\n", $mimeHeaders));
        $this->assertSame(['From', 'To', 'Subject', 'X-Tagged', 'Old-X-Tag', 'Message-ID', 'MIME-Version', 'Date', 'Content-Type', 'Content-Transfer-Encoding'], $names);
        $this->assertStringEndsWith("\r\n\r\n".$mimeBody, $sentMessage->toString());
        $this->assertTrue($email->getHeaders()->has('X-Tag'));
    }

    public function testOptionsSetByAListenerAreSentBesideTheMessage()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new MessageListener((new Headers())->addTextHeader('X-Mailway-Category', 'Invoices')));

        $this->createTransport($dispatcher)->send($this->createEmail());

        $this->assertSame('Invoices', $this->requests[0][4]['category']);
        $this->assertStringNotContainsString('X-Mailway-Category', $this->requests[0][3]);
    }

    public function testOptionHeadersCoveredByADkimSignatureStayInTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()
            ->add(new TagHeader('invoice'))
            ->addTextHeader('X-Mailway-Category', 'Invoices')
            ->addTextHeader('DKIM-Signature', 'v=1; q=dns/txt; a=rsa-sha256; bh=aGFzaA==; d=example.com; h=From: To: Subject: X-Tag; i=@example.com; s=sf; t=1798416000; c=relaxed/relaxed; b=c2lnbmF0dXJl');

        $this->createTransport()->send($email);

        [, , , $mime, $meta] = $this->requests[0];
        $this->assertStringContainsString("X-Tag: invoice\r\n", $mime);
        $this->assertStringNotContainsString('X-Mailway-Category', $mime);
        $this->assertSame(['invoice'], $meta['tags']);
        $this->assertSame('Invoices', $meta['category']);
    }

    public function testABodyThatLooksLikeAnOptionHeaderIsKept()
    {
        $email = $this->createEmail()->text("X-Tag: in the body\r\n\r\nX-Tag: again");
        $email->getHeaders()->add(new TagHeader('invoice'));

        $this->createTransport()->send($email);

        $this->assertStringContainsString("\r\n\r\nX-Tag: in the body\r\n\r\nX-Tag: again", $this->requests[0][3]);
        $this->assertStringNotContainsString('X-Tag: invoice', $this->requests[0][3]);
    }

    #[DataProvider('getInvalidOptions')]
    public function testInvalidOptionsAreRefused(string $name, string $value, string $message)
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader($name, $value);

        try {
            $this->createTransport()->send($email);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame([], $this->requests);
    }

    public static function getInvalidOptions(): iterable
    {
        yield 'unknown option' => ['X-Mailway-Pause', 'true', 'The "X-Mailway-Pause" header is not a Mailway option.'];
        yield 'not a boolean' => ['X-Mailway-Paused', 'maybe', 'The "X-Mailway-Paused" header must be "true" or "false", "maybe" given.'];
        yield 'empty boolean' => ['X-Mailway-Paused', '', 'The "X-Mailway-Paused" header must be "true" or "false", "" given.'];
    }

    public function testAnOptionSetTwiceIsRefused()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Mailway-Paused', 'true')->addTextHeader('X-Mailway-Paused', 'false');

        try {
            $this->createTransport()->send($email);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The "X-Mailway-Paused" header must not be set more than once.', $e->getMessage());
        }

        $this->assertSame([], $this->requests);
    }

    public function testMetadataWithANumericKeyIsSentAsAnObject()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new MetadataHeader('0', 'first'));

        $this->createTransport()->send($email);

        $this->assertStringContainsString('"metadata":{"0":"first"}', $this->requests[0][5]);
    }

    public function testTheTrackingHeaderStaysInTheMessage()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TrackingHeader(false, false));

        $this->createTransport()->send($email);

        $this->assertStringContainsString("\r\nX-Track: opens=false; clicks=false\r\n", $this->requests[0][3]);
        $this->assertSame(['recipients', 'sender'], array_keys($this->requests[0][4]));
    }

    public function testMetadataThatIsNotUtf8IsRefused()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new MetadataHeader('note', "\xff"));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The Mailway options cannot be encoded as JSON: Malformed UTF-8 characters');

        $this->createTransport()->send($email);
    }

    #[DataProvider('getErrors')]
    public function testSendThrowsForErrorResponse(ResponseInterface $response, string $message)
    {
        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage($message);

        (new MailwayHttpTransport('mw_live_KEY', new MockHttpClient($response)))->send($this->createEmail());
    }

    public static function getErrors(): iterable
    {
        yield 'error with a code' => [
            new JsonMockResponse(['error' => ['type' => 'permission_error', 'code' => 'no_raw_mime_provider', 'message' => 'No provider can send this message.']], ['http_code' => 422]),
            'Unable to send an email: No provider can send this message. [no_raw_mime_provider] (code 422).',
        ];

        yield 'error with fields' => [
            new JsonMockResponse(['error' => ['code' => 'recipients:invalid', 'message' => 'The request is invalid.', 'details' => [['field' => 'recipients.0', 'code' => 'recipients:invalid'], ['field' => 'tags', 'code' => 'tags:too_many']]]], ['http_code' => 422]),
            'Unable to send an email: The request is invalid. [recipients:invalid] (recipients.0: recipients:invalid, tags: tags:too_many) (code 422).',
        ];

        yield 'error with fields of another shape' => [
            new JsonMockResponse(['error' => ['code' => ['invalid'], 'message' => 'The request is invalid.', 'details' => ['tags', ['field' => 'tags'], ['field' => 'tags', 'code' => 'tags:too_many']]]], ['http_code' => 422]),
            'Unable to send an email: The request is invalid. (tags: tags:too_many) (code 422).',
        ];

        yield 'details that are not a list' => [
            new JsonMockResponse(['error' => ['message' => 'The request is invalid.', 'details' => 'tags']], ['http_code' => 422]),
            'Unable to send an email: The request is invalid. (code 422).',
        ];

        yield 'another status with a mail id' => [
            new JsonMockResponse(['id' => self::MAIL_ID], ['http_code' => 409]),
            'Unable to send an email: {"id":"'.self::MAIL_ID.'"} (code 409).',
        ];

        yield 'not JSON' => [
            new MockResponse('Bad Gateway', ['http_code' => 502]),
            'Unable to send an email: Bad Gateway (code 502).',
        ];

        yield 'no mail id' => [
            new JsonMockResponse(['status' => 'queued'], ['http_code' => 202]),
            'Unable to send an email: {"status":"queued"} (code 202).',
        ];

        yield 'network failure' => [
            new MockResponse('', ['error' => 'Connection refused']),
            'Could not reach the remote Mailway server.',
        ];
    }

    #[DataProvider('getStatuses')]
    public function testARejectedEmailIsLogged(string $status, array $warnings)
    {
        $logger = new class extends AbstractLogger {
            public array $warnings = [];

            public function log($level, $message, array $context = []): void
            {
                if ('warning' === $level) {
                    $this->warnings[] = $context;
                }
            }
        };

        $client = new MockHttpClient(new JsonMockResponse(['id' => self::MAIL_ID, 'status' => $status], ['http_code' => 202]));
        $sentMessage = (new MailwayHttpTransport('mw_live_KEY', $client, null, $logger))->send($this->createEmail());

        $this->assertSame(self::MAIL_ID, $sentMessage->getMessageId());
        $this->assertSame($warnings, $logger->warnings);
    }

    public static function getStatuses(): iterable
    {
        yield ['queued', []];
        yield ['rejected', [['id' => self::MAIL_ID]]];
    }

    private function createEmail(): Email
    {
        return (new Email())->from('billing@example.com')->to('jane@example.com')->subject('Hello')->text('Hi.');
    }

    private function createTransport(?EventDispatcher $dispatcher = null): MailwayHttpTransport
    {
        return new MailwayHttpTransport('mw_live_KEY', new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = '';
            while ('' !== $chunk = $options['body'](16384)) {
                $body .= $chunk;
            }

            preg_match('/boundary=(\S+)/', implode("\n", $options['headers']), $boundary);
            [, $message, $meta] = explode('--'.$boundary[1], $body);
            $this->assertStringContainsString('name="message"; filename="message.eml"', $message);
            $content = static fn (string $part): string => substr(explode("\r\n\r\n", $part, 2)[1], 0, -2);
            $this->requests[] = [$method, $url, $options['headers'], $content($message), json_decode($content($meta), true), $content($meta)];

            return new JsonMockResponse(['id' => self::MAIL_ID, 'status' => 'queued'], ['http_code' => 202]);
        }), $dispatcher);
    }
}
