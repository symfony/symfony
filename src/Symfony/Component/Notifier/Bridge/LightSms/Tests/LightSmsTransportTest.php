<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\LightSms\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\LightSms\LightSmsTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class LightSmsTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): LightSmsTransport
    {
        return new LightSmsTransport('accountSid', 'authToken', 'from', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['lightsms://www.lightsms.com?from=from', self::createTransport()];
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

    #[DataProvider('provideResponsesWithoutErrorCode')]
    public function testSendFailsWhenTheResponseHasNoErrorCode(string $body)
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse($body)));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS.');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }

    public static function provideResponsesWithoutErrorCode(): iterable
    {
        yield 'empty object' => ['{}'];
        yield 'another phone number' => ['{"611223344":{"error":"0","id_sms":"42"}}'];
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new LightSmsTransport('secretLogin', 'secretPassword', 'from', new MockHttpClient($response));

        try {
            $transport->send(new SmsMessage('0611223344', 'testMessage'));
            $this->fail('The transport should have thrown.');
        } catch (TransportException $e) {
            do {
                $this->assertStringNotContainsString('secretLogin', $e->getMessage());
                $this->assertStringNotContainsString('signature', $e->getMessage());
            } while ($e = $e->getPrevious());
        }
    }

    public static function sendFailureProvider(): iterable
    {
        yield 'unreachable server' => [static function (string $method, string $url): MockResponse {
            return new MockResponse('', ['error' => \sprintf('Could not resolve host for "%s".', $url)]);
        }];
        yield 'HTML success page' => [new MockResponse('<html>OK</html>', ['http_code' => 200])];
        yield 'empty success body' => [new MockResponse('', ['http_code' => 200])];
        yield 'success body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 200])];
    }
}
