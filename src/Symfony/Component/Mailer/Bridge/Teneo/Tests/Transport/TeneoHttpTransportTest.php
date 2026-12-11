<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoHttpTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\ResponseInterface;

class TeneoHttpTransportTest extends TestCase
{
    private const LOGIN = 'mailclass-orders@tlsrelay.teneo.be';

    #[DataProvider('getTransportData')]
    public function testToString(TeneoHttpTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): \Generator
    {
        yield [
            new TeneoHttpTransport(self::LOGIN, 'PASSWORD'),
            'teneo+https://tlsrelay.teneo.be',
        ];

        yield [
            (new TeneoHttpTransport(self::LOGIN, 'PASSWORD'))->setHost('example.com'),
            'teneo+https://example.com',
        ];

        yield [
            (new TeneoHttpTransport(self::LOGIN, 'PASSWORD'))->setHost('example.com')->setPort(99),
            'teneo+https://example.com:99',
        ];
    }

    public function testTheMessageIsPostedAsRawMime()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://tlsrelay.teneo.be/api/v1/send.json', $url);
            $this->assertContains('Content-Type: application/json', $options['headers']);
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);

        $email = (new Email())
            ->from(new Address('billing@example.com', 'Billing'))
            ->to('anna@example.net')
            ->cc('bob@example.net')
            ->replyTo('support@example.com')
            ->subject('Your order')
            ->text('Hello')
            ->html('<p>Hello</p>');
        $email->getHeaders()->addTextHeader('X-Order-Id', '4821');

        $sentMessage = $transport->send($email);

        $this->assertSame(['username', 'password', 'message'], array_keys($sentBody));
        $this->assertSame(self::LOGIN, $sentBody['username']);
        $this->assertSame('PASSWORD', $sentBody['password']);
        $this->assertSame(['mailclass', 'envelope_recipients', 'return_path', 'mime'], array_keys($sentBody['message']));
        $this->assertSame('orders', $sentBody['message']['mailclass']);
        $this->assertSame(['anna@example.net', 'bob@example.net'], $sentBody['message']['envelope_recipients']);
        $this->assertSame('billing@example.com', $sentBody['message']['return_path']);
        $this->assertSame($sentMessage->toString(), $sentBody['message']['mime']);

        foreach (['From: Billing <billing@example.com>', 'To: anna@example.net', 'Cc: bob@example.net', 'Reply-To: support@example.com', 'Subject: Your order', 'X-Order-Id: 4821', 'MIME-Version: 1.0', 'multipart/alternative'] as $part) {
            $this->assertStringContainsString($part, $sentBody['message']['mime']);
        }
    }

    public function testTheEnvelopeDecidesWhoReceivesTheMessage()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);

        $email = (new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello');
        $transport->send($email, new Envelope(new Address('bounces@example.com'), [new Address('redirect@example.org'), new Address('copy@example.org')]));

        $this->assertSame(['redirect@example.org', 'copy@example.org'], $sentBody['message']['envelope_recipients']);
        $this->assertSame('bounces@example.com', $sentBody['message']['return_path']);
        $this->assertStringContainsString('To: anna@example.net', $sentBody['message']['mime']);
    }

    public function testBccRecipientsAreInTheEnvelopeButNotInTheHeaders()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);

        $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->cc('bob@example.net')->bcc('hidden@example.net')->subject('Your order')->text('Hello'));

        $this->assertSame(['anna@example.net', 'bob@example.net', 'hidden@example.net'], $sentBody['message']['envelope_recipients']);
        $this->assertStringNotContainsString('hidden@example.net', $sentBody['message']['mime']);
        $this->assertStringNotContainsString('Bcc', $sentBody['message']['mime']);
    }

    public function testAMessageWithOnlyBccRecipientsIsSent()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);

        $transport->send((new Email())->from('billing@example.com')->bcc('hidden@example.net')->subject('Your order')->text('Hello'));

        $this->assertSame(['hidden@example.net'], $sentBody['message']['envelope_recipients']);
    }

    public function testInlineImagesAndAttachmentsAreKept()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);

        $email = (new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')
            ->html('<p>Hello <img src="cid:logo"></p>')
            ->embed('logo-bytes', 'logo', 'image/png')
            ->attach('invoice-bytes', 'invoice.pdf', 'application/pdf');

        $transport->send($email);

        $mime = $sentBody['message']['mime'];
        $this->assertStringContainsString('Content-Type: multipart/mixed', $mime);
        $this->assertStringContainsString('Content-Type: multipart/related', $mime);
        $this->assertStringContainsString('Content-Type: image/png; name=logo', $mime);
        $this->assertMatchesRegularExpression('/^Content-ID: <(\w++)@symfony>\r$/m', $mime);
        $this->assertMatchesRegularExpression('/<img src=3D"cid:\w++@symfony">/', $mime);
        $this->assertStringContainsString('Content-Disposition: inline', $mime);
        $this->assertStringContainsString('Content-Type: application/pdf; name=invoice.pdf', $mime);
        $this->assertStringContainsString('Content-Disposition: attachment; name=invoice.pdf; filename=invoice.pdf', $mime);
        $this->assertStringContainsString(chunk_split(base64_encode('invoice-bytes'), 76, "\r\n"), $mime);
    }

    #[DataProvider('getMailClasses')]
    public function testTheMailClass(string $login, ?string $mailClass, string $expected)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        });
        $transport = new TeneoHttpTransport($login, 'PASSWORD', $mailClass, $client);

        $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello'));

        $this->assertSame($expected, $sentBody['message']['mailclass']);
    }

    public static function getMailClasses(): iterable
    {
        yield 'derived from the login' => [self::LOGIN, null, 'orders'];
        yield 'prefix in capitals' => ['MailClass-Orders_2@tlsrelay.teneo.be', null, 'Orders_2'];
        yield 'given explicitly' => [self::LOGIN, 'billing', 'billing'];
        yield 'given for another login form' => ['someone@example.org', 'billing', 'billing'];
    }

    #[DataProvider('getLoginsWithoutAMailClass')]
    public function testALoginWithoutAMailClassIsRefused(string $login)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Teneo mail class cannot be derived from the login, which must look like "mailclass-<name>@<host>".');

        new TeneoHttpTransport($login, 'PASSWORD');
    }

    public static function getLoginsWithoutAMailClass(): iterable
    {
        yield ['someone@example.org'];
        yield ['orders'];
        yield ['mailclass-orders'];
        yield ['mailclass-@tlsrelay.teneo.be'];
    }

    public function testTheHostAndPortAreUsed()
    {
        $client = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->assertSame('https://example.com:8080/api/v1/send.json', $url);

            return $this->createResponse();
        });
        $transport = (new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client))->setHost('example.com')->setPort(8080);

        $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello'));
    }

    public function testTheMessageIdOfTheAnswerIsTheMessageIdOfTheSentMessage()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient($this->createResponse('<abc.123@example.com>')));
        $email = (new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello');
        $email->getHeaders()->addIdHeader('Message-ID', 'abc.123@example.com');

        $sentMessage = $transport->send($email);

        $this->assertSame('abc.123@example.com', $sentMessage->getMessageId());
        $this->assertSame(1, preg_match('/^Message-ID: <([^>]++)>\r$/m', $sentMessage->toString(), $matches));
        $this->assertSame($matches[1], $sentMessage->getMessageId());
    }

    public function testTheMessageIdOfTheMessageIsKeptWhenTheAnswerHasNone()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient(new MockResponse('{"success":1}', ['response_headers' => ['content-type: text/html']])));

        $sentMessage = $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello'));

        $this->assertSame(1, preg_match('/^Message-ID: <([^>]++)>\r$/m', $sentMessage->toString(), $matches));
        $this->assertSame($matches[1], $sentMessage->getMessageId());
    }

    #[DataProvider('getErrorAnswers')]
    public function testAnErrorAnswerIsAnException(string $body, int $code, string $message)
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient(new MockResponse($body, ['http_code' => $code, 'response_headers' => ['content-type: text/html; charset=UTF-8']])));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage($message);

        $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello'));
    }

    public static function getErrorAnswers(): iterable
    {
        yield 'wrong credentials' => [
            '{"success":0,"error":"incorrect username\/password","result_reason":"request_error"}',
            200,
            'Unable to send an email: "incorrect username/password" (reason "request_error", code 200).',
        ];

        yield 'invalid message' => [
            '{"success":0,"error":"key \'mime\' must not be empty","result_reason":"message_validation_error"}',
            200,
            'Unable to send an email: "key \'mime\' must not be empty" (reason "message_validation_error", code 200).',
        ];

        yield 'failure without details' => [
            '{"success":0}',
            200,
            'Unable to send an email: "unknown error" (reason "unknown", code 200).',
        ];

        yield 'success on an error status' => [
            '{"success":1,"message_id":"abc@example.com"}',
            500,
            'Unable to send an email: "unknown error" (reason "unknown", code 500).',
        ];

        yield 'not JSON' => [
            '<html>Bad gateway</html>',
            502,
            'Unable to send an email: <html>Bad gateway</html> (code 502).',
        ];

        yield 'JSON that is not an object' => [
            '"nope"',
            200,
            'Unable to send an email: "nope" (code 200).',
        ];
    }

    public function testATransportErrorIsAnException()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient(new MockResponse('', ['error' => 'Connection refused'])));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Teneo server.');

        $transport->send((new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello'));
    }

    public function testTagsAndMetadataAreInTheMimeThatIsPosted()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient(function (string $method, string $url, array $options) use (&$sentBody): ResponseInterface {
            $sentBody = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR);

            return $this->createResponse();
        }));
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order'));
        $email->getHeaders()->add(new TagHeader('shipping'));
        $email->getHeaders()->add(new MetadataHeader('customer', 'c-1042'));
        $email->getHeaders()->add(new MetadataHeader('city', 'Gent/Zürich'));

        $sentMessage = $transport->send($email);

        $mime = $sentBody['message']['mime'];
        $this->assertSame($sentMessage->toString(), $mime);
        $this->assertSame(1, preg_match_all('/^X-Tag: /m', $mime));
        $this->assertStringContainsString("\nX-Tag: order,shipping\r\n", $mime);
        $this->assertStringContainsString("\nX-Metadata: {\"customer\":\"c-1042\",\"city\":\"Gent/Z\\u00fcrich\"}\r\n", $mime);
        $this->assertSame(1, preg_match_all('/^X-Metadata/mi', $mime), 'No X-Metadata-<key> header is left.');
    }

    public function testATagWithACommaIsRejected()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient($this->createResponse()));
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order,shipping'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('cannot contain a comma');

        $transport->send($email);
    }

    public function testMetadataOfMoreThanTheLimitIsRejectedBeforeSending()
    {
        $client = new MockHttpClient(fn () => $this->createResponse());
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, $client);
        $email = $this->createEmail();
        // {"key":""} is 10 bytes
        $email->getHeaders()->add(new MetadataHeader('key', str_repeat('a', 977)));

        try {
            $transport->send($email);
            $this->fail('An exception was expected.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('987 bytes as JSON, the limit is 986 bytes', $e->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    public function testMetadataOfExactlyTheLimitIsSent()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient($this->createResponse()));
        $email = $this->createEmail();
        $email->getHeaders()->add(new MetadataHeader('key', str_repeat('a', 976)));

        $this->assertStringContainsString('X-Metadata: {"key":"', $transport->send($email)->toString());
    }

    public function testAMessageWithoutTagsAndMetadataIsNotChanged()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient($this->createResponse()));
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Order-Id', '4821');

        $mime = $transport->send($email)->toString();

        $this->assertStringContainsString("\nX-Order-Id: 4821\r\n", $mime);
        $this->assertStringNotContainsString('X-Tag', $mime);
        $this->assertStringNotContainsString('X-Metadata', $mime);
    }

    public function testTheSameEmailCanBeSentTwice()
    {
        $transport = new TeneoHttpTransport(self::LOGIN, 'PASSWORD', null, new MockHttpClient(fn () => $this->createResponse()));
        $email = $this->createEmail();
        $email->getHeaders()->add(new TagHeader('order'));
        $email->getHeaders()->add(new TagHeader('shipping'));
        $email->getHeaders()->add(new MetadataHeader('customer', 'c-1042'));

        $first = $transport->send($email)->toString();
        $second = $transport->send($email)->toString();

        $this->assertCount(2, iterator_to_array($email->getHeaders()->all('X-Tag'), false));
        $this->assertTrue($email->getHeaders()->has('X-Metadata-customer'));
        $this->assertFalse($email->getHeaders()->has('X-Metadata'));

        foreach ([$first, $second] as $mime) {
            $this->assertSame(1, preg_match_all('/^X-Tag: order,shipping\r$/m', $mime));
            $this->assertSame(1, preg_match_all('/^X-Metadata: \{"customer":"c-1042"\}\r$/m', $mime));
        }
    }

    private function createEmail(): Email
    {
        return (new Email())->from('billing@example.com')->to('anna@example.net')->subject('Your order')->text('Hello');
    }

    private function createResponse(string $messageId = '<abc.123@example.com>'): ResponseInterface
    {
        // the API answers JSON with a "text/html" content type
        return new MockResponse(json_encode(['success' => 1, 'message_id' => $messageId, 'result_reason' => 'success_immediate']), ['response_headers' => ['content-type: text/html; charset=UTF-8']]);
    }
}
