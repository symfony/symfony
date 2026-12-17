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
use Symfony\Component\Notifier\Bridge\Matrix\MatrixOptions;
use Symfony\Component\Notifier\Bridge\Matrix\MatrixTransport;
use Symfony\Component\Notifier\Exception\LogicException;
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
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): JsonMockResponse {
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
}
