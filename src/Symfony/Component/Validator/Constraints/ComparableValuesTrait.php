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
     * PHP compares values of different kinds in arbitrary ways, for example an array is greater than any number and "abc" is greater than "5".
     */
    private static function canBeCompared(mixed $value1, mixed $value2): bool
    {
        if ($value1 instanceof \DateTimeInterface || $value2 instanceof \DateTimeInterface) {
            return $value1 instanceof \DateTimeInterface && $value2 instanceof \DateTimeInterface;
        }

        if (self::isNumber($value1) || self::isNumber($value2)) {
            return (self::isNumber($value1) || is_numeric($value1)) && (self::isNumber($value2) || is_numeric($value2));
        }

        if (\is_string($value1) && \is_string($value2)) {
            return is_numeric($value1) === is_numeric($value2);
        }

        if (\is_string($value1) || \is_string($value2)) {
            return (\is_string($value1) || \is_object($value1) && method_exists($value1, '__toString'))
                && (\is_string($value2) || \is_object($value2) && method_exists($value2, '__toString'));
        }

        return \gettype($value1) === \gettype($value2);
    }

    private static function isNumber(mixed $value): bool
    {
        return \is_int($value) || \is_float($value) || $value instanceof \GMP || $value instanceof \BcMath\Number || $value instanceof \Decimal\Decimal;
    }
}
