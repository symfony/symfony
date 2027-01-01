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

interface BatchRejectingReceiverInterface extends ReceiverInterface
{
    /**
     * Rejects several failed messages that should not be retried.
     *
     * All messages must come from this receiver. If an exception is thrown, some messages may already have been rejected.
     *
     * @param non-empty-list<Envelope> $envelopes
     *
     * @throws TransportException If the transport could not reject the batch
     */
    public function rejectBatch(array $envelopes): void;
}
