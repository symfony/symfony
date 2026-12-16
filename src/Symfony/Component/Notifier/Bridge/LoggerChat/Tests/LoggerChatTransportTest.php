<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\LoggerChat\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Bridge\LoggerChat\LoggerChatTransportFactory;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport;
use Symfony\Component\Notifier\Transport\Dsn;

final class LoggerChatTransportTest extends TestCase
{
    public function testLogsChatMessage()
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('New Chat message for recipient: Oskar: Hello!');

        $options = $this->createStub(MessageOptionsInterface::class);
        $options->method('getRecipientId')->willReturn('Oskar');
        $factory = new LoggerChatTransportFactory($logger);
        $transport = (new Transport([$factory]))->fromString('logger://default');

        $this->assertSame('logger://default', (string) $transport);
        $this->assertFalse($factory->supports(new Dsn('mailer://default')));
        $this->assertFalse($transport->supports(new SmsMessage('0611223344', 'Hello!')));

        $transport->send(new ChatMessage('Hello!', $options));
    }
}
