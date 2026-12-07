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

use Symfony\Component\RemoteEvent\Exception\UnhandledRemoteEventException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a consumer reported that it does not handle a remote event.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class RemoteEventUnhandledEvent extends Event
{
    public function __construct(
        private readonly string $type,
        private readonly RemoteEvent $event,
        private readonly UnhandledRemoteEventException $exception,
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

    public function getReason(): string
    {
        return $this->exception->getMessage();
    }

    public function getException(): UnhandledRemoteEventException
    {
        return $this->exception;
    }
}
