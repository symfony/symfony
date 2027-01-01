<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\RuntimeException;

/**
 * Makes the running workers skip some transports, without stopping them, until these transports are resumed.
 *
 * The messages wait in the paused transports, and the workers keep consuming the other ones.
 */
final class TransportPauser
{
    private const PAUSED_TRANSPORT_KEY = 'workers.paused_transport';

    /**
     * @param string[]              $transportNames The names of the transports that can be paused
     * @param array<string, string> $aliases        The names of the transports, indexed by their other names, like their service ids
     */
    public function __construct(
        private CacheItemPoolInterface $cachePool,
        private array $transportNames,
        private array $aliases = [],
    ) {
    }

    /**
     * @throws InvalidArgumentException When a transport does not exist or is synchronous
     * @throws RuntimeException         When the signal cannot be stored
     */
    public function pause(string $transportName, string ...$transportNames): void
    {
        $allSaved = true;

        foreach ($this->getKeys($transportName, ...$transportNames) as $key) {
            $allSaved = $this->cachePool->save($this->cachePool->getItem($key)->set(true)) && $allSaved;
        }

        if (!$allSaved) {
            throw new RuntimeException('Failed to send the signal to pause the transports.');
        }
    }

    /**
     * @throws InvalidArgumentException When a transport does not exist or is synchronous
     * @throws RuntimeException         When the signal cannot be removed
     */
    public function resume(string $transportName, string ...$transportNames): void
    {
        if (!$this->cachePool->deleteItems($this->getKeys($transportName, ...$transportNames))) {
            throw new RuntimeException('Failed to send the signal to resume the transports.');
        }
    }

    public function isPaused(string $transportName): bool
    {
        // not hasItem(), which can keep returning true in a worker after another process removed the file of the item
        return $this->cachePool->getItem($this->getKey($transportName))->isHit();
    }

    /**
     * @return string[]
     */
    private function getKeys(string ...$transportNames): array
    {
        if ($unknownNames = array_filter($transportNames, fn ($name) => !\in_array($this->aliases[$name] ?? $name, $this->transportNames, true))) {
            throw new InvalidArgumentException(\sprintf('The transport "%s" does not exist or is synchronous. Valid transports are: "%s".', implode('", "', $unknownNames), implode('", "', $this->transportNames)));
        }

        return array_map($this->getKey(...), $transportNames);
    }

    private function getKey(string $transportName): string
    {
        return self::PAUSED_TRANSPORT_KEY.'.'.rawurlencode($this->aliases[$transportName] ?? $transportName);
    }
}
