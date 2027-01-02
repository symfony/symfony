<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Infobip\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Infobip\InfobipTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class InfobipTransportTest extends TransportTestCase
{
    public function testRejectedSmsIsNotReportedAsSent()
    {
        $response = new \Symfony\Component\HttpClient\Response\JsonMockResponse([
            'messages' => [['status' => ['groupId' => 5, 'groupName' => 'REJECTED', 'name' => 'REJECTED_ROUTE_NOT_AVAILABLE']]],
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('REJECTED_ROUTE_NOT_AVAILABLE');
        self::createTransport(new MockHttpClient($response))->send(new SmsMessage('+33612345678', 'Alert'));
    }

    public static function createTransport(?HttpClientInterface $client = null): InfobipTransport
    {
        return (new InfobipTransport('authtoken', '0611223344', $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['infobip://host.test?from=0611223344', self::createTransport()];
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
        $this->expectExceptionMessage('Unable to send the SMS: 502 (<h1>Bad gateway</h1>).');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }
}
