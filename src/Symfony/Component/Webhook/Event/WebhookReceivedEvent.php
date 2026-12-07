<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Event;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a webhook delivery was accepted, after its remote events were dispatched to the message bus.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class WebhookReceivedEvent extends Event
{
    /**
     * @param list<RemoteEvent> $remoteEvents
     */
    public function __construct(
        private readonly string $type,
        private readonly string $deliveryId,
        private readonly Request $request,
        private readonly array $remoteEvents,
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getDeliveryId(): string
    {
        return $this->deliveryId;
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    /**
     * @return list<RemoteEvent>
     */
    public function getRemoteEvents(): array
    {
        return $this->remoteEvents;
    }
}
