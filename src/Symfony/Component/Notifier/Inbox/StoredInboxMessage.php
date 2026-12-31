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

/**
 * A message read from the inbox of a recipient.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class StoredInboxMessage
{
    /**
     * @param array<string, mixed>    $context
     * @param \DateTimeImmutable|null $readAt  Null when the message is unread
     */
    public function __construct(
        public readonly string $id,
        public readonly string $subject,
        public readonly string $content,
        public readonly string $importance,
        public readonly ?string $type,
        public readonly array $context,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $readAt = null,
    ) {
    }
}
