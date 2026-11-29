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
use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\StringRefinementType;
use Symfony\Component\TypeInfo\TypeIdentifier;

class StringRefinementTypeTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('non-empty-string', (string) new StringRefinementType(StringRefinement::NonEmptyString));
    }

    public function testIsBuiltinString()
    {
        $type = new StringRefinementType(StringRefinement::NonEmptyString);

        $this->assertInstanceOf(BuiltinType::class, $type);
        $this->assertSame(TypeIdentifier::STRING, $type->getTypeIdentifier());
        $this->assertSame(StringRefinement::NonEmptyString, $type->getRefinement());
        $this->assertTrue($type->isIdentifiedBy('string'));
        $this->assertFalse($type->isIdentifiedBy(TypeIdentifier::INT));
    }

    public function testAccepts()
    {
        $this->assertFalse((new StringRefinementType(StringRefinement::NonEmptyString))->accepts(1));
        $this->assertFalse((new StringRefinementType(StringRefinement::NonEmptyString))->accepts(''));
        $this->assertTrue((new StringRefinementType(StringRefinement::NonEmptyString))->accepts('a'));
        $this->assertFalse((new StringRefinementType(StringRefinement::LiteralString))->accepts(1));
    }
}
