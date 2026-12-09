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

use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanValidator;
use Symfony\Component\Validator\Tests\IcuCompatibilityTrait;

/**
 * @author Daniel Holmes <daniel@danielholmes.org>
 */
class GreaterThanValidatorTest extends AbstractComparisonValidatorTestCase
{
    use CompareWithNullValueAtPropertyAtTestTrait;
    use IcuCompatibilityTrait;
    use InvalidComparisonToValueTestTrait;
    use ThrowsOnInvalidStringDatesTestTrait;
    use ValidComparisonToValueTrait;

    protected function createValidator(): GreaterThanValidator
    {
        return new GreaterThanValidator();
    }

    protected static function createConstraint(?array $options = null): Constraint
    {
        if (null !== $options) {
            return new GreaterThan(...$options);
        }

        return new GreaterThan();
    }

    protected function getErrorCode(): ?string
    {
        return GreaterThan::TOO_LOW_ERROR;
    }

    public static function provideValidComparisons(): array
    {
        return [
            [2, 1],
            [new \DateTime('2005/01/01'), new \DateTime('2001/01/01')],
            [new \DateTime('2005/01/01'), '2001/01/01'],
            [new \DateTime('2005/01/01 UTC'), '2001/01/01 UTC'],
            [new ComparisonTest_Class(5), new ComparisonTest_Class(4)],
            ['333', '22'],
            ['15', 10],
            [[1, 2], [1]],
            [true, false],
            [new ComparisonTest_Class(5), '4'],
            [null, 1],
        ];
    }

    public static function provideValidComparisonsToPropertyPath(): array
    {
        return [
            [6],
        ];
    }

    public static function provideInvalidComparisons(): array
    {
        return [
            [1, '1', 2, '2', 'int'],
            [2, '2', 2, '2', 'int'],
            [new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), new \DateTime('2005/01/01'), self::normalizeIcuSpaces("Jan 1, 2005, 12:00\u{202F}AM"), 'DateTime'],
            [new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), 'DateTime'],
            [new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), '2005/01/01', self::normalizeIcuSpaces("Jan 1, 2005, 12:00\u{202F}AM"), 'DateTime'],
            [new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), '2000/01/01', self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), 'DateTime'],
            [new \DateTime('2000/01/01 UTC'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), '2005/01/01 UTC', self::normalizeIcuSpaces("Jan 1, 2005, 12:00\u{202F}AM"), 'DateTime'],
            [new \DateTime('2000/01/01 UTC'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), '2000/01/01 UTC', self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), 'DateTime'],
            [new ComparisonTest_Class(4), '4', new ComparisonTest_Class(5), '5', __NAMESPACE__.'\ComparisonTest_Class'],
            [new ComparisonTest_Class(5), '5', new ComparisonTest_Class(5), '5', __NAMESPACE__.'\ComparisonTest_Class'],
            ['22', '"22"', '333', '"333"', 'string'],
            ['22', '"22"', '22', '"22"', 'string'],
            ['abc', '"abc"', 10, '10', 'int'],
            [new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), 0, '0', 'int'],
            [5, '5', new \DateTime('2000/01/01'), self::normalizeIcuSpaces("Jan 1, 2000, 12:00\u{202F}AM"), 'DateTime'],
            [[1], 'array', 0, '0', 'int'],
            [[1], 'array', '0', '"0"', 'string'],
            [true, 'true', 0, '0', 'int'],
            [true, 'true', '0', '"0"', 'string'],
            [new \stdClass(), 'object', 0, '0', 'int'],
            [new \stdClass(), 'object', '0', '"0"', 'string'],
            ['abc', '"abc"', '5', '"5"', 'string'],
            ['A10', '"A10"', '100', '"100"', 'string'],
        ];
    }

    public function testNonNumericStringAndNumericStringAtPropertyPath()
    {
        $this->setObject(new ComparisonTest_Class('5.00'));

        $this->validator->validate('abc', new GreaterThan(propertyPath: 'value', message: 'Constraint Message'));

        $this->buildViolation('Constraint Message')
            ->setParameter('{{ value }}', '"abc"')
            ->setParameter('{{ compared_value }}', '"5.00"')
            ->setParameter('{{ compared_value_path }}', 'value')
            ->setParameter('{{ compared_value_type }}', 'string')
            ->setCode(GreaterThan::TOO_LOW_ERROR)
            ->assertRaised();
    }

    #[RequiresPhp('>=8.4.0')]
    #[RequiresPhpExtension('bcmath')]
    public function testBcMathNumberAndNonNumericString()
    {
        $this->validator->validate(new \BcMath\Number('15'), new GreaterThan(value: '', message: 'Constraint Message'));

        $this->buildViolation('Constraint Message')
            ->setParameter('{{ value }}', '15')
            ->setParameter('{{ compared_value }}', '""')
            ->setParameter('{{ compared_value_type }}', 'string')
            ->setCode(GreaterThan::TOO_LOW_ERROR)
            ->assertRaised();
    }

    #[RequiresPhpExtension('gmp')]
    public function testGmpAndNonNumericString()
    {
        $this->validator->validate(gmp_init(15), new GreaterThan(value: '', message: 'Constraint Message'));

        $this->buildViolation('Constraint Message')
            ->setParameter('{{ value }}', 'object')
            ->setParameter('{{ compared_value }}', '""')
            ->setParameter('{{ compared_value_type }}', 'string')
            ->setCode(GreaterThan::TOO_LOW_ERROR)
            ->assertRaised();
    }
}
