<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailgun\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ExpectUserDeprecationMessageTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailgunApiTransportTest extends TestCase
{
    use ExpectUserDeprecationMessageTrait;

    #[DataProvider('getTransportData')]
    public function testToString(MailgunApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData()
    {
        return [
            [
                new MailgunApiTransport('ACCESS_KEY', 'DOMAIN'),
                'mailgun+api://api.mailgun.net?domain=DOMAIN',
            ],
            [
                new MailgunApiTransport('ACCESS_KEY', 'DOMAIN', 'us-east-1'),
                'mailgun+api://api.us-east-1.mailgun.net?domain=DOMAIN',
            ],
            [
                (new MailgunApiTransport('ACCESS_KEY', 'DOMAIN'))->setHost('example.com'),
                'mailgun+api://example.com?domain=DOMAIN',
            ],
            [
                (new MailgunApiTransport('ACCESS_KEY', 'DOMAIN'))->setHost('example.com')->setPort(99),
                'mailgun+api://example.com:99?domain=DOMAIN',
            ],
        ];
    }

    public function testRemoteTemplate()
    {
        $email = (new RemoteTemplateEmail())
            ->template('order-confirmation', ['firstName' => 'Fabien']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('order-confirmation', $payload['template']);
        $this->assertSame('{"firstName":"Fabien"}', $payload['t:variables']);
        $this->assertArrayNotHasKey('subject', $payload);
        $this->assertArrayNotHasKey('text', $payload);
        $this->assertArrayNotHasKey('html', $payload);
    }

    public function testRemoteTemplateWithSubject()
    {
        $email = (new RemoteTemplateEmail())
            ->subject('Hello!')
            ->template('order-confirmation');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('Hello!', $payload['subject']);
        $this->assertSame('order-confirmation', $payload['template']);
        $this->assertArrayNotHasKey('t:variables', $payload);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDeprecatedTemplateHeader()
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/mailgun-mailer 8.2: Using the "template" email header to select a Mailgun template is deprecated, use a "%s" instead.', RemoteTemplateEmail::class));

        $email = (new Email())->subject('Hello!');
        $email->getHeaders()->addTextHeader('template', 'order-confirmation');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('order-confirmation', $payload['template']);
    }

    public function testCustomHeader()
    {
        $json = json_encode(['foo' => 'bar']);
        $deliveryTime = (new \DateTimeImmutable('2020-03-20 13:01:00'))->format(\DateTimeInterface::RFC2822);

        $email = new Email();
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);
        $email->getHeaders()->addTextHeader('h:Sender', $envelope->getSender()->toString());
        $email->getHeaders()->addTextHeader('h:X-Mailgun-Variables', $json);
        $email->getHeaders()->addTextHeader('h:foo', 'foo-value');
        $email->getHeaders()->addTextHeader('t:text', 'text-value');
        $email->getHeaders()->addTextHeader('o:deliverytime', $deliveryTime);
        $email->getHeaders()->addTextHeader('v:version', 'version-value');
        $email->getHeaders()->addTextHeader('recipient-variables', 'recipient-variables-value');
        $email->getHeaders()->addTextHeader('amp-html', 'amp-html-value');

        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('h:X-Mailgun-Variables', $payload);
        $this->assertEquals($json, $payload['h:X-Mailgun-Variables']);

        $this->assertArrayHasKey('h:Sender', $payload);
        $this->assertEquals($envelope->getSender()->toString(), $payload['h:Sender']);
        $this->assertArrayHasKey('h:foo', $payload);
        $this->assertEquals('foo-value', $payload['h:foo']);
        $this->assertArrayHasKey('t:text', $payload);
        $this->assertEquals('text-value', $payload['t:text']);
        $this->assertArrayHasKey('o:deliverytime', $payload);
        $this->assertEquals($deliveryTime, $payload['o:deliverytime']);
        $this->assertArrayHasKey('v:version', $payload);
        $this->assertEquals('version-value', $payload['v:version']);
        $this->assertArrayHasKey('recipient-variables', $payload);
        $this->assertEquals('recipient-variables-value', $payload['recipient-variables']);
        $this->assertArrayHasKey('amp-html', $payload);
        $this->assertEquals('amp-html-value', $payload['amp-html']);
    }

    public function testPrefixHeaderWithH()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('h:bar', 'bar-value');

        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('h:bar', $payload, 'We should prefix headers with "h:" to keep BC');
        $this->assertEquals('bar-value', $payload['h:bar']);
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.us-east-1.mailgun.net:8984/v3/symfony/messages', $url);
            $this->assertStringContainsString('Basic YXBpOkFDQ0VTU19LRVk=', $options['headers'][2] ?? $options['request_headers'][1]);

            $content = '';
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            $this->assertStringContainsString('Hello!', $content);
            $this->assertStringContainsString('"Saif Eddin" <saif.gmati@symfony.com>', $content);
            $this->assertStringContainsString('"Fabien" <fabpot@symfony.com>', $content);
            $this->assertStringContainsString('Hello There!', $content);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendWithMultipleTagHeaders()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = '';
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            $this->assertStringContainsString("Content-Disposition: form-data; name=\"o:tag\"\r\n\r\npassword-reset\r\n", $content);
            $this->assertStringContainsString("Content-Disposition: form-data; name=\"o:tag\"\r\n\r\nproduct-name\r\n", $content);

            return new JsonMockResponse(['id' => 'foobar2'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $mail->getHeaders()
            ->add(new TagHeader('password-reset'))
            ->add(new TagHeader('product-name'));

        $message = $transport->send($mail);

        $this->assertSame('foobar2', $message->getMessageId());
    }

    public function testSendWithInlineAttachmentsSharingANamePrefix()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = '';
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            $this->assertStringContainsString("name=\"inline[0]\"; filename=\"b\"\r\n", $content);
            $this->assertStringContainsString("name=\"inline[1]\"; filename=\"c\"\r\n", $content);
            $this->assertStringContainsString("\r\n\r\n<img src=\"cid:b\"><img src=\"cid:c\">\r\n", $content);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html('<img src="cid:a/b"><img src="cid:a/b/c">')
            ->addPart((new DataPart('image', 'a/b', 'image/png'))->asInline())
            ->addPart((new DataPart('nested-image', 'a/b/c', 'image/png'))->asInline());

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendWithInlineAttachmentsReferencedByContentId()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = '';
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            $this->assertStringContainsString("name=\"inline[0]\"; filename=\"logo.png\"\r\n", $content);
            $this->assertStringContainsString("\r\n\r\n<img src=\"cid:logo.png\">\r\n", $content);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);

        $part = (new DataPart('image', '@images/logo.png', 'image/png'))->asInline();

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html('<img src="cid:'.$part->getContentId().'">');

        method_exists($mail, 'addPart') ? $mail->addPart($part) : $mail->attachPart($part);

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    #[DataProvider('provideInlineAttachmentNames')]
    public function testSendWithInlineAttachmentsReferencedByContentIdKeepsTheMarkup(string $name)
    {
        $content = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$content): ResponseInterface {
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);
        $part = (new DataPart('image', $name, 'image/png'))->asInline();
        $contentId = $part->getContentId();
        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html('<img src="cid:'.$contentId.'" alt=logo>');
        method_exists($mail, 'addPart') ? $mail->addPart($part) : $mail->attachPart($part);

        $transport->send($mail);

        $this->assertStringContainsString('name="inline[0]"; filename="'.$contentId."\"\r\n", $content);
        $this->assertStringContainsString("\r\n\r\n<img src=\"cid:".$contentId."\" alt=logo>\r\n", $content);
    }

    public static function provideInlineAttachmentNames(): iterable
    {
        yield 'double quote' => ['logo" width="1.png'];
        yield 'single quote' => ["logo' width='1.png"];
        yield 'space' => ['logo width=1.png'];
        yield 'tab' => ["logo\twidth=1.png"];
        yield 'angle brackets' => ['logo><b>.png'];
        yield 'backtick' => ['logo`.png'];
        yield 'directory' => ['images/logo 1.png'];
    }

    public function testSendWithInlineAttachmentsReferencedByANameWithSpaces()
    {
        $content = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$content): ResponseInterface {
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);
        $part = (new DataPart('image', 'images/my logo.png', 'image/png'))->asInline();
        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html('<img src="cid:images/my logo.png">');
        method_exists($mail, 'addPart') ? $mail->addPart($part) : $mail->attachPart($part);

        $transport->send($mail);

        $this->assertStringContainsString("name=\"inline[0]\"; filename=\"my logo.png\"\r\n", $content);
        $this->assertStringContainsString("\r\n\r\n<img src=\"cid:my logo.png\">\r\n", $content);
    }

    #[TestWith(['base64'])]
    #[TestWith(['quoted-printable'])]
    public function testSendWithAttachmentsThatHaveAnExplicitEncoding(string $encoding)
    {
        $content = '';
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$content): ResponseInterface {
            while ($chunk = $options['body']()) {
                $content .= $chunk;
            }

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us-east-1', $client);
        $mail = (new Email())
            ->to('saif.gmati@symfony.com')
            ->from('fabpot@symfony.com')
            ->subject('Hello!')
            ->html('<img src="cid:logo.svg">')
            ->addPart($attachment = new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', $encoding))
            ->addPart((new DataPart('<svg title="Café"/>', 'logo.svg', 'image/svg+xml', $encoding))->asInline());

        $transport->send($mail);

        $this->assertStringContainsString("name=\"attachment[0]\"; filename=\"invite.ics\"\r\n\r\nSUMMARY:Café\r\n", $content);
        $this->assertStringContainsString("name=\"inline[0]\"; filename=\"logo.svg\"\r\n\r\n<svg title=\"Café\"/>\r\n", $content);
        $this->assertSame($encoding, $attachment->getPreparedHeaders()->getHeaderBody('Content-Transfer-Encoding'));
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mailgun.net:8984/v3/symfony/messages', $url);
            $this->assertStringContainsStringIgnoringCase('Authorization: Basic YXBpOkFDQ0VTU19LRVk=', $options['headers'][2] ?? $options['request_headers'][1]);

            return new JsonMockResponse(['message' => 'i\'m a teapot'], [
                'http_code' => 418,
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: i\'m a teapot (code 418).');
        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithoutMessage()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['error' => 'Internal Server Error'], [
            'http_code' => 500,
        ]));
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"error":"Internal Server Error"} (code 500).');
        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithContentTypeTextHtml()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mailgun.net:8984/v3/symfony/messages', $url);
            $this->assertStringContainsStringIgnoringCase('Authorization: Basic YXBpOkFDQ0VTU19LRVk=', $options['headers'][2] ?? $options['request_headers'][1]);

            // NOTE: Mailgun API does this even if "Accept" request header value is "application/json".
            return new MockResponse('Forbidden', [
                'http_code' => 401,
                'response_headers' => [
                    'content-type' => 'text/html',
                ],
            ]);
        });
        $transport = new MailgunApiTransport('ACCESS_KEY', 'symfony', 'us', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Forbidden (code 401).');
        $transport->send($mail);
    }

    public function testTagAndMetadataHeaders()
    {
        $json = json_encode(['foo' => 'bar']);
        $email = new Email();
        $email->getHeaders()->addTextHeader('h:X-Mailgun-Variables', $json);
        $email->getHeaders()->addTextHeader('Custom-Header', 'value');
        $email->getHeaders()->add(new TagHeader('password-reset'));
        $email->getHeaders()->add(new TagHeader('product-name'));
        $email->getHeaders()->add(new MetadataHeader('Color', 'blue'));
        $email->getHeaders()->add(new MetadataHeader('Client-ID', '12345'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);
        $this->assertArrayHasKey('h:X-Mailgun-Variables', $payload);
        $this->assertEquals($json, $payload['h:X-Mailgun-Variables']);
        $this->assertArrayHasKey('h:Custom-Header', $payload);
        $this->assertEquals('value', $payload['h:Custom-Header']);
        $this->assertArrayHasKey(0, $payload);
        $this->assertArrayHasKey(1, $payload);
        $this->assertSame('password-reset', $payload[0]['o:tag']);
        $this->assertSame('product-name', $payload[1]['o:tag']);
        $this->assertArrayHasKey('v:Color', $payload);
        $this->assertSame('blue', $payload['v:Color']);
        $this->assertArrayHasKey('v:Client-ID', $payload);
        $this->assertSame('12345', $payload['v:Client-ID']);
    }

    public function testEnvelopeSenderHeaderIsCorrectlyEncoded()
    {
        $email = new Email();
        $envelope = new Envelope(new Address('alice@system.com', 'Žluťoučký Kůň'), [new Address('bob@system.com')]);

        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('h:Sender', $payload);
        $this->assertSame('=?utf-8?Q?=C5=BDlu=C5=A5ou=C4=8Dk=C3=BD_K=C5=AF=C5=88?= <alice@system.com>', $payload['h:Sender']);
    }

    public function testTrackingHeader()
    {
        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $enabled = new Email();
        $enabled->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));
        $enabledPayload = $method->invoke($transport, $enabled, $envelope);
        $this->assertSame('yes', $enabledPayload['o:tracking-opens']);
        $this->assertSame('yes', $enabledPayload['o:tracking-clicks']);

        $disabled = new Email();
        $disabled->getHeaders()->add(new TrackingHeader(opens: false, clicks: false));
        $disabledPayload = $method->invoke($transport, $disabled, $envelope);
        $this->assertSame('no', $disabledPayload['o:tracking-opens']);
        $this->assertSame('no', $disabledPayload['o:tracking-clicks']);
    }

    public function testTrackingHeaderControlsOpensAndClicksIndependently()
    {
        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->add(new TrackingHeader(opens: false));
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('no', $payload['o:tracking-opens']);
        $this->assertArrayNotHasKey('o:tracking-clicks', $payload);
    }

    public function testExplicitMailgunTrackingHeaderOverridesTrackingHeaderRegardlessOfOrder()
    {
        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $trackingHeaderFirst = new Email();
        $trackingHeaderFirst->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));
        $trackingHeaderFirst->getHeaders()->addTextHeader('o:tracking-clicks', 'no');

        $payload = $method->invoke($transport, $trackingHeaderFirst, $envelope);
        $this->assertSame('yes', $payload['o:tracking-opens']);
        $this->assertSame('no', $payload['o:tracking-clicks']);

        $nativeHeaderFirst = new Email();
        $nativeHeaderFirst->getHeaders()->addTextHeader('o:tracking-clicks', 'no');
        $nativeHeaderFirst->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));

        $payload = $method->invoke($transport, $nativeHeaderFirst, $envelope);
        $this->assertSame('yes', $payload['o:tracking-opens']);
        $this->assertSame('no', $payload['o:tracking-clicks']);
    }

    public function testPlainTextTrackingHeaderIsResolved()
    {
        $transport = new MailgunApiTransport('ACCESS_KEY', 'DOMAIN');
        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->addTextHeader('X-Track', 'opens=false; clicks=default');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('no', $payload['o:tracking-opens']);
        $this->assertArrayNotHasKey('o:tracking-clicks', $payload);
        $this->assertArrayNotHasKey('h:X-Track', $payload);
    }

    public function testBodiesEqualToZero()
    {
        $email = (new Email())->from('foo@example.com')->to('bar@example.com')->text('0')->html('0');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('bar@example.com')]);

        $method = new \ReflectionMethod(MailgunApiTransport::class, 'getPayload');
        $payload = $method->invoke(new MailgunApiTransport('ACCESS_KEY', 'DOMAIN'), $email, $envelope);

        $this->assertSame('0', $payload['text'] ?? null);
        $this->assertSame('0', $payload['html'] ?? null);
    }
}
