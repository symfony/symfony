<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Traits;

/**
 * @internal
 */
trait RedisProxyTrait
{
    private \Closure $initializer;
    private ?parent $realInstance = null;
    private ?int $dbIndex = null;

    public static function createLazyProxy(\Closure $initializer, ?self $instance = null): static
    {
        $instance ??= (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        $instance->realInstance = null;
        $instance->dbIndex = null;
        $instance->initializer = $initializer;

        return $instance;
    }

    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        return isset($this->realInstance);
    }

    public function initializeLazyObject(): object
    {
        if (null === $this->realInstance || !$this->needsNewConnection($this->realInstance)) {
            return $this->realInstance ??= ($this->initializer)();
        }

        $redis = ($this->initializer)();

        // Keep the options that the app set on the previous connection, like a prefix
        foreach ((new \ReflectionClass(\Redis::class))->getConstants() as $name => $option) {
            if (str_starts_with($name, 'OPT_') && $redis->getOption($option) !== $value = $this->realInstance->getOption($option)) {
                $redis->setOption($option, $value);
            }
        }

        if (null !== $this->dbIndex && $redis->getDbNum() !== $this->dbIndex) {
            $redis->select($this->dbIndex);
        }

        return $this->realInstance = $redis;
    }

    public function resetLazyObject(): bool
    {
        $this->realInstance = null;
        $this->dbIndex = null;

        return true;
    }

    public function __destruct()
    {
    }

    private function needsNewConnection(object $redis): bool
    {
        if (!$redis instanceof \Redis) {
            return false;
        }

        if ($redis->isConnected()) {
            // Remember the database, phpredis can't tell which one it was after it failed to reconnect
            $this->dbIndex = $redis->getDbNum();
        } elseif (!$redis->getHost()) {
            // Once phpredis failed to reconnect, it never tries again. Only then does getHost() return false, otherwise it connects when needed.
            return true;
        }

        // After a failover, the server can be the former master
        return \Redis::ATOMIC === $redis->getMode() && str_starts_with($redis->getLastError() ?? '', 'READONLY ');
    }
}
