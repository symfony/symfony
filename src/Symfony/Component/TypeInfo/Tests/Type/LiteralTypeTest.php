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
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\LiteralType;
use Symfony\Component\TypeInfo\TypeIdentifier;

class LiteralTypeTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('42', (string) new LiteralType(42));
        $this->assertSame('-1.5', (string) new LiteralType(-1.5));
        $this->assertSame('1.0', (string) new LiteralType(1.0));
        $this->assertSame("'draft'", (string) new LiteralType('draft'));
        $this->assertSame("'it\\'s'", (string) new LiteralType("it's"));
    }

    public function testIsBuiltinType()
    {
        $this->assertInstanceOf(BuiltinType::class, new LiteralType(1));
        $this->assertSame(TypeIdentifier::INT, (new LiteralType(1))->getTypeIdentifier());
        $this->assertSame(TypeIdentifier::FLOAT, (new LiteralType(1.5))->getTypeIdentifier());
        $this->assertSame(TypeIdentifier::STRING, (new LiteralType('1'))->getTypeIdentifier());
    }

    public function testGetValue()
    {
        $this->assertSame('draft', (new LiteralType('draft'))->getValue());
    }

    #[TestWith(['a\\b', "'a\\\\b'"])]
    #[TestWith(['a\\', "'a\\\\'"])]
    #[TestWith(["a\\'b", "'a\\\\\\'b'"])]
    public function testEscapesBackslashes(string $value, string $expected)
    {
        $this->assertSame($expected, (string) new LiteralType($value));
    }

    public function testAccepts()
    {
        $this->assertTrue((new LiteralType(1))->accepts(1));
        $this->assertFalse((new LiteralType(1))->accepts(2));
        $this->assertFalse((new LiteralType(1))->accepts('1'));
        $this->assertFalse((new LiteralType(1))->accepts(1.0));
        $this->assertTrue((new LiteralType('10'))->accepts('10'));
        $this->assertFalse((new LiteralType('10'))->accepts('1e1'));
    }
}
