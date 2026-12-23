<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock;

/**
 * An exclusive grant with a decimal token ordered only within the same resource and store.
 *
 * The destination must check the token atomically with the write.
 */
final class FencedLock
{
    /**
     * @internal
     */
    public function __construct(
        public readonly string $token,
        private readonly \Closure $refresh,
        private readonly \Closure $release,
    ) {
    }

    public function refresh(): void
    {
        ($this->refresh)();
    }

    public function release(): void
    {
        ($this->release)();
    }
}
