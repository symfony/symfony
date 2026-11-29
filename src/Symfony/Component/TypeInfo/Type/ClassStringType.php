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
use Symfony\Component\TypeInfo\StringRefinement;

/**
 * The name of a class or interface of a given type, such as "class-string<Foo>".
 *
 * @author Martin Rademacher <mano@radebatz.net>
 *
 * @template T of ObjectType
 */
final class ClassStringType extends StringRefinementType
{
    /**
     * @param T $objectType
     */
    public function __construct(
        StringRefinement $refinement,
        private readonly ObjectType $objectType,
    ) {
        if (!$refinement->isClassLike()) {
            throw new InvalidArgumentException(\sprintf('"%s" cannot name a class-like type.', $refinement->value));
        }

        parent::__construct($refinement);
    }

    /**
     * @return T
     */
    public function getObjectType(): ObjectType
    {
        return $this->objectType;
    }

    public function accepts(mixed $value): bool
    {
        return parent::accepts($value) && is_a($value, $this->objectType->getClassName(), true);
    }

    public function __toString(): string
    {
        return \sprintf('%s<%s>', $this->getRefinement()->value, $this->objectType);
    }
}
