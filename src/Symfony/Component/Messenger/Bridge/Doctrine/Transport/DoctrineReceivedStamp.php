<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Transport;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * @author Vincent Touzet <vincent.touzet@gmail.com>
 */
class DoctrineReceivedStamp implements NonSendableStampInterface
{
    public function __construct(
        private string $id,
        private ?int $queueWaitingTime = null,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Returns the number of seconds the message waited for delivery after becoming available, or null when unknown.
     */
    public function getQueueWaitingTime(): ?int
    {
        return $this->queueWaitingTime;
    }
}
