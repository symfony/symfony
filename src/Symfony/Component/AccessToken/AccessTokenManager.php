<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken;

use Psr\Cache\CacheException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\AccessToken\Exception\TokenCacheException;
use Symfony\Component\AccessToken\Exception\TokenFetchException;
use Symfony\Component\AccessToken\Exception\TokenLockException;
use Symfony\Component\AccessToken\Exception\TransientTokenFetchException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Caches access tokens and coordinates renewal for a configured identity.
 */
final class AccessTokenManager
{
    private const int RETRY_DELAY = 5;

    private readonly string $cacheKey;

    /**
     * @param CacheItemPoolInterface $cache        A trusted pool for storing access tokens
     * @param string                 $cacheKey     A stable, non-secret key unique to the fetcher configuration
     * @param int                    $expiryLeeway Maximum number of seconds before expiration to attempt renewal
     * @param float                  $lockTtl      Maximum expected renewal time in seconds, including cache operations
     */
    public function __construct(
        private readonly TokenFetcherInterface $fetcher,
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
        string $cacheKey,
        private readonly int $expiryLeeway = 30,
        private readonly ?ClockInterface $clock = null,
        private readonly float $lockTtl = 30.0,
    ) {
        if ('' === $cacheKey) {
            throw new \InvalidArgumentException('The access token cache key must not be empty.');
        }

        if (0 > $expiryLeeway) {
            throw new \InvalidArgumentException('The access token expiry leeway must be zero or a positive number of seconds.');
        }

        if (!is_finite($lockTtl) || 0 >= $lockTtl) {
            throw new \InvalidArgumentException('The access token lock duration must be a positive, finite number of seconds.');
        }

        $this->cacheKey = hash('sha256', 'access-token.'.$cacheKey);
    }

    /**
     * @throws TokenFetchException If a usable access token cannot be obtained
     * @throws TokenCacheException If the cache cannot be accessed
     * @throws TokenLockException  If renewal cannot be coordinated
     */
    public function getToken(): AccessToken
    {
        try {
            $item = $this->cache->getItem($this->cacheKey);
            $cached = $this->readToken($item->isHit() ? $item->get() : null, $this->now());
        } catch (CacheException) {
            throw new TokenCacheException('Could not read the access token cache.');
        }

        if (null !== $cached && $cached['refresh_at'] > $this->now()) {
            return $this->createToken($cached);
        }

        return $this->renew();
    }

    /**
     * Reuses a valid replacement if another caller has already renewed the rejected token.
     *
     * @throws TokenFetchException If a usable replacement cannot be obtained
     * @throws TokenCacheException If the cache cannot be accessed
     * @throws TokenLockException  If renewal cannot be coordinated
     */
    public function renewAfterRejection(#[\SensitiveParameter] AccessToken $rejectedToken): AccessToken
    {
        return $this->renew($rejectedToken);
    }

    private function renew(#[\SensitiveParameter] ?AccessToken $rejectedToken = null): AccessToken
    {
        try {
            $lock = $this->lockFactory->createLock('access-token.'.$this->cacheKey, $this->lockTtl, false);
        } catch (LockExceptionInterface) {
            throw new TokenLockException('Could not acquire the access token renewal lock.');
        }

        try {
            $acquired = $lock->acquire(true);
        } catch (LockExceptionInterface) {
            try {
                $lock->release();
            } catch (LockExceptionInterface) {
                // Preserve the acquisition error if release fails as well.
            }

            $acquired = false;
        }

        if (!$acquired) {
            throw new TokenLockException('Could not acquire the access token renewal lock.');
        }

        $releaseFailed = false;

        try {
            $renewal = $this->renewWhileLocked($lock, $rejectedToken);
        } catch (CacheException) {
            throw new TokenCacheException('Could not access the access token cache during renewal.');
        } catch (LockExceptionInterface) {
            throw new TokenLockException('Could not extend the access token renewal lock.');
        } finally {
            try {
                $lock->release();
            } catch (LockExceptionInterface) {
                $releaseFailed = true;
            }
        }

        $token = $renewal['token'];
        if (null !== $token->expiresAt && $token->expiresAt->getTimestamp() <= $this->now()) {
            throw $renewal['fetchFailure'] ?? new TokenFetchException('The access token expired during renewal.');
        }

        if ($releaseFailed) {
            throw new TokenLockException('Could not release the access token renewal lock.');
        }

        return $token;
    }

    /**
     * @return array{token: AccessToken, fetchFailure?: TransientTokenFetchException}
     */
    private function renewWhileLocked(LockInterface $lock, #[\SensitiveParameter] ?AccessToken $rejectedToken): array
    {
        $item = $this->cache->getItem($this->cacheKey);
        $data = $item->isHit() ? $item->get() : null;
        $now = $this->now();
        $cached = $this->readToken($data, $now);
        $rejectedHash = null !== $rejectedToken ? hash('sha256', $rejectedToken->getValue()) : null;

        if (null !== $rejectedToken) {
            $rejectedExpiration = $rejectedToken->expiresAt?->getTimestamp();
            if (null !== $cached && hash_equals(hash('sha256', $cached['value']), $rejectedHash)) {
                $expiration = max($cached['expires_at'], $rejectedExpiration ?? $cached['expires_at']);
                $data = ['rejected_hash' => $rejectedHash, 'expires_at' => $expiration];
                $this->save($item, $lock, $data, $expiration);
            } else {
                $this->rememberRejection($lock, $rejectedHash, $rejectedExpiration);

                if (null !== $cached) {
                    return ['token' => $this->createToken($cached)];
                }
            }
        } elseif (null !== $cached && $cached['refresh_at'] > $now) {
            return ['token' => $this->createToken($cached)];
        }

        try {
            $token = $this->fetcher->fetch();
        } catch (TransientTokenFetchException $e) {
            $now = $this->now();
            if (null === $rejectedToken && null !== $cached && $cached['expires_at'] > $now) {
                $retryAfter = $e->getRetryAfter()?->getTimestamp() ?? $now + self::RETRY_DELAY;
                $cached['refresh_at'] = min($cached['expires_at'], max($now + 1, $retryAfter));
                $this->save($item, $lock, $cached, $cached['expires_at']);

                return ['token' => $this->createToken($cached), 'fetchFailure' => $e];
            }

            throw $e;
        }

        $value = $token->getValue();
        $hash = hash('sha256', $value);
        $cachedRejection = \is_array($data) && \is_string($data['rejected_hash'] ?? null) ? $data['rejected_hash'] : null;
        $rejectionExpiration = null !== $cachedRejection && \is_int($data['expires_at'] ?? null) ? $data['expires_at'] : null;
        if (null === $rejectionExpiration || $rejectionExpiration <= $this->now()) {
            $cachedRejection = null;
        }

        if ((null !== $rejectedHash && hash_equals($hash, $rejectedHash)) || (null !== $cachedRejection && hash_equals($hash, $cachedRejection)) || $this->isRejected($hash)) {
            throw new TokenFetchException('The token fetcher returned the rejected access token.');
        }

        if (null === $token->expiresAt) {
            $this->refreshLock($lock);

            return ['token' => $token];
        }

        $expiration = $token->expiresAt->getTimestamp();
        $remaining = $expiration - $this->now();

        if (0 >= $remaining) {
            throw new TokenFetchException('The token fetcher returned an expired access token.');
        }

        if (null !== $cachedRejection) {
            $this->rememberRejection($lock, $cachedRejection, $rejectionExpiration);
        }

        $this->save($item, $lock, [
            'value' => $value,
            'expires_at' => $expiration,
            'refresh_at' => $expiration - min($this->expiryLeeway, intdiv($remaining, 2)),
        ], $expiration);

        return ['token' => $token];
    }

    private function rememberRejection(LockInterface $lock, string $hash, ?int $expiration): void
    {
        $now = $this->now();
        if (null === $expiration || $expiration <= $now) {
            return;
        }

        $item = $this->rejectionItem($hash);
        if (!$item->isHit() || !\is_int($cachedExpiration = $item->get()) || $cachedExpiration < $expiration) {
            $this->save($item, $lock, $expiration, $expiration);
        }
    }

    private function isRejected(string $hash): bool
    {
        $item = $this->rejectionItem($hash);

        return $item->isHit() && \is_int($expiration = $item->get()) && $expiration > $this->now();
    }

    private function rejectionItem(string $hash): CacheItemInterface
    {
        return $this->cache->getItem(hash('sha256', 'access-token.rejected.'.$this->cacheKey.'.'.$hash));
    }

    private function save(CacheItemInterface $item, LockInterface $lock, #[\SensitiveParameter] array|int $data, int $expiration): void
    {
        $this->refreshLock($lock);
        $item->set($data)->expiresAt(new \DateTimeImmutable('@'.$expiration));
        if (!$this->cache->save($item)) {
            throw new TokenCacheException('Could not save the access token cache entry.');
        }
    }

    private function refreshLock(LockInterface $lock): void
    {
        if ($lock->isExpired()) {
            throw new TokenLockException('The access token renewal lock expired.');
        }

        $lock->refresh();
    }

    /**
     * @return array{value: string, expires_at: int, refresh_at: int}|null
     */
    private function readToken(#[\SensitiveParameter] mixed $data, int $now): ?array
    {
        if (!\is_array($data) || !\is_string($data['value'] ?? null) || '' === $data['value'] || !\is_int($data['expires_at'] ?? null) || !\is_int($data['refresh_at'] ?? null) || $data['expires_at'] <= $now || $data['refresh_at'] > $data['expires_at']) {
            return null;
        }

        return $data;
    }

    /**
     * @param array{value: string, expires_at: int, refresh_at: int} $data
     */
    private function createToken(#[\SensitiveParameter] array $data): AccessToken
    {
        return new AccessToken($data['value'], new \DateTimeImmutable('@'.$data['expires_at']));
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
