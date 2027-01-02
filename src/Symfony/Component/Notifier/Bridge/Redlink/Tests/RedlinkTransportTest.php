<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Redlink\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Redlink\RedlinkOptions;
use Symfony\Component\Notifier\Bridge\Redlink\RedlinkTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class RedlinkTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): RedlinkTransport
    {
        return (new RedlinkTransport(
            'testApiToken',
            'testAppToken',
            'TEST',
            'v2.1',
            $client ?? new MockHttpClient()
        ))->setHost('api.redlink.pl');
    }

    public static function toStringProvider(): iterable
    {
        yield ['redlink://api.redlink.pl?from=TEST&version=v2.1', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+48123123123', 'Summary')];
        yield [new SmsMessage('+48123123123', 'Summary', '')];
        yield [new SmsMessage('+48123123123', 'Summary', 'customSender')];
        yield [new SmsMessage('+48123123123', 'Summary', '', (new RedlinkOptions())->externalId('aaa-aaa-aaa'))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hi!', 'Hello!')];
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendPreservesPercentSignsInProviderErrors()
    {
        $client = new MockHttpClient(new JsonMockResponse(['errors' => [['message' => 'Quota used: 100%']]], ['http_code' => 429]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Quota used: 100%');
        self::createTransport($client)->send(new SmsMessage('0611223344', 'Hello!'));
    }

    public function testMessageWithForeignOptionsIsNotSupported()
    {
        $this->assertFalse(self::createTransport()->supports(new SmsMessage('+48123123123', 'Summary', '', new TestOptions())));
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "<h1>Bad gateway</h1>". UniqId: ().');

        $transport->send(new SmsMessage('+48123123123', 'Summary'));
    }
}
