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

if (version_compare(phpversion('redis'), '6.4.0-dev', '>=')) {
    /**
     * @internal
     */
    trait RedisCluster64ProxyTrait
    {
        public function _digest($value): string
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->_digest(...\func_get_args());
        }

        public function bitrangeintarray($key, $start, $end, $options = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitrangeintarray(...\func_get_args());
        }

        public function bless($command, $key = null, $directive = null, $options = null, $key_or_address = null): mixed
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bless(...\func_get_args());
        }

        public function blmovem($src, $dst, $wherefrom, $whereto, $timeout, $options = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->blmovem(...\func_get_args());
        }

        public function delex($key, $options = null): \RedisCluster|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->delex(...\func_get_args());
        }

        public function digest($key): \RedisCluster|string|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->digest(...\func_get_args());
        }

        public function gcra($key, $maxBurst, $requestsPerPeriod, $period, $tokens = 0): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->gcra(...\func_get_args());
        }

        public function himport($op, $hash, $fieldset = null, $fields = []): \RedisCluster|bool|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->himport(...\func_get_args());
        }

        public function increx($key, $value = null, $options = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->increx(...\func_get_args());
        }

        public function lmovem($src, $dst, $wherefrom, $whereto, $options = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->lmovem(...\func_get_args());
        }

        public function msetex($key_vals, $expiry = null): \RedisCluster|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->msetex(...\func_get_args());
        }

        public function reconnect(): bool
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->reconnect(...\func_get_args());
        }

        public function sdiffcard($keys, $options = null): \RedisCluster|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->sdiffcard(...\func_get_args());
        }

        public function sunioncard($keys, $options = null): \RedisCluster|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->sunioncard(...\func_get_args());
        }

        public function wait($key_or_address, $numreplicas, $timeout): \RedisCluster|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->wait(...\func_get_args());
        }

        public function xackdel($key, $group, $ids, $mode = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->xackdel(...\func_get_args());
        }

        public function xdelex($key, $ids, $mode = null): \RedisCluster|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->xdelex(...\func_get_args());
        }
    }
} else {
    /**
     * @internal
     */
    trait RedisCluster64ProxyTrait
    {
    }
}
