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
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class DateValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): DateValidator
    {
        return new DateValidator();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new Date());

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validate('', new Date());

        $this->assertNoViolation();
    }

    public function testExpectsStringCompatibleType()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validate(new \stdClass(), new Date());
    }

    #[DataProvider('getValidDates')]
    public function testValidDates($date)
    {
        $this->validate($date, new Date());

        $this->assertNoViolation();
    }

    #[DataProvider('getValidDates')]
    public function testValidDatesWithNewLine(string $date)
    {
        $this->validate($date."\n", new Date(message: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"'.$date."\n\"")
            ->setCode(Date::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public static function getValidDates()
    {
        return [
            ['2010-01-01'],
            ['1955-12-12'],
            ['2030-05-31'],
            ['2000-02-29'],
            ['2024-02-29'],
            ['2024-04-30'],
        ];
    }

    #[DataProvider('getInvalidDates')]
    public function testInvalidDates($date, $code)
    {
        $constraint = new Date(message: 'myMessage');

        $this->validate($date, $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"'.$date.'"')
            ->setCode($code)
            ->assertRaised();
    }

    public function testInvalidDateNamed()
    {
        $constraint = new Date(message: 'myMessage');

        $this->validate('foobar', $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"foobar"')
            ->setCode(Date::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public static function getInvalidDates()
    {
        return [
            ['foobar', Date::INVALID_FORMAT_ERROR],
            ['024-02-01', Date::INVALID_FORMAT_ERROR],
            ['2024-2-01', Date::INVALID_FORMAT_ERROR],
            ['2024-02-1', Date::INVALID_FORMAT_ERROR],
            ['foobar 2010-13-01', Date::INVALID_FORMAT_ERROR],
            ['2010-13-01 foobar', Date::INVALID_FORMAT_ERROR],
            ['2010-13-01', Date::INVALID_DATE_ERROR],
            ['2010-04-32', Date::INVALID_DATE_ERROR],
            ['2010-02-29', Date::INVALID_DATE_ERROR],
            ['1900-02-29', Date::INVALID_DATE_ERROR],
            ['2024-04-31', Date::INVALID_DATE_ERROR],
        ];
    }
}
