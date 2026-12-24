<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Discord\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Notifier\Bridge\Discord\DiscordBotTransport;
use Symfony\Component\Notifier\Bridge\Discord\DiscordOptions;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DiscordBotTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): DiscordBotTransport
    {
        return (new DiscordBotTransport('testToken', $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public function testSendPreservesZeroContent()
    {
        $response = new JsonMockResponse([]);
        $transport = self::createTransport(new MockHttpClient($response));

        $transport->send(new ChatMessage('0', (new DiscordOptions())->recipient('channel_id')));

        $this->assertJsonStringEqualsJsonString('{"content":"0"}', $response->getRequestOptions()['body']);
    }

    public static function toStringProvider(): iterable
    {
        yield ['discord+bot://host.test', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!', new DiscordOptions(['recipient_id' => 'channel_id']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendThrowsWithoutRecipientId()
    {
        $transport = self::createTransport();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Missing configured recipient id on Discord message.');

        $transport->send(new ChatMessage('testMessage'));
    }

    public function testSendReportsNestedValidationErrors()
    {
        $error = ['message' => 'Invalid Form Body', 'errors' => ['content' => ['_errors' => [['message' => 'Content is too long.']]]]];
        $response = new JsonMockResponse($error, ['http_code' => 400]);
        $transport = self::createTransport(new MockHttpClient($response));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Content is too long.');

        $transport->send(new ChatMessage('testMessage', (new DiscordOptions())->recipient('channel_id')));
    }

    public function testSendWithErrorResponseThrows()
    {
        $response = new JsonMockResponse(
            ['message' => 'testDescription', 'code' => 'testErrorCode'],
            ['http_code' => 400],
        );

        $client = new MockHttpClient($response);

        $transport = self::createTransport($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/testDescription.+testErrorCode/');

        $transport->send(new ChatMessage('testMessage', (new DiscordOptions())->recipient('channel_id')));
    }

    #[DataProvider('provideRecipientIds')]
    public function testSendPutsTheRecipientIdInOnePathSegment(string $recipientId, string $expectedUrl)
    {
        $requestedUrl = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new JsonMockResponse(['id' => '1']);
        });
        $transport = self::createTransport($client);

        $transport->send(new ChatMessage('testMessage', (new DiscordOptions())->recipient($recipientId)));

        $this->assertSame($expectedUrl, $requestedUrl);
    }

    public static function provideRecipientIds(): iterable
    {
        yield ['1234567890', 'https://host.test/api/channels/1234567890/messages'];
        yield ['../guilds/1111/prune#', 'https://host.test/api/channels/..%2Fguilds%2F1111%2Fprune%23/messages'];
        yield ['1234567890/invites?', 'https://host.test/api/channels/1234567890%2Finvites%3F/messages'];
    }

    #[DataProvider('provideDotSegments')]
    public function testSendThrowsWhenTheRecipientIdIsADotSegment(string $recipientId)
    {
        $transport = self::createTransport();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a valid recipient id');

        $transport->send(new ChatMessage('testMessage', (new DiscordOptions())->recipient($recipientId)));
    }

    public static function provideDotSegments(): iterable
    {
        yield ['.'];
        yield ['..'];
    }
}
