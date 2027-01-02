<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\OneTimeTask\Store;

use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRecord;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;

/**
 * Remembers which one-time tasks ran in an environment.
 *
 * The storage must be shared by all the servers of the environment and must not expire or evict records: a lost record makes its task run again.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface OneTimeTaskStoreInterface
{
    /**
     * Creates the record of a task that has none.
     *
     * This must be atomic: when several processes create the record of the same task, only one of them gets true.
     *
     * @return bool false when the task has a record already
     */
    public function create(string $id, OneTimeTaskState $state, \DateTimeImmutable $now): bool;

    /**
     * Moves the record of a task to another state; does nothing when the task has no record.
     *
     * @param OneTimeTaskState[] $from  The states the task must be in to be moved, any state when empty
     * @param string|null        $error Why the task failed; the error of the previous state is always replaced
     */
    public function transition(string $id, OneTimeTaskState $to, \DateTimeImmutable $now, array $from = [], ?string $error = null): void;

    /**
     * Removes the record of a task, which makes the task pending again.
     *
     * @param OneTimeTaskState[] $from The states the task must be in for its record to be removed, any state when empty
     */
    public function forget(string $id, array $from = []): void;

    public function get(string $id): ?OneTimeTaskRecord;

    /**
     * @return array<string, OneTimeTaskRecord> The records keyed and ordered by task id
     */
    public function all(): array;
}
