<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Matrix\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Matrix\MatrixOptions;
use Symfony\Component\Notifier\Bridge\Matrix\MatrixTransport;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MatrixTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?bool $ssl = false): MatrixTransport
    {
        return new MatrixTransport('apiKey', $ssl, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['matrix://', self::createTransport(null, true)];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '#testchannelalias:matrix.io', 'format' => 'org.matrix.custom.html']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testUnsupportedRecipients()
    {
        $transport = self::createTransport();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Only recipients starting with "!","@","#" are supported ("+" given).');
        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '+testchannelalias:matrix.io'])));
    }

    public function testUnsupportedMsgType()
    {
        $transport = self::createTransport();
        $this->expectException(LogicException::class);
        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '@user:matrix.io', 'msgtype' => 'm.anything'])));
    }

    #[DataProvider('provideRoomIds')]
    public function testSendPutsTheRoomIdInOnePathSegment(string $roomId, string $expectedUrlPrefix)
    {
        $requestedUrl = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new JsonMockResponse(['event_id' => '$143273582443PhrSn:example.org']);
        });
        $transport = self::createTransport($client)->setHost('host.test');

        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => $roomId, 'format' => 'org.matrix.custom.html'])));

        $this->assertStringStartsWith($expectedUrlPrefix, $requestedUrl);
    }

    public static function provideRoomIds(): iterable
    {
        yield ['!room:example.org', 'http://host.test/_matrix/client/v3/rooms/%21room%3Aexample.org/send/m.room.message/'];
        yield ['!room:example.org/state/m.room.power_levels#', 'http://host.test/_matrix/client/v3/rooms/%21room%3Aexample.org%2Fstate%2Fm.room.power_levels%23/send/m.room.message/'];
        yield ['!room:example.org/redact/$event:example.org/1?', 'http://host.test/_matrix/client/v3/rooms/%21room%3Aexample.org%2Fredact%2F%24event%3Aexample.org%2F1%3F/send/m.room.message/'];
    }

    public function testSendCreatesTheFirstDirectMessageRoom()
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $path = parse_url($url, \PHP_URL_PATH);
            $requests[] = [$method, $path, $options['body'] ?? ''];

            return match (true) {
                str_ends_with($path, '/account/whoami') => new JsonMockResponse(['user_id' => '@bot:example.org']),
                'GET' === $method => new JsonMockResponse(['errcode' => 'M_NOT_FOUND', 'error' => 'Account data not found.'], ['http_code' => 404]),
                str_ends_with($path, '/createRoom') => new JsonMockResponse(['room_id' => '!new:example.org']),
                str_ends_with($path, '/account_data/m.direct') => new JsonMockResponse([]),
                default => new JsonMockResponse(['event_id' => '$143273582443PhrSn:example.org']),
            };
        });
        $transport = self::createTransport($client)->setHost('host.test');

        $sentMessage = $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '@user:example.org', 'format' => 'org.matrix.custom.html'])));

        $this->assertSame('$143273582443PhrSn:example.org', $sentMessage->getMessageId());
        $this->assertContains(['PUT', '/_matrix/client/v3/user/%40bot%3Aexample.org/account_data/m.direct', '{"@user:example.org":["!new:example.org"]}'], $requests);
        $this->assertStringStartsWith('/_matrix/client/v3/rooms/%21new%3Aexample.org/send/m.room.message/', end($requests)[1]);
    }

    public function testSendWithoutFormat()
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body) {
            $body = $options['body'];

            return new JsonMockResponse(['event_id' => '$143273582443PhrSn:example.org']);
        });
        $transport = self::createTransport($client)->setHost('host.test');

        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '!room:example.org'])));

        $this->assertSame('{"recipient_id":"!room:example.org","msgtype":"m.text","body":"Hello!"}', $body);
    }

    public function testSendWhenTheServerCannotBeReached()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('', ['error' => 'Connection refused'])))->setHost('host.test');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not reach the Matrix server.');

        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '!room:example.org'])));
    }

    #[DataProvider('provideErrorResponses')]
    public function testSendWithErrorResponseThrows(MockResponse $response, string $expectedMessage)
    {
        $transport = self::createTransport(new MockHttpClient($response))->setHost('host.test');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '!room:example.org'])));
    }

    public static function provideErrorResponses(): iterable
    {
        yield 'forbidden' => [new JsonMockResponse(['errcode' => 'M_FORBIDDEN', 'error' => 'You are not invited to this room.'], ['http_code' => 403]), 'Error: Matrix responded with "You are not invited to this room. (M_FORBIDDEN)"'];
        yield 'expired token' => [new JsonMockResponse(['errcode' => 'M_UNKNOWN_TOKEN', 'error' => 'Invalid access token passed.'], ['http_code' => 401]), 'Error: Matrix responded with "Invalid access token passed. (M_UNKNOWN_TOKEN)"'];
        yield 'unknown room' => [new JsonMockResponse(['errcode' => 'M_NOT_FOUND', 'error' => 'Unknown room'], ['http_code' => 404]), 'Error: Matrix responded with "Unknown room (M_NOT_FOUND)"'];
        yield 'rate limit' => [new JsonMockResponse(['errcode' => 'M_LIMIT_EXCEEDED', 'error' => 'Too Many Requests', 'retry_after_ms' => 2000], ['http_code' => 429]), 'Error: Matrix responded with "Too Many Requests (M_LIMIT_EXCEEDED)"'];
        yield 'server error' => [new JsonMockResponse(['errcode' => 'M_UNKNOWN', 'error' => 'Internal server error'], ['http_code' => 500]), 'Error: Matrix responded with "Internal server error (M_UNKNOWN)"'];
        yield 'no error message' => [new JsonMockResponse(['errcode' => 'M_UNKNOWN'], ['http_code' => 500]), 'Error: Matrix responded with "unknown error (M_UNKNOWN)"'];
        yield 'proxy error' => [new MockResponse('<html><body>Bad Gateway</body></html>', ['http_code' => 502]), 'Error: Matrix responded with "unknown error (502)"'];
    }

    public function testSendToAnUnknownAliasThrows()
    {
        $transport = self::createTransport(new MockHttpClient(new JsonMockResponse(['errcode' => 'M_NOT_FOUND', 'error' => 'Room alias not found.'], ['http_code' => 404])))->setHost('host.test');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Error: Matrix responded with "Room alias not found. (M_NOT_FOUND)"');

        $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '#room:example.org'])));
    }

    public function testNoRoomIsCreatedWhenTheDirectChatsCannotBeRead()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['user_id' => '@bot:example.org']),
            new JsonMockResponse(['errcode' => 'M_LIMIT_EXCEEDED', 'error' => 'Too Many Requests'], ['http_code' => 429]),
        ]);
        $transport = self::createTransport($client)->setHost('host.test');

        try {
            $transport->send(new ChatMessage('Hello!', new MatrixOptions(['recipient_id' => '@user:example.org'])));
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame('Error: Matrix responded with "Too Many Requests (M_LIMIT_EXCEEDED)"', $e->getMessage());
        }

        $this->assertSame(2, $client->getRequestsCount());
    }
}
