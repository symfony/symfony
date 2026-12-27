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
     * Returns the number of messages waiting to be handled, the number of delayed messages and the age of the oldest message waiting to be handled.
     *
     * The age is in seconds since this message became available, or null when no message is waiting.
     * A transport leaves out the "delayed" and "oldest_ready_age" keys when it cannot provide them.
     *
     * @return array{count: int, delayed?: int, oldest_ready_age?: int|null}
     */
    public function getQueueStats(): array;
}
