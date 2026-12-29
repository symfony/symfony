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
use Symfony\Component\Validator\Constraints\Ulid;
use Symfony\Component\Validator\Constraints\UlidValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @author Laurent Clouet <laurent35240@gmail.com>
 */
class UlidValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): UlidValidator
    {
        return new UlidValidator();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new Ulid());

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validate('', new Ulid());

        $this->assertNoViolation();
    }

    public function testExpectsStringCompatibleType()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validate(new \stdClass(), new Ulid());
    }

    #[DataProvider('provideValidUlids')]
    public function testValidUlid(string $ulid)
    {
        $this->validate($ulid, new Ulid());

        $this->assertNoViolation();
    }

    public static function provideValidUlids(): iterable
    {
        yield ['01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        yield ['01arz3ndektsv4rrffq69g5fav'];
        yield ['01ARZ3ndekTSV4rrffQ69G5FAV'];
        yield ['00000000000000000000000000'];
        yield ['7ZZZZZZZZZZZZZZZZZZZZZZZZZ'];
    }

    public function testValidUlidAsBase58()
    {
        $this->validate('1CCD2w4mK2m455S2BAXFht', new Ulid(format: Ulid::FORMAT_BASE_58));

        $this->assertNoViolation();
    }

    public function testLargestBase58Ulid()
    {
        $this->validator->validate('YcVfxkQb6JRzqk5kF2tNLv', new Ulid(format: Ulid::FORMAT_BASE_58));

        $this->assertNoViolation();
    }

    public function testValidUlidAsRfc4122()
    {
        $this->validate('01912bf3-feff-fa6c-00f2-90d2f2e00564', new Ulid(format: Ulid::FORMAT_RFC_4122));

        $this->assertNoViolation();
    }

    #[DataProvider('getInvalidUlids')]
    public function testInvalidUlid(string $ulid, string $code)
    {
        $constraint = new Ulid(message: 'testMessage');

        $this->validate($ulid, $constraint);

        $this->buildViolation('testMessage')
            ->setParameters([
                '{{ value }}' => '"'.$ulid.'"',
                '{{ format }}' => Ulid::FORMAT_BASE_32,
            ])
            ->setCode($code)
            ->assertRaised();
    }

    public static function getInvalidUlids(): array
    {
        return [
            ['01ARZ3NDEKTSV4RRFFQ69G5FA', Ulid::TOO_SHORT_ERROR],
            ['01ARZ3NDEKTSV4RRFFQ69G5FAVA', Ulid::TOO_LONG_ERROR],
            ['01ARZ3NDEKTSV4RRFFQ69G5FAO', Ulid::INVALID_CHARACTERS_ERROR],
            ['01ARZ3NDEKTSV4RRFFQ69G5FAi', Ulid::INVALID_CHARACTERS_ERROR],
            ['01ARZ3NDEKTSV4RRFFQ69G5FAl', Ulid::INVALID_CHARACTERS_ERROR],
            ['01ARZ3NDEKTSV4RRFFQ69G5FAu', Ulid::INVALID_CHARACTERS_ERROR],
            ['80000000000000000000000000', Ulid::TOO_LARGE_ERROR],
            ['Z1ARZ3NDEKTSV4RRFFQ69G5FAV', Ulid::TOO_LARGE_ERROR],
            ['not-even-ulid-like', Ulid::TOO_SHORT_ERROR],
        ];
    }

    #[DataProvider('getInvalidBase58Ulids')]
    public function testInvalidBase58Ulid(string $ulid, string $code)
    {
        $constraint = new Ulid(message: 'testMessage', format: Ulid::FORMAT_BASE_58);

        $this->validate($ulid, $constraint);

        $this->buildViolation('testMessage')
            ->setParameters([
                '{{ value }}' => '"'.$ulid.'"',
                '{{ format }}' => Ulid::FORMAT_BASE_58,
            ])
            ->setCode($code)
            ->assertRaised();
    }

    public static function getInvalidBase58Ulids(): array
    {
        return [
            ['1CCD2w4mK2m455S2BAXFh', Ulid::TOO_SHORT_ERROR],
            ['1CCD2w4mK2m455S2BAXFhttt', Ulid::TOO_LONG_ERROR],
            ['YcVfxkQb6JRzqk5kF2tNLw', Ulid::TOO_LARGE_ERROR],
            ['1CCD2w4mK2m455S2BAXFhO', Ulid::INVALID_CHARACTERS_ERROR],
            ['not-even-ulid-like', Ulid::TOO_SHORT_ERROR],
        ];
    }

    #[DataProvider('getInvalidRfc4122Ulids')]
    public function testInvalidInvalid4122Ulid(string $ulid, string $code)
    {
        $constraint = new Ulid(message: 'testMessage', format: Ulid::FORMAT_RFC_4122);

        $this->validate($ulid, $constraint);

        $this->buildViolation('testMessage')
            ->setParameters([
                '{{ value }}' => '"'.$ulid.'"',
                '{{ format }}' => Ulid::FORMAT_RFC_4122,
            ])
            ->setCode($code)
            ->assertRaised();
    }

    public static function getInvalidRfc4122Ulids(): array
    {
        return [
            ['01912bf3-f5b7-e55d', Ulid::TOO_SHORT_ERROR],
            ['01912bf3-f5b7-e55d-d21f-5ef032cd8e29999999', Ulid::TOO_LONG_ERROR],
            ['01912bf3-f5b7-e55d-d21f-5ef032cd8eZZ', Ulid::INVALID_CHARACTERS_ERROR],
            ['not-even-ulid-like', Ulid::TOO_SHORT_ERROR],
            ['01912bf30feff0fa6c000f2090d2f2e00564', Ulid::INVALID_FORMAT_ERROR],
            ['019-2bf3-feff-fa6c-00f2-90d2f2e00564', Ulid::INVALID_FORMAT_ERROR],
        ];
    }

    public function testInvalidUlidNamed()
    {
        $constraint = new Ulid(message: 'testMessage');

        $this->validate('01ARZ3NDEKTSV4RRFFQ69G5FA', $constraint);

        $this->buildViolation('testMessage')
            ->setParameters([
                '{{ value }}' => '"01ARZ3NDEKTSV4RRFFQ69G5FA"',
                '{{ format }}' => Ulid::FORMAT_BASE_32,
            ])
            ->setCode(Ulid::TOO_SHORT_ERROR)
            ->assertRaised();
    }
}
