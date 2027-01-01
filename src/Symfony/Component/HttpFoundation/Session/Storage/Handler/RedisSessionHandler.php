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

use Predis\Command\Processor\KeyPrefixProcessor;
use Predis\Response\ErrorInterface;
use Relay\Cluster as RelayCluster;
use Relay\Relay;
use Symfony\Component\HttpFoundation\Session\SessionUtils;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Redis based session storage handler based on the Redis class
 * provided by the PHP redis extension.
 *
 * @author Dalibor Karlović <dalibor@flexolabs.io>
 */
class RedisSessionHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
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
        if (SessionUtils::isEmptySession($data)) {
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

    public function clear(): void
    {
        // SCAN returns full keys, while the client adds its own prefix to the keys to delete
        if ($this->redis instanceof \Predis\ClientInterface) {
            $processor = $this->redis->getOptions()->prefix;
            $clientPrefix = $processor instanceof KeyPrefixProcessor ? $processor->getPrefix() : '';
            $scanPrefix = false;
        } else {
            $isRelay = $this->redis instanceof Relay || $this->redis instanceof RelayCluster;
            $clientPrefix = $this->redis->getOption($isRelay ? Relay::OPT_PREFIX : \Redis::OPT_PREFIX);
            $scanOption = $this->redis->getOption($isRelay ? Relay::OPT_SCAN : \Redis::OPT_SCAN);

            if ($this->redis instanceof \RedisArray) {
                $clientPrefix = current($clientPrefix);
                $scanOption = current($scanOption);
            }

            $scanPrefix = ($isRelay ? Relay::SCAN_PREFIX : \Redis::SCAN_PREFIX) & $scanOption;
        }

        // Depending on its version, Relay\Cluster ignores the SCAN_PREFIX option, so this method doesn't use it
        $disableScanPrefix = $scanPrefix && $this->redis instanceof RelayCluster;
        $clientPrefixLength = \strlen($clientPrefix ?? '');
        $pattern = addcslashes(($scanPrefix && !$disableScanPrefix ? '' : $clientPrefix).$this->prefix, '*?[]\\').'*';

        if ($this->redis instanceof \Predis\ClientInterface) {
            $cursor = 0;
            do {
                [$cursor, $keys] = $this->redis->scan($cursor, 'MATCH', $pattern, 'COUNT', 1000);
                if ($keys) {
                    $this->redis->del(substr_replace($keys, '', 0, $clientPrefixLength));
                }
            } while ($cursor);

            return;
        }

        if ($this->redis instanceof \RedisCluster || $this->redis instanceof RelayCluster) {
            if ($disableScanPrefix) {
                $this->redis->setOption(Relay::OPT_SCAN, Relay::SCAN_NOPREFIX);
            }

            try {
                foreach ($this->redis->_masters() as $master) {
                    $cursor = null;
                    do {
                        $keys = $this->redis->scan($cursor, $master, $pattern, 1000);
                        if ($keys) {
                            $this->redis->del(...substr_replace($keys, '', 0, $clientPrefixLength));
                        }
                    } while ($cursor);
                }
            } finally {
                if ($disableScanPrefix) {
                    $this->redis->setOption(Relay::OPT_SCAN, Relay::SCAN_PREFIX);
                }
            }

            return;
        }

        if ($this->redis instanceof \RedisArray) {
            foreach ($this->redis->_hosts() as $host) {
                $instance = $this->redis->_instance($host);
                $cursor = null;
                do {
                    $keys = $instance->scan($cursor, $pattern, 1000);
                    if ($keys) {
                        $instance->del(...substr_replace($keys, '', 0, $clientPrefixLength));
                    }
                } while ($cursor);
            }

            return;
        }

        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, $pattern, 1000);
            if ($keys) {
                $this->redis->del(...substr_replace($keys, '', 0, $clientPrefixLength));
            }
        } while ($cursor);
    }

    /**
     * Closes the connection when it reconnects lazily on next use.
     */
    public function shutdown(): void
    {
        if ($this->redis instanceof ResetInterface) {
            $this->redis->reset();
        }
    }
}
