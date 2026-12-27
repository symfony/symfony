<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Sms77\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Sms77\Sms77Transport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[IgnoreDeprecations]
#[Group('legacy')]
final class Sms77TransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $from = null): Sms77Transport
    {
        return new Sms77Transport('apiKey', $from, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['sms77://gateway.sms77.io', self::createTransport()];
        yield ['sms77://gateway.sms77.io?from=TEST', self::createTransport(null, 'TEST')];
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

    public function testSendWithSuccessCodeReturnedAsString()
    {
        $response = new MockResponse(json_encode([
            'success' => '100',
            'messages' => [['id' => '1234567890']],
        ]));

        $transport = self::createTransport(new MockHttpClient($response));
        $sentMessage = $transport->send(new SmsMessage('0611223344', 'Hello!'));

        $this->assertSame('1234567890', $sentMessage->getMessageId());
    }

    public function testSendWithNoRecipientAcceptedThrows()
    {
        $response = new MockResponse(json_encode([
            'success' => '101',
            'messages' => [['id' => null, 'recipient' => '4917612345678', 'success' => false, 'error' => '101', 'error_text' => 'failed']],
        ]));

        $transport = self::createTransport(new MockHttpClient($response));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "101".');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }

    public function testSendWithSomeRecipientsAccepted()
    {
        $response = new MockResponse(json_encode([
            'success' => '101',
            'messages' => [
                ['id' => null, 'recipient' => '4917612345678', 'success' => false, 'error' => '101', 'error_text' => 'failed'],
                ['id' => '1234567890', 'recipient' => '4917687654321', 'success' => true, 'error' => null, 'error_text' => null],
            ],
        ]));

        $transport = self::createTransport(new MockHttpClient($response));
        $sentMessage = $transport->send(new SmsMessage('4917612345678,4917687654321', 'Hello!'));

        $this->assertSame('1234567890', $sentMessage->getMessageId());
    }

    public function testSendWithErrorCodeThrows()
    {
        $response = new MockResponse(json_encode(['success' => '900']));

        $transport = self::createTransport(new MockHttpClient($response));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "900".');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }
}
