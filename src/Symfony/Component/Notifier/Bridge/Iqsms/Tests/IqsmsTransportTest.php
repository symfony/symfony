<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Iqsms\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Iqsms\IqsmsTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class IqsmsTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): IqsmsTransport
    {
        return new IqsmsTransport('login', 'password', 'sender', $client ?? new MockHttpClient());
    }

    public function testRequestFailureWithoutReceiptsRaisesATransportException()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['status' => 'error'], ['http_code' => 503])));

        $this->expectException(TransportException::class);
        $transport->send(new SmsMessage('0611223344', 'Hello'));
    }

    public function testStatusOfTheMessageIsKeptOnHttpErrors()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['messages' => [['status' => 'invalid mobile phone']]], ['http_code' => 400])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "invalid mobile phone".');
        $transport->send(new SmsMessage('0611223344', 'Hello'));
    }

    public static function toStringProvider(): iterable
    {
        yield ['iqsms://api.iqsms.ru?from=sender', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "<h1>Bad gateway</h1>".');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }
}
