<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailtrap\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Mailtrap\Transport\MailtrapApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MailtrapApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(MailtrapApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): array
    {
        return [
            [
                new MailtrapApiTransport('KEY'),
                'mailtrap+api://send.api.mailtrap.io',
            ],
            [
                (new MailtrapApiTransport('KEY'))->setHost('example.com'),
                'mailtrap+api://example.com',
            ],
            [
                (new MailtrapApiTransport('KEY'))->setHost('example.com')->setPort(99),
                'mailtrap+api://example.com:99',
            ],
            [
                new MailtrapApiTransport('KEY', null, null, null, 123456),
                'mailtrap+sandbox://sandbox.api.mailtrap.io/?inboxId=123456',
            ],
            [
                (new MailtrapApiTransport('KEY', null, null, null, 123456))->setHost('example.com'),
                'mailtrap+sandbox://example.com/?inboxId=123456',
            ],
            [
                (new MailtrapApiTransport('KEY', null, null, null, 123456))->setHost('example.com')->setPort(99),
                'mailtrap+sandbox://example.com:99/?inboxId=123456',
            ],
            [
                new MailtrapApiTransport('KEY', null, null, null, 123456),
                'mailtrap+sandbox://sandbox.api.mailtrap.io/?inboxId=123456',
            ],
        ];
    }

    public function testCustomHeader()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('foo', 'bar');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('headers', $payload);
        $this->assertSame(['foo' => 'bar'], $payload['headers']);
    }

    public function testSendToLiveApi()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://send.api.mailtrap.io/api/send', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame(['email' => 'fabpot@symfony.com', 'name' => 'Fabien'], $body['from']);
            $this->assertSame([['email' => 'kevin@symfony.com', 'name' => 'Kevin']], $body['to']);
            $this->assertSame('Hello!', $body['subject']);
            $this->assertSame('Hello There!', $body['text']);

            return new JsonMockResponse([], [
                'http_code' => 200,
            ]);
        });

        $transport = new MailtrapApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('kevin@symfony.com', 'Kevin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $transport->send($mail);
    }

    public function testSendToSandboxApi()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://sandbox.api.mailtrap.io/api/send/123456', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame(['email' => 'fabpot@symfony.com', 'name' => 'Fabien'], $body['from']);
            $this->assertSame([['email' => 'kevin@symfony.com', 'name' => 'Kevin']], $body['to']);
            $this->assertSame('Hello!', $body['subject']);
            $this->assertSame('Hello There!', $body['text']);

            return new JsonMockResponse([], [
                'http_code' => 200,
            ]);
        });

        $transport = new MailtrapApiTransport('KEY', $client, null, null, 123456);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('kevin@symfony.com', 'Kevin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $transport->send($mail);
    }

    public function testRemoteTemplate()
    {
        $email = (new RemoteTemplateEmail())
            ->template('813e39e9-49b6-4560-a5d9-b7ffb0a5486f', ['firstName' => 'Fabien']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('813e39e9-49b6-4560-a5d9-b7ffb0a5486f', $payload['template_uuid']);
        $this->assertSame(['firstName' => 'Fabien'], $payload['template_variables']);
        $this->assertArrayNotHasKey('subject', $payload);
        $this->assertArrayNotHasKey('text', $payload);
        $this->assertArrayNotHasKey('html', $payload);
    }

    public function testRemoteTemplateRejectsSubject()
    {
        $email = (new RemoteTemplateEmail())
            ->subject('Hello!')
            ->template('813e39e9-49b6-4560-a5d9-b7ffb0a5486f');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mailtrap does not support overriding the subject of a template; define the subject in the template itself.');

        $method->invoke($transport, $email, $envelope);
    }

    public function testRemoteTemplateRejectsCategory()
    {
        $email = (new RemoteTemplateEmail())
            ->template('813e39e9-49b6-4560-a5d9-b7ffb0a5486f');
        $email->getHeaders()->add(new TagHeader('some-category'));
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mailtrap does not allow a category when using a template; define the category in the template itself.');

        $method->invoke($transport, $email, $envelope);
    }

    public function testSendToTheRecipientsOfTheEnvelope()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame([['email' => 'redirect@example.com']], $body['to']);
            $this->assertSame([['email' => 'cc@example.com']], $body['cc']);
            $this->assertSame([['email' => 'bcc@example.com']], $body['bcc']);

            return new JsonMockResponse(['success' => true], ['http_code' => 200]);
        });
        $transport = new MailtrapApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to('to@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->from('from@example.com')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('from@example.com'), [
            new Address('redirect@example.com'),
            new Address('cc@example.com'),
            new Address('bcc@example.com'),
        ]);

        $transport->send($mail, $envelope);
    }

    public function testNameEqualToZero()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame(['email' => 'from@example.com', 'name' => '0'], $body['from']);
            $this->assertSame([['email' => 'to@example.com', 'name' => '0']], $body['to']);

            return new JsonMockResponse(['success' => true], ['http_code' => 200]);
        });
        $transport = new MailtrapApiTransport('KEY', $client);

        $mail = (new Email())
            ->from(new Address('from@example.com', '0'))
            ->to(new Address('to@example.com', '0'))
            ->text('Hello There!');

        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['errors' => ['i\'m a teapot']], [
            'http_code' => 418,
        ]));
        $transport = new MailtrapApiTransport('KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('kevin@symfony.com', 'Kevin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send email: "i\'m a teapot" (status code 418).');
        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithoutErrors()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['error' => 'Internal Server Error'], [
            'http_code' => 500,
        ]));
        $transport = new MailtrapApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send email: "{"error":"Internal Server Error"}" (status code 500).');
        $transport->send($mail);
    }

    public function testTagAndMetadataHeaders()
    {
        $email = new Email();
        $email->getHeaders()->add(new TagHeader('password-reset'));
        $email->getHeaders()->add(new MetadataHeader('Color', 'blue'));
        $email->getHeaders()->add(new MetadataHeader('Client-ID', '12345'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayNotHasKey('Headers', $payload);
        $this->assertArrayHasKey('category', $payload);
        $this->assertArrayHasKey('custom_variables', $payload);

        $this->assertSame('password-reset', $payload['category']);
        $this->assertSame(['Color' => 'blue', 'Client-ID' => '12345'], $payload['custom_variables']);
    }

    public function testMultipleTagsAreNotAllowed()
    {
        $email = new Email();
        $email->getHeaders()->add(new TagHeader('tag1'));
        $email->getHeaders()->add(new TagHeader('tag2'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MailtrapApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');

        $this->expectException(TransportException::class);

        $method->invoke($transport, $email, $envelope);
    }

    public function testAttachmentWithQuotedPrintableEncoding()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->text('foo')
            ->addPart(new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', 'quoted-printable'));

        $method = new \ReflectionMethod(MailtrapApiTransport::class, 'getPayload');
        $payload = $method->invoke(new MailtrapApiTransport('ACCESS_KEY'), $email, Envelope::create($email));

        $this->assertSame('SUMMARY:Café', base64_decode($payload['attachments'][0]['content'], true));
    }
}
