<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

use Predis\Response\ErrorInterface;
use Relay\Cluster as RelayCluster;
use Relay\Relay;

/**
 * Redis based session storage handler based on the Redis class
 * provided by the PHP redis extension.
 *
 * @author Dalibor Karlović <dalibor@flexolabs.io>
 */
class RedisSessionHandler extends AbstractSessionHandler
{
    /**
     * Key prefix for shared environments.
     */
    private string $prefix;

    /**
     * Time to live in seconds.
     */
    private int|\Closure|null $ttl;

    /**
     * The id of the session that existed when it was read.
     */
    private ?string $existingSessionId = null;

    /**
     * List of available options:
     *  * prefix: The prefix to use for the keys in order to avoid collision on the Redis server
     *  * ttl: The time to live in seconds.
     *
     * @throws \InvalidArgumentException When unsupported client or options are passed
     */
    public function __construct(
        private \Redis|Relay|RelayCluster|\RedisArray|\RedisCluster|\Predis\ClientInterface $redis,
        array $options = [],
    ) {
        if ($diff = array_diff(array_keys($options), ['prefix', 'ttl'])) {
            throw new \InvalidArgumentException(\sprintf('The following options are not supported "%s".', implode(', ', $diff)));
        }

        $this->prefix = $options['prefix'] ?? 'sf_s';
        $this->ttl = $options['ttl'] ?? null;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string|false
    {
        $data = $this->redis->get($this->prefix.$sessionId);

        if ($data instanceof ErrorInterface) {
            return false;
        }

        $data = $data ?: '';
        $this->existingSessionId = '' !== $data ? $sessionId : null;

        return $data;
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        $ttl = (int) (($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime'));

        if ($sessionId !== $this->existingSessionId) {
            $result = $this->redis->setEx($this->prefix.$sessionId, $ttl, $data);

            return $result && !$result instanceof ErrorInterface;
        }

        // A session destroyed after it was read, for example by a concurrent logout, must not be recreated
        if ($this->redis instanceof \Predis\ClientInterface) {
            $result = $this->redis->set($this->prefix.$sessionId, $data, 'EX', $ttl, 'XX');
        } else {
            $result = $this->redis->set($this->prefix.$sessionId, $data, ['xx', 'ex' => $ttl]);
        }

        return !$result instanceof ErrorInterface;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        static $unlink = true;

        if ($sessionId === $this->existingSessionId) {
            $this->existingSessionId = null;
        }

        if ($unlink) {
            try {
                $unlink = false !== $this->redis->unlink($this->prefix.$sessionId);
            } catch (\Throwable) {
                $unlink = false;
            }
        }

        if (!$unlink) {
            $this->redis->del($this->prefix.$sessionId);
        }

        return true;
    }

    #[\ReturnTypeWillChange]
    public function close(): bool
    {
        return true;
    }

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        // PHP 8.6 calls updateTimestamp() instead of write() for a session that is still empty
        if ('' === $data || (\function_exists('igbinary_serialize') && igbinary_serialize([]) === $data)) {
            return $this->destroy($sessionId);
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');

        $key = $this->prefix.$sessionId;
        $result = $this->redis->expire($key, (int) $ttl);

        if ($result instanceof ErrorInterface) {
            return false;
        }

        // A concurrent logout may have removed the session since it was read.
        return $result || ($sessionId === $this->existingSessionId && 0 === $this->redis->exists($key));
    }
}
