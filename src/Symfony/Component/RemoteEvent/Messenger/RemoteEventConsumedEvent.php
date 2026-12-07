<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Messenger;

use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after a consumer processed a remote event.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class RemoteEventConsumedEvent extends Event
{
    public function __construct(
        private readonly string $type,
        private readonly RemoteEvent $event,
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getEvent(): RemoteEvent
    {
        return $this->event;
    }
}
