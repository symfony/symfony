<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Channel;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Channel\InboxChannel;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Inbox\InboxInterface;
use Symfony\Component\Notifier\Inbox\InboxMessage;
use Symfony\Component\Notifier\Notification\InboxNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;
use Symfony\Component\Notifier\Recipient\Recipient;

class InboxChannelTest extends TestCase
{
    public function testItStoresTheNotificationForTheRecipient()
    {
        $recipient = $this->createStub(InboxRecipientInterface::class);
        $notification = (new Notification('Hello'))->content('World')->importance(Notification::IMPORTANCE_LOW);

        $inbox = $this->createMock(InboxInterface::class);
        $inbox->expects($this->once())
            ->method('add')
            ->with($this->identicalTo($recipient), new InboxMessage('Hello', 'World', Notification::IMPORTANCE_LOW));

        new InboxChannel($inbox)->notify($notification, $recipient);
    }

    public function testItStoresTheMessageOfAnInboxNotification()
    {
        $recipient = $this->createStub(InboxRecipientInterface::class);
        $message = new InboxMessage('Custom', '', Notification::IMPORTANCE_LOW, 'comment.replied', ['comment' => 42]);

        $inbox = $this->createMock(InboxInterface::class);
        $inbox->expects($this->once())
            ->method('add')
            ->with($this->identicalTo($recipient), $this->identicalTo($message));

        new InboxChannel($inbox)->notify(new InboxChannelTestNotification($message), $recipient);
    }

    public function testItFallsBackToTheNotificationWhenAnInboxNotificationReturnsNull()
    {
        $recipient = $this->createStub(InboxRecipientInterface::class);

        $inbox = $this->createMock(InboxInterface::class);
        $inbox->expects($this->once())
            ->method('add')
            ->with($this->identicalTo($recipient), new InboxMessage('Default'));

        new InboxChannel($inbox)->notify(new InboxChannelTestNotification(null), $recipient);
    }

    public function testItRefusesATransportName()
    {
        $inbox = $this->createMock(InboxInterface::class);
        $inbox->expects($this->never())->method('add');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The inbox channel has no transports, "archive" given.');

        new InboxChannel($inbox)->notify(new Notification('Hello'), $this->createStub(InboxRecipientInterface::class), 'archive');
    }

    public function testItSupportsInboxRecipientsOnly()
    {
        $channel = new InboxChannel($this->createStub(InboxInterface::class));

        $this->assertTrue($channel->supports(new Notification(), $this->createStub(InboxRecipientInterface::class)));
        $this->assertFalse($channel->supports(new Notification(), new Recipient('hello@example.com')));
    }
}

class InboxChannelTestNotification extends Notification implements InboxNotificationInterface
{
    public function __construct(
        private ?InboxMessage $message,
    ) {
        parent::__construct('Default');
    }

    public function asInboxMessage(InboxRecipientInterface $recipient): ?InboxMessage
    {
        return $this->message;
    }
}
