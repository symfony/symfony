<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\OneTimeTask;

/**
 * What an environment remembers of a one-time task.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OneTimeTaskRecord
{
    /**
     * @param \DateTimeImmutable $createdAt When the task was first dispatched or skipped
     * @param \DateTimeImmutable $updatedAt When the task entered its current state
     * @param string|null        $error     Why the task failed, when it did
     */
    public function __construct(
        public readonly string $id,
        public readonly OneTimeTaskState $state,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $updatedAt,
        public readonly ?string $error = null,
    ) {
    }
}
