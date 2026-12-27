<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Store;

use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Exception\InvalidTtlException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * MemcachedStore is a PersistingStoreInterface implementation using Memcached as store engine.
 *
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class MemcachedStore implements PersistingStoreInterface
{
    use ExpiringStoreTrait;

    private bool $useExtendedReturn;

    public static function isSupported(): bool
    {
        return \extension_loaded('memcached');
    }

    /**
     * @param int $initialTtl the expiration delay of locks in seconds
     */
    public function __construct(
        private \Memcached $memcached,
        private int $initialTtl = 300,
    ) {
        if (!static::isSupported()) {
            throw new InvalidArgumentException('Memcached extension is required.');
        }

        if ($initialTtl < 1) {
            throw new InvalidArgumentException(\sprintf('"%s()" expects a strictly positive TTL. Got %d.', __METHOD__, $initialTtl));
        }
    }

    public function save(Key $key): void
    {
        $token = $this->getUniqueToken($key);
        $key->reduceLifetime($this->initialTtl);
        if (!$this->memcached->add($this->getKeyName($key), $token, $this->getExpiration($this->initialTtl))) {
            // the lock is already acquired. It could be us. Let's try to put off.
            $this->putOffExpiration($key, $this->initialTtl);
        }

        $this->checkNotExpired($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        if ($ttl < 1) {
            throw new InvalidTtlException(\sprintf('"%s()" expects a TTL greater or equals to 1 second. Got %s.', __METHOD__, $ttl));
        }

        // Interface defines a float value but Store required an integer.
        $ttl = (int) ceil($ttl);
        $expiration = $this->getExpiration($ttl);

        if (!$key->hasState(__CLASS__)) {
            throw new LockConflictedException();
        }

        $token = $this->getUniqueToken($key);

        [$value, $cas] = $this->getValueAndCas($key);

        $key->reduceLifetime($ttl);
        // Could happens when we ask a putOff after a timeout but in luck nobody steal the lock
        if (\Memcached::RES_NOTFOUND === $code = $this->memcached->getResultCode()) {
            if ($this->memcached->add($this->getKeyName($key), $token, $expiration)) {
                return;
            }

            // no luck, with concurrency, someone else acquire the lock
            throw new LockConflictedException();
        }

        if (\Memcached::RES_SERVER_MARKED_DEAD === $code && 1 < \count($this->memcached->getServerList())) {
            // the failed server was just removed from the pool, the next attempt uses another one
            throw new LockConflictedException();
        }

        if (\Memcached::RES_SUCCESS !== $code) {
            throw new LockStorageException($this->memcached->getResultMessage(), $code);
        }

        // Someone else steal the lock
        if ($value !== $token) {
            throw new LockConflictedException();
        }

        if (!$this->memcached->cas($cas, $this->getKeyName($key), $token, $expiration)) {
            throw new LockConflictedException();
        }

        $this->checkNotExpired($key);
    }

    public function delete(Key $key): void
    {
        if (!$key->hasState(__CLASS__)) {
            return;
        }

        $token = $this->getUniqueToken($key);

        [$value, $cas] = $this->getValueAndCas($key);

        if ($value !== $token) {
            // we are not the owner of the lock. Nothing to do.
            return;
        }

        // To avoid concurrency in deletion, the trick is to extends the TTL then deleting the key
        if (!$this->memcached->cas($cas, $this->getKeyName($key), $token, 2)) {
            // Someone steal our lock. It does not belongs to us anymore. Nothing to do.
            return;
        }

        // Now, we are the owner of the lock for 2 more seconds, we can delete it.
        $this->memcached->delete($this->getKeyName($key));
    }

    public function exists(Key $key): bool
    {
        if (!$key->hasState(__CLASS__)) {
            return false;
        }

        return $this->memcached->get($this->getKeyName($key)) === $this->getUniqueToken($key);
    }

    private function getUniqueToken(Key $key): string
    {
        if (!$key->hasState(__CLASS__)) {
            $token = base64_encode(random_bytes(32));
            $key->setState(__CLASS__, $token);
        }

        return $key->getState(__CLASS__);
    }

    private function getExpiration(int $ttl): int
    {
        // memcached reads an expiration longer than 30 days as a Unix timestamp, which its text protocol parses as a 32-bit signed integer
        return $ttl > 30 * 86400 ? min(time() + $ttl, 2147483647) : $ttl;
    }

    private function getValueAndCas(Key $key): array
    {
        if ($this->useExtendedReturn ??= version_compare(phpversion('memcached'), '2.9.9', '>')) {
            $extendedReturn = $this->memcached->get($this->getKeyName($key), null, \Memcached::GET_EXTENDED);
            if (\Memcached::GET_ERROR_RETURN_VALUE === $extendedReturn) {
                return [$extendedReturn, 0.0];
            }

            return [$extendedReturn['value'], $extendedReturn['cas']];
        }

        $cas = 0.0;
        $value = $this->memcached->get($this->getKeyName($key), null, $cas);

        return [$value, $cas];
    }

    /**
     * Returns the name of the key in memcached, hashing the names that memcached rejects.
     *
     * Keys can't be longer than 250 bytes, prefix included. With the text protocol, they can't contain
     * spaces or control characters, nor non-ASCII characters with php-memcached < 3.3 or its verify_key
     * option. With the binary protocol, php-memcached only rejects "\n".
     */
    private function getKeyName(Key $key): string
    {
        $name = (string) $key;

        if ($this->memcached->getOption(\Memcached::OPT_BINARY_PROTOCOL)) {
            $invalidChars = '/\n/';
        } elseif ($this->memcached->getOption(\Memcached::OPT_VERIFY_KEY) || version_compare(phpversion('memcached'), '3.3', '<')) {
            $invalidChars = '/[^\x21-\x7E]/';
        } else {
            $invalidChars = '/[\x00-\x20\x7F]/';
        }

        if ('' === $name || \strlen($this->memcached->getOption(\Memcached::OPT_PREFIX_KEY).$name) > 250 || preg_match($invalidChars, $name)) {
            return hash('sha256', $name);
        }

        return $name;
    }
}
