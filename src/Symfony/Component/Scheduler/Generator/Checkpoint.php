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
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Exception\RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class Checkpoint implements CheckpointInterface
{
    private const CACHE_EXPIRY = 5 * 365 * 86400; // 5 years

    private \DateTimeImmutable $from;
    private \DateTimeImmutable $time;
    private int $index = -1;
    /** @var array<string, int|true>|null */
    private ?array $progress = null;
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
            $state = !$this->reset && isset($this->time) ? [$this->time, $this->index, $this->from, null, null, $this->progress] : [$now, -1, $now];
            $this->reset = false;

            [$this->time, $this->index, $this->from, $time, $from, $this->progress] = $this->cache->get($this->name, static function (CacheItemInterface $item) use ($state) {
                $item->expiresAfter(self::CACHE_EXPIRY);

                return $state;
            }) + [2 => $now, 3 => null, 4 => null, 5 => null];

            if ($time && $from) {
                $this->time = $time->setTimezone($this->time->getTimezone());
                $this->from = $from->setTimezone($this->from->getTimezone());
            }

            $this->save($this->time, $this->index, $this->progress);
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

    /**
     * Returns what was done at the checkpoint's time when some messages might be left, by recurring message id: true when nothing is left, or the number of messages already sent.
     *
     * @internal
     *
     * @return array<string, int|true>|null
     */
    public function progress(): ?array
    {
        return $this->progress;
    }

    /**
     * @param array<string, int|true>|null $progress
     */
    public function save(\DateTimeImmutable $time, int $index, ?array $progress = null): void
    {
        $this->time = $time;
        $this->index = $index;
        $this->progress = $progress;
        $this->from ??= $time;
        $from = $this->from;

        if (!$this->cache) {
            return;
        }

        // A serialized date can come back one hour off when clocks go back, so the UTC copies keep the exact times.
        // Older versions read only the first three elements.
        $utc = new \DateTimeZone('UTC');
        $state = [$time, $index, $from, $time->setTimezone($utc), $from->setTimezone($utc)];
        if ($progress) {
            $state[] = $progress;
        }

        $this->cache->get($this->name, static function (CacheItemInterface $item) use ($state) {
            $item->expiresAfter(self::CACHE_EXPIRY);

            return $state;
        }, \INF, $metadata);

        // Cache pools report backend failures only through the metadata of get().
        // Going on would load the default state on every tick and skip all runs, or dispatch runs again after a restart.
        if (isset($metadata[ItemInterface::METADATA_SAVE_FAILED])) {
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
            if (1 <= $ttl = self::toTimestamp($nextTime) - self::toTimestamp($now) + $remaining) {
                $this->lock->refresh($ttl);
            }
        }
    }

    private static function toTimestamp(\DateTimeInterface $date): float
    {
        return \PHP_INT_SIZE >= 8 ? $date->getTimestamp() + $date->getMicrosecond() / 1e6 : (float) $date->format('U.u');
    }
}
