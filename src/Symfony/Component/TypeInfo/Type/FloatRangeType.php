<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Type;

use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * A float between two bounds, both included, such as "float<0.0, 1.0>" or "non-negative-float".
 *
 * A null bound is an open end, and so are "-INF" as the minimum and "INF" as the maximum.
 * NAN is in no range, so "float<min, max>" is "float" without NAN.
 *
 * @author Martin Rademacher <mano@radebatz.net>
 *
 * @extends BuiltinType<TypeIdentifier::FLOAT>
 */
final class FloatRangeType extends BuiltinType
{
    private readonly ?float $min;
    private readonly ?float $max;

    public function __construct(?float $min = null, ?float $max = null)
    {
        if ((null !== $min && is_nan($min)) || (null !== $max && is_nan($max))) {
            throw new InvalidArgumentException('The bounds of a float range cannot be NAN.');
        }

        if (\INF === $min || -\INF === $max) {
            throw new InvalidArgumentException('The minimum of a float range cannot be "INF", nor its maximum "-INF".');
        }

        if (null !== $min && null !== $max && $min > $max) {
            throw new InvalidArgumentException(\sprintf('The minimum of a float range cannot be greater than its maximum, "%s" and "%s" given.', var_export($min, true), var_export($max, true)));
        }

        // an infinite end is open, and "-0.0" is "0.0", so that a range has a single form
        $this->min = null === $min || -\INF === $min ? null : $min + 0.0;
        $this->max = null === $max || \INF === $max ? null : $max + 0.0;

        parent::__construct(TypeIdentifier::FLOAT);
    }

    public function getMin(): ?float
    {
        return $this->min;
    }

    public function getMax(): ?float
    {
        return $this->max;
    }

    public function accepts(mixed $value): bool
    {
        return \is_float($value) && !is_nan($value) && (null === $this->min || $this->min <= $value) && (null === $this->max || $value <= $this->max);
    }

    public function __toString(): string
    {
        return \sprintf('float<%s, %s>', null === $this->min ? 'min' : var_export($this->min, true), null === $this->max ? 'max' : var_export($this->max, true));
    }
}
