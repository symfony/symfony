<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Zendesk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Zendesk\ZendeskOptions;
use Symfony\Component\Notifier\Bridge\Zendesk\ZendeskTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ZendeskTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): ZendeskTransport
    {
        return (new ZendeskTransport('testEmail', 'testToken', $client ?? new MockHttpClient()))->setHost('test.zendesk.com');
    }

    public static function toStringProvider(): iterable
    {
        yield ['zendesk://test.zendesk.com', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new ChatMessage('Hello!', new ZendeskOptions('urgent'))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
    }

    #[DataProvider('errorResponseProvider')]
    public function testSendWithErrorResponseThrows(string $body, int $statusCode, string $expectedError)
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage(\sprintf('Unable to post the Zendesk message: "%s".', $expectedError));

        $transport->send(new ChatMessage('Hello!'));
    }

    public static function errorResponseProvider(): iterable
    {
        yield 'error as a string' => ['{"error":"RecordInvalid","description":"RecordValidation errors"}', 422, 'RecordInvalid'];
        yield 'error as an object' => ['{"error":{"title":"Forbidden","message":"You do not have access"}}', 403, 'Forbidden | You do not have access'];
        yield 'JSON without error' => ['{"message":"Something went wrong"}', 500, '{"message":"Something went wrong"}'];
        yield 'plain text' => ['Too many requests', 429, 'Too many requests'];
        yield 'empty body' => ['', 503, ''];
    }
}
