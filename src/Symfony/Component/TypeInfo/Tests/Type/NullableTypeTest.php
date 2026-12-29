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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\NullableType;

class NullableTypeTest extends TestCase
{
    public function testCannotCreateWithNullableType()
    {
        $this->expectException(InvalidArgumentException::class);
        new NullableType(Type::null());
    }

    public function testNullPartIsAdded()
    {
        $type = new NullableType(Type::int());
        $this->assertEquals([Type::int(), Type::null()], $type->getTypes());

        $type = new NullableType(Type::union(Type::int(), Type::string()));
        $this->assertEquals([Type::int(), Type::null(), Type::string()], $type->getTypes());
    }

    public function testPreservesTypesWithTheSameStringRepresentation()
    {
        $collection = Type::array(Type::string(), Type::int());
        $generic = $collection->getWrappedType();

        foreach ([[$generic, $collection], [$collection, $generic]] as $types) {
            $type = Type::nullable(Type::union(...$types));

            $this->assertCount(3, $type->getTypes());
            $this->assertTrue($type->accepts(null));
            $this->assertTrue($type->accepts([123]));
        }
    }

    public function testWrappedTypeIsSatisfiedBy()
    {
        $type = new NullableType(Type::int());
        $this->assertTrue($type->wrappedTypeIsSatisfiedBy(static fn (Type $t): bool => 'int' === (string) $t));

        $type = new NullableType(Type::string());
        $this->assertFalse($type->wrappedTypeIsSatisfiedBy(static fn (Type $t): bool => 'int' === (string) $t));
    }

    #[TestWith([null, true, false])]
    #[TestWith([[], true, true])]
    #[TestWith([[1, null], false, true])]
    #[TestWith([['1'], false, false])]
    public function testNullabilityOfListAndItems(?array $value, bool $nullableList, bool $nullableItems)
    {
        $this->assertSame($nullableList, Type::nullable(Type::list(Type::int()))->accepts($value));
        $this->assertSame($nullableItems, Type::list(Type::nullable(Type::int()))->accepts($value));
    }

    public function testAccepts()
    {
        $type = new NullableType(Type::int());

        $this->assertFalse($type->accepts('string'));
        $this->assertTrue($type->accepts(123));
        $this->assertTrue($type->accepts(null));
        $this->assertFalse((new NullableType(Type::list(Type::int())))->accepts(['a']));
    }
}
