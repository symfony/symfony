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
    trait RelayCluster63Trait
    {
        public function bitcount($key, $start = 0, $end = -1, $bybit = false): \Relay\Cluster|false|int
        {
            return $this->initializeLazyObject()->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = 0, $end = -1, $bybit = false): \Relay\Cluster|false|int
        {
            return $this->initializeLazyObject()->bitpos(...\func_get_args());
        }

        public function flushall($key_or_address, $async = false): \Relay\Cluster|bool
        {
            return $this->initializeLazyObject()->flushall(...\func_get_args());
        }

        public function flushdb($key_or_address, $async = false): \Relay\Cluster|bool
        {
            return $this->initializeLazyObject()->flushdb(...\func_get_args());
        }

        public function set($key, $value, $options = null): \Relay\Cluster|bool|string|null
        {
            return $this->initializeLazyObject()->set(...\func_get_args());
        }

        public function vemb($key, $element, $raw = false): \Relay\Cluster|array|false|null
        {
            return $this->initializeLazyObject()->vemb(...\func_get_args());
        }

        public function vgetattr($key, $element, $raw = false): \Relay\Cluster|array|false|string|null
        {
            return $this->initializeLazyObject()->vgetattr(...\func_get_args());
        }

        public function vinfo($key): \Relay\Cluster|array|false|null
        {
            return $this->initializeLazyObject()->vinfo(...\func_get_args());
        }

        public function vrandmember($key, $count = 0): \Relay\Cluster|array|false|string|null
        {
            return $this->initializeLazyObject()->vrandmember(...\func_get_args());
        }

        public function xadd($key, $id, $values, $maxlen = 0, $approx = false, $nomkstream = false): \Relay\Cluster|false|string|null
        {
            return $this->initializeLazyObject()->xadd(...\func_get_args());
        }

        public function zrank($key, $rank, $withscore = false): \Relay\Cluster|array|false|int|null
        {
            return $this->initializeLazyObject()->zrank(...\func_get_args());
        }

        public function zrevrank($key, $rank, $withscore = false): \Relay\Cluster|array|false|int|null
        {
            return $this->initializeLazyObject()->zrevrank(...\func_get_args());
        }

        public function zscore($key, $member): \Relay\Cluster|false|float|null
        {
            return $this->initializeLazyObject()->zscore(...\func_get_args());
        }
    }
} else {
    /**
     * @internal
     */
    trait RelayCluster63Trait
    {
        public function bitcount($key, $start = 0, $end = -1, $by_bit = false): \Relay\Cluster|false|int
        {
            return $this->initializeLazyObject()->bitcount(...\func_get_args());
        }

        public function bitpos($key, $bit, $start = null, $end = null, $by_bit = false): \Relay\Cluster|false|int
        {
            return $this->initializeLazyObject()->bitpos(...\func_get_args());
        }

        public function flushall($key_or_address, $sync = null): \Relay\Cluster|bool
        {
            return $this->initializeLazyObject()->flushall(...\func_get_args());
        }

        public function flushdb($key_or_address, $sync = null): \Relay\Cluster|bool
        {
            return $this->initializeLazyObject()->flushdb(...\func_get_args());
        }

        public function set($key, $value, $options = null): \Relay\Cluster|bool|string
        {
            return $this->initializeLazyObject()->set(...\func_get_args());
        }

        public function vemb($key, $element, $raw = false): \Relay\Cluster|array|false
        {
            return $this->initializeLazyObject()->vemb(...\func_get_args());
        }

        public function vgetattr($key, $element, $raw = false): \Relay\Cluster|array|false|string
        {
            return $this->initializeLazyObject()->vgetattr(...\func_get_args());
        }

        public function vinfo($key): \Relay\Cluster|array|false
        {
            return $this->initializeLazyObject()->vinfo(...\func_get_args());
        }

        public function vrandmember($key, $count = 0): \Relay\Cluster|array|false|string
        {
            return $this->initializeLazyObject()->vrandmember(...\func_get_args());
        }

        public function xadd($key, $id, $values, $maxlen = 0, $approx = false, $nomkstream = false): \Relay\Cluster|false|string
        {
            return $this->initializeLazyObject()->xadd(...\func_get_args());
        }

        public function zrank($key, $rank, $withscore = false): \Relay\Cluster|array|false|int
        {
            return $this->initializeLazyObject()->zrank(...\func_get_args());
        }

        public function zrevrank($key, $rank, $withscore = false): \Relay\Cluster|array|false|int
        {
            return $this->initializeLazyObject()->zrevrank(...\func_get_args());
        }

        public function zscore($key, $member): \Relay\Cluster|false|float
        {
            return $this->initializeLazyObject()->zscore(...\func_get_args());
        }
    }
}
