<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Exception;

use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Thrown by a consumer to report that it does not handle a remote event, as opposed to having processed it.
 *
 * The ConsumeRemoteEventMessage is then considered handled and is not retried.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
class UnhandledRemoteEventException extends RuntimeException
{
    public function __construct(
        private readonly RemoteEvent $event,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message ?: \sprintf('The remote event "%s" was not handled.', $event->getName()), 0, $previous);
    }

    public function getEvent(): RemoteEvent
    {
        return $this->event;
    }
}
