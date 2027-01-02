<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Pushy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Pushy\PushyOptions;
use Symfony\Component\Notifier\Bridge\Pushy\PushyTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class PushyTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): PushyTransport
    {
        return new PushyTransport('apiKey', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['pushy://api.pushy.me', self::createTransport()];
    }

    public function testAcceptedPushyMessageWithoutResponseBuffering()
    {
        $response = new MockResponse('{"id":"123","success":true}');
        $transport = self::createTransport((new MockHttpClient($response))->withOptions(['buffer' => false]));

        $sent = $transport->send(new PushMessage('Title', 'Body', (new PushyOptions())->to('device')));

        $this->assertSame('123', $sent->getMessageId());
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello!', 'World')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendWithOptions()
    {
        $messageSubject = 'testMessageSubject';
        $messageContent = 'testMessageContent';

        $expectedBody = json_encode([
            'to' => 'device',
            'time_to_live' => 0,
            'mutable_content' => false,
            'data' => ['title' => $messageSubject, 'message' => $messageContent],
            'notification' => ['title' => $messageSubject, 'body' => $messageContent],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use (
            $expectedBody
        ): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.pushy.me/push?api_key=apiKey', $url);
            $this->assertSame($expectedBody, $options['body']);

            return new JsonMockResponse(['success' => true, 'id' => '123']);
        });
        $transport = self::createTransport($client);

        $options = new PushyOptions();
        $options->to('device')->ttl(0)->mutableContent(false);

        $sentMessage = $transport->send(new PushMessage($messageSubject, $messageContent, $options));

        $this->assertSame('123', $sentMessage->getMessageId());
    }

    public function testBodyOptionIsNotReplacedByTheContent()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame(['title' => 'Title', 'message' => 'Content'], $body['data']);
            $this->assertSame(['body' => 'Body', 'title' => 'Title'], $body['notification']);

            return new JsonMockResponse(['success' => true, 'id' => '123']);
        });

        self::createTransport($client)->send(new PushMessage('Title', 'Content', (new PushyOptions())->to('device')->body('Body')));
    }

    public function testSendWithNotification()
    {
        $messageSubject = 'testMessageSubject';
        $messageContent = 'testMessageContent';

        $options = new PushyOptions();
        $options->to('device');

        $notification = (new Notification($messageSubject))->content($messageContent);
        $pushMessage = PushMessage::fromNotification($notification);
        $pushMessage->options($options);

        $expectedBody = json_encode([
            'to' => 'device',
            'data' => ['title' => $messageSubject, 'message' => $messageContent],
            'notification' => ['title' => $messageSubject, 'body' => $messageContent],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use (
            $expectedBody
        ): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.pushy.me/push?api_key=apiKey', $url);
            $this->assertSame($expectedBody, $options['body']);

            return new JsonMockResponse(['success' => true, 'id' => '123']);
        });
        $transport = self::createTransport($client);

        $sentMessage = $transport->send($pushMessage);

        $this->assertSame('123', $sentMessage->getMessageId());
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new PushyTransport('secretApiKey', new MockHttpClient($response));

        try {
            $transport->send(new PushMessage('testMessageSubject', 'testMessageContent', (new PushyOptions())->to('device')));
            $this->fail('The transport should have thrown.');
        } catch (TransportException $e) {
            do {
                $this->assertStringNotContainsString('secretApiKey', $e->getMessage());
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
}
