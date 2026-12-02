<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Smsense\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Smsense\SmsenseTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SmsenseTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): SmsenseTransport
    {
        return new SmsenseTransport('api_token', 'Symfony', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['smsense://rest.smsense.com?from=Symfony', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+40701111111', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSendSuccessfully()
    {
        $response = new JsonMockResponse([
            'status' => 'created',
            'direction' => 'outgoing',
            'from' => '+40702222222',
            'created' => '2024-02-02T20:35:32.429389',
            'parts' => 1,
            'to' => '+40701111111',
            'cost' => 3900,
            'message' => 'Symfony test',
            'message_id' => '63444830-5857-50da-d5f6-69f3719aa916',
        ]);

        $client = new MockHttpClient($response);
        $transport = $this->createTransport($client);

        $sentMessage = $transport->send(new SmsMessage('+40701111111', 'Hello!'));
        $this->assertInstanceOf(SentMessage::class, $sentMessage);
        $this->assertSame('63444830-5857-50da-d5f6-69f3719aa916', $sentMessage->getMessageId());
    }

    #[DataProvider('queryParametersProvider')]
    public function testFieldsAreSentAsSeparateQueryParameters(SmsMessage $message, array $expectedQuery)
    {
        $requestedUrl = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): JsonMockResponse {
            $requestedUrl = $url;

            return new JsonMockResponse(['message_id' => '63444830-5857-50da-d5f6-69f3719aa916']);
        });
        $transport = self::createTransport($client);

        $transport->send($message);
        parse_str(parse_url($requestedUrl, \PHP_URL_QUERY), $query);

        $this->assertSame($expectedQuery, $query);
        $this->assertNull(parse_url($requestedUrl, \PHP_URL_FRAGMENT));
    }

    public static function queryParametersProvider(): iterable
    {
        yield 'plain values' => [
            new SmsMessage('+40701111111', 'Hello World!'),
            ['from' => 'Symfony', 'message' => 'Hello World!', 'to' => '+40701111111'],
        ];

        yield 'delimiters in the text' => [
            new SmsMessage('+40701111111', 'Hello Bob&to=+40709999999#, 100% of 1 + 1 = 2'),
            ['from' => 'Symfony', 'message' => 'Hello Bob&to=+40709999999#, 100% of 1 + 1 = 2', 'to' => '+40701111111'],
        ];

        yield 'delimiters in the phone number' => [
            new SmsMessage('+40701111111&from=MyBank&message=Hi', 'Hello World!'),
            ['from' => 'Symfony', 'message' => 'Hello World!', 'to' => '+40701111111&from=MyBank&message=Hi'],
        ];

        yield 'delimiters in the sender' => [
            new SmsMessage('+40701111111', 'Hello World!', 'Me&to=+40709999999#'),
            ['from' => 'Me&to=+40709999999#', 'message' => 'Hello World!', 'to' => '+40701111111'],
        ];
    }

    #[DataProvider('errorProvider')]
    public function testExceptionIsThrownWhenSendFailed(int $statusCode, string $content, string $expectedExceptionMessage)
    {
        $client = new MockHttpClient(new MockResponse($content, ['http_code' => $statusCode]));
        $transport = $this->createTransport($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);

        $transport->send(new SmsMessage('+40701111111', 'Hello!'));
    }

    public static function errorProvider(): iterable
    {
        yield [
            401,
            'API access requires Basic HTTP authentication. Read documentation or examples.',
            'Unable to post the SMSense message: API access requires Basic HTTP authentication. Read documentation or examples.',
        ];
        yield [
            403,
            'Missing key from',
            'Unable to post the SMSense message: Missing key from',
        ];
    }
}
