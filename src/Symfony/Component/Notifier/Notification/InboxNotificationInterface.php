<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Notification;

use Symfony\Component\Notifier\Inbox\InboxMessage;
use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface InboxNotificationInterface
{
    public function asInboxMessage(InboxRecipientInterface $recipient): ?InboxMessage;
}
