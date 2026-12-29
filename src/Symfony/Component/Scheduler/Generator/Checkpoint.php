<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Generator;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Exception\RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;

final class Checkpoint implements CheckpointInterface
{
    private const CACHE_EXPIRY = 5 * 365 * 86400; // 5 years

    private \DateTimeImmutable $from;
    private \DateTimeImmutable $time;
    private int $index = -1;
    /** @var array<string, true>|null */
    private ?array $completed = null;
    private bool $reset = false;

    public function __construct(
        private readonly string $name,
        private readonly ?LockInterface $lock = null,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    /**
     * @phpstan-impure
     */
    public function acquire(\DateTimeImmutable $now): bool
    {
        if ($this->lock && !$this->lock->acquire()) {
            // Reset local state if a Lock is acquired by another Worker and state is not shared through cache.
            $this->reset = true;

            return false;
        }

        if ($this->cache) {
            // When the cache lost the state, restore the local one, unless another Worker held the Lock in the meantime.
            $state = !$this->reset && isset($this->time) ? [$this->time, $this->index, $this->from, 'completed' => $this->completed] : [$now, -1, $now];
            $this->reset = false;

            $state = $this->cache->get($this->name, static function (CacheItemInterface $item) use ($state) {
                $item->expiresAfter(self::CACHE_EXPIRY);

                return $state;
            });
            [$this->time, $this->index, $this->from, $time, $from] = $state + [2 => $now, 3 => null, 4 => null];
            $this->completed = $state['completed'] ?? null;

            if ($time && $from) {
                $this->time = $time->setTimezone($this->time->getTimezone());
                $this->from = $from->setTimezone($this->from->getTimezone());
            }

            $this->saveProgress($this->time, $this->index, $this->completed);
        } elseif ($this->reset) {
            $this->reset = false;
            $this->save($now, -1);
        }

        $this->time ??= $now;
        $this->from ??= $now;

        return true;
    }

    public function from(): \DateTimeImmutable
    {
        return $this->from;
    }

    public function time(): \DateTimeImmutable
    {
        return $this->time;
    }

    public function index(): int
    {
        return $this->index;
    }

    public function save(\DateTimeImmutable $time, int $index): void
    {
        $this->saveProgress($time, $index, null);
    }

    /**
     * @internal
     *
     * @return array<string, true>|null
     */
    public function completed(): ?array
    {
        return $this->completed;
    }

    /**
     * @internal
     *
     * @param array<string, true>|null $completed
     */
    public function saveProgress(\DateTimeImmutable $time, int $index, ?array $completed): void
    {
        $this->completed = $completed;
        $this->time = $time;
        $this->index = $index;
        $this->from ??= $time;
        $from = $this->from;

        // A serialized date can come back one hour off when clocks go back, so the UTC copies keep the exact times.
        // Older versions read only the first three elements.
        $utc = new \DateTimeZone('UTC');
        $state = [$time, $index, $from, $time->setTimezone($utc), $from->setTimezone($utc)];
        if (null !== $completed) {
            $state['completed'] = $completed;
        }

        if (!$this->cache instanceof CacheItemPoolInterface) {
            $this->cache?->get($this->name, static function (CacheItemInterface $item) use ($state) {
                $item->expiresAfter(self::CACHE_EXPIRY);

                return $state;
            }, \INF);

            return;
        }

        $item = $this->cache->getItem($this->name);
        $item->set($state);
        $item->expiresAfter(self::CACHE_EXPIRY);

        // Cache pools report backend failures only through the return value of save(). Going on would
        // load the default state on every tick and skip all runs, or dispatch runs again after a restart.
        if (!$this->cache->save($item)) {
            throw new RuntimeException(\sprintf('Failed to save the "%s" scheduler checkpoint, the cache backend may be unavailable.', $this->name));
        }
    }

    /**
     * Releases State, not Lock.
     *
     * It tries to keep a Lock as long as a Worker is alive.
     */
    public function release(\DateTimeImmutable $now, ?\DateTimeImmutable $nextTime): void
    {
        if (!$this->lock) {
            return;
        }

        if (!$nextTime) {
            $this->lock->release();
        } elseif (0 < $remaining = $this->lock->getRemainingLifetime()) {
            // an expired lock might be held by another worker now; some stores reject TTLs below one second
            if (1 <= $ttl = (float) $nextTime->format('U.u') - (float) $now->format('U.u') + $remaining) {
                $this->lock->refresh($ttl);
            }
        }
    }
}
