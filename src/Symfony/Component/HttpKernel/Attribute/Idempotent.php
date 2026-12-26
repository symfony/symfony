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

/**
 * @experimental
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final class Idempotent
{
    /**
     * @param string|Expression|\Closure $key      The authorized scope for the client's Idempotency-Key, e.g. "orders:{account}"
     * @param string                     $factory  The name of the lock factory
     * @param int                        $ttl      How long to keep the completed response, in seconds
     * @param bool                       $required Whether to reject requests without an Idempotency-Key header
     */
    public function __construct(
        public readonly string|Expression|\Closure $key,
        public readonly string $factory = 'default',
        public readonly int $ttl = 86400,
        public readonly bool $required = true,
    ) {
        if ($ttl <= 0) {
            throw new \InvalidArgumentException(\sprintf('The "$ttl" argument of "%s" must be greater than 0, "%d" given.', self::class, $ttl));
        }
    }
}
