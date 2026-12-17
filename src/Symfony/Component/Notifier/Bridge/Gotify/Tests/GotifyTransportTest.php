<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Gotify\GotifyOptions;
use Symfony\Component\Notifier\Bridge\Gotify\GotifyTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 */
final class GotifyTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $path = null): GotifyTransport
    {
        return new GotifyTransport('testToken', $path, $client ?? new MockHttpClient())->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['gotify://host.test', self::createTransport()];
        yield ['gotify://host.test:8080', self::createTransport()->setPort(8080)];
        yield ['gotify://host.test/gotify', self::createTransport(null, '/gotify/')];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello!', 'World')];
        yield [new PushMessage('Hello!', 'World', new GotifyOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testSupportsRejectsForeignOptions()
    {
        $message = new PushMessage('Hello!', 'World', $this->createStub(MessageOptionsInterface::class));

        $this->assertFalse(self::createTransport()->supports($message));
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame('https://host.test/message', $url);
            $this->assertContains('X-Gotify-Key: testToken', $options['headers']);
            $this->assertJsonStringEqualsJsonString('{"title":"Hello!","message":"World"}', $options['body']);

            return new JsonMockResponse(['id' => 25, 'appid' => 5, 'title' => 'Hello!', 'message' => 'World', 'priority' => 0, 'date' => '2026-12-17T10:00:00Z']);
        });

        $sentMessage = self::createTransport($client)->send(new PushMessage('Hello!', 'World'));

        $this->assertSame('25', $sentMessage->getMessageId());
    }

    public function testSendWithOptions()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertJsonStringEqualsJsonString('{"title":"Hello!","message":"**World**","priority":8,"extras":{"client::display":{"contentType":"text/markdown"}}}', $options['body']);

            return new JsonMockResponse(['id' => 26]);
        });

        $options = new GotifyOptions()->priority(8)->contentType('text/markdown');
        $sentMessage = self::createTransport($client)->send(new PushMessage('Hello!', '**World**', $options));

        $this->assertSame('26', $sentMessage->getMessageId());
    }

    public function testSendUsesTheSubjectAsMessageWhenTheContentIsEmpty()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertJsonStringEqualsJsonString('{"message":"Hello!"}', $options['body']);

            return new JsonMockResponse(['id' => 27]);
        });

        self::createTransport($client)->send(new PushMessage('Hello!', ''));
    }

    public function testSendMapsTheImportanceOfTheNotificationToThePriority()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertJsonStringEqualsJsonString('{"title":"Hello!","message":"World","priority":10}', $options['body']);

            return new JsonMockResponse(['id' => 28]);
        });

        $notification = new Notification('Hello!')->content('World')->importance(Notification::IMPORTANCE_URGENT);
        self::createTransport($client)->send(PushMessage::fromNotification($notification));
    }

    public function testSendKeepsTheOptionsOfTheMessageOverTheImportanceOfTheNotification()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertJsonStringEqualsJsonString('{"title":"Hello!","message":"World","priority":1}', $options['body']);

            return new JsonMockResponse(['id' => 29]);
        });

        $message = PushMessage::fromNotification(new Notification('Hello!')->content('World'))->options(new GotifyOptions()->priority(1));
        self::createTransport($client)->send($message);
    }

    public function testSendWithForeignOptionsThrows()
    {
        $options = $this->createStub(MessageOptionsInterface::class);

        $this->expectException(UnsupportedOptionsException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" transport only supports instances of "%s" for options (instance of "%s" given).', GotifyTransport::class, GotifyOptions::class, get_debug_type($options)));

        self::createTransport()->send(new PushMessage('Hello!', 'World', $options));
    }

    #[DataProvider('errorResponseProvider')]
    public function testSendThrowsTransportExceptionOnErrorResponse(int $statusCode, string $body, string $expectedMessage)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::createTransport($client)->send(new PushMessage('Hello!', 'World'));
    }

    public static function errorResponseProvider(): iterable
    {
        yield 'error of the server' => [401, '{"error":"Unauthorized","errorCode":401,"errorDescription":"you need to provide a valid access token or user credentials to access this api"}', 'Unable to send the Gotify message (status code: 401): "you need to provide a valid access token or user credentials to access this api".'];
        yield 'error that is not JSON' => [502, '<html><body>502 Bad Gateway</body></html>', 'Unable to send the Gotify message (status code: 502).'];
        yield 'error without a readable description' => [500, '{"errorDescription":["unexpected"]}', 'Unable to send the Gotify message (status code: 500).'];
    }

    public function testSendThrowsTransportExceptionOnNonJsonSuccessfulResponse()
    {
        $client = new MockHttpClient(new MockResponse(''));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the Gotify message: the response contains no message ID.');

        self::createTransport($client)->send(new PushMessage('Hello!', 'World'));
    }

    #[DataProvider('networkErrorProvider')]
    public function testSendThrowsTransportExceptionOnNetworkError(MockResponse $response, string $expectedMessage)
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::createTransport(new MockHttpClient($response))->send(new PushMessage('Hello!', 'World'));
    }

    public static function networkErrorProvider(): iterable
    {
        yield 'no response' => [new MockResponse('', ['error' => 'Could not resolve host for "host.test".']), 'Could not reach the remote Gotify server.'];
        yield 'connection reset while reading the body' => [new MockResponse(['{"id":', new HttpClientTransportException('Connection reset')]), 'Could not read the response of the remote Gotify server.'];
    }
}
