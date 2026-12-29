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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\PasswordStrengthValidator;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\StringableValue;

class PasswordStrengthValidatorWithClosureTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): PasswordStrengthValidator
    {
        return new PasswordStrengthValidator(static function (string $value) {
            $length = \strlen($value);

            return match (true) {
                $length < 6 => PasswordStrength::STRENGTH_VERY_WEAK,
                $length < 10 => PasswordStrength::STRENGTH_WEAK,
                $length < 15 => PasswordStrength::STRENGTH_MEDIUM,
                $length < 20 => PasswordStrength::STRENGTH_STRONG,
                default => PasswordStrength::STRENGTH_VERY_STRONG,
            };
        });
    }

    #[DataProvider('getValidValues')]
    public function testValidValues(string|\Stringable $value, int $expectedStrength)
    {
        $this->validate($value, new PasswordStrength(minScore: $expectedStrength));

        $this->assertNoViolation();

        if (PasswordStrength::STRENGTH_VERY_STRONG === $expectedStrength) {
            return;
        }

        $this->validate($value, new PasswordStrength(minScore: $expectedStrength + 1));

        $this->buildViolation('The password strength is too low. Please use a stronger password.')
            ->setCode(PasswordStrength::PASSWORD_STRENGTH_ERROR)
            ->setParameter('{{ strength }}', $expectedStrength)
            ->assertRaised();
    }

    public static function getValidValues(): iterable
    {
        yield ['az34tyu', PasswordStrength::STRENGTH_WEAK];
        yield ['A med1um one', PasswordStrength::STRENGTH_MEDIUM];
        yield ['a str0ng3r one doh', PasswordStrength::STRENGTH_STRONG];
        yield [new StringableValue('HeloW0rld'), PasswordStrength::STRENGTH_WEAK];
    }

    #[DataProvider('provideInvalidConstraints')]
    public function testThePasswordIsWeak(PasswordStrength $constraint, string $password, string $expectedMessage, string $expectedCode, string $strength)
    {
        $this->validate($password, $constraint);

        $this->buildViolation($expectedMessage)
            ->setCode($expectedCode)
            ->setParameters([
                '{{ strength }}' => $strength,
            ])
            ->assertRaised();
    }

    public static function provideInvalidConstraints(): iterable
    {
        yield [
            new PasswordStrength(),
            'password',
            'The password strength is too low. Please use a stronger password.',
            PasswordStrength::PASSWORD_STRENGTH_ERROR,
            (string) PasswordStrength::STRENGTH_WEAK,
        ];
        yield [
            new PasswordStrength(minScore: PasswordStrength::STRENGTH_VERY_STRONG),
            'Good password?',
            'The password strength is too low. Please use a stronger password.',
            PasswordStrength::PASSWORD_STRENGTH_ERROR,
            (string) PasswordStrength::STRENGTH_MEDIUM,
        ];
        yield [
            new PasswordStrength(message: 'This password should be strong.'),
            'password',
            'This password should be strong.',
            PasswordStrength::PASSWORD_STRENGTH_ERROR,
            (string) PasswordStrength::STRENGTH_WEAK,
        ];
    }

    public function testAClosureIsAChoiceOfAlgorithm()
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->validate('password', new PasswordStrength());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    public function testAClosureReturningAnIntegerKeepsTheGenericMessage()
    {
        $this->validate('Password1234567', new PasswordStrength(null, PasswordStrength::STRENGTH_VERY_STRONG));

        $this->buildViolation('The password strength is too low. Please use a stronger password.')
            ->setCode(PasswordStrength::PASSWORD_STRENGTH_ERROR)
            ->setParameter('{{ strength }}', (string) PasswordStrength::STRENGTH_STRONG)
            ->assertRaised();
    }

    public function testAClosureAndAnAlgorithmCannotBeCombined()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pass either a password strength estimator or an algorithm, not both.');

        new PasswordStrengthValidator(static fn (string $password): int => PasswordStrength::STRENGTH_VERY_STRONG, 'patterns');
    }
}
