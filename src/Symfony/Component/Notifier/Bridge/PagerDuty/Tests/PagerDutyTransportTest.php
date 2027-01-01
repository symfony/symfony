<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\PagerDuty\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\PagerDuty\PagerDutyOptions;
use Symfony\Component\Notifier\Bridge\PagerDuty\PagerDutyTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class PagerDutyTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): PagerDutyTransport
    {
        return (new PagerDutyTransport('testToken', $client ?? new MockHttpClient()))->setHost('test.pagerduty.com');
    }

    public static function toStringProvider(): iterable
    {
        yield ['pagerduty://test.pagerduty.com', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Source', 'Summary')];
        yield [new PushMessage('Source', 'Summary', new PagerDutyOptions('e93facc04764012d7bfb002500d5d1a6', 'trigger', 'info'))];
        yield [new PushMessage('Source', 'Summary', new PagerDutyOptions('e93facc04764012d7bfb002500d5d1a6', 'acknowledge', 'info', ['dedup_key' => 'srv01/test']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendWithErrorResponseThrows()
    {
        $body = '{"status":"invalid event","message":"Event object is invalid","errors":["Length of \'routing_key\' is incorrect (should be 32 characters)"]}';
        $transport = self::createTransport(new MockHttpClient(new MockResponse($body, ['http_code' => 400])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to post the PagerDuty message: "'.$body.'".');

        $transport->send(new PushMessage('Source', 'Summary'));
    }

    public function testSendNotificationWithoutContent()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('Backup failed', json_decode($options['body'], true)['payload']['summary']);

            return new MockResponse('{"status":"success","message":"Event processed","dedup_key":"srv01"}', ['http_code' => 202]);
        });

        $message = PushMessage::fromNotification(new Notification('Backup failed'));
        $message->options(new PagerDutyOptions('e93facc04764012d7bfb002500d5d1a6', 'trigger', 'info'));

        $this->assertSame('srv01', self::createTransport($client)->send($message)->getMessageId());
    }
}
