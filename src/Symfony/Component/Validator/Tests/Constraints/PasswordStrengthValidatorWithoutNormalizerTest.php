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

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\PasswordStrengthValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

#[RunTestsInSeparateProcesses]
class PasswordStrengthValidatorWithoutNormalizerTest extends ConstraintValidatorTestCase
{
    public static function setUpBeforeClass(): void
    {
        ClassExistsMock::register(PasswordStrengthValidator::class);
        ClassExistsMock::withMockedClasses([\Normalizer::class => false]);
    }

    public static function tearDownAfterClass(): void
    {
        ClassExistsMock::withMockedClasses([]);
    }

    protected function createValidator(): PasswordStrengthValidator
    {
        return new PasswordStrengthValidator(null, 'patterns');
    }

    public function testComposedCharactersAreEstimatedAsWithTheNormalizer()
    {
        $this->assertSame(PasswordStrength::STRENGTH_WEAK, $this->estimate('crème brûlée'));
        $this->assertSame(PasswordStrength::STRENGTH_VERY_WEAK, $this->estimate('bépoèvdljzwauie,ctsrnmç'));
    }

    public function testDecomposedCharactersCountTheirCombiningMarks()
    {
        $this->assertSame(PasswordStrength::STRENGTH_MEDIUM, $this->estimate("cre\u{300}me bru\u{302}le\u{301}e"));
        $this->assertSame(PasswordStrength::STRENGTH_WEAK, $this->estimate("be\u{301}poe\u{300}vdljzwauie,ctsrnmc\u{327}"));
    }

    private function estimate(string $password): int
    {
        $this->context = $this->createContext();
        $this->validate($password, new PasswordStrength(null, PasswordStrength::STRENGTH_VERY_STRONG));

        $violations = $this->context->getViolations();

        return \count($violations) ? (int) $violations->get(0)->getParameters()['{{ strength }}'] : PasswordStrength::STRENGTH_VERY_STRONG;
    }
}
