<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\SendPulse\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\SendPulse\Transport\SendPulseApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class SendPulseApiTransportTest extends TestCase
{
    private Email $email;

    protected function setUp(): void
    {
        $this->email = (new Email())->from('sender@example.com')->to('to@example.com')->subject('Hello')->text('Text')->html('<p>Text</p>');
    }

    protected function tearDown(): void
    {
        unset($this->email);
    }

    public function testSendsPayloadWithStaticApiKey()
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse('{"result":true,"id":"message-id"}');
        });
        $transport = (new SendPulseApiTransport('api-key', $client))->setHost('api.example.com')->setPort(8443);
        $this->email->cc('cc@example.com')->bcc('hidden@example.com')->replyTo('reply@example.com')->attach("\x00binary", 'file.bin');
        $envelope = new Envelope(new Address('bounce@example.com'), [new Address('to@example.com'), new Address('cc@example.com'), new Address('hidden@example.com')]);

        $sent = $transport->send($this->email, $envelope);

        $this->assertCount(1, $requests);
        $this->assertSame('message-id', $sent->getMessageId());
        $this->assertSame('https://api.example.com:8443/smtp/emails', $requests[0][1]);
        $this->assertSame('POST', $requests[0][0]);
        $this->assertSame(['Authorization: Bearer api-key'], $requests[0][2]['normalized_headers']['authorization']);
        $this->assertSame(0, $requests[0][2]['max_redirects']);
        $payload = json_decode($requests[0][2]['body'], true)['email'];
        $this->assertSame([['email' => 'to@example.com', 'name' => '']], $payload['to']);
        $this->assertSame([['email' => 'cc@example.com', 'name' => '']], $payload['cc']);
        $this->assertSame([['email' => 'hidden@example.com', 'name' => '']], $payload['bcc']);
        $this->assertSame('bounce@example.com', $payload['from']['email']);
        $this->assertSame('reply@example.com', $payload['reply_to']['email']);
        $this->assertSame(base64_encode("\x00binary"), $payload['attachments_binary']['file.bin']);
        $this->assertSame(base64_encode('<p>Text</p>'), $payload['html']);
        $this->assertSame('Text', $payload['text']);
        $this->assertSame('Hello', $payload['subject']);
        $this->assertSame('sendpulse+api://api.example.com:8443', (string) $transport);
    }

    #[DataProvider('streamBodyProvider')]
    public function testStreamBodiesCanBeSentTwice(string $body)
    {
        $text = fopen('php://temp', 'r+');
        $html = fopen('php://temp', 'r+');
        fwrite($text, $body);
        fwrite($html, $body);
        rewind($text);
        rewind($html);
        $payloads = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$payloads): MockResponse {
            $payloads[] = json_decode($options['body'], true)['email'];

            return new MockResponse('{"result":true,"id":"id"}');
        });
        $transport = new SendPulseApiTransport('api-key', $client);
        $this->email->text($text)->html($html);

        try {
            $transport->send($this->email);
            $transport->send($this->email);

            $this->assertCount(2, $payloads);
            foreach ($payloads as $payload) {
                $this->assertSame($body, $payload['text']);
                $this->assertSame(base64_encode($body), $payload['html']);
            }
        } finally {
            fclose($text);
            fclose($html);
        }
    }

    public static function streamBodyProvider(): iterable
    {
        yield 'text' => ['Hello'];
        yield 'zero' => ['0'];
        yield 'empty' => [''];
    }

    public function testNetworkFailuresAreNotRetried()
    {
        $failedRequests = 0;
        $failure = static function () use (&$failedRequests): MockResponse {
            ++$failedRequests;

            throw new TransportException('Connection lost.');
        };
        $client = new MockHttpClient($failure);
        $transport = new SendPulseApiTransport('api-key', $client);

        try {
            $transport->send($this->email);
            $this->fail('A network failure must not be reported as sent.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('Could not reach the SendPulse server.', $e->getMessage());
            $this->assertSame(1, $failedRequests);
        }
    }

    public function testStreamAttachmentsAreEncodedAsAnObject()
    {
        $attachment = fopen('php://temp', 'r+');
        fwrite($attachment, "\x00binary");
        $this->email->attach($attachment, '0');
        $client = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $attachments = json_decode($options['body'])->email->attachments_binary;
                $this->assertInstanceOf(\stdClass::class, $attachments);
                $this->assertSame(base64_encode("\x00binary"), $attachments->{'0'});

                return new MockResponse('{"result":true,"id":"id"}');
            },
        ]);

        try {
            (new SendPulseApiTransport('api-key', $client))->send($this->email);
        } finally {
            fclose($attachment);
        }
    }

    public function testEnvelopeOverridesDoNotReintroduceExcludedRecipients()
    {
        $client = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $payload = json_decode($options['body'], true)['email'];
                $this->assertSame([['email' => 'override@example.com', 'name' => '']], $payload['to']);
                $this->assertArrayNotHasKey('cc', $payload);
                $this->assertArrayNotHasKey('bcc', $payload);

                return new MockResponse('{"result":true,"id":"id"}');
            },
        ]);
        $this->email->cc('excluded@example.com')->bcc('hidden@example.com');
        $transport = new SendPulseApiTransport('api-key', $client);

        $transport->send($this->email, new Envelope(new Address('sender@example.com'), [new Address('override@example.com')]));
    }

    public function testAddressesInSeveralFieldsAreSentOnceInTheMostVisibleField()
    {
        $client = new MockHttpClient([
            function (string $method, string $url, array $options): MockResponse {
                $payload = json_decode($options['body'], true)['email'];
                $this->assertSame([['email' => 'to@example.com', 'name' => '']], $payload['to']);
                $this->assertSame([['email' => 'cc@example.com', 'name' => '']], $payload['cc']);
                $this->assertArrayNotHasKey('bcc', $payload);

                return new MockResponse('{"result":true,"id":"id"}');
            },
        ]);
        $this->email->cc('cc@example.com', 'to@example.com')->bcc('to@example.com', 'cc@example.com');

        (new SendPulseApiTransport('api-key', $client))->send($this->email);
    }

    #[DataProvider('invalidResponseProvider')]
    public function testRejectsFailedResponses(string $body, int $status)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $transport = new SendPulseApiTransport('api-key', $client);

        try {
            $transport->send($this->email);
            $this->fail('A failed response must not be reported as sent.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame(1, $client->getRequestsCount());
            $this->assertStringNotContainsString('api-key', $e->getMessage());
        }
    }

    public static function invalidResponseProvider(): iterable
    {
        yield 'unauthorized' => ['{}', 401];
        yield 'send rejected' => ['{}', 429];
        yield 'server failure' => ['error', 500];
        yield 'invalid json' => ['not-json', 200];
        yield 'negative result' => ['{"result":false}', 200];
        yield 'missing message id' => ['{"result":true}', 200];
        yield 'invalid message id' => ['{"result":true,"id":[]}', 200];
    }

    #[DataProvider('apiErrorProvider')]
    public function testReportsTheApiErrorMessage(string $body, int $status, string $message)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $transport = new SendPulseApiTransport('api-key', $client);

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage($message);

        $transport->send($this->email);
    }

    public static function apiErrorProvider(): iterable
    {
        yield 'unauthorized' => ['{"message":"Client authentication failed"}', 401, 'SendPulse returned HTTP 401: "Client authentication failed".'];
        yield 'send' => ['{"message":"Sender is not valid","error_code":422}', 422, 'SendPulse returned HTTP 422: "Sender is not valid".'];
        yield 'no message' => ['error', 500, 'SendPulse returned HTTP 500.'];
    }

    #[DataProvider('unsupportedMessageProvider')]
    public function testRejectsUnsupportedMessagesBeforeSending(Email $email)
    {
        $client = new MockHttpClient([]);
        $transport = new SendPulseApiTransport('api-key', $client);

        try {
            $transport->send($email);
            $this->fail('The unsupported message must be rejected.');
        } catch (TransportExceptionInterface) {
            $this->assertSame(0, $client->getRequestsCount());
        }
    }

    public static function unsupportedMessageProvider(): iterable
    {
        $email = (new Email())->from('sender@example.com')->to('to@example.com')->text('Text');

        yield 'inline' => [(clone $email)->embed('image', 'logo.png', 'image/png')];
        yield 'duplicate' => [(clone $email)->attach('one', 'same.txt')->attach('two', 'same.txt')];
        yield 'reply-to' => [(clone $email)->replyTo('one@example.com', 'two@example.com')];
        yield 'bcc-only' => [(clone $email)->to()->bcc('hidden@example.com')];
    }
}
