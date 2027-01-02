<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Wayvz\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Wayvz\WayvzOptions;
use Symfony\Component\Notifier\Bridge\Wayvz\WayvzTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WayvzTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, string $from = 'WAYVZ'): WayvzTransport
    {
        return new WayvzTransport('sk_test_key', $from, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['wayvz://api.wayvzgroup.com?from=WAYVZ', self::createTransport()];
        yield ['wayvz://host.test?from=WAYVZ', self::createTransport()->setHost('host.test')];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+971501234567', 'Hello!')];
        yield [new SmsMessage('+971501234567', 'Hello!', '', new WayvzOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendSuccessfully()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.wayvzgroup.com/v1/messages', $url);
            $this->assertContains('Authorization: Bearer sk_test_key', $options['headers']);
            $this->assertContains('Accept: application/json', $options['headers']);
            $this->assertContains('Content-Type: application/json', $options['headers']);
            $this->assertSame([
                'messages' => [[
                    'sender' => 'WAYVZ',
                    'destinations' => [['to' => '971501234567']],
                    'content' => ['text' => 'Hello!'],
                ]],
                'options' => ['type' => 'transactional'],
            ], json_decode($options['body'], true));

            return new JsonMockResponse([
                'bulkId' => 'bulk-1',
                'messages' => [[
                    'messageId' => 'a3e0c6f2-0b1d-4c1e-9d4f-2a7b8c9d0e1f',
                    'to' => '971501234567',
                    'smsCount' => 1,
                    'status' => ['groupId' => 1, 'groupName' => 'PENDING'],
                ]],
            ], ['http_code' => 202]);
        });

        $sentMessage = self::createTransport($client)->send(new SmsMessage('+971 50 123 4567', 'Hello!'));

        $this->assertSame('a3e0c6f2-0b1d-4c1e-9d4f-2a7b8c9d0e1f', $sentMessage->getMessageId());
        $this->assertSame('wayvz://api.wayvzgroup.com?from=WAYVZ', $sentMessage->getTransport());
    }

    public function testSendWithOptionsAndMessageSender()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame([
                'messages' => [[
                    'sender' => 'My Shop',
                    'destinations' => [['to' => '971501234567', 'clientReference' => 'order-1234']],
                    'content' => ['text' => 'Hello!'],
                    'callbackData' => 'some data',
                    'notifyUrl' => 'https://example.com/reports',
                ]],
                'options' => ['type' => 'marketing'],
            ], json_decode($options['body'], true));

            return new JsonMockResponse(['messages' => [['messageId' => 'msg-1', 'status' => ['groupName' => 'PENDING']]]], ['http_code' => 202]);
        });

        $options = (new WayvzOptions())
            ->type('marketing')
            ->clientReference('order-1234')
            ->callbackData('some data')
            ->notifyUrl('https://example.com/reports');

        $sentMessage = self::createTransport($client)->send(new SmsMessage('+971501234567', 'Hello!', 'My Shop', $options));

        $this->assertSame('msg-1', $sentMessage->getMessageId());
    }

    public function testSendOverPlainHttpOnCustomHost()
    {
        $client = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->assertSame('http://host.test:8080/v1/messages', $url);

            return new JsonMockResponse(['messages' => [['messageId' => 'msg-1', 'status' => ['groupName' => 'PENDING']]]], ['http_code' => 202]);
        });

        $transport = self::createTransport($client)->setHost('host.test')->setPort(8080)->setSsl(false);

        $this->assertSame('msg-1', $transport->send(new SmsMessage('+971501234567', 'Hello!'))->getMessageId());
    }

    public function testRejectedNumberThrowsTransportException()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'messages' => [[
                'messageId' => 'msg-1',
                'to' => '123',
                'status' => ['groupId' => 5, 'groupName' => 'REJECTED', 'name' => 'REJECTED_DESTINATION'],
                'error' => ['code' => 'INVALID_DESTINATION', 'description' => 'The destination is not a valid phone number.', 'permanent' => true],
            ]],
        ], ['http_code' => 202]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: The destination is not a valid phone number.');

        self::createTransport($client)->send(new SmsMessage('123', 'Hello!'));
    }

    #[DataProvider('errorProvider')]
    public function testExceptionIsThrownWhenSendFailed(int $statusCode, string $content, string $expectedExceptionMessage)
    {
        $client = new MockHttpClient(new MockResponse($content, ['http_code' => $statusCode]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);

        self::createTransport($client)->send(new SmsMessage('+971501234567', 'Hello!'));
    }

    public static function errorProvider(): iterable
    {
        yield 'invalid key' => [
            401,
            json_encode(['error' => ['code' => 'UNAUTHORIZED', 'message' => 'The API key is not valid.', 'requestId' => 'req-1']]),
            'Unable to send the SMS: The API key is not valid.',
        ];
        yield 'insufficient balance' => [
            402,
            json_encode(['error' => ['code' => 'INSUFFICIENT_BALANCE', 'message' => 'Your balance is too low.']]),
            'Unable to send the SMS: Your balance is too low.',
        ];
        yield 'not json' => [
            503,
            'Service Unavailable',
            'Unable to send the SMS: Service Unavailable',
        ];
        yield 'empty body' => [
            500,
            '',
            'Unable to send the SMS: unknown reason (HTTP 500).',
        ];
    }

    #[DataProvider('invalidSenderProvider')]
    public function testInvalidSenderThrowsInvalidArgumentException(string $from)
    {
        $transport = self::createTransport(new MockHttpClient(), $from);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a valid WAYVZ sender ID');

        $transport->send(new SmsMessage('+971501234567', 'Hello!'));
    }

    public static function invalidSenderProvider(): iterable
    {
        yield 'too long alphanumeric' => ['ABCDEFGHIJKL'];
        yield 'too long number' => ['1234567890123456'];
        yield 'non-ASCII characters' => ['Café'];
        yield 'control characters' => ["My\tShop"];
        yield 'empty' => [''];
    }

    public function testInvalidMessageTypeThrowsInvalidArgumentException()
    {
        $this->expectException(InvalidArgumentException::class);

        (new WayvzOptions())->type('bulk');
    }
}
