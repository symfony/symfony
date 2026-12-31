<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Wayvz;

use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author WAYVZ <hfares@wayvzgroup.com>
 */
final class WayvzOptions implements MessageOptionsInterface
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
     * Either "transactional" (the default) or "marketing".
     *
     * @return $this
     */
    public function type(string $type): static
    {
        if (!\in_array($type, ['transactional', 'marketing'], true)) {
            throw new InvalidArgumentException(\sprintf('The message type "%s" is not supported, use "transactional" or "marketing".', $type));
        }

        $this->options['type'] = $type;

        return $this;
    }

    /**
     * Your own reference for the message, returned with its delivery reports.
     *
     * @return $this
     */
    public function clientReference(string $clientReference): static
    {
        $this->options['clientReference'] = $clientReference;

        return $this;
    }

    /**
     * Any text, returned unchanged with the delivery reports and webhooks.
     *
     * @return $this
     */
    public function callbackData(string $callbackData): static
    {
        $this->options['callbackData'] = $callbackData;

        return $this;
    }

    /**
     * A public https URL that receives the delivery report of the message.
     *
     * @return $this
     */
    public function notifyUrl(string $notifyUrl): static
    {
        $this->options['notifyUrl'] = $notifyUrl;

        return $this;
    }
}
