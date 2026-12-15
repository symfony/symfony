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

/**
 * Dispatched when the request parser of a webhook delivery rejected it by throwing a RejectWebhookException.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class WebhookRejectedEvent
{
    public function __construct(
        private readonly string $type,
        private readonly string $deliveryId,
        private readonly Request $request,
        private readonly RejectWebhookException $exception,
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

    public function getException(): RejectWebhookException
    {
        return $this->exception;
    }
}
