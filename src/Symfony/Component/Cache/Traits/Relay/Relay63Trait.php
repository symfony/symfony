<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Traits\Relay;

if (version_compare(phpversion('relay'), '0.63.0', '>=')) {
    /**
     * @internal
     */
    trait Relay63Trait
    {
        public function bitcount($key, $start = 0, $end = -1, $bybit = false): \Relay\Relay|false|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = 0, $end = -1, $bybit = false): \Relay\Relay|false|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitpos(...\func_get_args());
        }

        public function replicaof($host = null, $port = 6379): \Relay\Relay|bool
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->replicaof(...\func_get_args());
        }
    }
} else {
    /**
     * @internal
     */
    trait Relay63Trait
    {
        public function bitcount($key, $start = 0, $end = -1, $by_bit = false): \Relay\Relay|false|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = null, $end = null, $bybit = false): \Relay\Relay|false|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitpos(...\func_get_args());
        }

        public function replicaof($host = null, $port = 0): \Relay\Relay|bool
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->replicaof(...\func_get_args());
        }
    }
}
