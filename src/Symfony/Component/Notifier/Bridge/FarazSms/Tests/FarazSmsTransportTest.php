<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\FarazSms\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\FarazSms\FarazSmsOptions;
use Symfony\Component\Notifier\Bridge\FarazSms\FarazSmsTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class FarazSmsTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): FarazSmsTransport
    {
        return new FarazSmsTransport('apiKey', '90008361', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['farazsms://api.farazsms.com?from=90008361', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('09121111111', 'Hello!')];
        yield [new SmsMessage('09121111111', 'Hello!', '', new FarazSmsOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendSuccessfully()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.farazsms.com/ws/v1/sms/simple', $url);
            $this->assertContains('Api-Key: apiKey', $options['headers']);
            $this->assertContains('Content-Type: application/json', $options['headers']);
            $this->assertContains('Accept: application/json', $options['headers']);
            $this->assertSame([
                'line_number' => '90008361',
                'number_format' => 'english',
                'text' => 'Hello!',
                'recipients' => ['09121111111'],
            ], json_decode($options['body'], true));

            return new JsonMockResponse([
                'status' => 'success',
                'message' => '',
                'data' => [
                    'id' => 6976329,
                    'type' => 'simple',
                    'status' => 'in-queue',
                ],
            ]);
        });

        $sentMessage = self::createTransport($client)->send(new SmsMessage('+989121111111', 'Hello!'));

        $this->assertSame('6976329', $sentMessage->getMessageId());
    }

    public function testSendPatternSuccessfully()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.farazsms.com/ws/v1/sms/pattern', $url);
            $this->assertSame([
                'line_number' => '90008361',
                'number_format' => 'english',
                'code' => 'otp-pattern',
                'attributes' => ['code' => '123456'],
                'recipient' => '09121111111',
            ], json_decode($options['body'], true));

            return new JsonMockResponse([
                'status' => 'success',
                'message' => '',
                'data' => [
                    'id' => 42,
                    'type' => 'pattern',
                    'status' => 'in-queue',
                ],
            ]);
        });

        $message = new SmsMessage('09121111111', 'ignored', '', (new FarazSmsOptions())->patternCode('otp-pattern')->attributes(['code' => '123456']));
        $sentMessage = self::createTransport($client)->send($message);

        $this->assertSame('42', $sentMessage->getMessageId());
    }

    #[TestWith(['09121111111', '09121111111'])]
    #[TestWith(['+98 912 111 1111', '09121111111'])]
    #[TestWith(['989121111111', '09121111111'])]
    #[TestWith(['00989121111111', '09121111111'])]
    #[TestWith(['+33612345678', '+33612345678'])]
    public function testPhoneNumbersFromIranAreSentInLocalFormat(string $phone, string $expected)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expected): JsonMockResponse {
            $this->assertSame([$expected], json_decode($options['body'], true)['recipients']);

            return new JsonMockResponse(['status' => 'success', 'data' => ['id' => 1]]);
        });

        self::createTransport($client)->send(new SmsMessage($phone, 'Hello!'));
    }

    public function testSendUsesTheMessageSender()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('3000505', json_decode($options['body'], true)['line_number']);

            return new JsonMockResponse(['status' => 'success', 'data' => ['id' => 1]]);
        });

        self::createTransport($client)->send(new SmsMessage('09121111111', 'Hello!', '3000505'));
    }

    public function testSendWithErrorThrowsTransportException()
    {
        $client = new MockHttpClient(new JsonMockResponse(['status' => 'error', 'message' => 'Api-Key not valid', 'data' => null], ['http_code' => 401]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Api-Key not valid" (401).');

        self::createTransport($client)->send(new SmsMessage('09121111111', 'Hello!'));
    }

    public function testSendWithErrorStatusOnSuccessHttpCodeThrowsTransportException()
    {
        $client = new MockHttpClient(new JsonMockResponse(['status' => 'error', 'message' => 'Insufficient balance', 'data' => null]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Insufficient balance" (200).');

        self::createTransport($client)->send(new SmsMessage('09121111111', 'Hello!'));
    }

    public function testSendWithNonJsonErrorThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse('Unauthorized', ['http_code' => 401]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Unauthorized" (401).');

        self::createTransport($client)->send(new SmsMessage('09121111111', 'Hello!'));
    }

    public function testSendWithForeignOptionsThrows()
    {
        $options = new class implements MessageOptionsInterface {
            public function toArray(): array
            {
                return [];
            }

            public function getRecipientId(): ?string
            {
                return null;
            }
        };

        $transport = self::createTransport();

        $this->assertFalse($transport->supports(new SmsMessage('09121111111', 'Hello!', '', $options)));

        $this->expectException(UnsupportedOptionsException::class);

        $transport->send(new SmsMessage('09121111111', 'Hello!', '', $options));
    }
}
