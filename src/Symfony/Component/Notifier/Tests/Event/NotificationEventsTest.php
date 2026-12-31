<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Event;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Notifier\EventListener\NotificationLoggerListener;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Messenger\MessageHandler;
use Symfony\Component\Notifier\Texter;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Component\Notifier\Transport\NullTransport;
use Symfony\Component\Notifier\Transport\TransportInterface;

class NotificationEventsTest extends TestCase
{
    private EventDispatcher $dispatcher;
    private NotificationLoggerListener $logger;

    protected function setUp(): void
    {
        $this->logger = new NotificationLoggerListener();
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber($this->logger);
    }

    public function testMessagesSentThroughASynchronousBusAreReportedOnce()
    {
        $transport = $this->createTransport();
        $texter = new Texter($transport, $this->createSynchronousBus($transport), $this->dispatcher);
        $texter->send($first = new SmsMessage('+33612345678', 'First'));
        $texter->send($second = new SmsMessage('+33612345678', 'Second'));

        $this->assertCount(4, $this->logger->getEvents()->getEvents());
        $this->assertSame([$first, $second], $this->logger->getEvents()->getMessages());
    }

    public function testMessageSentTwiceThroughASynchronousBusIsReportedTwice()
    {
        $transport = $this->createTransport();
        $texter = new Texter($transport, $this->createSynchronousBus($transport), $this->dispatcher);
        $texter->send($message = new SmsMessage('+33612345678', 'Hello'));
        $texter->send($message);

        $this->assertSame([$message, $message], $this->logger->getEvents()->getMessages());
    }

    public function testMessageSentByTheNullTransportIsReportedOnce()
    {
        $transport = new NullTransport($this->dispatcher);
        $texter = new Texter($transport, $this->createSynchronousBus($transport), $this->dispatcher);
        $texter->send($message = new SmsMessage('+33612345678', 'Hello'));

        $this->assertCount(2, $this->logger->getEvents()->getEvents());
        $this->assertSame([$message], $this->logger->getEvents()->getMessages());
    }

    public function testMessageLeftInTheQueueIsReportedWhenAnotherOneIsSentLater()
    {
        $transport = $this->createTransport();
        $texter = new Texter($transport, new MessageBus(), $this->dispatcher);
        $texter->send($queued = new SmsMessage('+33612345678', 'Queued'));
        $transport->send($sent = new ChatMessage('Sent'));

        $this->assertSame([$queued, $sent], $this->logger->getEvents()->getMessages());
    }

    private function createTransport(): TransportInterface
    {
        return new class(null, $this->dispatcher) extends AbstractTransport {
            public function __toString(): string
            {
                return 'test';
            }

            public function supports(MessageInterface $message): bool
            {
                return true;
            }

            protected function doSend(MessageInterface $message): SentMessage
            {
                return new SentMessage($message, 'test');
            }
        };
    }

    private function createSynchronousBus(TransportInterface $transport): MessageBus
    {
        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([SmsMessage::class => [new MessageHandler($transport)]]))]);
    }
}
