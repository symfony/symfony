<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\Fixtures;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RecordingWebhookBus implements MessageBusInterface
{
    public array $messages = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return new Envelope($this->messages[] = $message, $stamps);
    }
}
