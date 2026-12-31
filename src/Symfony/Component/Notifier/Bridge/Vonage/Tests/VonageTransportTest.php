<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Vonage\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Notifier\Bridge\Vonage\VonageTransport;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Component\Notifier\Transport\FailoverTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class VonageTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): VonageTransport
    {
        return new VonageTransport('apiKey', 'apiSecret', 'sender', $client ?? new MockHttpClient());
    }

    public function testHttpErrorWithoutMessagesTriggersFailover()
    {
        $primary = self::createTransport(new MockHttpClient(new JsonMockResponse(['title' => 'Service unavailable'], ['http_code' => 503])));
        $fallback = self::createTransport(new MockHttpClient(new JsonMockResponse(['messages' => [['status' => '0', 'message-id' => 'fallback']]])));
        $transport = new FailoverTransport([$primary, $fallback]);

        $this->assertSame('fallback', $transport->send(new SmsMessage('0611223344', 'Hello'))->getMessageId());
    }

    public function testAcceptedSmsWithAnUnbufferedResponse()
    {
        $response = new JsonMockResponse(['messages' => [['status' => '0', 'message-id' => '123']]]);
        $transport = self::createTransport((new MockHttpClient($response))->withOptions(['buffer' => false]));

        $sent = $transport->send(new SmsMessage('0611223344', 'Hello'));

        $this->assertSame('123', $sent->getMessageId());
    }

    #[TestWith(['Señor [Müller], it costs 5 €', 'text'])]
    #[TestWith(['Привет', 'unicode'])]
    #[TestWith(['Hello 👋', 'unicode'])]
    public function testTypeDependsOnTheCharacters(string $text, string $expectedType)
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            parse_str($options['body'], $body);

            return new JsonMockResponse(['messages' => [['status' => '0', 'message-id' => '123']]]);
        });

        self::createTransport($client)->send(new SmsMessage('0611223344', $text));

        $this->assertSame($text, $body['text']);
        $this->assertSame($expectedType, $body['type']);
    }

    public static function toStringProvider(): iterable
    {
        yield ['vonage://rest.nexmo.com?from=sender', self::createTransport()];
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
}
