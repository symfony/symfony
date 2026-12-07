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
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a webhook delivery was rejected by its request parser.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class WebhookRejectedEvent extends Event
{
    public function __construct(
        private readonly string $type,
        private readonly string $deliveryId,
        private readonly Request $request,
        private readonly string $reason,
        private readonly ?RejectWebhookException $exception = null,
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

    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * The exception thrown by the request parser, null when the parser returned no remote event.
     */
    public function getException(): ?RejectWebhookException
    {
        return $this->exception;
    }
}
