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

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * @author Christian Flothmann <christian.flothmann@sensiolabs.de>
 */
class ValidValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Valid) {
            throw new UnexpectedTypeException($constraint, Valid::class);
        }

        if (null === $value) {
            return;
        }

        $context = $this->context;
        $validator = $context->getValidator()->inContext($context);
        $traversal = $constraint->traverse ? null : new Valid(traverse: false);
        $group = $context->getGroup();

        if ('*' !== $group || !$constraint->restrictGroups || null === $constraint->groups) {
            $validator->validate($value, $traversal, $group);

            return;
        }

        if (!$context instanceof ExecutionContext) {
            $validator->validate($value, $traversal, $constraint->groups);

            return;
        }

        $previousGroups = $context->getWildcardGroups();
        $context->setWildcardGroups(null === $previousGroups ? $constraint->groups : array_intersect($previousGroups, $constraint->groups));

        try {
            $validator->validate($value, $traversal, '*');
        } finally {
            $context->setWildcardGroups($previousGroups);
        }
    }
}
