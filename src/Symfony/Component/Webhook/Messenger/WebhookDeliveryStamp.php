<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Identifies the webhook delivery a dispatched remote event message comes from.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class WebhookDeliveryStamp implements StampInterface
{
    public function __construct(
        private readonly string $type,
        private readonly string $deliveryId,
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
}
