<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\History;

/**
 * Stores the attempts of the workers to handle messages.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface HistoryStoreInterface
{
    public function add(HistoryEntry $entry): void;

    public function find(string $id): ?HistoryEntry;

    /**
     * @return iterable<HistoryEntry> The latest entries, the most recent one first
     */
    public function all(int $limit = 50, ?string $messageClass = null): iterable;
}
