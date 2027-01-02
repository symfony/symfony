<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Bandwidth\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Bandwidth\BandwidthOptions;
use Symfony\Component\Notifier\Bridge\Bandwidth\BandwidthTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class BandwidthTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, string $from = 'from'): BandwidthTransport
    {
        return new BandwidthTransport('username', 'password', $from, 'account_id', 'application_id', 'priority', $client ?? new MockHttpClient());
    }

    public static function invalidFromProvider(): iterable
    {
        yield 'no zero at start if phone number' => ['+0'];
        yield 'phone number too short' => ['+1'];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new SmsMessage('0611223344', 'Hello!', 'from', new BandwidthOptions(['from' => 'from']))];
    }

    #[DataProvider('invalidFromProvider')]
    public function testInvalidArgumentExceptionIsThrownIfFromIsInvalid(string $from)
    {
        $transport = $this->createTransport(null, $from);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "From" number "%s" is not a valid phone number. The number must be in E.164 format.', $from));

        $transport->send(new SmsMessage('+33612345678', 'Hello!'));
    }

    #[DataProvider('validFromProvider')]
    public function testNoInvalidArgumentExceptionIsThrownIfFromIsValid(string $from)
    {
        $message = new SmsMessage('+33612345678', 'Hello!');
        $client = new MockHttpClient(static function (string $method, string $url): ResponseInterface {
            self::assertSame('POST', $method);
            self::assertSame('https://messaging.bandwidth.com/api/v2/users/account_id/messages', $url);

            return new MockResponse(json_encode(['id' => 'foo']), ['http_code' => 202]);
        });
        $transport = $this->createTransport($client, $from);
        $sentMessage = $transport->send($message);
        self::assertSame('foo', $sentMessage->getMessageId());
    }

    #[DataProvider('provideAccountIds')]
    public function testSendPutsTheAccountIdInOnePathSegment(string $accountId, string $expectedUrl)
    {
        $requestedUrl = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): ResponseInterface {
            $requestedUrl = $url;

            return new MockResponse(json_encode(['id' => 'foo']), ['http_code' => 202]);
        });
        $transport = self::createTransport($client, '+11');
        $options = (new BandwidthOptions())->accountId($accountId);

        $transport->send(new SmsMessage('+33612345678', 'Hello!', '', $options));

        $this->assertSame($expectedUrl, $requestedUrl);
    }

    public static function provideAccountIds(): iterable
    {
        yield ['9900000', 'https://messaging.bandwidth.com/api/v2/users/9900000/messages'];
        yield ['../../x#', 'https://messaging.bandwidth.com/api/v2/users/..%2F..%2Fx%23/messages'];
        yield ['9900000/media?', 'https://messaging.bandwidth.com/api/v2/users/9900000%2Fmedia%3F/messages'];
    }

    #[DataProvider('provideDotSegments')]
    public function testSendThrowsWhenTheAccountIdIsADotSegment(string $accountId)
    {
        $transport = self::createTransport(null, '+11');
        $options = (new BandwidthOptions())->accountId($accountId);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" is not a valid account id.', $accountId));

        $transport->send(new SmsMessage('+33612345678', 'Hello!', '', $options));
    }

    public static function provideDotSegments(): iterable
    {
        yield ['.'];
        yield ['..'];
    }

    public static function toStringProvider(): iterable
    {
        yield ['bandwidth://messaging.bandwidth.com?from=from&account_id=account_id&application_id=application_id&priority=priority', self::createTransport()];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public static function validFromProvider(): iterable
    {
        yield ['+11'];
        yield ['+112'];
        yield ['+1123'];
        yield ['+11234'];
        yield ['+112345'];
        yield ['+1123456'];
        yield ['+11234567'];
        yield ['+112345678'];
        yield ['+1123456789'];
        yield ['+11234567891'];
        yield ['+112345678912'];
        yield ['+1123456789123'];
        yield ['+11234567891234'];
        yield ['+112345678912345'];
    }

    public function testSendMessageEqualToZero()
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = json_decode($options['body'], true);

            return new JsonMockResponse(['id' => '1'], ['http_code' => 202]);
        });

        self::createTransport($client, '+33612345679')->send(new SmsMessage('+33612345678', '0'));

        $this->assertSame('0', $body['text'] ?? null);
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])), '+33612345678');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS - "502" - "<h1>Bad gateway</h1>".');

        $transport->send(new SmsMessage('+33611223344', 'Hello!'));
    }
}
