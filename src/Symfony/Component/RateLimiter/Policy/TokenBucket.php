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
final class TokenBucket implements LimiterStateInterface
{
    /**
     * __serialize() stores the burst size in a 32-bit field; 2^31-1 is the
     * largest value that also survives the round trip on 32-bit platforms.
     */
    public const MAX_BURST_SIZE = 2147483647;

    private int $tokens;
    private int $burstSize;
    private float $timer;

    /**
     * @param string     $id            unique identifier for this bucket
     * @param int        $initialTokens the initial number of tokens in the bucket (i.e. the max burst size), capped at self::MAX_BURST_SIZE
     * @param Rate       $rate          the fill rate and time of this bucket
     * @param float|null $timer         the current timer of the bucket, defaulting to microtime(true)
     */
    public function __construct(
        private string $id,
        int $initialTokens,
        private Rate $rate,
        ?float $timer = null,
    ) {
        if ($initialTokens < 1) {
            throw new \InvalidArgumentException(\sprintf('Cannot set the limit of "%s" to 0, as that would never accept any hit.', TokenBucketLimiter::class));
        }

        $this->id = $id;
        $this->tokens = $this->burstSize = min($initialTokens, self::MAX_BURST_SIZE);
        $this->rate = $rate;
        $this->timer = $timer ?? microtime(true);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setTimer(float $microtime): void
    {
        $this->timer = $microtime;
    }

    public function getTimer(): float
    {
        return $this->timer;
    }

    public function setTokens(int $tokens): void
    {
        $this->tokens = $tokens;
    }

    public function getAvailableTokens(float $now): int
    {
        $elapsed = max(0, $now - $this->timer);
        $cycleTime = $this->rate->getRefillIntervalInSeconds();
        $cycles = floor($elapsed / $cycleTime);
        if (0.0 === $cycles) {
            return min($this->burstSize, $this->tokens);
        }

        $newTokens = $cycles * $this->rate->getRefillAmount();
        $duration = $cycles * $cycleTime;
        // Preserve the integer return checks when either product approaches the integer range.
        if (abs($newTokens) >= \PHP_INT_MAX || abs($duration) >= \PHP_INT_MAX || is_nan($newTokens)) {
            $newTokens = $this->rate->calculateNewTokensDuringInterval($elapsed);
            if ($newTokens > 0) {
                $this->timer += $this->rate->calculateRefillInterval($elapsed);
            }
        } elseif ($newTokens > 0) {
            $this->timer += (int) $duration;
        }

        $newTokens = (int) $newTokens;

        return min($this->burstSize, $this->tokens + $newTokens);
    }

    public function getExpirationTime(): int
    {
        // The bucket must persist long enough to cover both a natural refill
        // back to the burst size and any outstanding reservation debt — the
        // latter is tracked by a negative token count. Evicting early would
        // lose the debt and let a fresh bucket hand out already-reserved
        // tokens.
        return $this->rate->calculateTimeForTokens(max($this->burstSize, $this->burstSize - $this->tokens));
    }

    public function configure(int $burstSize, Rate $rate): void
    {
        // TokenBucketLimiter enforces a lower burst size. A larger burst size keeps the bucket in storage long enough for limiters that still use that size.
        $this->burstSize = max($this->burstSize, min($burstSize, self::MAX_BURST_SIZE));
        $this->rate = $rate;
    }

    public function __serialize(): array
    {
        return [
            pack('N', $this->burstSize).$this->id => $this->tokens,
            (string) $this->rate => $this->timer,
        ];
    }

    public function __unserialize(array $data): void
    {
        // BC layer for old objects serialized via __sleep
        if (5 === \count($data)) {
            $data = array_values($data);
            if ($data[0] instanceof \Stringable || $data[4] instanceof \Stringable) {
                throw new \BadMethodCallException('Cannot unserialize '.self::class);
            }
            $this->id = $data[0];
            $this->tokens = $data[1];
            $this->timer = $data[2];
            $this->burstSize = $data[3];
            $this->rate = Rate::fromString($data[4]);

            return;
        }

        [$this->tokens, $this->timer] = array_values($data);
        [$pack, $rate] = array_keys($data);
        $this->rate = Rate::fromString($rate);
        $this->burstSize = unpack('Na', $pack)['a'];
        $this->id = substr($pack, 4);
    }
}
