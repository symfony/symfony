<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Bridge\HttpKernel;

/**
 * @experimental
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Idempotent
{
    public function __construct(public string $operation)
    {
        if ('' === $operation) {
            throw new \InvalidArgumentException('An operation name is required.');
        }
    }
}
