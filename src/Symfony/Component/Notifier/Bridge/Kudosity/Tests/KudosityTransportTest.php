<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Kudosity\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Kudosity\KudosityOptions;
use Symfony\Component\Notifier\Bridge\Kudosity\KudosityTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class KudosityTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): KudosityTransport
    {
        return new KudosityTransport('apiKey', '61400000000', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['kudosity://api.transmitmessage.com?from=61400000000', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+61411111111', 'Hello!')];
        yield [new SmsMessage('+61411111111', 'Hello!', '', new KudosityOptions())];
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
            $this->assertSame('https://api.transmitmessage.com/v2/sms', $url);
            $this->assertContains('x-api-key: apiKey', $options['headers']);
            $this->assertSame([
                'recipient' => '61411111111',
                'sender' => '61400000000',
                'message' => 'Hello!',
                'message_ref' => 'order-42',
            ], json_decode($options['body'], true));

            return new JsonMockResponse(['id' => 'a1b2c3', 'status' => 'QUEUED'], ['http_code' => 201]);
        });

        $message = new SmsMessage('+61411111111', 'Hello!', '', (new KudosityOptions())->messageRef('order-42'));
        $sentMessage = self::createTransport($client)->send($message);

        $this->assertSame('a1b2c3', $sentMessage->getMessageId());
    }

    public function testSendUsesTheMessageSender()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('Symfony', json_decode($options['body'], true)['sender']);

            return new JsonMockResponse(['id' => 'a1b2c3']);
        });

        self::createTransport($client)->send(new SmsMessage('+61411111111', 'Hello!', 'Symfony'));
    }

    public function testSendWithErrorThrowsTransportException()
    {
        $client = new MockHttpClient(new JsonMockResponse(['status' => 'Invalid api key'], ['http_code' => 401]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Invalid api key" (401).');

        self::createTransport($client)->send(new SmsMessage('+61411111111', 'Hello!'));
    }

    public function testSendWithNonJsonErrorThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse('Unauthorized', ['http_code' => 401]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "Unknown reason" (401).');

        self::createTransport($client)->send(new SmsMessage('+61411111111', 'Hello!'));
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

        $this->assertFalse($transport->supports(new SmsMessage('+61411111111', 'Hello!', '', $options)));

        $this->expectException(UnsupportedOptionsException::class);

        $transport->send(new SmsMessage('+61411111111', 'Hello!', '', $options));
    }
}
