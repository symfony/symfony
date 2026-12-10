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

use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * A single integer, float or string value, such as "42" or "'draft'".
 *
 * @author Martin Rademacher <mano@radebatz.net>
 *
 * @template T of int|float|string
 *
 * @extends BuiltinType<(
 *     T is int ? TypeIdentifier::INT :
 *     T is float ? TypeIdentifier::FLOAT :
 *     TypeIdentifier::STRING
 * )>
 */
final class LiteralType extends BuiltinType
{
    /**
     * @param T $value
     */
    public function __construct(
        private readonly int|float|string $value,
    ) {
        parent::__construct(match (true) {
            \is_int($value) => TypeIdentifier::INT,
            \is_float($value) => TypeIdentifier::FLOAT,
            default => TypeIdentifier::STRING,
        });
    }

    /**
     * @return T
     */
    public function getValue(): int|float|string
    {
        return $this->value;
    }

    public function accepts(mixed $value): bool
    {
        return $value === $this->value;
    }

    public function __toString(): string
    {
        return match (true) {
            \is_string($this->value) => "'".addcslashes($this->value, "'\\")."'",
            \is_float($this->value) => var_export($this->value, true),
            default => (string) $this->value,
        };
    }
}
