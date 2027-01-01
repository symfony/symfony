<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailomat\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Mailomat\Transport\MailomatApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailomatApiTransportTest extends TestCase
{
    private const KEY = 'K3Y';

    #[DataProvider('getTransportData')]
    public function testToString(MailomatApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): iterable
    {
        yield [
            new MailomatApiTransport(self::KEY),
            'mailomat+api://api.mailomat.swiss',
        ];

        yield [
            (new MailomatApiTransport(self::KEY))->setHost('example.com'),
            'mailomat+api://example.com',
        ];

        yield [
            (new MailomatApiTransport(self::KEY))->setHost('example.com')->setPort(99),
            'mailomat+api://example.com:99',
        ];
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.mailomat.swiss/message', $url);
            $this->assertContains('Authorization: Bearer '.self::KEY, $options['headers']);
            $this->assertContains('Content-Type: application/json', $options['headers']);
            $this->assertContains('Accept: application/json', $options['headers']);

            $body = json_decode($options['body'], true);
            $this->assertSame('from@mailomat.swiss', $body['from']['email']);
            $this->assertSame('From Doe', $body['from']['name']);

            $this->assertSame('to@mailomat.swiss', $body['to'][0]['email']);
            $this->assertSame('To Doe', $body['to'][0]['name']);
            $this->assertSame('to-simple@mailomat.swiss', $body['to'][1]['email']);

            $this->assertSame('cc@mailomat.swiss', $body['cc'][0]['email']);
            $this->assertSame('Cc Doe', $body['cc'][0]['name']);
            $this->assertSame('cc-simple@mailomat.swiss', $body['cc'][1]['email']);

            $this->assertSame('bcc@mailomat.swiss', $body['bcc'][0]['email']);
            $this->assertSame('Bcc Doe', $body['bcc'][0]['name']);
            $this->assertSame('bcc-simple@mailomat.swiss', $body['bcc'][1]['email']);

            $this->assertSame('replyto@mailomat.swiss', $body['replyTo'][0]['email']);
            $this->assertSame('ReplyTo Doe', $body['replyTo'][0]['name']);
            $this->assertSame('replyto-simple@mailomat.swiss', $body['replyTo'][1]['email']);

            $this->assertSame('Hello!', $body['subject']);
            $this->assertSame('Hello There!', $body['text']);
            $this->assertSame('<p>Hello There!</p>', $body['html']);

            return new JsonMockResponse(['messageUuid' => 'foobar'], [
                'http_code' => 202,
            ]);
        });

        $transport = new MailomatApiTransport(self::KEY, $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->from(new Address('from@mailomat.swiss', 'From Doe'))
            ->to(new Address('to@mailomat.swiss', 'To Doe'), 'to-simple@mailomat.swiss')
            ->cc(new Address('cc@mailomat.swiss', 'Cc Doe'), 'cc-simple@mailomat.swiss')
            ->bcc(new Address('bcc@mailomat.swiss', 'Bcc Doe'), 'bcc-simple@mailomat.swiss')
            ->replyTo(new Address('replyto@mailomat.swiss', 'ReplyTo Doe'), 'replyto-simple@mailomat.swiss')
            ->text('Hello There!')
            ->html('<p>Hello There!</p>');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendToTheRecipientsOfTheEnvelope()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame([['email' => 'redirect@mailomat.swiss']], $body['to']);
            $this->assertSame([['email' => 'cc@mailomat.swiss']], $body['cc']);
            $this->assertSame([['email' => 'bcc@mailomat.swiss']], $body['bcc']);

            return new JsonMockResponse(['messageUuid' => 'foobar'], [
                'http_code' => 202,
            ]);
        });

        $transport = new MailomatApiTransport(self::KEY, $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->from('from@mailomat.swiss')
            ->to('to@mailomat.swiss')
            ->cc('cc@mailomat.swiss')
            ->bcc('bcc@mailomat.swiss')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('from@mailomat.swiss'), [
            new Address('redirect@mailomat.swiss'),
            new Address('cc@mailomat.swiss'),
            new Address('bcc@mailomat.swiss'),
        ]);

        $transport->send($mail, $envelope);
    }

    public function testSendWithInlineAttachments()
    {
        $image = (new DataPart('image', 'logo.png', 'image/png'))->asInline();
        $html = '<img src="cid:'.$image->getContentId().'"><img src="cid:photo.jpg">';

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($image, $html): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame($html, $body['html']);
            $this->assertSame('cid:'.$image->getContentId(), $body['attachments'][0]['ContentID']);
            $this->assertSame('cid:photo.jpg', $body['attachments'][1]['ContentID']);

            return new JsonMockResponse(['messageUuid' => 'foobar'], [
                'http_code' => 202,
            ]);
        });

        $transport = new MailomatApiTransport(self::KEY, $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->from(new Address('from@mailomat.swiss', 'From Doe'))
            ->to(new Address('to@mailomat.swiss', 'To Doe'))
            ->html($html)
            ->addPart($image)
            ->embed('photo', 'photo.jpg', 'image/jpeg');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendWithCustomHeaders()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $headers = json_decode($options['body'], true)['headers'];
            $this->assertSame(['In-Reply-To', 'X-Custom'], array_column($headers, 'name'));
            $this->assertSame('<first@example.com>', $headers[0]['value']);
            $this->assertStringNotContainsString("\r\n", $headers[1]['value']);
            $this->assertStringStartsWith('=?utf-8?Q?', $headers[1]['value']);

            return new JsonMockResponse(['messageUuid' => 'foobar'], ['http_code' => 202]);
        });

        $mail = (new Email())
            ->from('from@mailomat.swiss')
            ->to('to@mailomat.swiss')
            ->replyTo('reply@mailomat.swiss')
            ->returnPath('bounces@mailomat.swiss')
            ->date(new \DateTimeImmutable('2027-01-01 UTC'))
            ->text('Hello There!');
        $mail->getHeaders()
            ->addIdHeader('In-Reply-To', 'first@example.com')
            ->addTextHeader('X-Custom', str_repeat('é', 50))
            ->addTextHeader('X-Empty', '')
            ->addTextHeader('X-CSA-Complaints', 'csa-complaints@eco.de')
            ->addTextHeader('X-MOM-Tag', 'foo');

        (new MailomatApiTransport(self::KEY, $client))->send($mail);
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(
            [
                'status' => 422,
                'violations' => [
                    [
                        'propertyPath' => '',
                        'message' => 'You must specify either text or html',
                    ],
                    [
                        'propertyPath' => 'from',
                        'message' => 'Dieser Wert sollte nicht null sein.',
                    ],
                    [
                        'propertyPath' => 'to[1].email',
                        'message' => 'Dieser Wert sollte nicht leer sein.',
                    ],
                    [
                        'propertyPath' => 'subject',
                        'message' => 'Dieser Wert sollte nicht leer sein.',
                    ],
                ],
            ], [
                'http_code' => 422,
            ]));
        $transport = new MailomatApiTransport(self::KEY, $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('to@mailomat.swiss', 'To Doe'))
            ->from(new Address('from@mailomat.swiss', 'From Doe'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: You must specify either text or html; (from) Dieser Wert sollte nicht null sein.; (to[1].email) Dieser Wert sollte nicht leer sein.; (subject) Dieser Wert sollte nicht leer sein. (code 422)');
        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithoutViolations()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['error' => 'Internal Server Error'], [
            'http_code' => 500,
        ]));
        $transport = new MailomatApiTransport(self::KEY, $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"error":"Internal Server Error"} (code 500).');
        $transport->send($mail);
    }

    public function testNamesEqualToZero()
    {
        $email = (new Email())->from(new Address('foo@example.com', '0'))->to(new Address('bar@example.com', '0'))->text('foo');

        $method = new \ReflectionMethod(MailomatApiTransport::class, 'getPayload');
        $payload = $method->invoke(new MailomatApiTransport(self::KEY), $email, Envelope::create($email));

        $this->assertSame(['email' => 'foo@example.com', 'name' => '0'], $payload['from']);
        $this->assertSame([['email' => 'bar@example.com', 'name' => '0']], $payload['to']);
    }

    public function testAttachmentWithQuotedPrintableEncoding()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->text('foo')
            ->addPart(new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', 'quoted-printable'));

        $method = new \ReflectionMethod(MailomatApiTransport::class, 'getPayload');
        $payload = $method->invoke(new MailomatApiTransport(self::KEY), $email, Envelope::create($email));

        $this->assertSame('SUMMARY:Café', base64_decode($payload['attachments'][0]['contentBase64'], true));
    }
}
