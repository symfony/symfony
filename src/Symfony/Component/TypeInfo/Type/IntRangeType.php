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
 * An integer between two bounds, such as "int<0, 100>" or "positive-int".
 *
 * A null bound is an open end, and so are "PHP_INT_MIN" and "PHP_INT_MAX".
 * A range open at both ends is "int", so it cannot be created.
 *
 * @author Martin Rademacher <mano@radebatz.net>
 *
 * @extends BuiltinType<TypeIdentifier::INT>
 */
final class IntRangeType extends BuiltinType
{
    private readonly ?int $min;
    private readonly ?int $max;

    public function __construct(?int $min = null, ?int $max = null)
    {
        if (null !== $min && null !== $max && $min > $max) {
            throw new InvalidArgumentException(\sprintf('The minimum of an integer range cannot be greater than its maximum, "%d" and "%d" given.', $min, $max));
        }

        // an end at the integer limit is open, so that a range has a single form
        $this->min = \PHP_INT_MIN === $min ? null : $min;
        $this->max = \PHP_INT_MAX === $max ? null : $max;

        if (null === $this->min && null === $this->max) {
            throw new InvalidArgumentException('An integer range cannot be open at both ends, use "Type::int()" instead.');
        }

        parent::__construct(TypeIdentifier::INT);
    }

    public function getMin(): ?int
    {
        return $this->min;
    }

    public function getMax(): ?int
    {
        return $this->max;
    }

    public function accepts(mixed $value): bool
    {
        return \is_int($value) && (null === $this->min || $this->min <= $value) && (null === $this->max || $value <= $this->max);
    }

    public function __toString(): string
    {
        return \sprintf('int<%s, %s>', $this->min ?? 'min', $this->max ?? 'max');
    }
}
