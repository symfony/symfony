<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Constraints;

/**
 * @internal
 */
trait ComparableValuesTrait
{
    /**
     * PHP compares a number and a non-numeric string as strings, and a date with something that isn't a date in arbitrary ways.
     */
    private static function canBeCompared(mixed $value1, mixed $value2): bool
    {
        if ((\is_int($value1) || \is_float($value1)) && \is_string($value2) && !is_numeric($value2)
            || (\is_int($value2) || \is_float($value2)) && \is_string($value1) && !is_numeric($value1)
        ) {
            return false;
        }

        return ($value1 instanceof \DateTimeInterface) === ($value2 instanceof \DateTimeInterface);
    }
}
