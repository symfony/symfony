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
use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\Tests\Fixtures\AbstractDummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\Dummy;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\ClassStringType;
use Symfony\Component\TypeInfo\TypeIdentifier;

class ClassStringTypeTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('class-string<'.Dummy::class.'>', (string) new ClassStringType(StringRefinement::ClassString, Type::object(Dummy::class)));
    }

    public function testIsBuiltinString()
    {
        $type = new ClassStringType(StringRefinement::ClassString, Type::object(Dummy::class));

        $this->assertInstanceOf(BuiltinType::class, $type);
        $this->assertSame(TypeIdentifier::STRING, $type->getTypeIdentifier());
        $this->assertSame(StringRefinement::ClassString, $type->getRefinement());
        $this->assertEquals(Type::object(Dummy::class), $type->getObjectType());
    }

    public function testAccepts()
    {
        $type = new ClassStringType(StringRefinement::ClassString, Type::object(AbstractDummy::class));

        $this->assertTrue($type->accepts(AbstractDummy::class));
        $this->assertTrue($type->accepts(Dummy::class));
        $this->assertFalse($type->accepts(\stdClass::class));
        $this->assertFalse($type->accepts(new Dummy()));
    }

    public function testCannotCreateFromNonClassLikeRefinement()
    {
        $this->expectException(InvalidArgumentException::class);

        new ClassStringType(StringRefinement::NonEmptyString, Type::object(Dummy::class));
    }
}
