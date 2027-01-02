<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Fixtures;

use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\History\HistoryStoreInterface;

class DummyHistoryStore implements HistoryStoreInterface
{
    /**
     * @var array<string, HistoryEntry>
     */
    public array $entries = [];

    public function add(HistoryEntry $entry): void
    {
        $id = (string) (\count($this->entries) + 1);

        $this->entries[$id] = new HistoryEntry($entry->messageClass, $entry->transportName, $entry->handledAt, $entry->duration, $entry->retryCount, $entry->error, $entry->encodedEnvelope, $id);
    }

    public function find(string $id): ?HistoryEntry
    {
        return $this->entries[$id] ?? null;
    }

    public function all(int $limit = 50, ?string $messageClass = null): iterable
    {
        $entries = array_filter($this->entries, static fn (HistoryEntry $entry) => null === $messageClass || $messageClass === $entry->messageClass);

        return \array_slice(array_reverse($entries), 0, $limit);
    }
}
