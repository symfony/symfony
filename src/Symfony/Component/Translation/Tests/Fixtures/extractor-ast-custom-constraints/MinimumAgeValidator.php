<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

class MinimumAgeValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        $this->context->buildViolation($constraint->message)->addViolation();

        $this->context->buildViolation('violation')->addViolation();
        $this->context->buildViolation('violation with parameters', ['{{ limit }}' => 18])
            ->setParameter('{{ value }}', 'not a message')
            ->atPath('birthDate')
            ->addViolation();
        $this->context->buildViolation(parameters: [], message: 'violation with named arguments')->addViolation();
        $this->context->buildViolation('violation in another domain')
            ->setParameter('{{ limit }}', 18)
            ->setTranslationDomain('profile')
            ->addViolation();
        $this->context->buildViolation('violation in a dynamic domain')->setTranslationDomain($constraint->domain)->addViolation();
        $this->context->buildViolation('violation that is not translated')->disableTranslation()->addViolation();

        $this->context->addViolation('short violation', ['{{ limit }}' => 18]);
    }
}
