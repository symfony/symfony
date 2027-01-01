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

use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Exception\LogicException;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\Tests\Fixtures\AbstractDummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\Dummy;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyBackedEnum;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyBackedEnumInterface;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyCollection;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyEnum;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithConstants;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithConstantsInterface;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithTemplates;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithTemplateTypeAlias;
use Symfony\Component\TypeInfo\Tests\Fixtures\DummyWithTypeAliases;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\TypeContext\TypeContext;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;

class StringTypeResolverTest extends TestCase
{
    private StringTypeResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new StringTypeResolver();
    }

    public function testContextualNameCanResolveToACollection()
    {
        $context = new TypeContext(\ArrayObject::class, \ArrayObject::class);

        $this->assertEquals(Type::collection(Type::object(\ArrayObject::class)), $this->resolver->resolve('self', $context));
        $this->assertEquals(Type::collection(Type::object(\ArrayObject::class)), $this->resolver->resolve('static', $context));

        $child = new class extends \ArrayObject {};
        $context = new TypeContext($child::class, $child::class);
        $this->assertEquals(Type::collection(Type::object(\ArrayObject::class)), $this->resolver->resolve('parent', $context));
    }

    public function testScalarNameWithCustomLexer()
    {
        $defaultLexer = class_exists(ParserConfig::class) ? new Lexer(new ParserConfig([])) : new Lexer();
        $lexer = $this->createMock(Lexer::class);
        $lexer->expects($this->once())->method('tokenize')->with('int')->willReturn($defaultLexer->tokenize('bool'));

        $this->assertEquals(Type::bool(), new StringTypeResolver($lexer)->resolve('int'));
    }

    public function testScalarNameWithCustomParser()
    {
        $parser = $this->createMock(TypeParser::class);
        $parser->expects($this->once())->method('parse')->willReturn(new IdentifierTypeNode('string'));

        $this->assertEquals(Type::string(), new StringTypeResolver(null, $parser)->resolve('int'));
    }

    #[DataProvider('resolveDataProvider')]
    public function testResolve(Type $expectedType, string $string, ?TypeContext $typeContext = null)
    {
        $this->assertEquals($expectedType, $this->resolver->resolve($string, $typeContext));
    }

    #[DataProvider('resolveDataProvider')]
    public function testResolveStringable(Type $expectedType, string $string, ?TypeContext $typeContext = null)
    {
        $this->assertEquals($expectedType, $this->resolver->resolve(new class($string) implements \Stringable {
            public function __construct(private string $value)
            {
            }

            public function __toString(): string
            {
                return $this->value;
            }
        }, $typeContext));
    }

    /**
     * @return iterable<array{0: Type, 1: string, 2?: TypeContext}>
     */
    public static function resolveDataProvider(): iterable
    {
        $typeContextFactory = new TypeContextFactory(new StringTypeResolver());

        /**
         * @template TFoo of int
         * @template TBar of string
         */
        $dummyTemplateKeyUnion = new class {};

        // callable
        yield [Type::callable(), 'callable(string, int): mixed'];

        // array
        yield [Type::array(Type::bool()), 'bool[]'];
        yield [Type::array(Type::bool()), 'array<bool>'];
        yield [Type::array(Type::bool(), Type::int()), 'array<int, bool>'];
        yield [Type::array(Type::bool(), Type::arrayKey()), 'array<array-key, bool>'];
        yield [Type::array(Type::bool(), Type::arrayKey()), 'array<int|string, bool>'];
        yield [Type::array(Type::bool(), Type::arrayKey()), 'non-empty-array<int|string, bool>'];
        yield [Type::array(Type::bool(), Type::template('TKey', Type::union(Type::int(), Type::string()))), 'array<TKey, bool>', $typeContextFactory->createFromClassName(DummyCollection::class)];
        yield [Type::array(Type::template('TValue', Type::mixed()), Type::template('TKey', Type::union(Type::int(), Type::string()))), 'array<TKey, TValue>', $typeContextFactory->createFromClassName(DummyCollection::class)];
        yield [Type::array(Type::template('TValue', Type::mixed()), Type::arrayKey()), 'array<array-key, TValue>', $typeContextFactory->createFromClassName(DummyCollection::class)];
        yield [Type::array(Type::bool(), Type::union(Type::template('TFoo', Type::int()), Type::template('TBar', Type::string()))), 'array<TFoo|TBar, bool>', $typeContextFactory->createFromClassName($dummyTemplateKeyUnion::class)];
        // explicitly test both with fully qualified class name and with imported short class name
        yield [Type::array(Type::bool(), Type::arrayKey()), 'array<\\'.DummyWithConstants::class.'::DUMMY_STRING_A|DummyWithConstants::DUMMY_INT_A, bool>', $typeContextFactory->createFromClassName(DummyWithConstants::class)];

        // list
        yield [Type::list(Type::bool()), 'list<bool>'];
        yield [Type::list(Type::bool()), 'non-empty-list<bool>'];
        yield [Type::list(Type::template('TValue', Type::mixed())), 'list<TValue>', $typeContextFactory->createFromClassName(DummyCollection::class)];

        // array shape
        yield [Type::arrayShape(['foo' => Type::true(), 1 => Type::false()]), 'array{foo: true, 1: false}'];
        yield [Type::arrayShape(['foo' => ['type' => Type::bool(), 'optional' => true]]), 'array{foo?: bool}'];
        yield [Type::arrayShape(['foo' => Type::bool()], sealed: false), 'array{foo: bool, ...}'];
        yield [Type::arrayShape(['foo' => Type::bool()], extraKeyType: Type::int(), extraValueType: Type::string()), 'array{foo: bool, ...<int, string>}'];
        yield [Type::arrayShape(['foo' => Type::bool()], extraValueType: Type::int()), 'array{foo: bool, ...<int>}'];
        yield [Type::arrayShape(['foo' => Type::union(Type::bool(), Type::float(), Type::int(), Type::null(), Type::string()), 'bar' => Type::string()]), 'array{foo: scalar|null, bar: string}'];
        yield [Type::arrayShape(['foo' => Type::int(), 'bar baz' => Type::string()]), "array{'foo': int, \"bar baz\": string}"];
        yield [Type::arrayShape([0 => Type::int()]), "array{'0': int}"];
        yield [Type::arrayShape([Type::int(), Type::string()]), 'array{int, string}'];
        yield [Type::arrayShape(["it's" => Type::int()]), "array{'it\\'s': int}"];
        yield [new ArrayShapeType([['type' => Type::int(), 'optional' => false], ['type' => Type::string(), 'optional' => false]], null, null, true), 'list{int, string}'];
        yield [new ArrayShapeType([['type' => Type::int(), 'optional' => false]], Type::int(), Type::string(), true), 'list{int, ...<string>}'];
        yield [new ArrayShapeType([], Type::int(), Type::mixed(), true), 'list{...}'];

        if (\defined(ArrayShapeNode::class.'::KIND_NON_EMPTY_LIST')) {
            yield [new ArrayShapeType([['type' => Type::int(), 'optional' => false]], null, null, true), 'non-empty-list{int}'];
        }

        // object shape
        yield [Type::objectShape(['foo' => Type::true(), 'bar' => Type::false()]), 'object{foo: true, bar: false}'];
        yield [Type::objectShape(['foo' => ['type' => Type::bool(), 'optional' => true]]), 'object{foo?: bool}'];
        yield [Type::objectShape(['foo bar' => Type::int()]), "object{'foo bar': int}"];

        // this
        yield [Type::object(Dummy::class), '$this', $typeContextFactory->createFromClassName(Dummy::class, AbstractDummy::class)];

        // const
        yield [Type::array(), 'array[1, 2, 3]'];
        yield [Type::float(), '1.23'];
        yield [Type::int(), '1'];
        yield [Type::string(), '"string"'];

        // const fetch
        yield [Type::string(), DummyWithConstants::class.'::DUMMY_STRING_*'];
        yield [Type::string(), DummyWithConstants::class.'::DUMMY_STRING_A'];
        yield [Type::string(), 'DummyWithConstants::DUMMY_STRING_A', $typeContextFactory->createFromClassName(DummyWithConstants::class)];
        yield [Type::string(), 'self::DUMMY_STRING_A', $typeContextFactory->createFromClassName(DummyWithConstants::class)];
        yield [Type::int(), 'static::DUMMY_INT_*', $typeContextFactory->createFromClassName(DummyWithConstants::class)];
        yield [Type::int(), DummyWithConstants::class.'::DUMMY_INT_*'];
        yield [Type::int(), DummyWithConstants::class.'::DUMMY_INT_A'];
        yield [Type::float(), DummyWithConstants::class.'::DUMMY_FLOAT_*'];
        yield [Type::true(), DummyWithConstants::class.'::DUMMY_TRUE_*'];
        yield [Type::false(), DummyWithConstants::class.'::DUMMY_FALSE_*'];
        yield [Type::null(), DummyWithConstants::class.'::DUMMY_NULL_*'];
        yield [Type::array(null, Type::union(Type::int(), Type::string())), DummyWithConstants::class.'::DUMMY_ARRAY_*'];
        yield [Type::enum(DummyEnum::class, Type::string()), DummyWithConstants::class.'::DUMMY_ENUM_*'];
        yield [Type::union(Type::enum(DummyEnum::class, Type::string()), Type::array(Type::mixed(), Type::union(Type::int(), Type::string())), Type::string(), Type::int(), Type::float(), Type::bool(), Type::null()), DummyWithConstants::class.'::DUMMY_MIX_*'];

        // const fetch on interface
        yield [Type::string(), DummyWithConstantsInterface::class.'::DUMMY_STRING_*'];
        yield [Type::int(), DummyWithConstantsInterface::class.'::DUMMY_INT_*'];
        yield [Type::array(Type::string(), Type::string()), 'array<'.DummyWithConstantsInterface::class.'::DUMMY_STRING_*, '.DummyWithConstantsInterface::class.'::DUMMY_STRING_*>'];

        // identifiers
        yield [Type::bool(), 'bool'];
        yield [Type::bool(), 'boolean'];
        yield [Type::true(), 'true'];
        yield [Type::false(), 'false'];
        yield [Type::int(), 'int'];
        yield [Type::int(), 'integer'];
        yield [Type::int(), 'positive-int'];
        yield [Type::int(), 'negative-int'];
        yield [Type::int(), 'non-positive-int'];
        yield [Type::int(), 'non-negative-int'];
        yield [Type::int(), 'non-zero-int'];
        yield [Type::int(), 'int-mask<1, 2, 4>'];
        yield [Type::int(), 'int-mask-of<'.DummyWithConstants::class.'::DUMMY_INT_*>'];
        yield [Type::float(), 'float'];
        yield [Type::float(), 'double'];
        yield [Type::float(), 'positive-float'];
        yield [Type::float(), 'negative-float'];
        yield [Type::float(), 'non-positive-float'];
        yield [Type::float(), 'non-negative-float'];
        yield [Type::float(), 'finite-float'];
        yield [Type::string(), 'string'];
        yield [Type::string(), 'class-string'];
        yield [Type::string(), 'trait-string'];
        yield [Type::string(), 'interface-string'];
        yield [Type::string(), 'enum-string'];
        yield [Type::string(), 'callable-string'];
        yield [Type::string(), 'numeric-string'];
        yield [Type::string(), 'decimal-int-string'];
        yield [Type::string(), 'non-decimal-int-string'];
        yield [Type::string(), 'lowercase-string'];
        yield [Type::string(), 'non-empty-lowercase-string'];
        yield [Type::string(), 'uppercase-string'];
        yield [Type::string(), 'non-empty-uppercase-string'];
        yield [Type::string(), 'non-empty-string'];
        yield [Type::string(), 'non-falsy-string'];
        yield [Type::string(), 'truthy-string'];
        yield [Type::string(), 'literal-string'];
        yield [Type::string(), 'non-empty-literal-string'];
        yield [Type::string(), 'html-escaped-string'];
        yield [Type::resource(), 'resource'];
        yield [Type::resource(), 'open-resource'];
        yield [Type::resource(), 'closed-resource'];
        yield [Type::object(), 'object'];
        yield [Type::object(), 'callable-object'];
        yield [Type::callable(), 'callable'];
        yield [Type::callable(), 'pure-callable'];
        yield [Type::object(\Closure::class), 'pure-Closure'];
        yield [Type::object(\Closure::class), 'static-Closure'];
        yield [Type::object(\Closure::class), 'static-pure-Closure'];
        yield [Type::array(), 'array'];
        yield [Type::array(), 'non-empty-array'];
        yield [Type::array(), 'callable-array'];
        yield [Type::array(Type::int(), Type::string()), 'associative-array<string, int>'];
        yield [Type::list(), 'list'];
        yield [Type::list(), 'non-empty-list'];
        yield [Type::iterable(), 'iterable'];
        yield [Type::mixed(), 'mixed'];
        yield [Type::mixed(), 'non-empty-mixed'];
        yield [Type::mixed(), 'empty'];
        yield [Type::null(), 'null'];
        yield [Type::void(), 'void'];
        yield [Type::never(), 'never'];
        yield [Type::never(), 'never-return'];
        yield [Type::never(), 'never-returns'];
        yield [Type::never(), 'no-return'];
        yield [Type::never(), 'noreturn'];
        yield [Type::arrayKey(), 'array-key'];
        yield [Type::union(Type::int(), Type::float(), Type::string(), Type::bool()), 'scalar'];
        yield [Type::union(Type::int(), Type::float(), Type::string(), Type::bool()), 'non-empty-scalar'];
        yield [Type::union(Type::int(), Type::float(), Type::string(), Type::bool()), 'empty-scalar'];
        yield [Type::union(Type::int(), Type::float()), 'number'];
        yield [Type::union(Type::int(), Type::float(), Type::string()), 'numeric'];
        yield [Type::object(AbstractDummy::class), 'self', $typeContextFactory->createFromClassName(Dummy::class, AbstractDummy::class)];
        yield [Type::object(Dummy::class), 'static', $typeContextFactory->createFromClassName(Dummy::class, AbstractDummy::class)];
        yield [Type::object(AbstractDummy::class), 'parent', $typeContextFactory->createFromClassName(Dummy::class)];
        yield [Type::object(Dummy::class), 'Dummy', $typeContextFactory->createFromClassName(Dummy::class)];
        yield [Type::object(Dummy::class), '\\'.Dummy::class];
        yield [Type::enum(DummyBackedEnum::class), '\\'.DummyBackedEnum::class];
        yield [Type::enum(DummyEnum::class), 'DummyEnum', $typeContextFactory->createFromClassName(DummyEnum::class)];
        yield [Type::enum(DummyBackedEnum::class), 'DummyBackedEnum', $typeContextFactory->createFromClassName(DummyBackedEnum::class)];
        yield [Type::object(DummyBackedEnumInterface::class), 'DummyBackedEnumInterface', $typeContextFactory->createFromClassName(DummyBackedEnumInterface::class)];
        yield [Type::template('T', Type::union(Type::int(), Type::string())), 'T', $typeContextFactory->createFromClassName(DummyWithTemplates::class)];
        yield [Type::template('V'), 'V', $typeContextFactory->createFromReflection(new \ReflectionMethod(DummyWithTemplates::class, 'getPrice'))];

        // nullable
        yield [Type::nullable(Type::int()), '?int'];

        // generic
        yield [Type::generic(Type::object(\DateTime::class), Type::string(), Type::bool()), \DateTime::class.'<string, bool>'];
        yield [Type::generic(Type::object(\DateTime::class), Type::generic(Type::object(\Stringable::class), Type::bool())), \sprintf('%s<%s<bool>>', \DateTime::class, \Stringable::class)];
        yield [Type::int(), 'int<0, 100>'];
        yield [Type::float(), 'float<0.0, 100.0>'];
        yield [Type::float(), 'float<0.0, max>'];
        yield [Type::float(), 'float<min, -1.5>'];
        yield [Type::nullable(Type::float()), 'float<0.0, max>|null'];
        yield [Type::string(), \sprintf('value-of<%s>', DummyBackedEnum::class)];
        yield [Type::string(), \sprintf('enum-string<%s>', DummyEnum::class)];
        yield [Type::int(), 'key-of<list<bool>>'];
        yield [Type::bool(), 'value-of<list<bool>>'];

        // union
        yield [Type::union(Type::int(), Type::string()), 'int|string'];
        yield [Type::mixed(), 'int|mixed'];
        yield [Type::mixed(), 'mixed|int'];
        yield [Type::bool(), 'true|false'];
        yield [Type::bool(), 'bool|true'];
        yield [Type::nullable(Type::bool()), 'true|false|null'];
        yield [Type::union(Type::bool(), Type::float(), Type::int(), Type::string()), 'scalar|false'];
        yield [Type::object(), \sprintf('object|%s', \DateTime::class)];
        yield [Type::nullable(Type::object()), \sprintf('%s|object|null', \DateTime::class)];
        yield [Type::int(), 'int|int'];
        yield [Type::string(), "'asc'|'desc'"];
        yield [Type::nullable(Type::int()), 'positive-int|0|null'];

        // conditional types
        yield 'conditional parameter type' => [Type::union(Type::array(Type::string()), Type::list(Type::int())), '($flag is null ? array<string> : list<int>)'];
        yield 'conditional template type' => [Type::union(Type::list(Type::template('TFoo', Type::int())), Type::string(), Type::null()), '(TFoo is int ? list<TFoo> : string|null)', $typeContextFactory->createFromClassName($dummyTemplateKeyUnion::class)];
        yield 'conditional branches collapse' => [Type::bool(), '($flag is true ? true : false)'];
        yield 'nested conditional types' => [Type::union(Type::int(), Type::float(), Type::string()), '($flag is true ? (TFoo is int ? int : float) : string)'];

        // intersection
        yield [Type::intersection(Type::object(\DateTime::class), Type::object(\Stringable::class)), \DateTime::class.'&'.\Stringable::class];
        yield [Type::object(\DateTime::class), \DateTime::class.'&'.\DateTime::class];
        yield [Type::arrayShape(['limit' => ['type' => Type::int(), 'optional' => true], 'offset' => ['type' => Type::int(), 'optional' => true], 'name' => ['type' => Type::string(), 'optional' => true]]), 'array{limit?: int, offset?: int}&array{name?: string}'];
        yield [Type::arrayShape(['foo' => Type::int(), 'bar' => Type::string()]), 'array{foo?: int}&array{foo: int, bar: string}'];
        yield [Type::arrayShape(['foo' => Type::int(), 'bar' => Type::string()], false), 'array{foo: int, ...}&array{bar: string, ...}'];
        yield [new ArrayShapeType([['type' => Type::int(), 'optional' => false]], null, null, true), 'list{0?: int}&array{0: int}'];

        // DNF
        yield [Type::union(Type::int(), Type::intersection(Type::object(\DateTime::class), Type::object(\Stringable::class))), \sprintf('int|(%s&%s)', \DateTime::class, \Stringable::class)];

        // collection objects
        yield [Type::collection(Type::object(\Traversable::class)), \Traversable::class];
        yield [Type::collection(Type::object(\Traversable::class), Type::string()), \Traversable::class.'<string>'];
        yield [Type::collection(Type::object(\Traversable::class), Type::bool(), Type::string()), \Traversable::class.'<string, bool>'];
        yield [Type::collection(Type::object(\Iterator::class)), \Iterator::class];
        yield [Type::collection(Type::object(\Iterator::class), Type::string()), \Iterator::class.'<string>'];
        yield [Type::collection(Type::object(\Iterator::class), Type::bool(), Type::string()), \Iterator::class.'<string, bool>'];
        yield [Type::collection(Type::object(\IteratorAggregate::class)), \IteratorAggregate::class];
        yield [Type::collection(Type::object(\IteratorAggregate::class), Type::string()), \IteratorAggregate::class.'<string>'];
        yield [Type::collection(Type::object(\IteratorAggregate::class), Type::bool(), Type::string()), \IteratorAggregate::class.'<string, bool>'];
        yield [Type::collection(Type::object(DummyCollection::class), Type::bool(), Type::string()), DummyCollection::class.'<string, bool>'];
        yield [Type::collection(Type::object(\Generator::class), Type::bool(), Type::string()), \Generator::class.'<string, bool, mixed, void>'];

        yield [Type::string(), 'String'];
        yield [Type::int(), 'Int'];
        yield [Type::int(), 'Integer'];
        yield [Type::bool(), 'Bool'];
        yield [Type::bool(), 'Boolean'];
        yield [Type::float(), 'Double'];
        yield [Type::mixed(), 'MIXED'];
        yield [Type::null(), 'NULL'];
        yield [Type::string(), 'Non-Empty-String'];
        yield [Type::array(), 'Array'];
        yield [Type::list(Type::string()), 'List<String>'];
        yield 'mixed-case value-of enum' => [Type::string(), \sprintf('Value-Of<%s>', DummyBackedEnum::class)];
        yield 'mixed-case value-of list' => [Type::bool(), 'Value-Of<list<Bool>>'];
        yield 'mixed-case key-of array' => [Type::string(), 'Key-Of<array<String, Bool>>'];
        yield 'uppercase key-of list' => [Type::int(), 'KEY-OF<LIST<Bool>>'];
        yield 'nested mixed-case generic keywords' => [Type::array(Type::bool(), Type::string()), 'array<Key-Of<array<string, bool>>, VALUE-OF<list<Bool>>>'];
        yield [Type::array(Type::list(Type::int()), Type::string()), 'Array<String, List<Integer>>'];
        yield [Type::arrayShape(['Array' => Type::string(), 'List' => ['type' => Type::int(), 'optional' => true], 'NON-EMPTY-ARRAY' => Type::bool()]), 'array{Array: String, List?: Integer, NON-EMPTY-ARRAY: Bool}'];
        yield [Type::arrayShape(['Array{' => Type::string()]), "array{'Array{': String}"];
        yield [Type::arrayShape(['KEY' => Type::arrayShape(['NESTED' => Type::string()])]), 'array{KEY: array{NESTED: String}}'];
        yield [Type::nullable(Type::int()), '?Int'];
        yield [Type::object(Dummy::class), 'Self', $typeContextFactory->createFromClassName(Dummy::class)];
        yield [Type::object(Dummy::class), 'Number', new TypeContext(Dummy::class, Dummy::class, null, ['Number' => Dummy::class])];
        yield [Type::template('Number', Type::bool()), 'Number', new TypeContext(Dummy::class, Dummy::class, null, [], ['Number' => Type::bool()])];
        yield [Type::list(Type::int()), 'list<Number>', new TypeContext(Dummy::class, AbstractDummy::class, null, [], ['Number' => Type::bool()], [], ['Number' => Type::int()])];
        yield [Type::string(), 'Number', new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Number' => Type::string()])];

        // type aliases
        yield [Type::int(), 'CustomInt', $typeContextFactory->createFromClassName(DummyWithTypeAliases::class)];
        yield [Type::string(), 'CustomString', $typeContextFactory->createFromClassName(DummyWithTypeAliases::class)];
        yield [Type::template('T'), 'AliasWithTemplate', $typeContextFactory->createFromClassName(DummyWithTemplateTypeAlias::class)];

        // type aliases and templates of collection objects
        $collection = Type::collection(Type::object(DummyCollection::class), Type::string(), Type::int());
        yield [$collection, 'Items', new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Items' => $collection])];
        yield [Type::nullable($collection), 'Items', new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Items' => Type::nullable($collection)])];
        yield [Type::union($collection, Type::int()), 'Items', new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Items' => Type::union($collection, Type::int())])];
        yield [Type::list($collection), 'list<Items>', new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Items' => $collection])];
        yield [Type::template('T', $collection), 'T', new TypeContext(Dummy::class, Dummy::class, null, [], ['T' => $collection])];
    }

    #[DataProvider('resolveRefinementsDataProvider')]
    public function testResolveRefinements(Type $expectedType, string $string, ?TypeContext $typeContext = null)
    {
        $this->assertEquals($expectedType, (new StringTypeResolver(null, null, [], true))->resolve($string, $typeContext));
    }

    /**
     * @return iterable<array{0: Type, 1: string, 2?: TypeContext}>
     */
    public static function resolveRefinementsDataProvider(): iterable
    {
        $typeContext = (new TypeContextFactory())->createFromClassName(DummyWithConstants::class);

        // integer ranges
        yield [Type::intRange(1), 'positive-int'];
        yield [Type::intRange(null, -1), 'negative-int'];
        yield [Type::intRange(null, 0), 'non-positive-int'];
        yield [Type::intRange(0), 'non-negative-int'];
        yield [Type::union(Type::intRange(null, -1), Type::intRange(1)), 'non-zero-int'];
        yield [Type::intRange(1), 'Positive-Int'];
        yield [Type::intRange(0, 100), 'int<0, 100>'];
        yield [Type::intRange(-5, 5), 'int<-5, 5>'];
        yield [Type::intRange(1), 'int<1, max>'];
        yield [Type::intRange(null, 1), 'int<min, 1>'];
        yield [Type::intRange(16, 255), 'int<0x10, 0xff>'];
        yield [Type::intRange(1000), 'int<1_000, max>'];
        yield [Type::intRange(9, 10), 'int<09, 10>'];

        // "int<min, max>" and bounds that are open ends are plain integers
        yield [Type::int(), 'int<min, max>'];
        yield [Type::int(), 'int<-9223372036854775808, 9223372036854775807>'];
        yield [Type::intRange(0), 'int<0, PHP_INT_MAX>'];
        yield [Type::intRange(null, 0), 'int<PHP_INT_MIN, 0>'];

        // constant bounds
        yield [Type::intRange(0, 1), 'int<0, self::DUMMY_INT_A>', $typeContext];
        yield [Type::intRange(0, 1), \sprintf('int<0, %s::DUMMY_INT_A>', DummyWithConstants::class)];

        // malformed ranges are plain integers, as they are without refinements
        yield [Type::int(), 'int<0>'];
        yield [Type::int(), 'int<0, 5, 9>'];
        yield [Type::int(), 'int<0, string>'];
        yield [Type::int(), 'int<5, 1>'];
        yield [Type::int(), 'int<max, 5>'];
        yield [Type::int(), 'int<MIN, 5>'];
        yield [Type::int(), 'int<0, 99999999999999999999>'];
        yield [Type::int(), 'int<0, self::DUMMY_INT_A>'];
        yield [Type::int(), 'int<0, self::DUMMY_STRING_A>', $typeContext];
        yield [Type::int(), 'int<0, self::MISSING>', $typeContext];
        yield [Type::int(), 'int<0, self::DUMMY_*>', $typeContext];
        yield [Type::int(), 'int<0, UNDEFINED_CONSTANT>'];
        yield [Type::int(), 'int<0, PHP_EOL>'];

        yield [Type::floatRange(null, 0.0), 'non-positive-float'];
        yield [Type::floatRange(0.0), 'non-negative-float'];
        yield [Type::floatRange(0.0, 100.0), 'float<0.0, 100.0>'];
        yield [Type::floatRange(-1.5, 1.5), 'float<-1.5, 1.5>'];
        yield [Type::floatRange(0.0), 'float<0.0, max>'];
        yield [Type::floatRange(null, -1.5), 'float<min, -1.5>'];
        yield [Type::floatRange(0.0, 1.0), 'float<0, 1>'];
        yield [Type::floatRange(1000.0), 'float<1_000.0, max>'];
        yield [Type::floatRange(0.0, \PHP_FLOAT_MAX), 'float<0.0, PHP_FLOAT_MAX>'];
        yield [Type::floatRange(0.0, 1.0), 'float<0.0, self::DUMMY_INT_A>', $typeContext];
        // 9007199254740993 is 2^53 + 1, which a float rounds to 2^53
        yield [Type::floatRange(9007199254740992.0, 9007199254740992.0), 'float<9007199254740993, 9007199254740992.0>'];
        // an integer beyond the integer range is a float, as in PHP
        yield [Type::floatRange(0.0, 9223372036854775808.0), 'float<0, 9223372036854775808>'];
        yield [Type::floatRange(-18446744073709551616.0, 0.0), 'float<-0x10000000000000000, 0>'];

        // infinite bounds are open ends, and "float<min, max>" is not "float", as NAN is in no range
        yield [Type::floatRange(), 'float<min, max>'];
        yield [Type::floatRange(), 'float<min, INF>'];
        yield [Type::floatRange(0.0), 'float<0.0, INF>'];
        yield [Type::floatRange(0.0), 'float<0.0, 1e400>'];
        yield [Type::floatRange(null, 0.0), 'float<-1e400, 0.0>'];

        // "-0.0" is "0.0", so a union of the two ranges has one member
        yield [Type::floatRange(0.0, 1.0), 'float<-0.0, 1.0>|float<0.0, 1.0>'];

        // 5.0E-324 is the smallest positive float
        yield [Type::floatRange(5.0E-324), 'positive-float'];
        yield [Type::floatRange(null, -5.0E-324), 'negative-float'];
        yield [Type::floatRange(-\PHP_FLOAT_MAX, \PHP_FLOAT_MAX), 'finite-float'];

        // malformed ranges
        yield [Type::float(), 'float<0.0>'];
        yield [Type::float(), 'float<1.0, 0.5>'];
        yield [Type::float(), 'float<INF, max>'];
        yield [Type::float(), 'float<0.0, MAX>'];
        yield [Type::float(), 'float<1e400, max>'];
        yield [Type::float(), 'float<0.5, 0>'];
        yield [Type::float(), 'float<0.0, string>'];
        yield [Type::float(), 'float<0.0, NAN>'];
        yield [Type::float(), 'float<0.0, PHP_EOL>'];
        yield [Type::int(), 'int<0, 1.5>'];
        yield [Type::int(), 'int<0, PHP_FLOAT_MAX>'];

        // literals
        yield [Type::literal(42), '42'];
        yield [Type::literal(-1), '-1'];
        yield [Type::literal(26), '0x1A'];
        yield [Type::literal(15), '017'];
        // a leading "0" makes an octal number only if all its digits are octal, as phpdoc-parser 2.4.2+ reads it
        yield [Type::literal(9), '09'];
        yield [Type::literal(-129), '-0129'];
        yield [Type::literal(1.5), '1.5'];
        yield [Type::literal('draft'), "'draft'"];
        yield [Type::literal('draft'), '"draft"'];
        yield [Type::union(Type::literal('draft'), Type::literal('live')), "'draft'|'live'"];
        yield [Type::union(Type::literal('10'), Type::literal('1e1')), "'10'|'1e1'"];
        yield [Type::nullable(Type::literal(1)), '?1'];
        yield [Type::float(), '1e400'];

        // trailing tokens are ignored by the parser, so what they follow is its builtin type
        yield [Type::int(), '0o9'];
        yield [Type::int(), '0b2'];
        yield [Type::string(), "'a' b"];

        // a refinement is absorbed by its builtin type
        yield [Type::int(), '1|int'];
        yield [Type::int(), 'int|positive-int'];
        yield [Type::int(), 'non-zero-int|int'];
        yield [Type::string(), "'a'|string"];
        yield [Type::string(), 'non-empty-string|string'];
        yield [Type::float(), '1.5|float'];
        yield [Type::union(Type::int(), Type::literal('a')), "'a'|int"];
        yield [Type::intRange(1), 'positive-int|positive-int'];
        yield [Type::union(Type::intRange(0), Type::intRange(null, 0)), 'non-negative-int|int<min, 0>'];

        // string pseudo-types
        yield [Type::stringRefinement(StringRefinement::NonEmptyString), 'non-empty-string'];
        yield [Type::stringRefinement(StringRefinement::NumericString), 'numeric-string'];
        yield [Type::stringRefinement(StringRefinement::DecimalIntString), 'decimal-int-string'];
        yield [Type::stringRefinement(StringRefinement::NonEmptyUppercaseString), 'non-empty-uppercase-string'];
        yield [Type::stringRefinement(StringRefinement::NonEmptyLiteralString), 'non-empty-literal-string'];
        yield [Type::stringRefinement(StringRefinement::ClassString), 'class-string'];
        yield [Type::classString(StringRefinement::ClassString, Type::object(Dummy::class)), \sprintf('class-string<%s>', Dummy::class)];
        yield [Type::classString(StringRefinement::EnumString, Type::enum(DummyEnum::class)), \sprintf('enum-string<%s>', DummyEnum::class)];
        yield [Type::classString(StringRefinement::InterfaceString, Type::object(\Countable::class)), 'interface-string<Countable>'];
        yield [Type::stringRefinement(StringRefinement::ClassString), 'class-string<int>'];
        yield [Type::stringRefinement(StringRefinement::ClassString), 'class-string<T>', new TypeContext(Dummy::class, Dummy::class, null, [], ['T' => Type::object(Dummy::class)])];

        // refinements inside other types
        yield [Type::list(Type::intRange(1)), 'list<positive-int>'];
        yield [Type::array(Type::string(), Type::intRange(1)), 'array<positive-int, string>'];
        yield [Type::nullable(Type::intRange(1)), '?positive-int'];
        yield [Type::arrayShape(['status' => Type::union(Type::literal('draft'), Type::literal('live'))]), "array{status: 'draft'|'live'}"];
    }

    public function testRefinementsAreOffByDefault()
    {
        $this->assertEquals(Type::int(), $this->resolver->resolve('positive-int'));
        $this->assertEquals(Type::int(), $this->resolver->resolve('int<0, 100>'));
        $this->assertEquals(Type::float(), $this->resolver->resolve('float<0.0, 1.0>'));
        $this->assertEquals(Type::float(), $this->resolver->resolve('non-negative-float'));
        $this->assertEquals(Type::string(), $this->resolver->resolve("'draft'|'live'"));
        $this->assertEquals(Type::string(), $this->resolver->resolve('non-empty-string'));
        $this->assertEquals(Type::string(), $this->resolver->resolve(\sprintf('class-string<%s>', Dummy::class)));
    }

    public function testResolveWithExtraTypeAlias()
    {
        $resolver = new StringTypeResolver(null, null, ['CustomAlias' => 'int', 'CustomPair' => 'array{0: CustomAlias, 1: CustomAlias}']);

        $this->assertEquals(Type::int(), $resolver->resolve('CustomAlias'));
        $this->assertEquals(Type::arrayShape([Type::int(), Type::int()]), $resolver->resolve('CustomPair'));
    }

    public function testDeclaredIdentifierTakesPrecedenceOverKeywordCase()
    {
        $resolver = new StringTypeResolver(null, null, ['Number' => 'string']);

        $this->assertEquals(Type::string(), $resolver->resolve('Number'));
        $this->assertEquals(Type::union(Type::int(), Type::float()), $resolver->resolve('number'));
    }

    public function testDeclaredGenericAliasesTakePrecedenceOverKeywordCase()
    {
        $resolver = new StringTypeResolver(null, null, ['Value-Of' => \DateTime::class, 'Key-Of' => \DateTime::class]);

        foreach (['Value-Of', 'Key-Of'] as $name) {
            $this->assertEquals(Type::generic(Type::object(\DateTime::class), Type::string()), $resolver->resolve($name.'<string>'));
        }
    }

    public function testContextGenericAliasesTakePrecedenceOverKeywordCase()
    {
        $context = new TypeContext(Dummy::class, Dummy::class, null, [], [], ['Value-Of' => Type::object(\DateTime::class), 'Key-Of' => Type::object(\DateTime::class)]);

        foreach (['Value-Of', 'Key-Of'] as $name) {
            $this->assertEquals(Type::generic(Type::object(\DateTime::class), Type::string()), $this->resolver->resolve($name.'<string>', $context));
        }
    }

    #[DataProvider('uppercaseShapeDataProvider')]
    public function testCannotResolveUppercaseShape(string $subject, string $keyword)
    {
        $this->expectException(UnsupportedException::class);

        try {
            $this->resolver->resolve($subject);
        } catch (UnsupportedException $e) {
            $this->assertSame(\sprintf('Use "%s{...}" instead of "%s{...}" for shape types.', strtolower($keyword), $keyword), $e->getPrevious()->getMessage());

            throw $e;
        }
    }

    public static function uppercaseShapeDataProvider(): iterable
    {
        yield ['Array{KEY: String}', 'Array'];
        yield ['Array {KEY: String}', 'Array'];
        yield ["Array\n{KEY: String}", 'Array'];
        yield ["Array\n *  {KEY: String}", 'Array'];
        yield ["List\t{String}", 'List'];
        yield ['ARRAY{KEY?: String, ...<String, Integer>}', 'ARRAY'];
        yield ['List{String, Integer}', 'List'];
        yield ['Non-Empty-Array{KEY: String}', 'Non-Empty-Array'];
        yield ['Non-Empty-List{String}', 'Non-Empty-List'];
        yield ['?Array{KEY: String}', 'Array'];
        yield ['String|Array{KEY: String}', 'Array'];
    }

    #[DataProvider('malformedTypeDataProvider')]
    public function testCannotResolveMalformedType(string $subject)
    {
        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage(\sprintf('Cannot resolve "%s".', $subject));

        $this->resolver->resolve($subject);
    }

    public static function malformedTypeDataProvider(): iterable
    {
        yield ['array<int,'];
        yield ['array{a: int'];
        yield ['int|'];
    }

    public function testUnknownIdentifierIsReportedAsWritten()
    {
        $this->expectException(UnsupportedException::class);

        try {
            $this->resolver->resolve('UnknownClass');
        } catch (UnsupportedException $e) {
            $this->assertSame('Unhandled "UnknownClass" identifier.', $e->getPrevious()->getMessage());

            throw $e;
        }
    }

    public function testExtraTypeAliasNamesAreCaseSensitive()
    {
        $resolver = new StringTypeResolver(null, null, ['custom' => 'string']);

        $this->expectException(UnsupportedException::class);
        $resolver->resolve('Custom');
    }

    public function testTypeAliasNamesAreCaseSensitive()
    {
        $context = new TypeContext(Dummy::class, Dummy::class, null, [], [], ['custom' => Type::string()]);

        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('Custom', $context);
    }

    public function testTemplateNamesAreCaseSensitive()
    {
        $context = new TypeContext(Dummy::class, Dummy::class, null, [], ['t' => Type::string()]);

        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('T', $context);
    }

    public function testClassNamesArePassedToAutoloadersAsWritten()
    {
        $autoloadedClasses = [];
        $autoload = static function (string $class) use (&$autoloadedClasses): void {
            $autoloadedClasses[] = $class;
        };
        spl_autoload_register($autoload);

        try {
            $this->resolver->resolve('UnknownClassWithOriginalCase');
            $this->fail('An unknown class cannot be resolved.');
        } catch (UnsupportedException) {
            $this->assertContains('UnknownClassWithOriginalCase', $autoloadedClasses);
            $this->assertNotContains('unknownclasswithoriginalcase', $autoloadedClasses);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testThrowWhenResolvingRecursiveExtraTypeAlias()
    {
        $resolver = new StringTypeResolver(null, null, ['Foo' => 'list<Foo>']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot resolve "Foo" type alias as it is recursive.');

        $resolver->resolve('Foo');
    }

    public function testCannotResolveNonStringType()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve(123);
    }

    public function testCannotResolveThisWithoutTypeContext()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('$this');
    }

    public function testCannotResolveSelfWithoutTypeContext()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('self');
    }

    public function testCannotResolveStaticWithoutTypeContext()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('static');
    }

    public function testCannotResolveParentWithoutTypeContext()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('parent');
    }

    #[DataProvider('classKeywordConstantDataProvider')]
    public function testCannotResolveClassKeywordConstantWithoutTypeContext(string $type, string $keyword)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('A "%s" must be provided to resolve "%s".', TypeContext::class, $keyword));

        $this->resolver->resolve($type);
    }

    /**
     * @return iterable<array{0: string, 1: string}>
     */
    public static function classKeywordConstantDataProvider(): iterable
    {
        yield ['self::FOO', 'self'];
        yield ['static::FOO_*', 'static'];
        yield ['parent::FOO', 'parent'];
    }

    public function testCannotResolveUnknownIdentifier()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('unknown');
    }

    public function testCannotResolveUnknownConstant()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve(DummyWithConstants::class.'::UNKNOWN');
    }

    public function testCannotResolveKeyOfInvalidType()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('key-of<int>');
    }

    public function testCannotResolveValueOfInvalidType()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('value-of<int>');
    }

    #[DataProvider('intersectionOfNonObjectTypesDataProvider')]
    public function testCannotResolveIntersectionOfNonObjectTypes(string $type)
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve($type);
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function intersectionOfNonObjectTypesDataProvider(): iterable
    {
        yield ['array{foo: int}&array{foo: string}'];
        yield ['array{foo: int}&array{bar: string, ...}'];
        yield ['array{foo: int, ...<string, int>}&array{bar: int, ...}'];
        yield ['array{foo: int}&array<string, int>'];
        yield ['int&string'];
        yield [\sprintf('%s&array{foo: int}', \DateTime::class)];
        yield [\sprintf('int|(%s&array{foo: int})', \DateTime::class)];
    }

    #[DataProvider('unionWithStandaloneTypeDataProvider')]
    public function testCannotResolveUnionWithStandaloneType(string $type)
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve($type);
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function unionWithStandaloneTypeDataProvider(): iterable
    {
        yield ['void|int'];
        yield ['never|int'];
        yield ['?void'];
        yield ['?never'];
    }

    public function testCannotResolveListWithKeyType()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('list<int, string>');
    }

    public function testCannotResolveListShapeWithStringKey()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('list{foo: int}');
    }

    public function testCannotResolveInvalidNonEmptyListWithKeyType()
    {
        $this->expectException(UnsupportedException::class);
        $this->resolver->resolve('non-empty-list<int, string>');
    }

    public function testCannotResolveInvalidArrayKeyType()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('array<mixed, string>');
    }

    public function testCannotResolveInvalidUnionArrayKeyType()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('array<int|mixed, string>');
    }

    public function testCannotResolveInvalidTemplateKeyType()
    {
        /**
         * @template TKey of mixed
         */
        $dummyClass = new class {};

        $typeContextFactory = new TypeContextFactory(new StringTypeResolver());

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('array<TKey, string>', $typeContextFactory->createFromClassName($dummyClass::class));
    }

    public function testCannotResolveUnionTemplateKeyTypeWithInvalidBound()
    {
        /**
         * @template TFoo of int
         * @template TBar of float
         */
        $dummyClass = new class {};

        $typeContextFactory = new TypeContextFactory(new StringTypeResolver());

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('array<TFoo|TBar, string>', $typeContextFactory->createFromClassName($dummyClass::class));
    }

    public function testCannotResolveInvalidScalarArrayKeyType()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve('array<scalar, string>');
    }
}
