<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\SmsFactor\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\SmsFactor\SmsFactorPushType;
use Symfony\Component\Notifier\Bridge\SmsFactor\SmsFactorTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class SmsFactorTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): SmsFactorTransport
    {
        return (new SmsFactorTransport('TOKEN', 'MY_COMPANY', SmsFactorPushType::Alert, $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['sms-factor://host.test?sender=MY_COMPANY&push_type=alert', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+33611223344', 'Hello World!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello World!')];
        yield [new DummyMessage()];
    }

    public function testSendSuccessfully()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['status' => 1, 'message' => 'OK', 'sent' => 1, 'invalid' => 0])));

        $sentMessage = $transport->send(new SmsMessage('+33611223344', 'Hello World!'));

        $this->assertSame('sms-factor://host.test?sender=MY_COMPANY&push_type=alert', $sentMessage->getTransport());
    }

    public function testSendWithErrorResponseWithoutDetails()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['status' => -8, 'message' => 'Not enough credits'])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: Not enough credits');
        $transport->send(new SmsMessage('+33611223344', 'Hello World!'));
    }

    public function testSendWithErrorStatusCode()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['status' => 1, 'sent' => 1, 'invalid' => 0], ['http_code' => 500])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: Unknown error');
        $transport->send(new SmsMessage('+33611223344', 'Hello World!'));
    }

    public function testSendMessageEqualToZero()
    {
        $query = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$query): JsonMockResponse {
            $query = $options['query'];

            return new JsonMockResponse(['status' => 1, 'sent' => 1, 'ticket' => '1']);
        });

        self::createTransport($client)->send(new SmsMessage('+33612345678', '0'));

        $this->assertSame('0', $query['text'] ?? null);
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: <h1>Bad gateway</h1>');

        $transport->send(new SmsMessage('+33611223344', 'Hello World!'));
    }
}
