<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Octopush\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Octopush\OctopushTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OctopushTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): OctopushTransport
    {
        return new OctopushTransport('userLogin', 'apiKey', 'from', 'type', $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['octopush://www.octopush-dm.com?from=from&type=type', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('33611223344', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testSend()
    {
        $client = new MockHttpClient(new MockResponse('{"error_code":"000","ticket":"api110000000021"}'));

        $sentMessage = self::createTransport($client)->send(new SmsMessage('33611223344', 'Hello!'));

        $this->assertSame('api110000000021', $sentMessage->getMessageId());
    }

    #[TestWith(['{"error_code":"101"}', 200, 'Unable to send the SMS: 101'])]
    #[TestWith(['', 200, 'Could not decode body to an array.'])]
    #[TestWith(['<html>Bad Gateway</html>', 502, 'Could not decode body to an array.'])]
    public function testSendWithErrorResponseThrowsTransportException(string $body, int $statusCode, string $expectedMessage)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::createTransport($client)->send(new SmsMessage('33611223344', 'Hello!'));
    }
}
