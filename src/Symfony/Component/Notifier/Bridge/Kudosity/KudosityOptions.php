<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Kudosity;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author Tony Becker <tony.becker@kudosity.com>
 *
 * @see https://developers.kudosity.com
 */
final class KudosityOptions implements MessageOptionsInterface
{
    public function __construct(
        private array $options = [],
    ) {
    }

    public function toArray(): array
    {
        return $this->options;
    }

    public function getRecipientId(): ?string
    {
        return null;
    }

    /**
     * Your own reference for the message. Kudosity returns it in delivery
     * and reply webhooks, so you can match them to the message you sent.
     *
     * @return $this
     */
    public function messageRef(string $messageRef): static
    {
        $this->options['message_ref'] = $messageRef;

        return $this;
    }
}
