<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\Tests\Fixtures\Dummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyEnum;

class StringRefinementTest extends TestCase
{
    #[DataProvider('acceptsDataProvider')]
    public function testAccepts(bool $expected, StringRefinement $refinement, string $value)
    {
        $this->assertSame($expected, $refinement->accepts($value));
    }

    /**
     * @return iterable<array{bool, StringRefinement, string}>
     */
    public static function acceptsDataProvider(): iterable
    {
        yield [false, StringRefinement::NonEmptyString, ''];
        yield [true, StringRefinement::NonEmptyString, '0'];
        yield [false, StringRefinement::NonFalsyString, '0'];
        yield [true, StringRefinement::NonFalsyString, 'a'];
        yield [false, StringRefinement::TruthyString, ''];
        yield [true, StringRefinement::NumericString, '1e3'];
        yield [false, StringRefinement::NumericString, 'abc'];
        yield [true, StringRefinement::DecimalIntString, '-42'];
        yield [false, StringRefinement::DecimalIntString, '042'];
        yield [false, StringRefinement::DecimalIntString, '1.5'];
        yield [true, StringRefinement::NonDecimalIntString, '042'];
        yield [false, StringRefinement::NonDecimalIntString, '42'];
        yield [true, StringRefinement::LowercaseString, ''];
        yield [false, StringRefinement::LowercaseString, 'Abc'];
        yield [false, StringRefinement::NonEmptyLowercaseString, ''];
        yield [true, StringRefinement::NonEmptyLowercaseString, 'abc'];
        yield [true, StringRefinement::UppercaseString, ''];
        yield [false, StringRefinement::UppercaseString, 'aBC'];
        yield [false, StringRefinement::NonEmptyUppercaseString, ''];
        yield [true, StringRefinement::NonEmptyUppercaseString, 'ABC'];
        yield [true, StringRefinement::CallableString, 'strtoupper'];
        yield [false, StringRefinement::CallableString, 'not_a_function'];
        yield [true, StringRefinement::ClassString, Dummy::class];
        yield [true, StringRefinement::ClassString, \Countable::class];
        yield [false, StringRefinement::ClassString, 'NotAClass'];
        yield [true, StringRefinement::InterfaceString, \Countable::class];
        yield [false, StringRefinement::InterfaceString, Dummy::class];
        yield [false, StringRefinement::TraitString, Dummy::class];
        yield [true, StringRefinement::EnumString, DummyEnum::class];
        yield [false, StringRefinement::EnumString, Dummy::class];
        yield [true, StringRefinement::LiteralString, 'anything'];
        yield [false, StringRefinement::NonEmptyLiteralString, ''];
        yield [true, StringRefinement::HtmlEscapedString, '<b>'];
    }

    public function testIsClassLike()
    {
        $this->assertTrue(StringRefinement::ClassString->isClassLike());
        $this->assertTrue(StringRefinement::InterfaceString->isClassLike());
        $this->assertTrue(StringRefinement::EnumString->isClassLike());
        $this->assertFalse(StringRefinement::TraitString->isClassLike());
        $this->assertFalse(StringRefinement::NonEmptyString->isClassLike());
    }
}
