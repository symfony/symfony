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
use Symfony\Component\Validator\Constraints\Time;
use Symfony\Component\Validator\Constraints\TimeValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class TimeValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): TimeValidator
    {
        return new TimeValidator();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new Time());

        $this->assertNoViolation();
    }

    public function testDefaultWithSeconds()
    {
        $this->validate('10:15:25', new Time());

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validate('', new Time());

        $this->assertNoViolation();
    }

    public function testExpectsStringCompatibleType()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validate(new \stdClass(), new Time());
    }

    #[DataProvider('getValidTimes')]
    public function testValidTimes($time)
    {
        $this->validate($time, new Time());

        $this->assertNoViolation();
    }

    #[DataProvider('getValidTimes')]
    public function testValidTimesWithNewLine(string $time)
    {
        $this->validate($time."\n", new Time());

        $this->buildViolation('This value is not a valid time.')
            ->setParameter('{{ value }}', '"'.$time."\n".'"')
            ->setCode(Time::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public static function getValidTimes()
    {
        return [
            ['01:02:03'],
            ['00:00:00'],
            ['23:59:59'],
        ];
    }

    #[DataProvider('getValidTimesWithoutSeconds')]
    public function testValidTimesWithoutSeconds(string $time)
    {
        $this->validate($time, new Time(withSeconds: false));

        $this->assertNoViolation();
    }

    #[DataProvider('getValidTimesWithoutSeconds')]
    public function testValidTimesWithoutSecondsWithNewLine(string $time)
    {
        $this->validate($time."\n", new Time(withSeconds: false));

        $this->buildViolation('This value is not a valid time.')
            ->setParameter('{{ value }}', '"'.$time."\n".'"')
            ->setCode(Time::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    public static function getValidTimesWithoutSeconds()
    {
        return [
            ['01:02'],
            ['00:00'],
            ['23:59'],
        ];
    }

    #[DataProvider('getValidTimesWithoutSeconds')]
    public function testInvalidTimesWithoutSeconds(string $time)
    {
        $this->validate($time, $constraint = new Time());

        $this->buildViolation($constraint->message)
            ->setParameter('{{ value }}', '"'.$time.'"')
            ->setCode(Time::INVALID_FORMAT_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideInvalidShortTimes')]
    public function testInvalidShortTimes(string $time, string $code)
    {
        $constraint = new Time();
        $constraint->withSeconds = false;
        $this->validate($time, $constraint);

        $this->buildViolation($constraint->message)
            ->setParameter('{{ value }}', '"'.$time.'"')
            ->setCode($code)
            ->assertRaised();
    }

    public static function provideInvalidShortTimes(): iterable
    {
        yield ['24:00', Time::INVALID_TIME_ERROR];
        yield ['00:60', Time::INVALID_TIME_ERROR];
        yield ['12:34:56', Time::INVALID_FORMAT_ERROR];
        yield ['9:05', Time::INVALID_FORMAT_ERROR];
    }

    #[DataProvider('getInvalidTimes')]
    public function testInvalidTimes($time, $code)
    {
        $constraint = new Time(message: 'myMessage');

        $this->validate($time, $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"'.$time.'"')
            ->setCode($code)
            ->assertRaised();
    }

    public static function getInvalidTimes()
    {
        return [
            ['foobar', Time::INVALID_FORMAT_ERROR],
            ['foobar 12:34:56', Time::INVALID_FORMAT_ERROR],
            ['12:34:56 foobar', Time::INVALID_FORMAT_ERROR],
            ['00:00', Time::INVALID_FORMAT_ERROR],
            ['1:02:03', Time::INVALID_FORMAT_ERROR],
            ['01:2:03', Time::INVALID_FORMAT_ERROR],
            ['01:02:3', Time::INVALID_FORMAT_ERROR],
            ['24:00:00', Time::INVALID_TIME_ERROR],
            ['00:60:00', Time::INVALID_TIME_ERROR],
            ['00:00:60', Time::INVALID_TIME_ERROR],
        ];
    }
}
