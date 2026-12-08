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

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\LightSms\LightSmsTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Component\Notifier\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class LightSmsTransportTest extends TransportTestCase
{
    /**
     * @return LightSmsTransport
     */
    public static function createTransport(?HttpClientInterface $client = null): TransportInterface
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

    /**
     * @dataProvider sendFailureProvider
     */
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
            return new MockResponse('', ['error' => sprintf('Could not resolve host for "%s".', $url)]);
        }];
        yield 'HTML success page' => [new MockResponse('<html>OK</html>', ['http_code' => 200])];
        yield 'empty success body' => [new MockResponse('', ['http_code' => 200])];
        yield 'success body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 200])];
    }
}
