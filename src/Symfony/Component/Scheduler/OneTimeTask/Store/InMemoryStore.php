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
 * Remembers the one-time tasks for the lifetime of the process; meant for tests.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class InMemoryStore implements OneTimeTaskStoreInterface
{
    /**
     * @var array<string, OneTimeTaskRecord>
     */
    private array $records = [];

    public function create(string $id, OneTimeTaskState $state, \DateTimeImmutable $now): bool
    {
        if (isset($this->records[$id])) {
            return false;
        }

        $this->records[$id] = new OneTimeTaskRecord($id, $state, $now, $now);

        return true;
    }

    public function transition(string $id, OneTimeTaskState $to, \DateTimeImmutable $now, array $from = [], ?string $error = null): void
    {
        if (!$record = $this->records[$id] ?? null) {
            return;
        }

        if ($from && !\in_array($record->state, $from, true)) {
            return;
        }

        $this->records[$id] = new OneTimeTaskRecord($id, $to, $record->createdAt, $now, $error);
    }

    public function forget(string $id, array $from = []): void
    {
        if ($from && !\in_array(($this->records[$id] ?? null)?->state, $from, true)) {
            return;
        }

        unset($this->records[$id]);
    }

    public function get(string $id): ?OneTimeTaskRecord
    {
        return $this->records[$id] ?? null;
    }

    public function all(): array
    {
        ksort($this->records, \SORT_STRING);

        return $this->records;
    }
}
