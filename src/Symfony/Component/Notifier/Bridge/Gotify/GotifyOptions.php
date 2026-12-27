<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Notification\Notification;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 *
 * @see https://gotify.net/docs/msgextras
 */
final class GotifyOptions implements MessageOptionsInterface
{
    private array $options = [];

    /**
     * @see https://gotify.net/docs/priority
     */
    public static function fromNotification(Notification $notification): self
    {
        return new self()->priority(match ($notification->getImportance()) {
            Notification::IMPORTANCE_URGENT => 10,
            Notification::IMPORTANCE_HIGH => 8,
            Notification::IMPORTANCE_LOW => 2,
            default => 5,
        });
    }

    public function toArray(): array
    {
        return $this->options;
    }

    public function getRecipientId(): ?string
    {
        return null;
    }

    public function priority(int $priority): static
    {
        $this->options['priority'] = $priority;

        return $this;
    }

    /**
     * @param string $contentType "text/plain" or "text/markdown"
     */
    public function contentType(string $contentType): static
    {
        $this->options['extras']['client::display']['contentType'] = $contentType;

        return $this;
    }

    public function clickUrl(string $url): static
    {
        $this->options['extras']['client::notification']['click']['url'] = $url;

        return $this;
    }

    public function bigImageUrl(string $url): static
    {
        $this->options['extras']['client::notification']['bigImageUrl'] = $url;

        return $this;
    }

    /**
     * Opens the URL as an Android intent when the message is received, without a click.
     */
    public function intentUrl(string $url): static
    {
        $this->options['extras']['android::action']['onReceive']['intentUrl'] = $url;

        return $this;
    }

    /**
     * Sets an extra and replaces any value already set under the same namespace.
     *
     * @param string $key The namespace of the extra, for example "client::notification"
     */
    public function extra(string $key, mixed $value): static
    {
        $this->options['extras'][$key] = $value;

        return $this;
    }
}
