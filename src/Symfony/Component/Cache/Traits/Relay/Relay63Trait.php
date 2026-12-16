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
            return $this->initializeLazyObject()->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = 0, $end = -1, $bybit = false): \Relay\Relay|false|int
        {
            return $this->initializeLazyObject()->bitpos(...\func_get_args());
        }

        public function cmsMerge($dstkey, $keys, $weights = null): \Relay\Relay|bool
        {
            return $this->initializeLazyObject()->cmsMerge(...\func_get_args());
        }

        public function replicaof($host = null, $port = 6379): \Relay\Relay|bool
        {
            return $this->initializeLazyObject()->replicaof(...\func_get_args());
        }

        public function vemb($key, $element, $raw = false): \Relay\Relay|array|false|null
        {
            return $this->initializeLazyObject()->vemb(...\func_get_args());
        }

        public function vgetattr($key, $element, $raw = false): \Relay\Relay|array|false|string|null
        {
            return $this->initializeLazyObject()->vgetattr(...\func_get_args());
        }

        public function vinfo($key): \Relay\Relay|array|false|null
        {
            return $this->initializeLazyObject()->vinfo(...\func_get_args());
        }

        public function vrandmember($key, $count = 0): \Relay\Relay|array|false|string|null
        {
            return $this->initializeLazyObject()->vrandmember(...\func_get_args());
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
            return $this->initializeLazyObject()->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = null, $end = null, $bybit = false): \Relay\Relay|false|int
        {
            return $this->initializeLazyObject()->bitpos(...\func_get_args());
        }

        public function cmsMerge($dstkey, $keys, $weights = []): \Relay\Relay|bool
        {
            return $this->initializeLazyObject()->cmsMerge(...\func_get_args());
        }

        public function replicaof($host = null, $port = 0): \Relay\Relay|bool
        {
            return $this->initializeLazyObject()->replicaof(...\func_get_args());
        }

        public function vemb($key, $element, $raw = false): \Relay\Relay|array|false
        {
            return $this->initializeLazyObject()->vemb(...\func_get_args());
        }

        public function vgetattr($key, $element, $raw = false): \Relay\Relay|array|false|string
        {
            return $this->initializeLazyObject()->vgetattr(...\func_get_args());
        }

        public function vinfo($key): \Relay\Relay|array|false
        {
            return $this->initializeLazyObject()->vinfo(...\func_get_args());
        }

        public function vrandmember($key, $count = 0): \Relay\Relay|array|false|string
        {
            return $this->initializeLazyObject()->vrandmember(...\func_get_args());
        }
    }
}
