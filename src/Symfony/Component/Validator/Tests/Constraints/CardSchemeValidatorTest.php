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
use Symfony\Component\Validator\Constraints\CardScheme;
use Symfony\Component\Validator\Constraints\CardSchemeValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class CardSchemeValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): CardSchemeValidator
    {
        return new CardSchemeValidator();
    }

    public function testNullIsValid()
    {
        $this->validator->validate(null, new CardScheme(schemes: []));

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validator->validate('', new CardScheme(schemes: []));

        $this->assertNoViolation();
    }

    #[DataProvider('getValidNumbers')]
    public function testValidNumbers($scheme, $number)
    {
        $this->validator->validate($number, new CardScheme(schemes: $scheme));

        $this->assertNoViolation();
    }

    #[DataProvider('getValidNumbers')]
    public function testValidNumbersWithNewLine($scheme, $number)
    {
        $this->validator->validate($number."\n", new CardScheme(schemes: $scheme, message: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"'.$number."\n\"")
            ->setCode(CardScheme::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public function testValidNumberWithOrderedArguments()
    {
        $this->validator->validate(
            '5555555555554444',
            new CardScheme([CardScheme::MASTERCARD, CardScheme::VISA])
        );

        $this->assertNoViolation();
    }

    #[DataProvider('getInvalidNumbers')]
    public function testInvalidNumbers($scheme, $number, $code)
    {
        $constraint = new CardScheme(
            schemes: $scheme,
            message: 'myMessage',
        );

        $this->validator->validate($number, $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', \is_string($number) ? '"'.$number.'"' : $number)
            ->setCode($code)
            ->assertRaised();
    }

    public function testInvalidNumberNamedArguments()
    {
        $this->validator->validate(
            '2721001234567890',
            eval('use Symfony\Component\Validator\Constraints\CardScheme; return new CardScheme(schemes: [CardScheme::MASTERCARD, CardScheme::VISA], message: "myMessage");')
        );

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"2721001234567890"')
            ->setCode(CardScheme::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public static function getValidNumbers()
    {
        return [
            ['AMEX', '378282246310005'],
            ['AMEX', '371449635398431'],
            ['AMEX', '378734493671000'],
            ['AMEX', '347298508610146'],
            ['CHINA_UNIONPAY', '6228888888888888'],
            ['CHINA_UNIONPAY', '62288888888888888'],
            ['CHINA_UNIONPAY', '622888888888888888'],
            ['CHINA_UNIONPAY', '6228888888888888888'],
            ['DINERS', '30569309025904'],
            ['DINERS', '36088894118515'],
            ['DINERS', '38520000023237'],
            ['DINERS', '3056930009020004'],
            ['DINERS', '3095000000000000'],
            ['DINERS', '3612569856088370'],
            ['DINERS', '362272000000007'],
            ['DINERS', '3622720000000000007'],
            ['DINERS', '3852000000000000001'],
            ['DINERS', '3900000000000005'],
            ['DISCOVER', '6011111111111117'],
            ['DISCOVER', '6011000990139424'],
            ['DISCOVER', '6221260000000000'],
            ['DISCOVER', '6229000000000002'],
            ['DISCOVER', '6229090000000003'],
            ['DISCOVER', '6229250000000003'],
            ['INSTAPAYMENT', '6372476031350068'],
            ['INSTAPAYMENT', '6385537775789749'],
            ['INSTAPAYMENT', '6393440808445746'],
            ['JCB', '3530111333300000'],
            ['JCB', '3566002020360505'],
            ['JCB', '213112345678901'],
            ['JCB', '180012345678901'],
            ['LASER', '6304678107004080'],
            ['LASER', '6706440607428128629'],
            ['LASER', '6771656738314582216'],
            ['MAESTRO', '6759744069209'],
            ['MAESTRO', '5020507657408074712'],
            ['MAESTRO', '5612559223580173965'],
            ['MAESTRO', '6759744069209'],
            ['MAESTRO', '6594371785970435599'],
            ['MASTERCARD', '5555555555554444'],
            ['MASTERCARD', '5105105105105100'],
            ['MASTERCARD', '2221005555554444'],
            ['MASTERCARD', '2230000000000000'],
            ['MASTERCARD', '2300000000000000'],
            ['MASTERCARD', '2699999999999999'],
            ['MASTERCARD', '2709999999999999'],
            ['MASTERCARD', '2720995105105100'],
            ['MIR', '2200381427330082'],
            ['MIR', '22003814273300821'],
            ['MIR', '220038142733008212'],
            ['MIR', '2200381427330082123'],
            ['UATP', '110165309696173'],
            ['VISA', '4111111111111111'],
            ['VISA', '4012888888881881'],
            ['VISA', '4222222222222'],
            ['VISA', '4917610000000000003'],
            [['AMEX', 'VISA'], '4111111111111111'],
            [['AMEX', 'VISA'], '378282246310005'],
            [['JCB', 'MASTERCARD'], '5105105105105100'],
            [['VISA', 'MASTERCARD'], '5105105105105100'],
        ];
    }

    public static function getInvalidNumbers()
    {
        return [
            ['VISA', '42424242424242424242', CardScheme::INVALID_FORMAT_ERROR],
            ['AMEX', '357298508610146', CardScheme::INVALID_FORMAT_ERROR],
            ['DINERS', '31569309025904', CardScheme::INVALID_FORMAT_ERROR],
            ['DINERS', '37088894118515', CardScheme::INVALID_FORMAT_ERROR],
            ['DINERS', '305693000000004', CardScheme::INVALID_FORMAT_ERROR], // invalid length
            ['DINERS', '30569300000000000005', CardScheme::INVALID_FORMAT_ERROR], // invalid length
            ['DINERS', '36227200000000000005', CardScheme::INVALID_FORMAT_ERROR], // invalid length
            ['DINERS', '3096000000000009', CardScheme::INVALID_FORMAT_ERROR],
            ['INSTAPAYMENT', '6313440808445746', CardScheme::INVALID_FORMAT_ERROR],
            ['CHINA_UNIONPAY', '622888888888888', CardScheme::INVALID_FORMAT_ERROR],
            ['CHINA_UNIONPAY', '62288888888888888888', CardScheme::INVALID_FORMAT_ERROR],
            ['AMEX', '30569309025904', CardScheme::INVALID_FORMAT_ERROR], // DINERS number
            ['AMEX', 'invalid', CardScheme::NOT_NUMERIC_ERROR], // A string
            ['AMEX', 0, CardScheme::INVALID_FORMAT_ERROR], // a lone number
            ['AMEX', '0', CardScheme::INVALID_FORMAT_ERROR], // a lone number
            ['AMEX', '000000000000', CardScheme::INVALID_FORMAT_ERROR], // a lone number
            ['DINERS', '3056930', CardScheme::INVALID_FORMAT_ERROR], // only first part of the number
            ['DISCOVER', '1117', CardScheme::INVALID_FORMAT_ERROR], // only last 4 digits
            ['DISCOVER', '6221250000000001', CardScheme::INVALID_FORMAT_ERROR],
            ['DISCOVER', '6229260000000002', CardScheme::INVALID_FORMAT_ERROR],
            ['MASTERCARD', '2721001234567890', CardScheme::INVALID_FORMAT_ERROR], // Not assigned yet
            ['MASTERCARD', '2220991234567890', CardScheme::INVALID_FORMAT_ERROR], // Not assigned yet
            ['UATP', '11016530969617', CardScheme::INVALID_FORMAT_ERROR], // invalid length
            ['MIR', '220038142733008', CardScheme::INVALID_FORMAT_ERROR], // invalid length
            ['MIR', '22003814273300821234', CardScheme::INVALID_FORMAT_ERROR], // invalid length
        ];
    }
}
