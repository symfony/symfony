<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\ContactEveryone\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\ContactEveryone\ContactEveryoneOptions;
use Symfony\Component\Notifier\Bridge\ContactEveryone\ContactEveryoneTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ContactEveryoneTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): ContactEveryoneTransport
    {
        return new ContactEveryoneTransport('API_TOKEN', 'Symfony', 'Foo', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['contact-everyone://contact-everyone.orange-business.com?diffusionname=Symfony&category=Foo', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new SmsMessage('0611223344', 'Hello!', 'from', new ContactEveryoneOptions(['from' => 'foo']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendSuccessfully()
    {
        $messageId = bin2hex(random_bytes(7));
        $response = new MockResponse($messageId);
        $client = new MockHttpClient(static fn (): ResponseInterface => $response);

        $transport = $this->createTransport($client);

        $sentMessage = $transport->send(new SmsMessage('phone', 'testMessage'));

        $this->assertSame($messageId, $sentMessage->getMessageId());
    }

    public function testSmsMessageWithFrom()
    {
        $transport = $this->createTransport();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Notifier\Bridge\ContactEveryone\ContactEveryoneTransport" transport does not support "from" in "Symfony\Component\Notifier\Message\SmsMessage".');

        $transport->send(new SmsMessage('0600000000', 'test', 'foo'));
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new ContactEveryoneTransport('secretToken', 'Symfony', 'Foo', new MockHttpClient($response));

        try {
            $transport->send(new SmsMessage('0611223344', 'testMessage'));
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
        yield 'success body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 200])];
    }

    public function testSendMessageEqualToZero()
    {
        $query = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$query): JsonMockResponse {
            $query = $options['query'];

            return new JsonMockResponse([]);
        });

        self::createTransport($client)->send(new SmsMessage('+33612345678', '0'));

        $this->assertSame('0', $query['msg'] ?? null);
    }
}
