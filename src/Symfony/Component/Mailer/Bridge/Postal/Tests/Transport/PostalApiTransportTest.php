<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Postal\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Postal\Transport\PostalApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class PostalApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(PostalApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): array
    {
        return [
            [
                new PostalApiTransport('TOKEN', 'postal.localhost'),
                'postal+api://postal.localhost',
            ],
            [
                (new PostalApiTransport('TOKEN', 'postal.localhost'))->setPort(99),
                'postal+api://postal.localhost:99',
            ],
        ];
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://postal.localhost:8984/api/v1/send/message', $url);
            $this->assertStringContainsString('X-Server-API-Key: TOKEN', $options['headers'][0] ?? $options['request_headers'][0]);

            $body = json_decode($options['body'], true);
            $this->assertSame('"Fabien" <fabpot@symfony.com>', $body['from']);
            $this->assertSame(['"Saif Eddin" <saif.gmati@symfony.com>'], $body['to']);
            $this->assertSame(['"Jeremy" <jeremy@derusse.com>'], $body['cc']);
            $this->assertSame('Hello!', $body['subject']);
            $this->assertSame('Hello There!', $body['plain_body']);
            $this->assertSame('<h1>Hello There!</h1>', $body['html_body']);
            $this->assertCount(1, $body['attachments']);
            $this->assertSame('attachment.txt', $body['attachments'][0]['name']);
            $this->assertSame('text/plain', $body['attachments'][0]['content_type']);
            $this->assertSame(base64_encode('some attachment'), $body['attachments'][0]['data']);
            $this->assertSame('"Foo" <foo@bar.fr>', $body['reply_to']);

            return new JsonMockResponse(['data' => ['message_id' => 'foobar']], [
                'http_code' => 200,
            ]);
        });
        $transport = new PostalApiTransport('TOKEN', 'postal.localhost', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->cc(new Address('jeremy@derusse.com', 'Jeremy'))
            ->replyTo(new Address('foo@bar.fr', 'Foo'))
            ->text('Hello There!')
            ->html('<h1>Hello There!</h1>')
            ->addPart(new DataPart('some attachment', 'attachment.txt', 'text/plain'));

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testCustomHeadersAndSeveralReplyTo()
    {
        $email = (new Email())->replyTo(new Address('foo@example.com', 'Foo'), 'bar@example.com');
        $email->getHeaders()
            ->addIdHeader('In-Reply-To', 'first@example.com')
            ->addTextHeader('X-Custom', 'value');
        $envelope = new Envelope(new Address('alice@example.com'), [new Address('bob@example.com')]);

        $method = new \ReflectionMethod(PostalApiTransport::class, 'getPayload');
        $payload = $method->invoke(new PostalApiTransport('TOKEN', 'postal.localhost'), $email, $envelope);

        $this->assertSame(['In-Reply-To' => '<first@example.com>', 'X-Custom' => 'value'], $payload['headers']);
        $this->assertSame('"Foo" <foo@example.com>, bar@example.com', $payload['reply_to']);
    }

    public function testSendThrowsWhenPostalReportsAnErrorInTheBody()
    {
        $client = new MockHttpClient(new JsonMockResponse(['status' => 'error', 'data' => ['message' => 'No recipients']]));
        $transport = new PostalApiTransport('TOKEN', 'postal.localhost', $client);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('No recipients');
        $transport->send((new Email())->from('foo@example.com')->to('bar@example.com')->text('Hello'));
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['message' => 'i\'m a teapot'], [
            'http_code' => 418,
        ]));
        $transport = new PostalApiTransport('TOKEN', 'postal.localhost', $client);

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
        $transport = new PostalApiTransport('TOKEN', 'postal.localhost', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"error":"Internal Server Error"} (code 500).');
        $transport->send($mail);
    }

    public function testBodiesEqualToZero()
    {
        $email = (new Email())->from('foo@example.com')->to('bar@example.com')->text('0')->html('0');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('bar@example.com')]);

        $method = new \ReflectionMethod(PostalApiTransport::class, 'getPayload');
        $payload = $method->invoke(new PostalApiTransport('TOKEN', 'postal.localhost'), $email, $envelope);

        $this->assertSame('0', $payload['plain_body'] ?? null);
        $this->assertSame('0', $payload['html_body'] ?? null);
    }
}
