<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Logger\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Notifier\Bridge\Logger\LoggerTransport;
use Symfony\Component\Notifier\Bridge\Logger\LoggerTransportFactory;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Transport;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class LoggerTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): LoggerTransport
    {
        return new LoggerTransport(new NullLogger());
    }

    public static function toStringProvider(): iterable
    {
        yield ['logger://default', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new SmsMessage('0611223344', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello!', 'World')];
    }

    public static function messageProvider(): iterable
    {
        yield 'chat without recipient' => [new ChatMessage('Hello!'), 'New Chat message without specified recipient!: Hello!'];
        yield 'sms' => [new SmsMessage('0611223344', 'Hello!'), 'New SMS on phone number: 0611223344: Hello!'];
    }

    #[DataProvider('messageProvider')]
    public function testLogsMessage(MessageInterface $message, string $expectedLog)
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($expectedLog);

        $transport = (new Transport([new LoggerTransportFactory($logger)]))->fromString('logger://default');

        $transport->send($message);
    }

    public function testLogsChatMessageRecipient()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('New Chat message for recipient: Oskar: Hello!');

        $options = $this->createStub(MessageOptionsInterface::class);
        $options->method('getRecipientId')->willReturn('Oskar');

        (new LoggerTransport($logger))->send(new ChatMessage('Hello!', $options));
    }
}
