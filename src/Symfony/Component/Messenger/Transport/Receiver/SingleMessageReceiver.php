<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Transport\Receiver;

use Symfony\Component\Messenger\Envelope;

/**
 * Receiver that decorates another, but receives only 1 specific message.
 *
 * @author Ryan Weaver <ryan@symfonycasts.com>
 *
 * @internal
 */
class SingleMessageReceiver implements KeepaliveReceiverInterface
{
    private bool $hasReceived = false;

    public function __construct(
        private ReceiverInterface $receiver,
        private Envelope $envelope,
    ) {
    }

    /**
     * @param int $fetchSize
     */
    public function get(/* int $fetchSize = 1 */): iterable
    {
        if ($this->hasReceived) {
            return [];
        }

        $this->hasReceived = true;

        return [$this->envelope];
    }

    public function ack(Envelope $envelope): void
    {
        $this->receiver->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->receiver->reject($envelope);
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        if ($this->receiver instanceof KeepaliveReceiverInterface) {
            $this->receiver->keepalive($envelope, $seconds);
        }
    }
}
