<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\RocketChat\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\RocketChat\RocketChatTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class RocketChatTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $channel = null): RocketChatTransport
    {
        return new RocketChatTransport('testAccessToken', $channel, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['rocketchat://rocketchat.com', self::createTransport()];
        yield ['rocketchat://rocketchat.com?channel=testChannel', self::createTransport(null, 'testChannel')];
    }

    public function testAcceptedRocketChatMessageWithoutResponseBuffering()
    {
        $response = new MockResponse('{"success":true,"message":{"_id":"123"}}');
        $transport = self::createTransport((new MockHttpClient($response))->withOptions(['buffer' => false]));

        $sent = $transport->send(new ChatMessage('Hello'));

        $this->assertSame('123', $sent->getMessageId());
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new RocketChatTransport('secretToken', 'testChannel', new MockHttpClient($response));

        try {
            $transport->send(new ChatMessage('testMessage'));
            $this->fail('The transport should have thrown.');
        } catch (TransportException $e) {
            do {
                $this->assertStringNotContainsString('secretToken', $e->getMessage());
            } while ($e = $e->getPrevious());
        }
    }

    public static function sendFailureProvider(): iterable
    {
        yield 'unreachable server' => [static fn (string $method, string $url): MockResponse => new MockResponse('', ['error' => \sprintf('Could not resolve host for "%s".', $url)])];
        yield 'error body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 502])];
        yield 'HTML success page' => [new MockResponse('<html>OK</html>', ['http_code' => 200])];
        yield 'empty success body' => [new MockResponse('', ['http_code' => 200])];
        yield 'success body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 200])];
    }

    public function testSendMessageEqualToZero()
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = json_decode($options['body'], true);

            return new JsonMockResponse(['success' => true]);
        });

        self::createTransport($client)->send(new ChatMessage('0'));

        $this->assertSame('0', $body['text'] ?? null);
    }
}
