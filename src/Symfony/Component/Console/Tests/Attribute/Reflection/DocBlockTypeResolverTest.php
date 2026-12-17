<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Attribute\Reflection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\Reflection\DocBlockTypeResolver;

class DocBlockTypeResolverTest extends TestCase
{
    #[DataProvider('provideArrayItemClass')]
    public function testResolveArrayItemClass(?string $expected, \Closure $function)
    {
        $this->assertSame($expected, DocBlockTypeResolver::resolveArrayItemClass(new \ReflectionParameter($function, 0)));
    }

    public static function provideArrayItemClass(): iterable
    {
        yield 'list' => ['Foo', /** @param list<\Foo> $x */ static function (array $x): void {}];
        yield 'array with key' => ['Foo', /** @param array<int, \Foo> $x */ static function (array $x): void {}];
        yield 'array with union key' => ['Foo', /** @param array<int|string, \Foo> $x */ static function (array $x): void {}];
        yield 'non-empty list' => ['Foo', /** @param non-empty-list<\Foo> $x */ static function (array $x): void {}];
        yield 'array with key and no space' => ['Foo', /** @param array<int,\Foo> $x */ static function (array $x): void {}];
        yield 'list with leading space' => ['Foo', /** @param list< \Foo> $x */ static function (array $x): void {}];
        yield 'list of nullable' => ['Foo', /** @param list<?\Foo> $x */ static function (array $x): void {}];
        yield 'list of item or null' => ['Foo', /** @param list<\Foo|null> $x */ static function (array $x): void {}];
        yield 'array with key of nullable' => ['Foo', /** @param array<int, ?\Foo> $x */ static function (array $x): void {}];
        yield 'list of union' => [null, /** @param list<\Foo|\Bar> $x */ static function (array $x): void {}];
        yield 'array with key of union' => [null, /** @param array<int, \Foo|\Bar> $x */ static function (array $x): void {}];
    }

    #[DataProvider('providePropertyArrayItemClass')]
    public function testResolvePropertyArrayItemClass(?string $expected, string $property)
    {
        $this->assertSame($expected, DocBlockTypeResolver::resolveArrayItemClass(new \ReflectionProperty(DocBlockTypeResolverFixture::class, $property)));
    }

    public static function providePropertyArrayItemClass(): iterable
    {
        yield 'list' => ['Foo', 'list'];
        yield 'array suffix' => ['Foo', 'arraySuffix'];
        yield 'nullable array suffix' => ['Foo', 'nullableArraySuffix'];
        yield 'union of arrays' => [null, 'unionOfArrays'];
        yield 'union of lists' => [null, 'unionOfLists'];
    }
}

class DocBlockTypeResolverFixture
{
    /** @var list<\Foo> */
    public array $list;

    /** @var \Foo[] */
    public array $arraySuffix;

    /** @var \Foo[]|null */
    public ?array $nullableArraySuffix;

    /** @var \Foo[]|\Bar[] */
    public array $unionOfArrays;

    /** @var list<\Foo>|list<\Bar> */
    public array $unionOfLists;
}
