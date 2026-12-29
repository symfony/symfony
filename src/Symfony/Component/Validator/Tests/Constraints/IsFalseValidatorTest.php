<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Validator\Constraints\IsFalse;
use Symfony\Component\Validator\Constraints\IsFalseValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class IsFalseValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): IsFalseValidator
    {
        return new IsFalseValidator();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new IsFalse());

        $this->assertNoViolation();
    }

    #[TestWith([false])]
    #[TestWith([0])]
    #[TestWith(['0'])]
    public function testFalseIsValid(mixed $value)
    {
        $this->validate($value, new IsFalse());

        $this->assertNoViolation();
    }

    #[TestWith([true, 'true'])]
    #[TestWith([0.0, '0'])]
    #[TestWith(['', '""'])]
    public function testInvalidValues(mixed $value, string $formatted)
    {
        $this->validate($value, new IsFalse(message: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', $formatted)
            ->setCode(IsFalse::NOT_FALSE_ERROR)
            ->assertRaised();
    }
}
