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

use Symfony\Component\Notifier\Notification\Notification;

/**
 * A message to store in the inbox of a recipient.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class InboxMessage
{
    /**
     * @param string|null          $type    What the message is about, for example to choose an icon
     * @param array<string, mixed> $context Data to display the message with, such as an id or a URL, which must be encodable as JSON
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $content = '',
        public readonly string $importance = Notification::IMPORTANCE_HIGH,
        public readonly ?string $type = null,
        public readonly array $context = [],
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function fromNotification(Notification $notification, array $context = [], ?string $type = null): self
    {
        return new self($notification->getSubject(), $notification->getContent(), $notification->getImportance(), $type, $context);
    }
}
