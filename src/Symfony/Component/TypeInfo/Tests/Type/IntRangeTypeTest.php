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

use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\IntRangeType;
use Symfony\Component\TypeInfo\TypeIdentifier;

class IntRangeTypeTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('int<-3, 5>', (string) new IntRangeType(-3, 5));
        $this->assertSame('int<1, max>', (string) new IntRangeType(1));
        $this->assertSame('int<min, 0>', (string) new IntRangeType(null, 0));
    }

    public function testGetBounds()
    {
        $type = new IntRangeType(1);

        $this->assertSame(1, $type->getMin());
        $this->assertNull($type->getMax());
    }

    public function testIntegerLimitsAreOpenEnds()
    {
        $this->assertNull((new IntRangeType(\PHP_INT_MIN, 0))->getMin());
        $this->assertNull((new IntRangeType(0, \PHP_INT_MAX))->getMax());
        $this->assertEquals(Type::intRange(0), Type::intRange(0, \PHP_INT_MAX));
        $this->assertEquals(Type::intRange(null, 0), Type::intRange(\PHP_INT_MIN, 0));
    }

    public function testIsBuiltinInt()
    {
        $type = new IntRangeType(0, 5);

        $this->assertInstanceOf(BuiltinType::class, $type);
        $this->assertSame(TypeIdentifier::INT, $type->getTypeIdentifier());
        $this->assertTrue($type->isIdentifiedBy(TypeIdentifier::INT));
        $this->assertFalse($type->isIdentifiedBy(TypeIdentifier::STRING));
    }

    public function testAccepts()
    {
        $this->assertFalse((new IntRangeType(-1, 5))->accepts('1'));
        $this->assertFalse((new IntRangeType(-1, 5))->accepts(1.0));
        $this->assertFalse((new IntRangeType(-1, 5))->accepts(-2));
        $this->assertTrue((new IntRangeType(-1, 5))->accepts(-1));
        $this->assertTrue((new IntRangeType(-1, 5))->accepts(5));
        $this->assertFalse((new IntRangeType(-1, 5))->accepts(6));
        $this->assertTrue((new IntRangeType(1))->accepts(\PHP_INT_MAX));
        $this->assertTrue((new IntRangeType(null, 0))->accepts(\PHP_INT_MIN));

        $this->assertFalse(Type::union(Type::intRange(null, -1), Type::intRange(1))->accepts(0));
        $this->assertTrue(Type::union(Type::intRange(null, -1), Type::intRange(1))->accepts(1));
    }

    public function testCannotCreateInvertedRange()
    {
        $this->expectException(InvalidArgumentException::class);

        new IntRangeType(5, 1);
    }

    public function testCannotCreateUnboundedRange()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An integer range cannot be open at both ends, use "Type::int()" instead.');

        new IntRangeType();
    }

    public function testCannotCreateRangeOfIntegerLimits()
    {
        $this->expectException(InvalidArgumentException::class);

        new IntRangeType(\PHP_INT_MIN, \PHP_INT_MAX);
    }
}
