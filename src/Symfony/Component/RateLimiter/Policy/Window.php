<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Policy;

use Symfony\Component\RateLimiter\LimiterStateInterface;

/**
 * @author Wouter de Jong <wouter@wouterj.nl>
 *
 * @internal
 */
final class Window implements LimiterStateInterface
{
    private int $hitCount = 0;
    private int $maxSize;
    private float $timer;

    public function __construct(
        private string $id,
        private int $intervalInSeconds,
        int $windowSize,
        ?float $timer = null,
    ) {
        $this->maxSize = $windowSize;
        $this->timer = $timer ?? microtime(true);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getExpirationTime(): ?int
    {
        // Keep the entry alive long enough for any reservation debt to be
        // carried forward, otherwise resets that span an idle interval would
        // re-issue the borrowed tokens and silently double the rate.
        return $this->intervalInSeconds * max(1, (int) ceil($this->hitCount / $this->maxSize));
    }

    public function configure(int $intervalInSeconds, int $windowSize): void
    {
        $this->intervalInSeconds = $intervalInSeconds;

        if ($windowSize !== $this->maxSize && $this->hitCount > 0) {
            // Full windows stay full and the last one is capped at the new size.
            // So a lower size doesn't turn accepted hits into debt, and a larger one doesn't free reserved windows.
            $fullWindows = intdiv($this->hitCount - 1, $this->maxSize);
            $this->hitCount = $fullWindows * $windowSize + min($this->hitCount - $fullWindows * $this->maxSize, $windowSize);
        }

        $this->maxSize = $windowSize;
    }

    public function add(int $hits = 1, ?float $now = null): void
    {
        $now ??= microtime(true);
        if (($now - $this->timer) > $this->intervalInSeconds) {
            // carry any reservation debt forward instead of zeroing it
            $this->hitCount = $this->getCarriedHitCount($now);
            $this->timer = $now;
        }

        $this->hitCount = max(0, $this->hitCount + $hits);
    }

    public function getHitCount(): int
    {
        return $this->hitCount;
    }

    public function getAvailableTokens(float $now): int
    {
        return $this->maxSize - $this->getCarriedHitCount($now);
    }

    /**
     * Returns the hit count after virtually applying any window resets that
     * have occurred between $this->timer and $now, carrying over reservations
     * that exceed the previous window's capacity (debt borrowed from future
     * windows via reserve()).
     */
    private function getCarriedHitCount(float $now): int
    {
        $elapsed = $now - $this->timer;
        if ($elapsed <= $this->intervalInSeconds) {
            return $this->hitCount;
        }

        $windowsElapsed = (int) ($elapsed / $this->intervalInSeconds);

        return max(0, $this->hitCount - $windowsElapsed * $this->maxSize);
    }

    public function calculateTimeForTokens(int $tokens, float $now): int
    {
        return (int) ceil($this->calculateAvailabilityTime($tokens, $now) - $now);
    }

    /**
     * The instant the tokens become available, as a Unix timestamp with microseconds.
     *
     * Unlike the duration returned by calculateTimeForTokens(), it does not move with the clock,
     * so it can be exposed as the moment the limit resets.
     */
    public function calculateAvailabilityTime(int $tokens, float $now): float
    {
        if (($this->maxSize - $this->hitCount) >= $tokens) {
            return $now;
        }

        $inWindow = (int) ceil(($this->hitCount + $tokens) / $this->maxSize) - 1;

        return $this->timer + ($this->intervalInSeconds * $inWindow);
    }

    public function __serialize(): array
    {
        if (0xFFFFFFFF < $this->hitCount) {
            // The compact format only has 32 bits for the count. Older readers also accept this layout.
            return [$this->id, $this->hitCount, $this->intervalInSeconds, $this->maxSize, $this->timer];
        }

        return [
            $this->id => $this->timer,
            pack('NN', $this->hitCount, $this->intervalInSeconds) => $this->maxSize,
        ];
    }

    public function __unserialize(array $data): void
    {
        // BC layer for old objects serialized via __sleep
        if (5 === \count($data)) {
            $data = array_values($data);
            if ($data[0] instanceof \Stringable) {
                throw new \BadMethodCallException('Cannot unserialize '.self::class);
            }
            $this->id = $data[0];
            $this->hitCount = $data[1];
            $this->intervalInSeconds = $data[2];
            $this->maxSize = $data[3];
            $this->timer = $data[4];

            return;
        }

        [$this->timer, $this->maxSize] = array_values($data);
        [$this->id, $pack] = array_keys($data);
        ['a' => $this->hitCount, 'b' => $this->intervalInSeconds] = unpack('Na/Nb', $pack);
    }
}
