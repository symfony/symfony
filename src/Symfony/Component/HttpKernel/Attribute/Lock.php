<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Attribute;

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * Prevents concurrent requests from running the controller.
 *
 * While another request holds the lock, the request is rejected with a "409 Conflict" response, unless $blocking is enabled, in which case it waits for the lock to be released.
 * Read locks are shared between requests, and exclusive of write locks.
 *
 * The lock is acquired as soon as the controller is known, before its arguments are resolved, unless $key reads them: a Closure, or an Expression that uses `args`.
 *
 * @see https://symfony.com/doc/current/lock.html
 */
#[\Attribute(\Attribute::IS_REPEATABLE | \Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
#[RecoverableAttribute(LockConflictedException::class)]
class Lock
{
    /** @var string[] */
    public readonly array $methods;

    /**
     * @param string|Expression|\Closure $key      The requests sharing the same key contend for the lock: a string where {name} is replaced by the "name" request attribute, such as a route parameter, or an Expression or a Closure evaluating to a string, an integer or a \Stringable object
     * @param string                     $factory  The name of the lock factory to use, as configured under the "lock" resources
     * @param float|null                 $ttl      The maximum expected duration of the request in seconds, after which the lock expires; null falls back to the TTL of the store, 300 seconds by default for the stores that expire locks
     * @param bool                       $blocking Whether to wait for the lock to be released instead of rejecting the request with a "409 Conflict" response
     * @param string[]|string            $methods  HTTP methods to lock; empty means all methods
     * @param bool                       $read     Whether to acquire a read lock, shared with the other read locks of the same key; falls back to a write lock when the store does not support read locks
     *
     * @stable-parameter-names
     */
    public function __construct(
        public readonly string|Expression|\Closure $key,
        public readonly string $factory = 'default',
        public readonly ?float $ttl = 30.0,
        public readonly bool $blocking = false,
        array|string $methods = [],
        public readonly bool $read = false,
    ) {
        if (null !== $this->ttl && $this->ttl <= 0) {
            throw new \InvalidArgumentException(\sprintf('The "$ttl" argument of "%s" must be greater than 0 or null, "%s" given.', static::class, $this->ttl));
        }

        $methods = array_reduce(array_map('strtoupper', (array) $methods), static fn (array $methods, string $method) => array_merge($methods, preg_split('/\s*,\s*/', $method)), []);

        if (\in_array('GET', $methods, true)) {
            $methods[] = 'HEAD';
        }
        $this->methods = $methods;
    }
}
