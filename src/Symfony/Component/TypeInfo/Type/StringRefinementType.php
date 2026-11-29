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

use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * A string more specific than "string", such as "non-empty-string" or "numeric-string".
 *
 * @author Martin Rademacher <mano@radebatz.net>
 *
 * @extends BuiltinType<TypeIdentifier::STRING>
 */
class StringRefinementType extends BuiltinType
{
    public function __construct(
        private readonly StringRefinement $refinement,
    ) {
        parent::__construct(TypeIdentifier::STRING);
    }

    public function getRefinement(): StringRefinement
    {
        return $this->refinement;
    }

    public function accepts(mixed $value): bool
    {
        return \is_string($value) && $this->refinement->accepts($value);
    }

    public function __toString(): string
    {
        return $this->refinement->value;
    }
}
