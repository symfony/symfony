<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Notifier\Channel\ChannelPolicy;
use Symfony\Component\Notifier\Channel\ChatChannel;
use Symfony\Component\Notifier\EventListener\SendFailedMessageToNotifierListener;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Notifier;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

class SendFailedMessageToNotifierListenerTest extends TestCase
{
    public function testItSendsWithoutAdminRecipients()
    {
        $notifier = new class implements NotifierInterface {
            public ?Notification $notification = null;
            public array $recipients = [];

            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
                $this->notification = $notification;
                $this->recipients = $recipients;
            }
        };

        (new SendFailedMessageToNotifierListener($notifier))->onMessageFailed($this->createEvent(new \RuntimeException('Boom')));

        $this->assertSame('A "stdClass" message has just failed: RuntimeException: Boom.', $notifier->notification->getSubject());
        $this->assertSame(Notification::IMPORTANCE_HIGH, $notifier->notification->getImportance());
        $this->assertSame([], $notifier->recipients);
    }

    public function testItSendsToAdminRecipients()
    {
        $notifier = new class implements NotifierInterface {
            public array $adminRecipients = [];
            public array $recipients = [];

            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
                $this->recipients = $recipients;
            }

            public function getAdminRecipients(): array
            {
                return $this->adminRecipients;
            }
        };
        $recipient = new Recipient('admin@example.com');
        $notifier->adminRecipients = [$recipient];

        (new SendFailedMessageToNotifierListener($notifier))->onMessageFailed($this->createEvent(new \RuntimeException('Boom')));

        $this->assertSame([$recipient], $notifier->recipients);
    }

    public function testItSendsNothingWhenTheMessageWillBeRetried()
    {
        $notifier = new class implements NotifierInterface {
            public bool $sent = false;

            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
                $this->sent = true;
            }
        };

        $event = $this->createEvent(new \RuntimeException('Boom'));
        $event->setForRetry();

        (new SendFailedMessageToNotifierListener($notifier))->onMessageFailed($event);

        $this->assertFalse($notifier->sent);
    }

    public function testTheWorkerRejectsTheMessageWhenTheNotificationCannotBeSent()
    {
        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new \stdClass()));
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('Boom'));
        $notifier = $this->createStub(NotifierInterface::class);
        $notifier->method('send')->willThrowException($exception = new \RuntimeException('The chat is down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), ['class' => \stdClass::class, 'error' => 'The chat is down', 'exception' => $exception]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new SendFailedMessageToNotifierListener($notifier, $logger));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        (new Worker(['async' => $transport], $bus, $dispatcher))->run();

        $this->assertCount(1, $transport->getRejected());
    }

    public function testItSendsNothingWhenItsOwnNotificationFails()
    {
        $dispatcher = new EventDispatcher();
        $transport = new InMemoryTransport(new PhpSerializer());
        $bus = $this->createBus($transport, $dispatcher);
        $dispatcher->addSubscriber(new SendFailedMessageToNotifierListener(new Notifier(['chat' => new ChatChannel(null, $bus)], new ChannelPolicy(['high' => ['chat']]))));

        $dispatcher->dispatch($this->createEvent(new \RuntimeException('Boom')));
        $this->assertCount(1, $transport->getSent());

        $dispatcher->dispatch(new WorkerMessageFailedEvent($transport->getSent()[0], 'receiver', new \RuntimeException('The chat is down')));
        $this->assertCount(1, $transport->getSent());
    }

    public function testItSendsANotificationWhenAMessageSentAfterItsOwnNotificationFails()
    {
        $dispatcher = new EventDispatcher();
        $transport = new InMemoryTransport(new PhpSerializer());
        $bus = $this->createBus($transport, $dispatcher);
        $dispatcher->addSubscriber(new SendFailedMessageToNotifierListener(new Notifier(['chat' => new ChatChannel(null, $bus)], new ChannelPolicy(['high' => ['chat']]))));

        $dispatcher->dispatch($this->createEvent(new \RuntimeException('Boom')));
        $bus->dispatch(new \stdClass());
        $this->assertCount(2, $transport->getSent());

        $dispatcher->dispatch(new WorkerMessageFailedEvent($transport->getSent()[1], 'receiver', new \RuntimeException('Boom')));
        $this->assertCount(3, $transport->getSent());
    }

    private function createEvent(\Throwable $throwable): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'receiver', $throwable);
    }

    private function createBus(InMemoryTransport $transport, EventDispatcher $dispatcher): MessageBus
    {
        $sendersLocator = $this->createStub(SendersLocatorInterface::class);
        $sendersLocator->method('getSenders')->willReturn(['async' => $transport]);

        return new MessageBus([new SendMessageMiddleware($sendersLocator, $dispatcher)]);
    }
}
