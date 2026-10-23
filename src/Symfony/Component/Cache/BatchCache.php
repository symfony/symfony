<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Reads several keys of a pool at once and computes all the missing values with a single callback.
 *
 * Unlike with CacheInterface::get(), items are never recomputed before they expire.
 * Saving the computed values also commits the items that are already deferred in the pool.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class BatchCache
{
    public function __construct(
        private CacheItemPoolInterface $pool,
    ) {
    }

    /**
     * Returns the values in the order of the keys.
     *
     * The callback receives the missing items keyed by cache key. It must return a value for each of them, using the same array keys.
     * As always with PHP arrays, numeric string keys become integers.
     *
     * The lock relies on the stampede protection of the pool, which must implement CacheInterface. This protection is disabled in the CLI by default.
     *
     * @template T
     *
     * @param string[]                                      $keys
     * @param callable(array<CacheItemInterface>): array<T> $callback
     * @param string|null                                   $lockKey  Calls that use the same lock key compute their missing values one after the other, nothing is saved under this key
     *
     * @param-immediately-invoked-callable $callback
     *
     * @return array<T>
     */
    public function get(array $keys, callable $callback, ?string $lockKey = null): array
    {
        if (null !== $lockKey) {
            CacheItem::validateKey($lockKey);
            if (!$this->pool instanceof CacheInterface) {
                throw new InvalidArgumentException(\sprintf('The pool must implement "%s" when a lock key is provided.', CacheInterface::class));
            }
        }

        $requested = [];
        foreach ($keys as $key) {
            CacheItem::validateKey($key);
            $requested[$key] = $key;
        }

        if (!$requested) {
            return [];
        }

        $items = [];
        foreach ($this->pool->getItems(array_values($requested)) as $item) {
            $items[$item->getKey()] = $item;
        }

        $values = $missing = [];
        foreach ($requested as $key) {
            $item = $items[$key];
            if ($item->isHit()) {
                $values[$key] = $item->get();
            } else {
                $values[$key] = null;
                $missing[$key] = $item;
            }
        }

        if (!$missing) {
            return $values;
        }

        if (null !== $lockKey) {
            $missingKeys = array_intersect_key($requested, $missing);

            return array_replace($values, $this->pool->get($lockKey, function (CacheItemInterface $item, bool &$save) use ($missingKeys, $callback): array {
                $save = false;

                return $this->get($missingKeys, $callback);
            }, \INF));
        }

        $computed = $callback($missing);

        if (!\is_array($computed)) {
            throw new InvalidArgumentException(\sprintf('The callback must return an array of values keyed by the missing cache keys, "%s" returned.', get_debug_type($computed)));
        }
        if ($diff = array_diff_key($missing, $computed)) {
            throw new InvalidArgumentException(\sprintf('The callback must return a value for each missing cache key, none found for "%s".', array_key_first($diff)));
        }
        if ($diff = array_diff_key($computed, $missing)) {
            throw new InvalidArgumentException(\sprintf('The callback must return values for the missing cache keys only, "%s" is not one of them.', array_key_first($diff)));
        }

        foreach ($missing as $key => $item) {
            $values[$key] = $computed[$key];
            $this->pool->saveDeferred($item->set($computed[$key]));
        }
        $this->pool->commit();

        return $values;
    }
}
