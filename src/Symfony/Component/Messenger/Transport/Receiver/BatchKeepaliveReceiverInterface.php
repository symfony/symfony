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

interface BatchKeepaliveReceiverInterface extends KeepaliveReceiverInterface
{
    /**
     * Keeps several deliveries alive in as few requests as the transport allows.
     *
     * The messages can come from several calls to get() and include messages waiting to be handled.
     *
     * @param non-empty-list<Envelope> $envelopes
     * @param int|null                 $seconds   The minimum duration the messages should be kept alive
     *
     * @throws TransportException If there is an issue communicating with the transport
     */
    public function keepaliveBatch(array $envelopes, ?int $seconds = null): void;
}
