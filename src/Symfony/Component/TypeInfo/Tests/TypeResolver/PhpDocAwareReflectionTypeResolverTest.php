<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Tests\TypeResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\Tests\Fixtures\AbstractDummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\AnotherNamespace\DummyInDifferentNs;
use Symfony\Component\TypeInfo\Tests\Fixtures\Dummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyUsingTraitInDifferentNs;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyUsingTraitWithUses;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithNullableNativeTypes;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithPhpDoc;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeResolver\PhpDocAwareReflectionTypeResolver;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

class PhpDocAwareReflectionTypeResolverTest extends TestCase
{
    #[DataProvider('readPhpDocDataProvider')]
    public function testReadPhpDoc(Type $expected, \Reflector $reflector)
    {
        $resolver = new PhpDocAwareReflectionTypeResolver(TypeResolver::create(), new StringTypeResolver(), new TypeContextFactory(new StringTypeResolver()));

        $this->assertEquals($expected, $resolver->resolve($reflector));
    }

    /**
     * @return iterable<array{0: Type, 1: \Reflector}>
     */
    public static function readPhpDocDataProvider(): iterable
    {
        $reflection = new \ReflectionClass(DummyWithPhpDoc::class);

        yield [Type::array(Type::object(Dummy::class)), $reflection->getProperty('arrayOfDummies')];
        yield [Type::bool(), $reflection->getProperty('promoted')];
        yield [Type::string(), $reflection->getProperty('promotedVar')];
        yield [Type::string(), $reflection->getProperty('promotedVarAndParam')];
        yield [Type::object(Dummy::class), $reflection->getMethod('getNextDummy')];
        yield [Type::object(Dummy::class), $reflection->getMethod('getNextDummy')->getParameters()[0]];
        yield [Type::int(), $reflection->getProperty('aliasedInt')];
        yield [Type::arrayShape(["it's" => Type::int(), 'quoted key' => Type::int()]), $reflection->getProperty('arrayShapeWithQuotedKeys')];
        yield [Type::arrayShape(["it's" => Type::int(), 'quoted key' => Type::int()]), $reflection->getProperty('aliasedArrayShapeWithQuotedKeys')];
        yield [Type::string(), $reflection->getProperty('literal')];

        $reflection = new \ReflectionClass(DummyUsingTraitInDifferentNs::class);

        yield [Type::list(Type::template('T')), $reflection->getProperty('items')];
        yield [Type::list(Type::object(DummyInDifferentNs::class)), $reflection->getProperty('dummies')];
        yield [Type::object(DummyUsingTraitInDifferentNs::class), $reflection->getProperty('self')];
        yield [Type::object(AbstractDummy::class), $reflection->getProperty('parent')];
        yield [Type::object(DummyInDifferentNs::class), $reflection->getMethod('getNextDummy')];
        yield [Type::object(DummyInDifferentNs::class), $reflection->getMethod('getNextDummy')->getParameters()[0]];

        $reflection = new \ReflectionClass(DummyUsingTraitWithUses::class);

        yield [Type::object(DummyInDifferentNs::class), $reflection->getProperty('dummy')];
        yield [Type::object(Dummy::class), $reflection->getProperty('dummyFromTrait')];
    }

    public function testConditionalReturnType()
    {
        $fixture = new class {
            /**
             * @return ($grouped is true ? array<string, list<int>> : list<int>)
             */
            public function items(bool $grouped): array
            {
                return $grouped ? ['group' => [1]] : [1];
            }
        };

        $this->assertEquals(Type::union(Type::array(Type::list(Type::int()), Type::string()), Type::list(Type::int())), TypeResolver::create()->resolve(new \ReflectionMethod($fixture, 'items')));
    }

    #[DataProvider('nullableNativeTypeDataProvider')]
    public function testNullableNativeTypeWithNonNullablePhpDoc(Type $expected, \Reflector $reflector)
    {
        $this->assertEquals($expected, TypeResolver::create()->resolve($reflector));
    }

    /**
     * @return iterable<string, array{0: Type, 1: \Reflector}>
     */
    public static function nullableNativeTypeDataProvider(): iterable
    {
        $reflection = new \ReflectionClass(DummyWithNullableNativeTypes::class);

        yield 'property' => [Type::nullable(Type::list(Type::int())), $reflection->getProperty('list')];
        yield 'property with a union type' => [Type::nullable(Type::int()), $reflection->getProperty('union')];
        yield 'property with a nullable PHPDoc type' => [Type::nullable(Type::list(Type::int())), $reflection->getProperty('nullable')];
        yield 'property with a "mixed" native type' => [Type::int(), $reflection->getProperty('mixed')];
        yield 'property without a native type' => [Type::int(), $reflection->getProperty('untyped')];
        yield 'property with a non-nullable native type' => [Type::list(Type::int()), $reflection->getProperty('nonNullable')];
        yield 'promoted property with "@param"' => [Type::nullable(Type::list(Type::int())), $reflection->getProperty('promoted')];
        yield 'promoted property with "@var"' => [Type::nullable(Type::list(Type::int())), $reflection->getProperty('promotedVar')];
        yield 'parameter' => [Type::nullable(Type::list(Type::int())), $reflection->getMethod('getList')->getParameters()[0]];
        yield 'return type' => [Type::nullable(Type::list(Type::int())), $reflection->getMethod('getList')];
        yield 'return type with "never"' => [Type::never(), $reflection->getMethod('getNever')];
        yield 'return type with "void"' => [Type::void(), $reflection->getMethod('getVoid')];
    }

    public function testFallbackWhenNoPhpDoc()
    {
        $resolver = new PhpDocAwareReflectionTypeResolver(TypeResolver::create(), new StringTypeResolver(), new TypeContextFactory());
        $reflection = new \ReflectionClass(Dummy::class);

        $this->assertEquals(Type::int(), $resolver->resolve($reflection->getProperty('id')));
        $this->assertEquals(Type::int(), $resolver->resolve($reflection->getMethod('getId')));
        $this->assertEquals(Type::int(), $resolver->resolve($reflection->getMethod('setId')->getParameters()[0]));
    }
}
