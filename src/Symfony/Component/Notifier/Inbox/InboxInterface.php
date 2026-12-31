<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Inbox;

use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;

/**
 * Stores the notifications of recipients, with a read state.
 *
 * Reading and marking messages is always limited to one recipient, so an id that comes from a request never gives access to the message of somebody else.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface InboxInterface
{
    public function add(InboxRecipientInterface $recipient, InboxMessage $message): void;

    /**
     * Returns a message, or null when the recipient has no message with this id.
     */
    public function find(InboxRecipientInterface $recipient, string $id): ?StoredInboxMessage;

    /**
     * Returns the messages of the recipient, the newest first.
     *
     * @param int|null $limit The maximum number of messages, null for all of them
     *
     * @return list<StoredInboxMessage>
     */
    public function list(InboxRecipientInterface $recipient, ?int $limit = null, int $offset = 0, bool $unreadOnly = false): array;

    public function countUnread(InboxRecipientInterface $recipient): int;

    /**
     * Marks messages of the recipient as read, and ignores the ids of the messages that are read already or not theirs.
     *
     * @param list<string>|null $ids The ids of the messages, null for all of them
     */
    public function markAsRead(InboxRecipientInterface $recipient, ?array $ids = null): void;

    /**
     * Removes the messages of all the recipients that were read before a date.
     *
     * @return int The number of removed messages
     */
    public function prune(\DateTimeInterface $readBefore): int;
}
