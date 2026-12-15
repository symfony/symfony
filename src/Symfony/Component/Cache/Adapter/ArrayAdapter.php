<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Adapter;

use Psr\Cache\CacheItemInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\ResettableInterface;
use Symfony\Component\VarExporter\DeepCloner;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

/**
 * An in-memory cache storage.
 *
 * Acts as a least-recently-used (LRU) storage when configured with a maximum number of items.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class ArrayAdapter implements AdapterInterface, CacheInterface, NamespacedPoolInterface, LoggerAwareInterface, ResettableInterface
{
    use LoggerAwareTrait;

    private array $values = [];
    private array $tags = [];
    private array $expiries = [];
    private float $nextExpiry = \INF;
    private array $subPools = [];
    private array $explicitExpiries = [];

    private static \Closure $createCacheItem;

    /**
     * @param bool $deepClone Disabling deep-cloning can lead to cache corruptions when storing mutable values but increases performance otherwise
     */
    public function __construct(
        private int $defaultLifetime = 0,
        private bool $deepClone = true,
        private float $maxLifetime = 0,
        private int $maxItems = 0,
        private ?ClockInterface $clock = null,
    ) {
        if (0 > $maxLifetime) {
            throw new InvalidArgumentException(\sprintf('Argument $maxLifetime must be positive, %F passed.', $maxLifetime));
        }

        if (0 > $maxItems) {
            throw new InvalidArgumentException(\sprintf('Argument $maxItems must be a positive integer, %d passed.', $maxItems));
        }

        self::$createCacheItem ??= \Closure::bind(
            static function ($key, $value, $isHit, $tags, $expiry = null, $clock = null) {
                $item = new CacheItem();
                $item->key = $key;
                $item->value = $value;
                $item->isHit = $isHit;
                $item->clock = $clock;
                if (null !== $tags) {
                    $item->metadata[CacheItem::METADATA_TAGS] = $tags;
                }
                if (null !== $expiry) {
                    $item->metadata[CacheItem::METADATA_EXPIRY] = $expiry;
                }

                return $item;
            },
            null,
            CacheItem::class
        );
    }

    /**
     * @param-immediately-invoked-callable $callback
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        if (\INF === $beta || self::class !== static::class || !$this->hasItem($key)) {
            $item = $this->getItem($key);
        } else {
            $isHit = true;
            $value = $this->deepClone ? $this->unfreeze($key, $isHit) : $this->values[$key];

            if ($isHit) {
                $metadata = [];
                if (isset($this->tags[$key])) {
                    $metadata[CacheItem::METADATA_TAGS] = $this->tags[$key];
                }
                if (isset($this->explicitExpiries[$key])) {
                    $metadata[CacheItem::METADATA_EXPIRY] = $this->explicitExpiries[$key];
                }

                return $value;
            }

            $item = (self::$createCacheItem)($key, null, false, $this->tags[$key] ?? null, $this->explicitExpiries[$key] ?? null, $this->clock);
        }
        $metadata = $item->getMetadata();

        // ArrayAdapter works in memory, we don't care about stampede protection
        if (\INF === $beta || !$item->isHit()) {
            $save = true;
            $item->set($callback($item, $save));
            if ($save && !$this->save($item)) {
                $metadata[CacheItem::METADATA_SAVE_FAILED] = true;
            }
        }

        return $item->get();
    }

    public function delete(string $key): bool
    {
        return $this->deleteItem($key);
    }

    public function hasItem(mixed $key): bool
    {
        if (\is_string($key) && isset($this->expiries[$key]) && $this->expiries[$key] > $this->getCurrentTime()) {
            if ($this->maxItems) {
                // Move the item last in the storage
                $value = $this->values[$key];
                unset($this->values[$key]);
                $this->values[$key] = $value;
            }

            return true;
        }
        \assert('' !== CacheItem::validateKey($key));

        return isset($this->expiries[$key]) && !$this->deleteItem($key);
    }

    public function getItem(mixed $key): CacheItem
    {
        if (!$isHit = $this->hasItem($key)) {
            $value = null;

            if (!$this->maxItems) {
                // Track misses in non-LRU mode only
                $this->values[$key] = null;
            }
        } else {
            $value = $this->deepClone ? $this->unfreeze($key, $isHit) : $this->values[$key];
        }

        return (self::$createCacheItem)($key, $value, $isHit, $this->tags[$key] ?? null, $this->explicitExpiries[$key] ?? null, $this->clock);
    }

    public function getItems(array $keys = []): iterable
    {
        \assert(self::validateKeys($keys));

        return $this->generateItems($keys, $this->getCurrentTime(), self::$createCacheItem);
    }

    public function deleteItem(mixed $key): bool
    {
        \assert('' !== CacheItem::validateKey($key));
        unset($this->values[$key], $this->tags[$key], $this->expiries[$key], $this->explicitExpiries[$key]);

        return true;
    }

    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            \assert('' !== CacheItem::validateKey($key));
        }

        foreach ($keys as $key) {
            $this->deleteItem($key);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof CacheItem) {
            return false;
        }
        $item = (array) $item;
        $key = $item["\0*\0key"];
        $value = $item["\0*\0value"];
        $expiry = $item["\0*\0expiry"];

        $now = $this->getCurrentTime();

        if (null !== $expiry) {
            if (!$expiry) {
                $expiry = \PHP_INT_MAX;
            } elseif ($expiry <= $now) {
                $this->deleteItem($key);

                return true;
            }
        }
        if ($this->deepClone) {
            try {
                $cloner = new DeepCloner($value, null, true);
            } catch (\Exception $e) {
                if (!isset($this->expiries[$key])) {
                    unset($this->values[$key]);
                }
                $type = get_debug_type($value);
                $message = \sprintf('Failed to save key "{key}" of type %s: %s', $type, $e->getMessage());
                CacheItem::log($this->logger, $message, ['key' => $key, 'exception' => $e, 'cache-adapter' => get_debug_type($this)]);

                return false;
            }

            // keep static values unwrapped for performance, except null (which must
            // stay distinguishable from a cache miss) and strings holding a colon
            // (which getValues() consumers must not confuse with a serialized value)
            if (!$cloner->isStaticValue() || null === $value || (\is_string($value) && str_contains($value, ':'))) {
                $value = $cloner;
            }
        }
        if (null === $expiry && 0 < $this->defaultLifetime) {
            $expiry = $this->defaultLifetime;
            $expiry = $now + ($expiry > ($this->maxLifetime ?: $expiry) ? $this->maxLifetime : $expiry);
        } elseif ($this->maxLifetime && (null === $expiry || $expiry > $now + $this->maxLifetime)) {
            $expiry = $now + $this->maxLifetime;
        }

        if ($this->maxItems) {
            unset($this->values[$key], $this->tags[$key]);

            // Vacuum expired items while they come first in access order
            while (null !== ($k = array_key_first($this->values)) && $this->expiries[$k] <= $now) {
                unset($this->values[$k], $this->tags[$k], $this->expiries[$k], $this->explicitExpiries[$k]);
            }

            // Access order and expiry order can differ. Only scan a full pool when an item could have expired.
            if ($this->nextExpiry <= $now && \count($this->values) >= $this->maxItems) {
                $nextExpiry = \INF;
                foreach ($this->expiries as $k => $expiresAt) {
                    if ($expiresAt <= $now) {
                        unset($this->values[$k], $this->tags[$k], $this->expiries[$k], $this->explicitExpiries[$k]);
                    } elseif ($expiresAt < $nextExpiry) {
                        $nextExpiry = $expiresAt;
                    }
                }
                $this->nextExpiry = $nextExpiry;
            }

            if (\count($this->values) >= $this->maxItems) {
                $k = array_key_first($this->values);
                unset($this->values[$k], $this->tags[$k], $this->expiries[$k], $this->explicitExpiries[$k]);
            }

            $this->nextExpiry = min($this->nextExpiry, $expiry ?? \INF);
        }

        $this->values[$key] = $value;
        $this->expiries[$key] = $expiry ?? \PHP_INT_MAX;

        if (null !== $item["\0*\0expiry"] && \PHP_INT_MAX !== $this->expiries[$key]) {
            $this->explicitExpiries[$key] = $this->expiries[$key];
        } else {
            unset($this->explicitExpiries[$key]);
        }

        if (null === $this->tags[$key] = $item["\0*\0newMetadata"][CacheItem::METADATA_TAGS] ?? null) {
            unset($this->tags[$key]);
        }

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }

    public function clear(string $prefix = ''): bool
    {
        if ('' !== $prefix) {
            $now = $this->getCurrentTime();

            foreach ($this->values as $key => $value) {
                if (!isset($this->expiries[$key]) || $this->expiries[$key] <= $now || str_starts_with($key, $prefix)) {
                    unset($this->values[$key], $this->tags[$key], $this->expiries[$key], $this->explicitExpiries[$key]);
                }
            }

            return true;
        }

        foreach (array_keys($this->subPools) as $namespace) {
            $pool = $this->subPools[$namespace];
            $pool->clear();

            if (!$pool->subPools) {
                // Keep a cleared namespace only while a caller still holds it or one of its children.
                $ref = \WeakReference::create($pool);
                unset($this->subPools[$namespace], $pool);
                if ($pool = $ref->get()) {
                    $this->subPools[$namespace] = $pool;
                }
            }
        }

        $this->nextExpiry = \INF;
        $this->values = $this->tags = $this->expiries = $this->explicitExpiries = [];

        return true;
    }

    public function withSubNamespace(string $namespace): static
    {
        CacheItem::validateKey($namespace);

        $subPools = $this->subPools;

        if (isset($subPools[$namespace])) {
            return $subPools[$namespace];
        }

        $this->subPools = [];
        $clone = clone $this;
        $clone->clear();

        $subPools[$namespace] = $clone;
        $this->subPools = $subPools;

        return $clone;
    }

    /**
     * Returns all cached values, with cache miss as null.
     *
     * @param bool $raw Whether to return the raw stored values (DeepCloner instances and unwrapped scalars) instead of serialized strings
     */
    public function getValues(/* bool $raw = false */): array
    {
        $raw = \func_num_args() ? func_get_arg(0) : false;

        if (!$this->deepClone || $raw) {
            return $this->values;
        }

        $values = $this->values;
        foreach ($values as $k => $v) {
            if (null === $v) {
                continue;
            }
            try {
                $values[$k] = serialize($v instanceof DeepCloner ? $v->clone(null, true) : $v);
            } catch (\Exception) {
                // skip values that cannot be serialized, e.g. when they hold a Closure
                unset($values[$k]);
            }
        }

        return $values;
    }

    public function reset(): void
    {
        $this->clear();
    }

    public function __clone()
    {
        foreach ($this->subPools as $i => $pool) {
            $this->subPools[$i] = clone $pool;
        }
    }

    private function generateItems(array $keys, float $now, \Closure $f): \Generator
    {
        foreach ($keys as $i => $key) {
            if (!$isHit = isset($this->expiries[$key]) && ($this->expiries[$key] > $now || !$this->deleteItem($key))) {
                $value = null;

                if (!$this->maxItems) {
                    // Track misses in non-LRU mode only
                    $this->values[$key] = null;
                }
            } else {
                if ($this->maxItems) {
                    // Move the item last in the storage
                    $value = $this->values[$key];
                    unset($this->values[$key]);
                    $this->values[$key] = $value;
                }

                $value = $this->deepClone ? $this->unfreeze($key, $isHit) : $this->values[$key];
            }
            unset($keys[$i]);

            yield $key => $f($key, $value, $isHit, $this->tags[$key] ?? null, $this->explicitExpiries[$key] ?? null, $this->clock);
        }

        foreach ($keys as $key) {
            yield $key => $f($key, null, false);
        }
    }

    private function unfreeze(string $key, bool &$isHit): mixed
    {
        $value = $this->values[$key];

        if ($value instanceof DeepCloner) {
            try {
                return $value->clone(null, true);
            } catch (\Exception $e) {
                CacheItem::log($this->logger, 'Failed to clone key "{key}": '.$e->getMessage(), ['key' => $key, 'exception' => $e, 'cache-adapter' => get_debug_type($this)]);
                $isHit = false;

                if (!$this->maxItems) {
                    $this->values[$key] = null;
                    unset($this->tags[$key], $this->expiries[$key], $this->explicitExpiries[$key]);
                }

                return null;
            }
        }

        return $value;
    }

    private function validateKeys(array $keys): bool
    {
        foreach ($keys as $key) {
            if (!\is_string($key) || !isset($this->expiries[$key])) {
                CacheItem::validateKey($key);
            }
        }

        return true;
    }

    private function getCurrentTime(): float
    {
        if (null === $this->clock) {
            return microtime(true);
        }

        $now = $this->clock->now();

        return \PHP_INT_SIZE >= 8 ? $now->getTimestamp() + $now->getMicrosecond() / 1e6 : (float) $now->format('U.u');
    }
}
