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
use Symfony\Component\Intl\Util\IntlTestHelper;
use Symfony\Component\Validator\Constraints\AbstractComparison;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;

trait ThrowsOnInvalidStringDatesTestTrait
{
    #[DataProvider('throwsOnInvalidStringDatesProvider')]
    public function testThrowsOnInvalidStringDates(AbstractComparison $constraint, $expectedMessage, $value)
    {
        $this->expectException(ConstraintDefinitionException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->validator->validate($value, $constraint);
    }

    public static function throwsOnInvalidStringDatesProvider(): array
    {
        $constraint = static::createConstraint([
            'value' => 'foo',
        ]);

        return [
            [$constraint, \sprintf('The compared value "foo" could not be converted to a "DateTimeImmutable" instance in the "%s" constraint.', $constraint::class), new \DateTimeImmutable()],
            [$constraint, \sprintf('The compared value "foo" could not be converted to a "DateTime" instance in the "%s" constraint.', $constraint::class), new \DateTime()],
        ];
    }

    public function testInvalidStringDateAtPropertyPath()
    {
        IntlTestHelper::requireIntl($this, '57.1');

        $constraint = $this->createConstraint(['propertyPath' => 'value']);
        $constraint->message = 'Constraint Message';

        $this->setObject(new ComparisonTest_Class('foo'));

        $this->validator->validate(new \DateTimeImmutable('2000-01-01 UTC'), $constraint);

        $this->buildViolation('Constraint Message')
            ->setParameter('{{ value }}', self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"))
            ->setParameter('{{ compared_value }}', '"foo"')
            ->setParameter('{{ compared_value_path }}', 'value')
            ->setParameter('{{ compared_value_type }}', 'string')
            ->setCode($this->getErrorCode())
            ->assertRaised();
    }
}
