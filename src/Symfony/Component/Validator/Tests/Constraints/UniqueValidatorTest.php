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

use Symfony\Component\Validator\Constraints\Unique;
use Symfony\Component\Validator\Constraints\UniqueValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class UniqueValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator()
    {
        return new UniqueValidator();
    }

    public function testExpectsUniqueConstraintCompatibleType()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validator->validate('', new Unique());
    }

    /**
     * @dataProvider getValidValues
     */
    public function testValidValues($value)
    {
        $this->validator->validate($value, new Unique());

        $this->assertNoViolation();
    }

    public static function getValidValues()
    {
        return [
            yield 'null' => [[null]],
            yield 'empty array' => [[]],
            yield 'single integer' => [[5]],
            yield 'single string' => [['a']],
            yield 'single object' => [[new \stdClass()]],
            yield 'unique booleans' => [[true, false]],
            yield 'unique integers' => [[1, 2, 3, 4, 5, 6]],
            yield 'unique floats' => [[0.1, 0.2, 0.3]],
            yield 'strict scalar types' => [[0, '0', 0.0, false, null, '', 1, '1', 1.0, true, '01', '+1', '1.0', 's1']],
            yield 'special floats' => [[\NAN, \NAN, \INF, -\INF]],
            yield 'unique strings' => [['a', 'b', 'c']],
            yield 'unique arrays' => [[[1, 2], [2, 4], [4, 6]]],
            yield 'arrays with keys in another order' => [[['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]]],
            yield 'arrays with values of another type' => [[[1], ['1'], [1.0], [true], [[1]], [0], [null], [false], ['']]],
            yield 'arrays with keys of another type' => [[[1 => 'a'], ['01' => 'a'], ['1.0' => 'a'], ['' => 'a']]],
            yield 'arrays that nest their values differently' => [[[1, 2], [[1, 2]], [[1], 2], [1, [2]], ['i:1;', 2], ['[i:0;i:1;]']]],
            yield 'arrays with special floats' => [[[\NAN], [\NAN], [\INF], [-\INF]]],
            yield 'unique objects' => [[new \stdClass(), new \stdClass()]],
            yield 'unique objects in arrays' => [[[new \stdClass()], [new \stdClass()]]],
        ];
    }

    /**
     * @dataProvider getInvalidValues
     */
    public function testInvalidValues($value, $expectedMessageParam)
    {
        $constraint = new Unique([
            'message' => 'myMessage',
        ]);
        $this->validator->validate($value, $constraint);

        $this->buildViolation('myMessage')
             ->setParameter('{{ value }}', $expectedMessageParam)
             ->setCode(Unique::IS_NOT_UNIQUE)
             ->assertRaised();
    }

    public static function getInvalidValues()
    {
        $object = new \stdClass();

        return [
            yield 'not unique booleans' => [[true, true], 'true'],
            yield 'integer after numeric string' => [['1', 1, 1], 1],
            yield 'numeric string after integer' => [[1, '1', '1'], '"1"'],
            yield 'signed zero' => [[0.0, -0.0], '-0'],
            yield 'not unique integers' => [[1, 2, 3, 3], 3],
            yield 'not unique floats' => [[0.1, 0.2, 0.1], 0.1],
            yield 'not unique string' => [['a', 'b', 'a'], '"a"'],
            yield 'not unique arrays' => [[[1, 1], [2, 3], [1, 1]], 'array'],
            yield 'not unique nested arrays' => [[['a' => [1, null, 'b'], 2 => [true, 0.5]], ['a' => [1, null, 'c'], 2 => [true, 0.5]], ['a' => [1, null, 'b'], 2 => [true, 0.5]]], 'array'],
            yield 'signed zero in arrays' => [[[0.0], [-0.0]], 'array'],
            yield 'not unique objects' => [[$object, $object], 'object'],
            yield 'not unique objects in arrays' => [[[$object], [new \stdClass()], [$object]], 'array'],
        ];
    }

    public function testExpectsUniqueObjectsCreatedByTheNormalizer()
    {
        $this->validator->validate([1, 2, 3], new Unique([
            'normalizer' => static function (int $id) {
                return [new \stdClass()];
            },
        ]));

        $this->assertNoViolation();
    }

    public function testExpectsUniqueElementsInLargeCollection()
    {
        $this->validator->validate(array_map(static function (int $id) {
            return ['id' => $id];
        }, range(1, 100000)), new Unique());

        $this->assertNoViolation();
    }

    /**
     * @requires PHP 8
     */
    public function testInvalidValueNamed()
    {
        $constraint = eval('return new \Symfony\Component\Validator\Constraints\Unique(message: "myMessage");');
        $this->validator->validate([1, 2, 3, 3], $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '3')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    /**
     * @dataProvider getCallback
     */
    public function testExpectsUniqueObjects($callback)
    {
        $object1 = new \stdClass();
        $object1->name = 'Foo';
        $object1->email = 'foo@email.com';

        $object2 = new \stdClass();
        $object2->name = 'Foo';
        $object2->email = 'foobar@email.com';

        $object3 = new \stdClass();
        $object3->name = 'Bar';
        $object3->email = 'foo@email.com';

        $value = [$object1, $object2, $object3];

        $this->validator->validate($value, new Unique([
            'normalizer' => $callback,
        ]));

        $this->assertNoViolation();
    }

    /**
     * @dataProvider getCallback
     */
    public function testExpectsNonUniqueObjects($callback)
    {
        $object1 = new \stdClass();
        $object1->name = 'Foo';
        $object1->email = 'bar@email.com';

        $object2 = new \stdClass();
        $object2->name = 'Foo';
        $object2->email = 'foo@email.com';

        $object3 = new \stdClass();
        $object3->name = 'Foo';
        $object3->email = 'foo@email.com';

        $value = [$object1, $object2, $object3];

        $this->validator->validate($value, new Unique([
            'message' => 'myMessage',
            'normalizer' => $callback,
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public static function getCallback()
    {
        return [
            yield 'static function' => [static function (\stdClass $object) {
                return [$object->name, $object->email];
            }],
            yield 'callable with string notation' => ['Symfony\Component\Validator\Tests\Constraints\CallableClass::execute'],
            yield 'callable with static notation' => [[CallableClass::class, 'execute']],
            yield 'callable with object' => [[new CallableClass(), 'execute']],
        ];
    }

    public function testExpectsInvalidNonStrictComparison()
    {
        $this->validator->validate([1, '1', 1.0, '1.0'], new Unique([
            'message' => 'myMessage',
            'normalizer' => 'intval',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '1')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public function testExpectsValidNonStrictComparison()
    {
        $callback = static function ($item) {
            return (int) $item;
        };

        $this->validator->validate([1, '2', 3, '4.0'], new Unique([
            'normalizer' => $callback,
        ]));

        $this->assertNoViolation();
    }

    public function testExpectsInvalidCaseInsensitiveComparison()
    {
        $callback = static function ($item) {
            return mb_strtolower($item);
        };

        $this->validator->validate(['Hello', 'hello', 'HELLO', 'hellO'], new Unique([
            'message' => 'myMessage',
            'normalizer' => $callback,
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"hello"')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public function testExpectsValidCaseInsensitiveComparison()
    {
        $callback = static function ($item) {
            return mb_strtolower($item);
        };

        $this->validator->validate(['Hello', 'World'], new Unique([
            'normalizer' => $callback,
        ]));

        $this->assertNoViolation();
    }
}

class CallableClass
{
    public static function execute(\stdClass $object)
    {
        return [$object->name, $object->email];
    }
}
