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
use Symfony\Component\Messenger\Exception\TransportException;

interface BatchAcknowledgingReceiverInterface extends ReceiverInterface
{
    /**
     * Acknowledges several messages together, in as few requests as the transport allows.
     *
     * The messages can come from several calls to get(). When only some of them can be acknowledged,
     * the transport delivers the others again later: the worker does not call ack() for them.
     *
     * @param non-empty-list<Envelope> $envelopes
     *
     * @throws TransportException If the transport could not acknowledge the batch
     */
    public function ackBatch(array $envelopes): void;
}
