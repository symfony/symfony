<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GoSms\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\GoSms\GoSmsOptions;
use Symfony\Component\Notifier\Bridge\GoSms\GoSmsTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GoSmsTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): GoSmsTransport
    {
        return (new GoSmsTransport('clientId', 'clientSecret', 123, $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['gosms://host.test?channel=123', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+420111222333', 'Hello!')];
        yield [new SmsMessage('+420111222333', 'Hello!', '', new GoSmsOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSend()
    {
        $client = new MockHttpClient([
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://host.test/oauth/v2/token', $url);
                $this->assertSame('client_id=clientId&client_secret=clientSecret&grant_type=client_credentials', $options['body']);

                return new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600, 'token_type' => 'bearer', 'scope' => 'user']);
            },
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://host.test/api/v1/messages', $url);
                $this->assertContains('Authorization: Bearer token', $options['headers']);
                $this->assertSame([
                    'channel' => 456,
                    'expectedSendStart' => '2026-12-13T09:30:00Z',
                    'message' => 'Hello!',
                    'recipients' => '+420111222333',
                ], json_decode($options['body'], true));

                return new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/42'], ['http_code' => 201]);
            },
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertSame('https://host.test/api/v1/messages', $url);
                $this->assertSame(123, json_decode($options['body'], true)['channel']);

                return new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/43'], ['http_code' => 201]);
            },
        ]);
        $transport = self::createTransport($client);

        $options = (new GoSmsOptions())
            ->channel(456)
            ->expectedSendStart(new \DateTimeImmutable('2026-12-13 10:30:00', new \DateTimeZone('Europe/Prague')));
        $sentMessage = $transport->send(new SmsMessage('+420111222333', 'Hello!', '', $options));

        $this->assertSame('42', $sentMessage->getMessageId());
        $this->assertSame('gosms://host.test?channel=123', $sentMessage->getTransport());
        $this->assertSame('43', $transport->send(new SmsMessage('+420111222333', 'Hello!'))->getMessageId());
        $this->assertSame(3, $client->getRequestsCount());
    }

    public function testSendWithInvalidCredentials()
    {
        $client = new MockHttpClient(new JsonMockResponse(['error' => 'invalid_client', 'error_description' => 'The client credentials are invalid'], ['http_code' => 400]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to get the GoSMS access token: "The client credentials are invalid".');

        self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!'));
    }

    public function testSendWithErrorResponse()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            new JsonMockResponse([
                'type' => '',
                'status' => 400,
                'title' => 'Non-existent channel',
                'detail' => 'Channel \'123\' doesn\'t exist in your organization',
            ], ['http_code' => 400, 'response_headers' => ['content-type' => 'application/problem+json']]),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Non-existent channel (Channel \'123\' doesn\'t exist in your organization)".');

        self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!'));
    }

    public function testSendToInvalidRecipient()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            new JsonMockResponse([
                'type' => '',
                'title' => 'Invalid Message',
                'status' => '400',
                'detail' => 'Message contains invalid fields and cannot be sent',
                'errors' => ['Invalid Recipients: 123'],
            ], ['http_code' => 400, 'response_headers' => ['content-type' => 'application/problem+json']]),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Invalid Message (Message contains invalid fields and cannot be sent, Invalid Recipients: 123)".');

        self::createTransport($client)->send(new SmsMessage('123', 'Hello!'));
    }

    public function testOptionsDoNotOverrideMessageAndRecipients()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            function (string $method, string $url, array $options): JsonMockResponse {
                $body = json_decode($options['body'], true);
                $this->assertSame('Hello!', $body['message']);
                $this->assertSame('+420111222333', $body['recipients']);

                return new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/42'], ['http_code' => 201]);
            },
        ]);
        $options = new GoSmsOptions(['message' => 'Other', 'recipients' => ['+420111222333', '+420111333444']]);

        self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!', '', $options));
    }

    public function testAccessTokenIsRenewedAfterUnauthorizedResponse()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'revoked', 'expires_in' => 3600]),
            new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 401]),
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertContains('Authorization: Bearer token', $options['headers']);

                return new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/42'], ['http_code' => 201]);
            },
        ]);

        $this->assertSame('42', self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!'))->getMessageId());
        $this->assertSame(4, $client->getRequestsCount());
    }

    public function testExpiredAccessTokenIsRenewed()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'expiring', 'expires_in' => 30]),
            new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/42'], ['http_code' => 201]),
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            function (string $method, string $url, array $options): JsonMockResponse {
                $this->assertContains('Authorization: Bearer token', $options['headers']);

                return new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/43'], ['http_code' => 201]);
            },
        ]);
        $transport = self::createTransport($client);

        $transport->send(new SmsMessage('+420111222333', 'Hello!'));

        $this->assertSame('43', $transport->send(new SmsMessage('+420111222333', 'Hello!'))->getMessageId());
    }

    #[DataProvider('serverErrorProvider')]
    public function testTokenServerError(MockResponse $response, string $message)
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage(\sprintf('Unable to get the GoSMS access token: "%s".', $message));

        self::createTransport(new MockHttpClient($response))->send(new SmsMessage('+420111222333', 'Hello!'));
    }

    #[DataProvider('serverErrorProvider')]
    public function testSendServerError(MockResponse $response, string $message)
    {
        $client = new MockHttpClient([new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]), $response]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage(\sprintf('Unable to send the SMS: "%s".', $message));

        self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!'));
    }

    public static function serverErrorProvider(): iterable
    {
        yield 'empty body' => [new MockResponse('', ['http_code' => 500]), ''];
        yield 'HTML body' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502]), '<html>Bad Gateway</html>'];
    }

    public function testSendWithInvalidResponse()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            new MockResponse('<html>OK</html>', ['http_code' => 201]),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: invalid response.');

        self::createTransport($client)->send(new SmsMessage('+420111222333', 'Hello!'));
    }
}
