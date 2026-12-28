<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Fixtures;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Records the locks taken and released, and runs a callback when one is.
 */
final class RecordingLockStore implements PersistingStoreInterface
{
    /**
     * @var list<string>
     */
    public array $events = [];

    private readonly InMemoryStore $store;

    /**
     * @param (\Closure(): void)|null $onSave   Runs once, the first time a lock is taken, before the store holds it
     * @param (\Closure(): void)|null $onDelete Runs each time a lock is released, before the store lets it go
     */
    public function __construct(
        private ?\Closure $onSave = null,
        private readonly ?\Closure $onDelete = null,
    ) {
        $this->store = new InMemoryStore();
    }

    public function save(Key $key): void
    {
        $this->events[] = 'save '.$key;

        if (null !== $onSave = $this->onSave) {
            $this->onSave = null;
            $onSave();
        }

        $this->store->save($key);
    }

    public function delete(Key $key): void
    {
        $this->events[] = 'delete '.$key;

        if (null !== $this->onDelete) {
            ($this->onDelete)();
        }

        $this->store->delete($key);
    }

    public function exists(Key $key): bool
    {
        return $this->store->exists($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->store->putOffExpiration($key, $ttl);
    }
}
