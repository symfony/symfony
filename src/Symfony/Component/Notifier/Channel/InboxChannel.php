<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Channel;

use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Inbox\InboxInterface;
use Symfony\Component\Notifier\Inbox\InboxMessage;
use Symfony\Component\Notifier\Notification\InboxNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;

/**
 * Stores notifications, so that the application can show them to their recipient.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class InboxChannel implements ChannelInterface
{
    public function __construct(
        private InboxInterface $inbox,
    ) {
    }

    /**
     * @param InboxRecipientInterface $recipient
     */
    public function notify(Notification $notification, RecipientInterface $recipient, ?string $transportName = null): void
    {
        if (null !== $transportName) {
            throw new LogicException(\sprintf('The inbox channel has no transports, "%s" given.', $transportName));
        }

        $message = null;
        if ($notification instanceof InboxNotificationInterface) {
            $message = $notification->asInboxMessage($recipient);
        }

        $this->inbox->add($recipient, $message ?? InboxMessage::fromNotification($notification));
    }

    public function supports(Notification $notification, RecipientInterface $recipient): bool
    {
        return $recipient instanceof InboxRecipientInterface;
    }
}
