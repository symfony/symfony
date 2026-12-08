<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Trello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Trello\TrelloOptions;
use Symfony\Component\Notifier\Bridge\Trello\TrelloTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\DesktopMessage;
use Symfony\Component\Notifier\Message\NullMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 */
final class TrelloTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $idList = null, ?string $host = null): TrelloTransport
    {
        return new TrelloTransport('api_key', 'token', $idList, $client ?? new MockHttpClient())->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield 'No list ID.' => [
            'trello://api.trello.com',
            self::createTransport(),
        ];

        yield 'Provided list ID.' => [
            'trello://api.trello.com?id_list=a1b2c3',
            self::createTransport(null, 'a1b2c3'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new TrelloOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new DesktopMessage('Foo', 'Bar')];
        yield [new DummyMessage()];
        yield [new NullMessage(new DummyMessage())];
        yield [new PushMessage('Foo', 'Bar')];
        yield [new SmsMessage('Foo', 'Bar')];
    }

    #[DataProvider('messageProvider')]
    public function testSend(ChatMessage $message, array $expectedBody)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedBody) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.trello.com/1/cards', $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: OAuth oauth_consumer_key="api_key", oauth_token="token"', $headers);
            $this->assertContains('Accept: application/json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);

            $actualBody = json_decode($options['body'], true);

            $keys = ['name', 'desc', 'pos', 'due', 'start', 'dueComplete', 'idList', 'idMembers', 'idLabels', 'urlSource', 'idCardSource', 'keepFromSource', 'address', 'locationName', 'coordinates', 'cardRole'];
            foreach ($keys as $key) {
                \array_key_exists($key, $expectedBody)
                    ? $this->assertSame($expectedBody[$key], $actualBody[$key])
                    : $this->assertArrayNotHasKey($key, $actualBody);
            }

            return new MockResponse('{"id":"d4e5f6"}', ['http_code' => 200]);
        });

        $transport = $this->createTransport($client, 'a1b2c3');
        $sentMessage = $transport->send($message);

        $this->assertSame('d4e5f6', $sentMessage->getMessageId());
    }

    public static function messageProvider(): iterable
    {
        yield 'Message options: all with the list ID.' => [
            new ChatMessage('Foo', new TrelloOptions()
                ->name('A')
                ->desc('B')
                ->pos('C')
                ->due('D')
                ->start('E')
                ->dueComplete(false)
                ->idList('F')
                ->idMembers(['G'])
                ->idLabels(['H'])
                ->urlSource('I')
                ->idCardSource('L')
                ->keepFromSource('M')
                ->address('N')
                ->locationName('O')
                ->coordinates('P')
                ->cardRole('Q'),
            ),
            [
                'name' => 'A',
                'desc' => 'B',
                'pos' => 'C',
                'due' => 'D',
                'start' => 'E',
                'dueComplete' => false,
                'idList' => 'F',
                'idMembers' => ['G'],
                'idLabels' => ['H'],
                'urlSource' => 'I',
                'idCardSource' => 'L',
                'keepFromSource' => 'M',
                'address' => 'N',
                'locationName' => 'O',
                'coordinates' => 'P',
                'cardRole' => 'Q',
            ],
        ];

        yield 'DSN query parameters: list ID. Message: name. Message options: position as an integer.' => [
            new ChatMessage('Foo', new TrelloOptions()
                ->pos(1),
            ),
            [
                'idList' => 'a1b2c3',
                'name' => 'Foo',
                'pos' => 1,
            ],
        ];

        yield 'DSN query parameters: list ID. Message: name. Message options: empty.' => [
            new ChatMessage('Foo', new TrelloOptions()),
            [
                'idList' => 'a1b2c3',
                'name' => 'Foo',
            ],
        ];

        yield 'DSN query parameters: list ID. Message: name. Message options: none.' => [
            new ChatMessage('Foo'),
            [
                'idList' => 'a1b2c3',
                'name' => 'Foo',
            ],
        ];

        yield 'DSN query parameters: list ID. Notification: name and description.' => [
            ChatMessage::fromNotification(new Notification('Bar', ['chat/trello'])->content('Baz')),
            [
                'idList' => 'a1b2c3',
                'name' => 'Bar',
                'desc' => 'Baz',
            ],
        ];

        yield 'DSN query parameters: list ID. Notification: name and description. Message options: label IDs.' => [
            ChatMessage::fromNotification(new Notification('Bar', ['chat/trello'])->content('Baz'))->options(new TrelloOptions()->idLabels(['Qux'])),
            [
                'idList' => 'a1b2c3',
                'name' => 'Bar',
                'desc' => 'Baz',
                'idLabels' => ['Qux'],
            ],
        ];

        yield 'DSN query parameters: list ID. Notification: name and description. Message options: description.' => [
            ChatMessage::fromNotification(new Notification('Bar', ['chat/trello'])->content('Baz'))->options(new TrelloOptions()->desc('Qux')),
            [
                'idList' => 'a1b2c3',
                'name' => 'Bar',
                'desc' => 'Qux',
            ],
        ];
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, string $errorMessage, string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));
        $transport = $this->createTransport($client, 'a1b2c3');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send(new ChatMessage('Foo'));
    }

    public static function errorProvider(): iterable
    {
        yield [400, 'Unable to create the Trello card (status code: 400): "invalid value for idList".', 'invalid value for idList'];
        yield [400, 'Unable to create the Trello card (status code: 400): "invalid value for name" (error code: "BAD_REQUEST_ERROR").', '{"message":"invalid value for name","error":"BAD_REQUEST_ERROR"}'];
        yield [400, 'Unable to create the Trello card (status code: 400): "foo".', '{"message":"foo"}'];
        yield [401, 'Unable to create the Trello card (status code: 401): "invalid key".', 'invalid key'];
        yield [401, 'Unable to create the Trello card (status code: 401): "invalid token".', "invalid token\n"];
        yield [429, 'Unable to create the Trello card (status code: 429): "Rate limit exceeded" (error code: "API_TOKEN_LIMIT_EXCEEDED").', '{"error":"API_TOKEN_LIMIT_EXCEEDED","message":"Rate limit exceeded"}'];
        yield [500, 'Unable to create the Trello card (status code: 500).', ''];
        yield [500, 'Unable to create the Trello card (status code: 500).', '{"message":["foo"]}'];
        yield [200, 'Unable to create the Trello card: the response contains no card ID.', '{}'];
        yield [200, 'Unable to create the Trello card: the response contains no card ID.', 'not json'];
    }

    public function testSendWithUnreachableServerThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));
        $transport = $this->createTransport($client, 'a1b2c3');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote Trello server.');

        $transport->send(new ChatMessage('Foo'));
    }

    public function testSendWithForeignOptionsThrows()
    {
        $transport = $this->createTransport(new MockHttpClient(), 'a1b2c3');

        $this->expectException(UnsupportedOptionsException::class);

        $transport->send(new ChatMessage('Foo', new TestOptions(['icon_emoji' => ':fire:'])));
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendWithoutIdListThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), $defaults['id_list']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        $errorMessage = \sprintf('The "%s" transport requires either the DSN "id_list" query parameter or the "%s" message options "idList".', TrelloTransport::class, TrelloOptions::class);
        yield [$errorMessage, ['id_list' => ''], new ChatMessage('Foo')];
        yield [$errorMessage, ['id_list' => null], new ChatMessage('Foo')];
        yield [$errorMessage, ['id_list' => null], new ChatMessage('Foo', new TrelloOptions())];
        yield [$errorMessage, ['id_list' => null], new ChatMessage('Foo', new TrelloOptions()->idList(''))];
        yield [$errorMessage, ['id_list' => null], ChatMessage::fromNotification(new Notification('Bar'))];
    }
}
