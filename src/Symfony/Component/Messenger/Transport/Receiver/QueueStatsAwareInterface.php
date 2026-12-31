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

interface QueueStatsAwareInterface extends MessageCountAwareInterface
{
    /**
     * Returns the number of messages waiting to be handled and optional queue statistics.
     *
     * The age of the oldest waiting message is in seconds since it became available, or null when no message is waiting.
     * In-flight messages have been delivered and are still awaiting acknowledgement or rejection.
     * A transport omits the optional keys for figures it cannot provide.
     *
     * @return array{count: int, delayed?: int, oldest_ready_age?: int|null, in_flight?: int}
     */
    public function getQueueStats(): array;
}
