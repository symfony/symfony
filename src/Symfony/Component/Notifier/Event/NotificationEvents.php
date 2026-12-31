<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Event;

use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\NullMessage;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class NotificationEvents
{
    private array $events = [];
    private array $transports = [];

    public function add(MessageEvent $event): void
    {
        $this->events[] = $event;
        $this->transports[(string) $event->getMessage()->getTransport()] = true;
    }

    public function getTransports(): array
    {
        return array_keys($this->transports);
    }

    /**
     * @return MessageEvent[]
     */
    public function getEvents(?string $name = null): array
    {
        if (null === $name) {
            return $this->events;
        }

        $events = [];
        foreach ($this->events as $event) {
            if ($name === (string) $event->getMessage()->getTransport()) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return MessageInterface[]
     */
    public function getMessages(?string $name = null): array
    {
        $messages = [];
        $queued = [];

        // a message that is queued and then sent in the same process is reported by two events; keep only the first one
        foreach ($this->getEvents($name) as $event) {
            $message = $event->getMessage();
            $id = spl_object_id($message instanceof NullMessage ? $message->getDecoratedMessage() : $message);

            if ($event->isQueued()) {
                $queued[$id] = ($queued[$id] ?? 0) + 1;
            } elseif ($queued[$id] ?? 0) {
                --$queued[$id];

                continue;
            }

            $messages[] = $message;
        }

        return $messages;
    }
}
