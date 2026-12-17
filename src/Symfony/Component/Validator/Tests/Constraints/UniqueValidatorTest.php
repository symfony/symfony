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
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Validator\Constraints\Unique;
use Symfony\Component\Validator\Constraints\UniqueValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Component\Validator\Tests\Dummy\DummyClassOne;

class UniqueValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): UniqueValidator
    {
        return new UniqueValidator();
    }

    public function testExpectsUniqueConstraintCompatibleType()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validate('', new Unique());
    }

    #[DataProvider('getValidValues')]
    public function testValidValues($value, array $fields = [])
    {
        $this->validate($value, new Unique(fields: $fields));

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
            yield 'strings that look like keys of other types' => [['[]', ']', [], 'N;', ';', null, 'b:1;', ':1;', true]],
            yield 'unique strings' => [['a', 'b', 'c']],
            yield 'unique arrays' => [[[1, 2], [2, 4], [4, 6]]],
            yield 'arrays with keys in another order' => [[['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]]],
            yield 'arrays with values of another type' => [[[1], ['1'], [1.0], [true], [[1]], [0], [null], [false], ['']]],
            yield 'arrays with keys of another type' => [[[1 => 'a'], ['01' => 'a'], ['1.0' => 'a'], ['' => 'a']]],
            yield 'arrays that nest their values differently' => [[[1, 2], [[1, 2]], [[1], 2], [1, [2]], ['i:1;', 2], ['[i:0;i:1;]']]],
            yield 'arrays with special floats' => [[[\NAN], [\NAN], [\INF], [-\INF]]],
            yield 'unique objects' => [[new \stdClass(), new \stdClass()]],
            yield 'unique objects in arrays' => [[[new \stdClass()], [new \stdClass()]]],
            yield 'unique objects public field' => [
                [
                    new class {
                        public int $fieldA = 1;
                    },
                    new class {
                        public int $fieldA = 2;
                    },
                ],
                ['fieldA'],
            ],
            yield 'unique objects private field' => [
                [
                    new class {
                        private int $fieldB = 1;

                        public function getFieldB(): int
                        {
                            return $this->fieldB;
                        }
                    },
                    new class {
                        private int $fieldB = 2;

                        public function getFieldB(): int
                        {
                            return $this->fieldB;
                        }
                    },
                ],
                ['fieldB'],
            ],
            yield 'unique objects property path field' => [
                [
                    new class {
                        public array $fieldA = ['fieldB' => 1];
                    },
                    new class {
                        public array $fieldA = ['fieldB' => 2];
                    },
                ],
                ['fieldA[fieldB]'],
            ],
            yield 'mixed objects and arrays' => [
                [
                    new class {
                        private int $fieldB = 1;

                        public function getFieldB(): int
                        {
                            return $this->fieldB;
                        }
                    },
                    new class {
                        public int $fieldB = 2;
                    },
                    ['fieldB' => 3],
                ],
                ['fieldB'],
            ],
        ];
    }

    #[DataProvider('getInvalidValues')]
    public function testInvalidValues($value, $expectedMessageParam)
    {
        $constraint = new Unique(message: 'myMessage');
        $this->validate($value, $constraint);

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
        $this->validator->validate([1, 2, 3], new Unique(normalizer: static fn (int $id): array => [new \stdClass()]));

        $this->assertNoViolation();
    }

    public function testExpectsUniqueElementsInLargeCollection()
    {
        $this->validator->validate(array_map(static fn (int $id): array => ['id' => $id], range(1, 100000)), new Unique());

        $this->assertNoViolation();
    }

    public function testInvalidValueNamed()
    {
        $constraint = new Unique(message: 'myMessage');
        $this->validate([1, 2, 3, 3], $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '3')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    #[DataProvider('getCallback')]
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

        $this->validate($value, new Unique(normalizer: $callback));

        $this->assertNoViolation();
    }

    #[DataProvider('getCallback')]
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

        $this->validate($value, new Unique(
            message: 'myMessage',
            normalizer: $callback,
        ));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public static function getCallback(): array
    {
        return [
            'static function' => [static fn (\stdClass $object): array => [$object->name, $object->email]],
            'callable with string notation' => ['Symfony\Component\Validator\Tests\Constraints\CallableClass::execute'],
            'callable with static notation' => [[CallableClass::class, 'execute']],
            'callable with first-class callable notation' => [CallableClass::execute(...)],
            'callable with object' => [[new CallableClass(), 'execute']],
        ];
    }

    public function testExpectsInvalidNonStrictComparison()
    {
        $this->validate([1, '1', 1.0, '1.0'], new Unique(
            message: 'myMessage',
            normalizer: 'intval',
        ));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '1')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public function testExpectsValidNonStrictComparison()
    {
        $callback = static fn ($item): int => (int) $item;

        $this->validate([1, '2', 3, '4.0'], new Unique(normalizer: $callback));

        $this->assertNoViolation();
    }

    public function testExpectsInvalidCaseInsensitiveComparison()
    {
        $callback = static fn ($item) => mb_strtolower($item);

        $this->validate(['Hello', 'hello', 'HELLO', 'hellO'], new Unique(
            message: 'myMessage',
            normalizer: $callback,
        ));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', '"hello"')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public function testExpectsValidCaseInsensitiveComparison()
    {
        $callback = static fn ($item) => mb_strtolower($item);

        $this->validate(['Hello', 'World'], new Unique(normalizer: $callback));

        $this->assertNoViolation();
    }

    public function testCollectionFieldsAreOptional()
    {
        $this->validate([['value' => 5], ['id' => 1, 'value' => 6]], new Unique(fields: 'id'));

        $this->assertNoViolation();
    }

    public function testCollectionObjectFieldsAreOptional()
    {
        $this->validate([
            new class {
                public int $value = 5;
            },
            new class {
                public int $id = 1;
                public int $value = 5;
            },
        ], new Unique(fields: 'id'));

        $this->assertNoViolation();
    }

    public function testCollectionObjectPrivateFieldsAreOptional()
    {
        $this->validate([
            new class {
                private int $id = 2;
                public int $value = 5;
            },
            new class {
                private int $id = 2;
                public int $value = 5;

                public function getId(): int
                {
                    return $this->id;
                }
            },
        ], new Unique(fields: 'id'));

        $this->assertNoViolation();
    }

    public function testCollectionObjectFieldsSeeChangesMadeByGetters()
    {
        $object = new class {
            public string $status = 'new';
            private int $id = 1;

            public function getId(): int
            {
                $this->status = 'read';

                return $this->id;
            }
        };
        $other = clone $object;
        $other->status = 'other';

        $this->validate([$object, $other], new Unique(fields: ['id', 'status']));

        $this->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    #[DataProvider('getInvalidFieldNames')]
    public function testCollectionFieldNamesMustBeString(string $type, mixed $field)
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->expectExceptionMessage(\sprintf('Expected argument of type "string", "%s" given', $type));

        $this->validate([['value' => 5], ['id' => 1, 'value' => 6]], new Unique(fields: [$field]));
    }

    public static function getInvalidFieldNames(): array
    {
        return [
            ['stdClass', new \stdClass()],
            ['int', 2],
            ['bool', false],
        ];
    }

    #[DataProvider('getValidCollectionValues')]
    public function testValidCollectionValues(array $value, array $fields)
    {
        $this->validate($value, new Unique(fields: $fields));

        $this->assertNoViolation();
    }

    public static function getValidCollectionValues(): array
    {
        return [
            'unique empty item' => [
                [['field' => 1], ['field' => 2], []],
                ['field'],
            ],
            'unique non-array item' => [
                [['field' => 1], ['field' => 2], '', 1, null],
                ['field'],
            ],
        ];
    }

    #[DataProvider('getInvalidCollectionValues')]
    public function testInvalidCollectionValues(array $value, array $fields, string $expectedMessageParam)
    {
        $this->validate($value, new Unique(
            message: 'myMessage',
            fields: $fields,
        ));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', $expectedMessageParam)
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public static function getInvalidCollectionValues(): array
    {
        return [
            'unique string' => [[
                ['lang' => 'eng', 'translation' => 'hi'],
                ['lang' => 'eng', 'translation' => 'hello'],
            ], ['lang'], 'array'],
            'unique floats' => [[
                ['latitude' => 51.509865, 'longitude' => -0.118092, 'poi' => 'capital'],
                ['latitude' => 52.520008, 'longitude' => 13.404954],
                ['latitude' => 51.509865, 'longitude' => -0.118092],
            ], ['latitude', 'longitude'], 'array'],
            'unique int' => [[
                ['id' => 1, 'email' => 'bar@email.com'],
                ['id' => 1, 'email' => 'foo@email.com'],
            ], ['id'], 'array'],
            'unique null' => [
                [null, null],
                [],
                'null',
            ],
            'unique field null' => [
                [['nullField' => null], ['nullField' => null]],
                ['nullField'],
                'array',
            ],
            'unique object string' => [[
                (object) ['lang' => 'eng', 'translation' => 'hi'],
                (object) ['lang' => 'eng', 'translation' => 'hello'],
            ], ['lang'], 'array'],
            'unique objects public field' => [[
                new class {
                    public int $fieldA = 1;
                },
                new class {
                    public int $fieldA = 1;
                },
            ], ['fieldA'], 'array'],
            'unique objects property path field' => [[
                new class {
                    public array $fieldA = ['fieldB' => 1];
                },
                new class {
                    public array $fieldA = ['fieldB' => 1];
                },
            ], ['fieldA[fieldB]'], 'array'],
            'unique objects private field' => [[
                new class {
                    private int $fieldB = 1;

                    public function getFieldB(): int
                    {
                        return $this->fieldB;
                    }
                },
                new class {
                    private int $fieldB = 1;

                    public function getFieldB(): int
                    {
                        return $this->fieldB;
                    }
                },
            ], ['fieldB'], 'array'],
            'mixed objects and arrays' => [[
                new class {
                    private int $fieldB = 1;

                    public function getFieldB(): int
                    {
                        return $this->fieldB;
                    }
                },
                new class {
                    public int $fieldB = 1;
                },
                ['fieldB' => 1],
            ], ['fieldB'], 'array'],
        ];
    }

    #[DataProvider('getEqualDateTimes')]
    public function testEqualDateTimesAreNotUnique(\DateTimeInterface $date1, \DateTimeInterface $date2)
    {
        $this->validate([$date1, $date2], new Unique(message: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'object')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    #[DataProvider('getEqualDateTimes')]
    public function testEqualDateTimesInArrayFieldsAreNotUnique(\DateTimeInterface $date1, \DateTimeInterface $date2)
    {
        $this->validate([
            ['room' => 'A', 'startsAt' => $date1],
            ['room' => 'A', 'startsAt' => $date2],
        ], new Unique(message: 'myMessage', fields: ['room', 'startsAt']));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    #[DataProvider('getEqualDateTimes')]
    public function testEqualDateTimesInNestedArraysAreNotUnique(\DateTimeInterface $date1, \DateTimeInterface $date2)
    {
        $this->validate([
            ['A', ['startsAt' => $date1]],
            ['A', ['startsAt' => $date2]],
        ], new Unique(message: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    #[DataProvider('getEqualDateTimes')]
    public function testEqualDateTimesInObjectFieldsAreNotUnique(\DateTimeInterface $date1, \DateTimeInterface $date2)
    {
        $this->validate([
            (object) ['room' => 'A', 'startsAt' => $date1],
            (object) ['room' => 'A', 'startsAt' => $date2],
        ], new Unique(message: 'myMessage', fields: ['room', 'startsAt']));

        $this->buildViolation('myMessage')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->assertRaised();
    }

    public static function getEqualDateTimes(): iterable
    {
        yield 'same class' => [new \DateTimeImmutable('2026-05-04 10:00:00'), new \DateTimeImmutable('2026-05-04 10:00:00')];
        yield 'different classes' => [new \DateTime('2026-05-04 10:00:00 UTC'), new DatePoint('2026-05-04 10:00:00 UTC')];
        yield 'different timezones' => [new \DateTimeImmutable('2026-05-04 10:00:00', new \DateTimeZone('UTC')), new DatePoint('2026-05-04 12:00:00', new \DateTimeZone('Europe/Paris'))];
    }

    #[DataProvider('getDistinctDateTimes')]
    public function testDistinctDateTimesAreUnique(mixed $value1, mixed $value2)
    {
        $this->validate([$value1, $value2], new Unique());

        $this->assertNoViolation();
    }

    #[DataProvider('getDistinctDateTimes')]
    public function testDistinctDateTimesInFieldsAreUnique(mixed $value1, mixed $value2)
    {
        $this->validate([
            ['room' => 'A', 'startsAt' => $value1],
            (object) ['room' => 'A', 'startsAt' => $value2],
        ], new Unique(fields: ['room', 'startsAt']));

        $this->assertNoViolation();
    }

    public static function getDistinctDateTimes(): iterable
    {
        yield 'different seconds' => [new \DateTimeImmutable('2026-05-04 10:00:00 UTC'), new \DateTimeImmutable('2026-05-04 10:00:01 UTC')];
        yield 'different microseconds' => [new \DateTimeImmutable('2026-05-04 10:00:00 UTC'), new \DateTimeImmutable('2026-05-04 10:00:00.000001 UTC')];
        yield 'same wall time in different timezones' => [new \DateTimeImmutable('2026-05-04 10:00:00', new \DateTimeZone('UTC')), new \DateTimeImmutable('2026-05-04 10:00:00', new \DateTimeZone('Europe/Paris'))];
        yield 'date and integer' => [\DateTimeImmutable::createFromTimestamp(1), 1];
        yield 'integer and date' => [1, \DateTimeImmutable::createFromTimestamp(1)];
    }

    public function testFieldsBesideEqualDateTimesAreComparedStrictly()
    {
        $this->validate([
            ['room' => 1, 'startsAt' => new \DateTimeImmutable('2026-05-04 10:00:00 UTC')],
            ['room' => '1', 'startsAt' => new DatePoint('2026-05-04 10:00:00 UTC')],
        ], new Unique(fields: ['room', 'startsAt']));

        $this->assertNoViolation();
    }

    public function testArrayOfObjectsUnique()
    {
        $array = [
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
        ];

        $array[0]->code = '1';
        $array[1]->code = '2';
        $array[2]->code = '3';

        $this->validate(
            $array,
            new Unique(
                normalizer: [self::class, 'normalizeDummyClassOne'],
                fields: 'code'
            )
        );

        $this->assertNoViolation();
    }

    public function testErrorPath()
    {
        $array = [
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
        ];

        $array[0]->code = 'a1';
        $array[1]->code = 'a2';
        $array[2]->code = 'a1';

        $this->validate(
            $array,
            new Unique(
                normalizer: [self::class, 'normalizeDummyClassOne'],
                fields: 'code',
                errorPath: 'code',
            )
        );

        $this->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[2].code')
            ->assertRaised();
    }

    public function testErrorPathWithIteratorAggregate()
    {
        $array = new \ArrayObject([
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
        ]);

        $array[0]->code = 'a1';
        $array[1]->code = 'a2';
        $array[2]->code = 'a1';

        $this->validate(
            $array,
            new Unique(
                normalizer: [self::class, 'normalizeDummyClassOne'],
                fields: 'code',
                errorPath: 'code',
            )
        );

        $this->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[2].code')
            ->assertRaised();
    }

    public function testErrorPathWithNonList()
    {
        $array = [
            'a' => new DummyClassOne(),
            'b' => new DummyClassOne(),
            'c' => new DummyClassOne(),
        ];

        $array['a']->code = 'a1';
        $array['b']->code = 'a2';
        $array['c']->code = 'a1';

        $this->validate(
            $array,
            new Unique(
                normalizer: [self::class, 'normalizeDummyClassOne'],
                fields: 'code',
                errorPath: 'code',
            )
        );

        $this->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[c].code')
            ->assertRaised();
    }

    public function testWithoutStopOnFirstError()
    {
        $this->validate(
            ['a1', 'a2', 'a1', 'a1', 'a2'],
            new Unique(stopOnFirstError: false),
        );

        $this
            ->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', '"a1"')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[2]')

            ->buildNextViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', '"a1"')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[3]')

            ->buildNextViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', '"a2"')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[4]')

            ->assertRaised();
    }

    public function testWithoutStopOnFirstErrorWithErrorPath()
    {
        $array = [
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
            new DummyClassOne(),
        ];

        $array[0]->code = 'a1';
        $array[1]->code = 'a2';
        $array[2]->code = 'a1';
        $array[3]->code = 'a1';
        $array[4]->code = 'a2';

        $this->validate(
            $array,
            new Unique(
                normalizer: [self::class, 'normalizeDummyClassOne'],
                fields: 'code',
                errorPath: 'code',
                stopOnFirstError: false,
            )
        );

        $this
            ->buildViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[2].code')

            ->buildNextViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[3].code')

            ->buildNextViolation('This collection should contain only unique elements.')
            ->setParameter('{{ value }}', 'array')
            ->setCode(Unique::IS_NOT_UNIQUE)
            ->atPath('property.path[4].code')

            ->assertRaised();
    }

    public static function normalizeDummyClassOne(DummyClassOne $obj): array
    {
        return [
            'code' => $obj->code,
        ];
    }
}

class CallableClass
{
    public static function execute(\stdClass $object)
    {
        return [$object->name, $object->email];
    }
}
