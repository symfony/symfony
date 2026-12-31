<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Expo\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Notifier\Bridge\Expo\ExpoOptions;
use Symfony\Component\Notifier\Bridge\Expo\ExpoTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Imad ZAIRIG <https://github.com/zairigimad>
 */
final class ExpoTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): ExpoTransport
    {
        return new ExpoTransport('token', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['expo://exp.host/--/api/v2/push/send', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello!', 'Symfony Notifier')];
        yield [new PushMessage('Hello!', 'Symfony Notifier', new ExpoOptions('ExponentPushToken[xxx]'))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0670802161', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testMessageWithForeignOptionsIsNotSupported()
    {
        $this->assertFalse(self::createTransport()->supports(new PushMessage('Hello!', 'Symfony Notifier', new TestOptions())));
    }

    public function testSendWithOtherErrorKeepsTheRecipient()
    {
        $client = new MockHttpClient(new JsonMockResponse(['data' => [
            'status' => 'error',
            'message' => 'Too many messages were sent to "ExponentPushToken[xxx]"',
            'details' => ['error' => 'MessageRateExceeded'],
        ]]));

        try {
            self::createTransport($client)->send(new PushMessage('Hello!', 'Symfony Notifier', new ExpoOptions('ExponentPushToken[xxx]')));
            $this->fail('The message should not have been sent.');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(UnregisteredRecipientException::class, $e);
        }
    }

    public function testSendToUnregisteredRecipient()
    {
        $client = new MockHttpClient(new JsonMockResponse(['data' => [
            'status' => 'error',
            'message' => '"ExponentPushToken[xxx]" is not a registered push notification recipient',
            'details' => ['error' => 'DeviceNotRegistered'],
        ]]));

        $this->expectException(UnregisteredRecipientException::class);
        $this->expectExceptionMessage('Unable to post the Expo message: ""ExponentPushToken[xxx]" is not a registered push notification recipient" (DeviceNotRegistered)');

        self::createTransport($client)->send(new PushMessage('Hello!', 'Symfony Notifier', new ExpoOptions('ExponentPushToken[xxx]')));
    }

    public function testSendKeepsZeroValuedOptions()
    {
        $requestBody = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestBody) {
            $requestBody = json_decode($options['body'], true);

            return new JsonMockResponse(['data' => ['status' => 'ok', 'id' => 'abc']]);
        });

        $options = (new ExpoOptions('ExponentPushToken[xxx]'))->badge(0)->ttl(0);

        self::createTransport($client)->send(new PushMessage('Hello!', 'Symfony Notifier', $options));

        $this->assertSame(0, $requestBody['badge']);
        $this->assertSame(0, $requestBody['ttl']);
    }

    public function testSendKeepsTitleAndBodyOptions()
    {
        $requestBody = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestBody) {
            $requestBody = json_decode($options['body'], true);

            return new JsonMockResponse(['data' => ['status' => 'ok', 'id' => 'abc']]);
        });
        $transport = self::createTransport($client);

        $transport->send(new PushMessage('Hello!', 'Symfony Notifier', new ExpoOptions('ExponentPushToken[xxx]')));

        $this->assertSame('Hello!', $requestBody['title']);
        $this->assertSame('Symfony Notifier', $requestBody['body']);

        $transport->send(new PushMessage('Hello!', 'Symfony Notifier', (new ExpoOptions('ExponentPushToken[xxx]'))->title('Title option')->body('Body option')));

        $this->assertSame('Title option', $requestBody['title']);
        $this->assertSame('Body option', $requestBody['body']);
    }
}
