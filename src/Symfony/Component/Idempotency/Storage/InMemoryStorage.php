<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Storage;

/**
 * @experimental
 */
final class InMemoryStorage implements StorageInterface
{
    /**
     * @var array<string, Record>
     */
    private array $records = [];

    public function read(string $id): ?Record
    {
        return $this->records[$id] ?? null;
    }

    public function compareAndSwap(string $id, ?string $version, Record $replacement): bool
    {
        if (($this->records[$id]->version ?? null) !== $version) {
            return false;
        }

        $this->records[$id] = $replacement;

        return true;
    }
}
