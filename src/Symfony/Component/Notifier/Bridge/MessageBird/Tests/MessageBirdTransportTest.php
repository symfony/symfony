<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\MessageBird\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\MessageBird\MessageBirdOptions;
use Symfony\Component\Notifier\Bridge\MessageBird\MessageBirdTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MessageBirdTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): MessageBirdTransport
    {
        return new MessageBirdTransport('token', 'from', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['messagebird://rest.messagebird.com?from=from', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new SmsMessage('0611223344', 'Hello!', 'from', new MessageBirdOptions(['from' => 'foo']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testImmediateDeliveryFailure()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'id' => 'abc',
            'recipients' => ['totalCount' => 1, 'totalDeliveryFailedCount' => 1],
        ], ['http_code' => 201]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to deliver the SMS.');

        self::createTransport($client)->send(new SmsMessage('0611223344', 'Hello!'));
    }

    public function testPartialDeliveryFailureIsNotReportedAsAFailure()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'id' => 'abc',
            'recipients' => ['totalCount' => 3, 'totalDeliveryFailedCount' => 1],
        ], ['http_code' => 201]));

        $sentMessage = self::createTransport($client)->send(new SmsMessage('0611223344', 'Hello!', '', (new MessageBirdOptions())->groupIds(['group'])));

        $this->assertSame('abc', $sentMessage->getMessageId());
    }

    public function testSendKeepsZeroOptionValues()
    {
        $requestBody = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestBody) {
            parse_str($options['body'], $requestBody);

            return new JsonMockResponse(['id' => 'abc'], ['http_code' => 201]);
        });

        $options = (new MessageBirdOptions())->mClass(0);

        self::createTransport($client)->send(new SmsMessage('0611223344', 'Hello!', 'from', $options));

        $this->assertSame('0', $requestBody['mClass']);
    }

    #[TestWith([null, 'auto'])]
    #[TestWith(['plain', 'plain'])]
    public function testDataCodingIsDetectedByDefault(?string $dataCoding, string $expectedDataCoding)
    {
        $requestBody = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestBody) {
            parse_str($options['body'], $requestBody);

            return new JsonMockResponse(['id' => 'abc'], ['http_code' => 201]);
        });

        $options = new MessageBirdOptions();
        if (null !== $dataCoding) {
            $options->dataCoding($dataCoding);
        }

        self::createTransport($client)->send(new SmsMessage('0611223344', 'Привет', 'from', $options));

        $this->assertSame($expectedDataCoding, $requestBody['datacoding']);
    }

    public function testSendWithErrorWithoutDescription()
    {
        $client = new MockHttpClient(new JsonMockResponse(['errors' => [['code' => 9]]], ['http_code' => 422]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: Unknown reason');

        self::createTransport($client)->send(new SmsMessage('0611223344', 'Hello!'));
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: <h1>Bad gateway</h1>');

        $transport->send(new SmsMessage('0611223344', 'Hello!'));
    }
}
