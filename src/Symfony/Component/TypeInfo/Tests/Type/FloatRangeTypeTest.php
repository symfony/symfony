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
use Symfony\Component\TypeInfo\Type\FloatRangeType;
use Symfony\Component\TypeInfo\TypeIdentifier;

class FloatRangeTypeTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('float<-1.5, 2.0>', (string) new FloatRangeType(-1.5, 2.0));
        $this->assertSame('float<0.0, max>', (string) new FloatRangeType(0.0));
        $this->assertSame('float<min, 0.0>', (string) new FloatRangeType(null, 0.0));
        $this->assertSame('float<min, max>', (string) new FloatRangeType());
    }

    public function testGetBounds()
    {
        $type = new FloatRangeType(0.5);

        $this->assertSame(0.5, $type->getMin());
        $this->assertNull($type->getMax());
    }

    public function testInfiniteBoundsAreOpenEnds()
    {
        $type = new FloatRangeType(-\INF, \INF);

        $this->assertNull($type->getMin());
        $this->assertNull($type->getMax());
        $this->assertEquals(Type::floatRange(0.0), Type::floatRange(0.0, \INF));
        $this->assertEquals(Type::floatRange(null, 0.0), Type::floatRange(-\INF, 0.0));
    }

    public function testNegativeZeroIsZero()
    {
        $type = new FloatRangeType(-0.0, -0.0);

        $this->assertSame('float<0.0, 0.0>', (string) $type);
        $this->assertSame((string) new FloatRangeType(0.0, 1.0), (string) new FloatRangeType(-0.0, 1.0));
    }

    public function testCannotCreateInfiniteMinimum()
    {
        $this->expectException(InvalidArgumentException::class);

        new FloatRangeType(\INF);
    }

    public function testCannotCreateNegativeInfiniteMaximum()
    {
        $this->expectException(InvalidArgumentException::class);

        new FloatRangeType(null, -\INF);
    }

    public function testIsBuiltinFloat()
    {
        $type = new FloatRangeType(0.0, 1.0);

        $this->assertInstanceOf(BuiltinType::class, $type);
        $this->assertSame(TypeIdentifier::FLOAT, $type->getTypeIdentifier());
        $this->assertTrue($type->isIdentifiedBy(TypeIdentifier::FLOAT));
        $this->assertFalse($type->isIdentifiedBy(TypeIdentifier::INT));
    }

    public function testAccepts()
    {
        $this->assertFalse((new FloatRangeType(0.0, 1.0))->accepts(1));
        $this->assertFalse((new FloatRangeType(0.0, 1.0))->accepts('0.5'));
        $this->assertFalse((new FloatRangeType(0.0, 1.0))->accepts(-0.1));
        $this->assertTrue((new FloatRangeType(0.0, 1.0))->accepts(0.0));
        $this->assertTrue((new FloatRangeType(0.0, 1.0))->accepts(1.0));
        $this->assertFalse((new FloatRangeType(0.0, 1.0))->accepts(1.1));
        $this->assertTrue((new FloatRangeType(0.0))->accepts(\INF));
        $this->assertFalse((new FloatRangeType())->accepts(\NAN));
    }

    public function testCannotCreateInvertedRange()
    {
        $this->expectException(InvalidArgumentException::class);

        new FloatRangeType(1.0, 0.5);
    }

    public function testCannotCreateNanBound()
    {
        $this->expectException(InvalidArgumentException::class);

        new FloatRangeType(\NAN);
    }
}
