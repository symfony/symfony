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
    trait Redis64ProxyTrait
    {
        public function _digest($value): string
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->_digest(...\func_get_args());
        }

        public function bitrangeintarray($key, $start, $end, $options = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bitrangeintarray(...\func_get_args());
        }

        public function bless($command, $key = null, $directive = null, $options = null): mixed
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->bless(...\func_get_args());
        }

        public function blmovem($src, $dst, $wherefrom, $whereto, $timeout, $options = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->blmovem(...\func_get_args());
        }

        public function delex($key, $options = null): \Redis|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->delex(...\func_get_args());
        }

        public function digest($key): \Redis|string|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->digest(...\func_get_args());
        }

        public function gcra($key, $maxBurst, $requestsPerPeriod, $period, $tokens = 0): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->gcra(...\func_get_args());
        }

        public function himport($op, $hash = null, $fieldset = null, $fields = []): \Redis|bool|int
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->himport(...\func_get_args());
        }

        public function incrEx($key, $value = null, $options = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->incrEx(...\func_get_args());
        }

        public function lmovem($src, $dst, $wherefrom, $whereto, $options = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->lmovem(...\func_get_args());
        }

        public function msetex($key_vals, $expiry = null): \Redis|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->msetex(...\func_get_args());
        }

        public function reconnect(): bool
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->reconnect(...\func_get_args());
        }

        public function sdiffcard($keys, $options = null): \Redis|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->sdiffcard(...\func_get_args());
        }

        public function sunioncard($keys, $options = null): \Redis|int|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->sunioncard(...\func_get_args());
        }

        public function xackdel($key, $group, $ids, $mode = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->xackdel(...\func_get_args());
        }

        public function xdelex($key, $ids, $mode = null): \Redis|array|false
        {
            return ($this->lazyObjectState->realInstance ??= ($this->lazyObjectState->initializer)())->xdelex(...\func_get_args());
        }
    }
} else {
    /**
     * @internal
     */
    trait Redis64ProxyTrait
    {
    }
}
