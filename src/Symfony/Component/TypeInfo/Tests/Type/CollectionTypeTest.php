<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Tests\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyBackedEnum;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyEnum;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeMismatch;

class CollectionTypeTest extends TestCase
{
    public function testCannotCreateInvalidBuiltinType()
    {
        $this->expectException(InvalidArgumentException::class);
        new CollectionType(Type::int());
    }

    public function testCanOnlyConstructListWithIntKeyType()
    {
        new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::int(), Type::bool()), isList: true);
        $this->addToAssertionCount(1);

        $this->expectException(InvalidArgumentException::class);
        new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::string(), Type::bool()), isList: true);
    }

    public function testCannotConstructListWithIntRangeKeyType()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"int<0, 1>" is not a valid list key type.');

        new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::intRange(0, 1), Type::string()), true);
    }

    public function testIsList()
    {
        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()));
        $this->assertFalse($type->isList());

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()), isList: true);
        $this->assertTrue($type->isList());
    }

    public function testGetCollectionKeyType()
    {
        $type = new CollectionType(Type::builtin(TypeIdentifier::ARRAY));
        $this->assertEquals(Type::arrayKey(), $type->getCollectionKeyType());

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()));
        $this->assertEquals(Type::int(), $type->getCollectionKeyType());

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::string(), Type::bool()));
        $this->assertEquals(Type::string(), $type->getCollectionKeyType());

        $type = new CollectionType(new GenericType(Type::builtin(TypeIdentifier::ITERABLE)));
        $this->assertEquals(Type::arrayKey(), $type->getCollectionKeyType());
    }

    public function testGetCollectionValueType()
    {
        $type = new CollectionType(Type::builtin(TypeIdentifier::ARRAY));
        $this->assertEquals(Type::mixed(), $type->getCollectionValueType());

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()));
        $this->assertEquals(Type::bool(), $type->getCollectionValueType());

        $type = new CollectionType(new GenericType(Type::builtin(TypeIdentifier::ARRAY), Type::string(), Type::bool()));
        $this->assertEquals(Type::bool(), $type->getCollectionValueType());

        $type = new CollectionType(new GenericType(Type::builtin(TypeIdentifier::ITERABLE)));
        $this->assertEquals(Type::mixed(), $type->getCollectionValueType());
    }

    public function testWrappedTypeIsSatisfiedBy()
    {
        $type = new CollectionType(Type::builtin(TypeIdentifier::ARRAY));
        $this->assertTrue($type->wrappedTypeIsSatisfiedBy(static fn (Type $t): bool => 'array' === (string) $t));

        $type = new CollectionType(Type::builtin(TypeIdentifier::ITERABLE));
        $this->assertFalse($type->wrappedTypeIsSatisfiedBy(static fn (Type $t): bool => 'array' === (string) $t));
    }

    public function testToString()
    {
        $type = new CollectionType(Type::builtin(TypeIdentifier::ITERABLE));
        $this->assertSame('iterable', (string) $type);

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()));
        $this->assertSame('array<bool>', (string) $type);

        $type = new CollectionType(new GenericType(Type::builtin(TypeIdentifier::ARRAY), Type::string(), Type::bool()));
        $this->assertSame('array<string, bool>', (string) $type);

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::bool()), isList: true);
        $this->assertSame('list<bool>', (string) $type);
    }

    public function testAccepts()
    {
        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::string(), Type::bool()));

        $this->assertFalse($type->accepts(new \ArrayObject(['foo' => true, 'bar' => true])));

        $this->assertTrue($type->accepts(['foo' => true, 'bar' => true]));
        $this->assertFalse($type->accepts(['foo' => true, 'bar' => 123]));
        $this->assertFalse($type->accepts([1 => true]));

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::int(), Type::bool()));

        $this->assertTrue($type->accepts([1 => true]));
        $this->assertFalse($type->accepts(['foo' => true]));

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::int(), Type::bool()), isList: true);

        $this->assertTrue($type->accepts([0 => true, 1 => false]));
        $this->assertFalse($type->accepts([0 => true, 2 => false]));

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ITERABLE), Type::string(), Type::bool()));

        $this->assertTrue($type->accepts(new \ArrayObject(['foo' => true, 'bar' => true])));
        $this->assertFalse($type->accepts(new \ArrayObject(['foo' => true, 'bar' => 123])));
        $this->assertFalse($type->accepts(new \ArrayObject([1 => true])));

        $type = new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ITERABLE), Type::int(), Type::bool()));

        $this->assertTrue($type->accepts(new \ArrayObject([1 => true])));
        $this->assertFalse($type->accepts(new \ArrayObject(['foo' => true])));
        $this->assertTrue($type->accepts(new \ArrayObject([0 => true, 1 => false])));
        $this->assertFalse($type->accepts(new \ArrayObject([0 => true, 1 => 'string'])));
        $this->assertTrue($type->accepts(new \ArrayIterator([1 => true])));
        $this->assertFalse($type->accepts(new \ArrayIterator([1 => 'string'])));

        $iteratorAggregate = new class implements \IteratorAggregate {
            public function getIterator(): \Generator
            {
                yield 1 => 'string';
            }
        };

        $this->assertFalse($type->accepts($iteratorAggregate));
        $this->assertSame([1 => 'string'], iterator_to_array($iteratorAggregate));
    }

    public function testAcceptsListWithMatchingValues()
    {
        $type = Type::list(Type::int());

        $this->assertTrue($type->accepts([]));
        $this->assertTrue($type->accepts([1, 2]));
        $this->assertFalse($type->accepts(['1', 2]));
        $this->assertFalse($type->accepts([1, '2']));
        $this->assertFalse($type->accepts([0 => 1, 2 => 2]));
    }

    public function testListMismatchesPreserveValuePathsAndRejectSparseKeys()
    {
        $type = Type::list(Type::int());

        $this->assertSame([], $type->getMismatches([1, 2]));
        $this->assertEquals([
            new TypeMismatch('[1]', Type::int(), 'string'),
            new TypeMismatch('[2]', Type::int(), 'bool'),
        ], $type->getMismatches([1, '2', false]));
        $this->assertEquals([new TypeMismatch('', $type, 'array')], $type->getMismatches([0 => 1, 2 => 2]));
    }

    public function testListInputStillChecksDeclaredStringKeys()
    {
        $type = Type::dict(Type::int());

        $this->assertFalse($type->accepts([1, 2]));
        $this->assertEquals([new TypeMismatch('', $type, 'array')], $type->getMismatches([1, 2]));
    }

    public function testAcceptsDoesNotConsumeIterators()
    {
        $type = Type::iterable(Type::bool(), Type::int());

        $generator = (static function (): \Generator {
            yield 1 => true;
            yield 2 => 'string';
        })();

        // the invalid value is accepted on purpose: only the outer type of such iterators is checked
        $this->assertTrue($type->accepts($generator));
        $this->assertSame([1 => true, 2 => 'string'], iterator_to_array($generator));

        $noRewindIterator = new \NoRewindIterator(new \ArrayIterator([1 => true, 2 => 'string']));

        $this->assertTrue($type->accepts($noRewindIterator));
        $this->assertSame([1 => true, 2 => 'string'], iterator_to_array($noRewindIterator));

        $heap = new \SplMinHeap();
        $heap->insert(true);
        $heap->insert(true);

        $this->assertTrue($type->accepts($heap));
        $this->assertCount(2, $heap);
    }

    public function testCannotCreateIterableList()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot create a "Symfony\Component\TypeInfo\Type\CollectionType" as list when type is not "array".');

        new CollectionType(Type::generic(Type::builtin(TypeIdentifier::ITERABLE), Type::bool()), isList: true);
    }

    public function testMergeCollectionValueTypes()
    {
        $this->assertEquals(Type::int(), CollectionType::mergeCollectionValueTypes([Type::int()]));
        $this->assertEquals(Type::union(Type::int(), Type::string()), CollectionType::mergeCollectionValueTypes([Type::int(), Type::string()]));

        $this->assertEquals(Type::mixed(), CollectionType::mergeCollectionValueTypes([Type::int(), Type::mixed()]));

        $this->assertEquals(Type::union(Type::int(), Type::true()), CollectionType::mergeCollectionValueTypes([Type::int(), Type::true()]));
        $this->assertEquals(Type::bool(), CollectionType::mergeCollectionValueTypes([Type::true(), Type::false(), Type::true()]));

        $this->assertEquals(Type::union(Type::object(\Stringable::class), Type::object(\Countable::class)), CollectionType::mergeCollectionValueTypes([Type::object(\Stringable::class), Type::object(\Countable::class)]));
        $this->assertEquals(Type::object(), CollectionType::mergeCollectionValueTypes([Type::object(\Stringable::class), Type::object()]));
    }

    public function testCannotMergeEmptyCollectionValueTypes()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The $types cannot be empty.');

        CollectionType::mergeCollectionValueTypes([]);
    }

    #[DataProvider('provideValueTypesWithTheSameStringRepresentation')]
    public function testMergeCollectionValueTypesPreservesTypesWithTheSameStringRepresentation(Type $first, Type $second)
    {
        $this->assertSame((string) $first, (string) $second);

        foreach ([[$first, $second], [$second, $first]] as $types) {
            $merged = CollectionType::mergeCollectionValueTypes($types);

            $this->assertInstanceOf(UnionType::class, $merged);
            $this->assertSame($types, $merged->getTypes());

            $merged = CollectionType::mergeCollectionValueTypes([...$types, clone $first, clone $second]);

            $this->assertInstanceOf(UnionType::class, $merged);
            $this->assertSame($types, $merged->getTypes());
        }
    }

    public static function provideValueTypesWithTheSameStringRepresentation(): iterable
    {
        $generic = Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::int(), Type::string());
        yield 'generic array and collection' => [$generic, new CollectionType($generic)];

        $generic = Type::generic(Type::object(\ArrayObject::class), Type::int(), Type::string());
        yield 'generic object and collection' => [$generic, new CollectionType($generic)];

        yield 'template bounds' => [Type::template('T', Type::int()), Type::template('T', Type::string())];
        yield 'nested generic arguments' => [Type::generic(Type::object(\ArrayObject::class), Type::template('T', Type::int())), Type::generic(Type::object(\ArrayObject::class), Type::template('T', Type::string()))];
        yield 'nested collection arguments' => [Type::array(Type::template('T', Type::int())), Type::array(Type::template('T', Type::string()))];
        yield 'enum and object' => [Type::enum(DummyEnum::class), Type::object(DummyEnum::class)];
        yield 'backed enum and object' => [Type::enum(DummyBackedEnum::class), Type::object(DummyBackedEnum::class)];
    }

    public function testMergeCollectionValueTypesPreservesNestedUnionMembers()
    {
        $generic = Type::generic(Type::builtin(TypeIdentifier::ARRAY), Type::int(), Type::string());
        $collection = new CollectionType($generic);
        $type = CollectionType::mergeCollectionValueTypes([$generic, Type::union($collection, Type::int())]);

        $this->assertInstanceOf(UnionType::class, $type);
        $this->assertEquals([$generic, $collection, Type::int()], $type->getTypes());
        $this->assertTrue($type->accepts([123]));
    }

    public function testMergeCollectionValueTypesRemovesEquivalentTypes()
    {
        $generic = Type::generic(Type::object(\ArrayObject::class), Type::int(), Type::string());
        $equivalent = Type::generic(Type::object(\ArrayObject::class), Type::int(), Type::string());

        $this->assertSame($generic, CollectionType::mergeCollectionValueTypes([$generic, $equivalent, clone $generic]));

        $type = CollectionType::mergeCollectionValueTypes([Type::bool(), $generic, Type::string(), $equivalent, Type::int(), clone $generic, Type::bool(), Type::int()]);

        $this->assertInstanceOf(UnionType::class, $type);
        $this->assertEquals([$generic, Type::bool(), Type::int(), Type::string()], $type->getTypes());
    }
}
