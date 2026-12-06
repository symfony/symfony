<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Attribute;

use Symfony\Component\Serializer\Exception\InvalidArgumentException;

/**
 * Maps the fields of an object to prefixed fields on its parent.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class Unwrapped
{
    public function __construct(
        public readonly string $prefix,
    ) {
        if ('' === $prefix) {
            throw new InvalidArgumentException('An unwrapped property requires a non-empty prefix.');
        }
    }
}
