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
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Discord\DiscordTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DiscordTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): DiscordTransport
    {
        return (new DiscordTransport('testToken', 'testWebhookId', $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public function testSendPreservesZeroContent()
    {
        $response = new MockResponse('', ['http_code' => 204]);
        $transport = self::createTransport(new MockHttpClient($response));

        $transport->send(new ChatMessage('0'));

        $this->assertJsonStringEqualsJsonString('{"content":"0"}', $response->getRequestOptions()['body']);
    }

    public static function toStringProvider(): iterable
    {
        yield ['discord://host.test?webhook_id=testWebhookId', self::createTransport()];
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

    public function testSendReportsNestedValidationErrors()
    {
        $error = ['message' => 'Invalid Form Body', 'errors' => ['content' => ['_errors' => [['message' => 'Content is too long.']]]]];
        $response = new MockResponse(json_encode($error), ['http_code' => 400]);
        $transport = self::createTransport(new MockHttpClient($response));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Content is too long.');

        $transport->send(new ChatMessage('testMessage'));
    }

    public function testSendWithErrorResponseThrows()
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['message' => 'testDescription', 'code' => 'testErrorCode']), ['http_code' => 400]));

        $transport = self::createTransport($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/testDescription.+testErrorCode/');

        $transport->send(new ChatMessage('testMessage'));
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new DiscordTransport('secretToken', 'testWebhookId', new MockHttpClient($response));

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
        yield 'HTML error page' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502])];
        yield 'empty error body' => [new MockResponse('', ['http_code' => 502])];
        yield 'error body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 502])];
    }
}
