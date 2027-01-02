<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\JsonStreamer\Exception\ExceptionInterface;
use Symfony\Component\JsonStreamer\Exception\InvalidStreamException;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\JsonStreamReader;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadata;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoaderInterface;
use Symfony\Component\JsonStreamer\NameConverter\SnakeCaseNameConverter;
use Symfony\Component\JsonStreamer\StreamerDumper;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnumWithInterface;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyOtherBackedEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Mapping\SyntheticPropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\CamelCaseDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithArrayShape;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBackedEnumValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBcMathNumber;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBoundGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithConcreteInheritedGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithConstructor;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateIntervals;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimeZones;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDummiesAndDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDummyAndDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGenericDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGmpNumber;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithIntersection;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithInvalidGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithIterable;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedDictDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNonNullableProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullablePropertiesAndDefaults;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullablePropertyWithDefault;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableRepeatedDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNulName;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNumericStreamedNames;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNumericStreamedObject;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithPhpDoc;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithPrivateConstructor;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithQuotes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithRequiredConstructor;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithScalarProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSelfReferencingDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSyntheticProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithTypedValueTransformers;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUids;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnresolvableType;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnresolvableValueTransformerType;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueObjects;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueTransformerAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithVirtualProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithVirtualPropertiesSharingStreamedName;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\MutuallyReferencingDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyDict;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyIterable;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyList;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithCollectionUnion;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithUnion;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\DivideStringAndCastToIntValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\HeightValueObjectTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\StringToBooleanValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\ValueObject\Height;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

class JsonStreamReaderTest extends TestCase
{
    private string $streamReadersDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->streamReadersDir = sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_reader';

        if (is_dir($this->streamReadersDir)) {
            \array_map('unlink', glob($this->streamReadersDir.'/*'));
            rmdir($this->streamReadersDir);
        }
    }

    public function testCreateUsesADirectorySpecificToTheInstallationByDefault()
    {
        $dir = sys_get_temp_dir().'/json_streamer_'.hash('xxh128', \dirname(__DIR__)).'/read';
        $filesystem = new Filesystem();
        $filesystem->remove($dir);

        try {
            JsonStreamReader::create()->read('1', Type::int());

            $this->assertNotEmpty(glob($dir.'/*.php'));
        } finally {
            $filesystem->remove($dir);
        }
    }

    public function testDifferentConfigurationsOfTheSameNameConverterDoNotShareGeneratedCode()
    {
        $type = Type::object(CamelCaseDummy::class);
        $snakeCase = new CamelCaseToSnakeCaseNameConverter(['firstName']);
        $camelCase = new CamelCaseToSnakeCaseNameConverter(['owner']);
        $dirs = [StreamerDumper::getDefaultCacheDir($snakeCase).'/read', StreamerDumper::getDefaultCacheDir($camelCase).'/read'];
        $filesystem = new Filesystem();
        $filesystem->remove($dirs);

        try {
            $this->assertSame('Jane', JsonStreamReader::create([], null, $snakeCase)->read('{"first_name":"Jane","ownerId":1}', $type)->firstName);
            $this->assertSame('John', JsonStreamReader::create([], null, $camelCase)->read('{"firstName":"John","ownerId":2}', $type)->firstName);
        } finally {
            $filesystem->remove($dirs);
        }
    }

    public function testCreateWithNameConverterUsesItsOwnDirectoryByDefault()
    {
        $dirs = array_map(static fn (string $class): string => sys_get_temp_dir().'/json_streamer_'.hash('xxh128', \dirname(__DIR__).$class).'/read', ['', SnakeCaseNameConverter::class]);
        $filesystem = new Filesystem();
        $filesystem->remove($dirs);

        try {
            $type = Type::object(CamelCaseDummy::class);

            $this->assertSame('Jane', JsonStreamReader::create()->read('{"firstName":"Jane","ownerId":1}', $type)->firstName);
            $this->assertSame('Jane', JsonStreamReader::create(nameConverter: new SnakeCaseNameConverter())->read('{"first_name":"Jane","ownerId":1}', $type)->firstName);

            $this->assertNotEmpty(glob($dirs[0].'/*.php'));
            $this->assertNotEmpty(glob($dirs[1].'/*.php'));
        } finally {
            $filesystem->remove($dirs);
        }
    }

    public function testReadScalar()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, null, 'null', Type::nullable(Type::int()));
        $this->assertRead($reader, true, 'true', Type::bool());
        $this->assertRead($reader, [['foo' => 1, 'bar' => 2], ['foo' => 3]], '[{"foo": 1, "bar": 2}, {"foo": 3}]', Type::builtin(TypeIdentifier::ARRAY));
        $this->assertRead($reader, [['foo' => 1, 'bar' => 2], ['foo' => 3]], '[{"foo": 1, "bar": 2}, {"foo": 3}]', Type::builtin(TypeIdentifier::ITERABLE));
        $this->assertRead($reader, (object) ['foo' => 'bar'], '{"foo": "bar"}', Type::object());
        $this->assertRead($reader, (object) ['foo' => 'bar'], '{"foo": "bar"}', Type::nullable(Type::object()));
        $this->assertRead($reader, null, 'null', Type::nullable(Type::object()));
        $this->assertRead($reader, (object) ['foo' => 'bar'], '{"foo": "bar"}', Type::union(Type::object(), Type::string()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame('baz', $read), '"baz"', Type::union(Type::object(), Type::string()));
        $this->assertRead($reader, DummyBackedEnum::ONE, '1', Type::enum(DummyBackedEnum::class, Type::string()));
    }

    #[DataProvider('invalidCollectionElementDataProvider')]
    public function testReadCollectionWithInvalidElementFromStream(string $json)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        $this->expectException(UnexpectedValueException::class);

        $reader->read($resource, Type::list(Type::int()));
    }

    public static function invalidCollectionElementDataProvider(): iterable
    {
        yield ['[1 0]'];
        yield ['[_]'];
        yield ['[[1}]'];
    }

    #[DataProvider('invalidUnknownPropertyDataProvider')]
    public function testReadObjectWithInvalidUnknownPropertyFromStream(string $json)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        $this->expectException(UnexpectedValueException::class);

        $reader->read($resource, Type::object(ClassicDummy::class))->id;
    }

    public static function invalidUnknownPropertyDataProvider(): iterable
    {
        yield ['{"id":1,"extra":[1 2 _],"name":"x"}'];
        yield ['{"id":1,"extra":[},"name":"x"}'];
        yield 'unpaired surrogate' => ['{"id":1,"extra":"\uD800","name":"x"}'];
    }

    public function testRejectsUnknownPropertyWithInvalidUnicodeEscapeFromStream()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $resource = fopen('php://temp', 'w');
        fwrite($resource, '{"id":1,"extra":"\uD800"}');
        rewind($resource);

        $this->expectException(UnexpectedValueException::class);

        $reader->read($resource, Type::object(ClassicDummy::class))->id;
    }

    public function testReadCollection()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead(
            $reader,
            [true, false],
            '{"0": true, "1": false}',
            Type::array(Type::bool()),
        );

        $this->assertRead(
            $reader,
            [true, false],
            '[true, false]',
            Type::array(Type::bool()),
        );

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame([1, 2], \array_map(static fn (ClassicDummy $d): int => $d->id, $read));
        }, '[{"id":1,"name":"a"},{"id":2,"name":"b"}]', Type::array(Type::object(ClassicDummy::class)));

        $this->assertRead(
            $reader,
            [true, false],
            '[true, false]',
            Type::list(Type::bool()),
        );

        $this->assertRead($reader, function (mixed $read) {
            $this->assertIsIterable($read);
            $this->assertSame([true, false], iterator_to_array($read));
        }, '{"0": true, "1": false}', Type::iterable(Type::bool()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertIsIterable($read);
            $this->assertSame([true, false], iterator_to_array($read));
        }, '[true, false]', Type::iterable(Type::bool()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertIsIterable($read);
            $this->assertSame([true, false], iterator_to_array($read));
        }, '[true, false]', Type::iterable(Type::bool(), Type::int()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(\Generator::class, $read);
            $this->assertSame([true, false], iterator_to_array($read));
        }, '[true, false]', Type::collection(Type::object(\Traversable::class), Type::bool(), Type::int()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame([3 => true, 7 => false], $read);
        }, '{"3": true, "7": false}', Type::array(Type::bool(), Type::int()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame([true, false], $read);
        }, '[true, false]', Type::array(Type::bool(), Type::int()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertIsIterable($read);
            $this->assertSame([3 => true, 7 => false], iterator_to_array($read));
        }, '{"3": true, "7": false}', Type::iterable(Type::bool(), Type::int()));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame([5 => ['a', 'b'], 9 => [3 => 'c']], $read);
        }, '{"5": ["a", "b"], "9": {"3": "c"}}', Type::array(Type::array(Type::string(), Type::int()), Type::int()));
    }

    public function testReadEmptyArrayAsDictOrObject()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, ['a' => []], '{"a": []}', Type::dict(Type::dict(Type::int())));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame([], $read->dummies);
        }, '{"dummies": []}', Type::object(DummyWithNestedDictDummies::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(1, $read->id);
        }, '[]', Type::object(ClassicDummy::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(1, $read['a']->id);
        }, '{"a": []}', Type::dict(Type::object(ClassicDummy::class)));

        $this->assertRead($reader, [[], null], '[[], null]', Type::list(Type::nullable(Type::dict(Type::int()))));
    }

    public function testReadArrayShapeWithQuotedKey()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::arrayShape(["it's" => Type::int(), "a\\'b" => Type::int()]);

        $this->assertRead($reader, ["it's" => 1, "a\\'b" => 2], '{"it\'s": 1, "a\\\\\'b": 2}', $type);
    }

    public function testReadArrayShapeWithDifferentTypes()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::arrayShape([
            'object' => Type::object(ClassicDummy::class),
            'otherObject' => ['type' => Type::nullable(Type::object(DummyWithNameAttributes::class)), 'optional' => true],
            'date' => Type::object(\DateTimeImmutable::class),
            'string' => Type::string(),
            'float' => Type::nullable(Type::float()),
            'list' => Type::list(Type::object(ClassicDummy::class)),
            'otherList' => Type::list(Type::object(DummyWithNameAttributes::class)),
            'shape' => Type::arrayShape(['object' => Type::object(DummyWithNameAttributes::class), 'otherObject' => Type::object(ClassicDummy::class)]),
        ]);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(ClassicDummy::class, $read['object']);
            $this->assertSame(10, $read['object']->id);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read['otherObject']);
            $this->assertSame(20, $read['otherObject']->id);
            $this->assertEquals(new \DateTimeImmutable('2024-11-20T00:00:00+00:00'), $read['date']);
            $this->assertSame('foo', $read['string']);
            $this->assertSame(1.0, $read['float']);
            $this->assertInstanceOf(ClassicDummy::class, $read['list'][0]);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read['otherList'][0]);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read['shape']['object']);
            $this->assertInstanceOf(ClassicDummy::class, $read['shape']['otherObject']);
        }, '{"object": {"id": 10}, "otherObject": {"@id": 20}, "date": "2024-11-20T00:00:00+00:00", "string": "foo", "float": 1, "list": [{"id": 30}], "otherList": [{"@id": 40}], "shape": {"object": {"@id": 50}, "otherObject": {"id": 60}}}', $type);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(['otherObject', 'list'], array_keys($read));
            $this->assertNull($read['otherObject']);
            $this->assertSame([], $read['list']);
        }, '{"otherObject": null, "list": []}', $type);
    }

    #[TestWith(['{"dummy": {"id": 10}, "name": 5}', false])]
    #[TestWith(['{"dummy": {"id": 10}, "name": 5}', true])]
    #[TestWith(['{"dummy": {"id": 10}, "name": null}', false])]
    #[TestWith(['{"dummy": {"id": 10}, "name": null}', true])]
    public function testThrowWhenReadingArrayShapeWithScalarOfWrongType(string $json, bool $fromStream)
    {
        if ($fromStream) {
            $resource = fopen('php://temp', 'w');
            fwrite($resource, $json);
            rewind($resource);
        }

        $this->expectException(UnexpectedValueException::class);

        JsonStreamReader::create([], $this->streamReadersDir)->read($resource ?? $json, Type::arrayShape(['dummy' => Type::object(ClassicDummy::class), 'name' => Type::string()]));
    }

    public function testReadListShapeWithDifferentTypes()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(ClassicDummy::class, $read[0]);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read[1]);
            $this->assertSame('foo', $read[2]);
        }, '[{"id": 10}, {"@id": 20}, "foo"]', Type::arrayShape([Type::object(ClassicDummy::class), Type::object(DummyWithNameAttributes::class), Type::string()]));
    }

    public function testReadArrayShapeOfObjectWithSameArrayShape()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read['dummy']);
            $this->assertInstanceOf(DummyWithArrayShape::class, $read['self']);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read['self']->shape['dummy']);
            $this->assertSame(20, $read['self']->shape['dummy']->id);
            $this->assertNull($read['self']->shape['self']);
        }, '{"dummy": {"@id": 10}, "self": {"shape": {"dummy": {"@id": 20}, "self": null}}}', Type::arrayShape(['dummy' => Type::object(DummyWithNameAttributes::class), 'self' => Type::nullable(Type::object(DummyWithArrayShape::class))]));
    }

    public function testReadObjectWithQuotedStreamedNameAndValueTransformerId()
    {
        $reader = JsonStreamReader::create(["divide'it" => new DivideStringAndCastToIntValueTransformer()], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithQuotes::class, $read);
            $this->assertSame(5, $read->name);
            $this->assertSame(10, $read->transformed);
        }, '{"it\'s \\\\\' quoted": 5, "transformed": "20"}', Type::object(DummyWithQuotes::class), ['scale' => 1]);
    }

    public function testReadObjectWithQuotedPropertyName()
    {
        $propertyMetadataLoader = new class implements PropertyMetadataLoaderInterface {
            public function load(string $className, array $options = [], array $context = []): array
            {
                return ['key' => new PropertyMetadata("a'b\\c", Type::int())];
            }
        };
        $reader = new JsonStreamReader(new Container(), $propertyMetadataLoader, $this->streamReadersDir);

        $read = $reader->read('{"key":7}', Type::object(\stdClass::class));

        $this->assertSame(["a'b\\c" => 7], get_object_vars($read));
    }

    public function testReadTypeWithUnsupportedCharacters()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::arrayShape(['foo*/bar' => Type::int()]);

        $this->assertRead($reader, ['foo*/bar' => 1], '{"foo*/bar": 1}', $type);
    }

    public function testReadObject()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(ClassicDummy::class, $read);
            $this->assertSame(10, $read->id);
            $this->assertSame('dummy name', $read->name);
        }, '{"id": 10, "name": "dummy name"}', Type::object(ClassicDummy::class));
    }

    public function testReadObjectWithGenerics()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithGenerics::class, $read);
            $this->assertSame(10, $read->dummies[0]->id);
            $this->assertSame('dummy name', $read->dummies[0]->name);
        }, '{"dummies":[{"id":10,"name":"dummy name"}]}', Type::generic(Type::object(DummyWithGenerics::class), Type::object(ClassicDummy::class)));
    }

    public function testReadGenericObjectWithoutTypeArguments()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithBoundGenerics::class, $read);
            $this->assertInstanceOf(ClassicDummy::class, $read->dummies[0]);
            $this->assertSame(10, $read->dummies[0]->id);
            $this->assertSame('dummy name', $read->dummies[0]->name);
        }, '{"dummies":[{"id":10,"name":"dummy name"}]}', Type::object(DummyWithBoundGenerics::class));
    }

    public function testReadObjectWithConcreteInheritedGenerics()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithConcreteInheritedGenerics::class, $read);
            $this->assertSame(1, $read->extra);
            $this->assertInstanceOf(ClassicDummy::class, $read->dummies[0]);
            $this->assertSame(10, $read->dummies[0]->id);
            $this->assertSame('dummy name', $read->dummies[0]->name);
        }, '{"extra":1,"dummies":[{"id":10,"name":"dummy name"}]}', Type::object(DummyWithConcreteInheritedGenerics::class));
    }

    public function testReadNullableStreamedValues()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $type = Type::nullable(Type::object(ClassicDummy::class));
        $this->assertRead($reader, null, 'null', $type);
        $this->assertRead($reader, null, ' null ', $type);
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1, $read->id), '{"id": 1, "name": "one"}', $type);

        $type = Type::nullable(Type::list(Type::object(ClassicDummy::class)));
        $this->assertRead($reader, null, 'null', $type);
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1, iterator_to_array($read)[0]->id), '[{"id": 1}]', $type);

        $type = Type::nullable(Type::dict(Type::object(ClassicDummy::class)));
        $this->assertRead($reader, null, 'null', $type);
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1, iterator_to_array($read)['a']->id), '{"a": {"id": 1}}', $type);

        $type = Type::union(Type::int(), Type::string());
        $this->assertRead($reader, 1, '1', $type);
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame('a', $read), '"a"', $type);
    }

    #[TestWith(['"foo"'])]
    #[TestWith(['nullx'])]
    public function testReadNullableStreamedValueWithUnexpectedJson(string $json)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        $this->expectException(UnexpectedValueException::class);

        // an object is only read from the stream when it's used
        $reader->read($resource, Type::nullable(Type::object(ClassicDummy::class)))?->id;
    }

    public function testReadObjectWithNestedGenerics()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNestedGenerics::class, $read);
            $this->assertInstanceOf(ClassicDummy::class, $read->dummies->dummies[0]);
            $this->assertSame(1, $read->dummies->dummies[0]->id);
            $this->assertInstanceOf(ClassicDummy::class, $read->dummiesList[0]->dummies[0]);
            $this->assertSame(2, $read->dummiesList[0]->dummies[0]->id);
            $this->assertInstanceOf(ClassicDummy::class, $read->nullableDummies->dummies[0]);
            $this->assertSame(3, $read->nullableDummies->dummies[0]->id);
            $this->assertInstanceOf(DummyWithGenerics::class, $read->nestedDummies->dummies[0]);
            $this->assertInstanceOf(ClassicDummy::class, $read->nestedDummies->dummies[0]->dummies[0]);
            $this->assertSame(4, $read->nestedDummies->dummies[0]->dummies[0]->id);
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read->namedDummies->dummies[0]);
            $this->assertSame(5, $read->namedDummies->dummies[0]->id);
        }, '{"dummies":{"dummies":[{"id":1}]},"dummiesList":[{"dummies":[{"id":2}]}],"nullableDummies":{"dummies":[{"id":3}]},"nestedDummies":{"dummies":[{"dummies":[{"id":4}]}]},"namedDummies":{"dummies":[{"@id":5}]}}', Type::object(DummyWithNestedGenerics::class));
    }

    public function testReadObjectWithStreamedName()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read);
            $this->assertSame(10, $read->id);
        }, '{"@id": 10}', Type::object(DummyWithNameAttributes::class));
    }

    public function testReadObjectWithNumericStreamedNames()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNumericStreamedNames::class, $read);
            $this->assertSame([10, 20, 'twelve'], [$read->first, $read->second, $read->third]);
        }, '{"0": 10, "1": 20, "12": "twelve"}', Type::object(DummyWithNumericStreamedNames::class));
    }

    public function testReadObjectWithValueTransformer()
    {
        $reader = JsonStreamReader::create([
            StringToBooleanValueTransformer::class => new StringToBooleanValueTransformer(),
            DivideStringAndCastToIntValueTransformer::class => new DivideStringAndCastToIntValueTransformer(),
        ], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithValueTransformerAttributes::class, $read);
            $this->assertSame(10, $read->id);
            $this->assertTrue($read->active);
            $this->assertSame('LOWERCASE NAME', $read->name);
            $this->assertSame([0, 1], $read->range);
        }, '{"id": "20", "active": "true", "name": "lowercase name", "range": "0..1"}', Type::object(DummyWithValueTransformerAttributes::class), ['scale' => 1]);
    }

    public function testReadObjectWithValueObjects()
    {
        $reader = JsonStreamReader::create([
            Height::class => new HeightValueObjectTransformer(),
        ], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithValueObjects::class, $read);
            $this->assertEquals(new Height(10, 'm'), $read->height);
            $this->assertEquals(new Height(10, 'dm'), $read->nullableHeight);
            $this->assertEquals(new Height(10, 'cm'), $read->unionHeight);
        }, '{"height":"10 m","nullableHeight":"10 dm","unionHeight":"10 cm"}', Type::object(DummyWithValueObjects::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithValueObjects::class, $read);
            $this->assertEquals(new Height(10, 'm'), $read->height);
            $this->assertNull($read->nullableHeight);
            $this->assertSame(10, $read->unionHeight);
        }, '{"height":"10 m","nullableHeight":null,"unionHeight":10}', Type::object(DummyWithValueObjects::class));
    }

    public function testReadObjectWithValueTransformerAndMissingProperty()
    {
        $reader = JsonStreamReader::create([
            StringToBooleanValueTransformer::class => new StringToBooleanValueTransformer(),
            DivideStringAndCastToIntValueTransformer::class => new DivideStringAndCastToIntValueTransformer(),
        ], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithValueTransformerAttributes::class, $read);
            $this->assertSame(1, $read->id);
            $this->assertTrue($read->active);
            $this->assertSame('DUMMY', $read->name);
            $this->assertSame([0, 1], $read->range);
        }, '{"active": "true", "range": "0..1"}', Type::object(DummyWithValueTransformerAttributes::class), ['scale' => 1]);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(1, $read->id);
            $this->assertFalse($read->active);
            $this->assertSame('DUMMY', $read->name);
            $this->assertSame([10, 20], $read->range);
        }, '{}', Type::object(DummyWithValueTransformerAttributes::class), ['scale' => 1]);
    }

    public function testReadObjectWithValueTransformerAndNullProperty()
    {
        $reader = JsonStreamReader::create([
            StringToBooleanValueTransformer::class => new StringToBooleanValueTransformer(),
            DivideStringAndCastToIntValueTransformer::class => new DivideStringAndCastToIntValueTransformer(),
        ], $this->streamReadersDir);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('Unexpected "null" value for "%s::$name".', DummyWithValueTransformerAttributes::class));

        $reader->read('{"id": "20", "active": "true", "name": null, "range": "0..1"}', Type::object(DummyWithValueTransformerAttributes::class), ['scale' => 1]);
    }

    public function testReadObjectWithBackedEnumValueTransformerAndMissingProperty()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('DEFAULT', $read->enum);
            $this->assertSame('DEFAULT', $read->nullableEnum);
            $this->assertFalse((new \ReflectionProperty($read, 'requiredEnum'))->isInitialized($read));
        }, '{}', Type::object(DummyWithBackedEnumValueTransformer::class));
    }

    public function testReadObjectWithBackedEnumValueTransformerAndMissingNullableProperty()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('TWO', $read->enum);
            $this->assertSame('DEFAULT', $read->nullableEnum);
            $this->assertSame('TWO', $read->requiredEnum);
        }, '{"enum": 2, "requiredEnum": 2}', Type::object(DummyWithBackedEnumValueTransformer::class));
    }

    public function testReadObjectWithBackedEnumValueTransformerAndMissingRequiredProperty()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('TWO', $read->enum);
            $this->assertSame('TWO', $read->nullableEnum);
            $this->assertFalse((new \ReflectionProperty($read, 'requiredEnum'))->isInitialized($read));
        }, '{"enum": 2, "nullableEnum": 2}', Type::object(DummyWithBackedEnumValueTransformer::class));
    }

    public function testReadObjectWithBackedEnumValueTransformer()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('TWO', $read->enum);
            $this->assertSame('TWO', $read->nullableEnum);
            $this->assertSame('TWO', $read->requiredEnum);
        }, '{"enum": 2, "nullableEnum": 2, "requiredEnum": 2}', Type::object(DummyWithBackedEnumValueTransformer::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('TWO', $read->enum);
            $this->assertNull($read->nullableEnum);
            $this->assertSame('TWO', $read->requiredEnum);
        }, '{"enum": 2, "nullableEnum": null, "requiredEnum": 2}', Type::object(DummyWithBackedEnumValueTransformer::class));
    }

    public function testReadObjectWithPhpDoc()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithPhpDoc::class, $read);
            $this->assertIsArray($read->arrayOfDummies);
            $this->assertContainsOnlyInstancesOf(DummyWithNameAttributes::class, $read->arrayOfDummies);
            $this->assertArrayHasKey('key', $read->arrayOfDummies);
        }, '{"arrayOfDummies":{"key":{"@id":10,"name":"dummy"}}}', Type::object(DummyWithPhpDoc::class));
    }

    public function testReadObjectWithCollectionInIntersection()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithIntersection::class, $read);
            $this->assertEquals([new ClassicDummy()], iterator_to_array($read->dummies));
        }, '{"dummies":[{"id":1,"name":"dummy"}]}', Type::object(DummyWithIntersection::class));
    }

    public function testReadObjectPropertyMatchingTheLegacyMissingValueMarker()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertSame('_symfony_missing_value', $reader->read('{"name": "_symfony_missing_value"}', Type::object(ClassicDummy::class))->name);
    }

    public function testReadObjectWithNullableProperties()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNullableProperties::class, $read);
            $this->assertNull($read->name);
            $this->assertNull($read->enum);
        }, '{"name":null,"enum":null}', Type::object(DummyWithNullableProperties::class));
    }

    public function testReadObjectKeepsDefaultValueOfMissingProperties()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(1, $read->id);
            $this->assertSame('dummy', $read->name);
        }, '{}', Type::object(ClassicDummy::class));
    }

    public function testReadObjectPreservesMissingValueSentinel()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame('_symfony_missing_value', $read->name);
        }, '{"name":"_symfony_missing_value"}', Type::object(ClassicDummy::class));
    }

    public function testReadObjectWithInvalidPropertyType()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        try {
            $reader->read('{"id":"not an int"}', Type::object(ClassicDummy::class));
            $this->fail(\sprintf('Expected "%s" to be thrown.', UnexpectedValueException::class));
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString(ClassicDummy::class.'::$id of type int', $e->getMessage());
            $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function testReadObjectDoesNotWrapValueTransformerTypeError()
    {
        $reader = JsonStreamReader::create([
            StringToBooleanValueTransformer::class => new StringToBooleanValueTransformer(),
            DivideStringAndCastToIntValueTransformer::class => new DivideStringAndCastToIntValueTransformer(),
        ], $this->streamReadersDir);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('Unexpected "array" value for "%s::$range".', DummyWithValueTransformerAttributes::class));

        $reader->read('{"id":"20","active":"true","name":"name","range":["not","a","string"]}', Type::object(DummyWithValueTransformerAttributes::class), ['scale' => 1]);
    }

    public function testReadObjectWithExplicitNullOnNullableProperties()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertNull($read->name);
            $this->assertNull($read->enum);
            $this->assertNull($read->mixed);
            $this->assertNull($read->list);
        }, '{"name":null,"enum":null,"mixed":null,"list":null}', Type::object(DummyWithNullablePropertiesAndDefaults::class));
    }

    #[DataProvider('throwWhenReadingNullOnNonNullablePropertyDataProvider')]
    public function testThrowWhenReadingNullOnNonNullableProperty(string $property)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $json = \sprintf('{"%s":null}', $property);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        foreach ([$json, $resource] as $input) {
            try {
                // objects read from a stream are lazy, so the property must be accessed
                $reader->read($input, Type::object(DummyWithNonNullableProperties::class))->{$property};
                $this->fail(\sprintf('Expected "%s" to be thrown.', UnexpectedValueException::class));
            } catch (UnexpectedValueException $e) {
                $this->assertSame(\sprintf('Unexpected "null" value for "%s::$%s".', DummyWithNonNullableProperties::class, $property), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function throwWhenReadingNullOnNonNullablePropertyDataProvider(): iterable
    {
        yield ['name'];
        yield ['union'];
        yield ['enum'];
        yield ['dummy'];
        yield ['date'];
        yield ['list'];
    }

    #[DataProvider('throwWhenReadingNullOnNonNullableTypeDataProvider')]
    public function testThrowWhenReadingNullOnNonNullableType(Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, 'null');
        rewind($resource);

        foreach (['null', $resource] as $input) {
            try {
                $reader->read($input, $type);
                $this->fail(\sprintf('Expected "%s" to be thrown.', UnexpectedValueException::class));
            } catch (UnexpectedValueException $e) {
                $this->assertSame(\sprintf('Unexpected "null" value for "%s".', $type), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<array{0: Type}>
     */
    public static function throwWhenReadingNullOnNonNullableTypeDataProvider(): iterable
    {
        yield [Type::int()];
        yield [Type::list(Type::int())];
        yield [Type::object(ClassicDummy::class)];
        yield [Type::object(\DateTimeImmutable::class)];
    }

    public function testThrowWhenReadingObjectFromNonArrayString()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('Unexpected "string" value for "%s".', ClassicDummy::class));

        $reader->read('"foo"', Type::object(ClassicDummy::class));
    }

    #[DataProvider('throwWhenReadingMistypedScalarPropertyDataProvider')]
    public function testThrowWhenReadingMistypedScalarProperty(string $json)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        foreach ([$json, $resource] as $input) {
            try {
                // objects read from a stream are lazy, so a property must be accessed
                $reader->read($input, Type::object(DummyWithScalarProperties::class))->name;
                $this->fail(\sprintf('Expected "%s" to be thrown.', UnexpectedValueException::class));
            } catch (UnexpectedValueException $e) {
                $this->assertInstanceOf(\TypeError::class, $e->getPrevious());
            }
        }
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function throwWhenReadingMistypedScalarPropertyDataProvider(): iterable
    {
        yield ['{"active":"no"}'];
        yield ['{"active":1}'];
        yield ['{"count":"99"}'];
        yield ['{"count":7.9}'];
        yield ['{"count":true}'];
        yield ['{"ratio":"1.5"}'];
        yield ['{"name":123}'];
        yield ['{"name":true}'];
    }

    public function testReadIntegerIntoFloatProperty()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(2.0, $read->ratio);
        }, '{"ratio":2}', Type::object(DummyWithScalarProperties::class));
    }

    public function testReadIntegerAsFloat()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1.0, $read), '1', Type::float());
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1.0, $read), '1', Type::nullable(Type::float()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1.0, $read), '1', Type::union(Type::float(), Type::string()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame([1.0, 2.5], $read), '[1, 2.5]', Type::list(Type::float()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(['a' => 1.0, 'b' => null], $read), '{"a": 1, "b": null}', Type::dict(Type::nullable(Type::float())));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame([1.0], iterator_to_array($read)), '[1]', Type::iterable(Type::float()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1, $read), '1', Type::union(Type::float(), Type::int()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame([1, 2.5], $read), '[1, 2.5]', Type::list(Type::union(Type::float(), Type::int())));
    }

    public function testReadObjectWithNullableRepeatedObjects()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNullableRepeatedDummies::class, $read);
            $this->assertSame(1, $read->first->id);
            $this->assertSame(2, $read->second->id);
        }, '{"first":{"id":1,"name":"a"},"second":{"id":2,"name":"b"}}', Type::object(DummyWithNullableRepeatedDummies::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertNull($read->first);
            $this->assertSame(2, $read->second->id);
        }, '{"first":null,"second":{"id":2,"name":"b"}}', Type::object(DummyWithNullableRepeatedDummies::class));
    }

    public function testReadObjectWithDateTimes()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithDateTimes::class, $read);
            $this->assertEquals(new \DateTimeImmutable('2024-11-20'), $read->interface);
            $this->assertEquals(new \DateTimeImmutable('2025-11-20'), $read->immutable);
            $this->assertEquals(new \DateTimeImmutable('2026-11-20'), $read->union);
        }, '{"interface":"2024-11-20","immutable":"2025-11-20","union":"2026-11-20"}', Type::object(DummyWithDateTimes::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithDateTimes::class, $read);
            $this->assertEquals(new \DateTimeImmutable('2024-11-20'), $read->interface);
            $this->assertEquals(new \DateTimeImmutable('2025-11-20'), $read->immutable);
            $this->assertEquals(10, $read->union);
        }, '{"interface":"2024-11-20","immutable":"2025-11-20","union":10}', Type::object(DummyWithDateTimes::class));
    }

    public function testReadObjectWithDateIntervals()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithDateIntervals::class, $read);
            $this->assertEquals(new \DateInterval('P2Y6M1DT12H30M5S'), $read->interval);
        }, '{"interval":"P2Y6M1DT12H30M5S"}', Type::object(DummyWithDateIntervals::class));
    }

    public function testReadObjectWithDateTimeZones()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithDateTimeZones::class, $read);
            $this->assertEquals(new \DateTimeZone('Asia/Tokyo'), $read->timezone);
        }, '{"timezone":"Asia/Tokyo"}', Type::object(DummyWithDateTimeZones::class));
    }

    #[RequiresPhpExtension('bcmath')]
    public function testReadObjectWithBcMathNumber()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithBcMathNumber::class, $read);
            $this->assertEquals(new \BcMath\Number('3.14'), $read->number);
        }, '{"number":"3.14"}', Type::object(DummyWithBcMathNumber::class));
    }

    #[RequiresPhpExtension('gmp')]
    public function testReadObjectWithGmpNumber()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithGmpNumber::class, $read);
            $this->assertEquals(new \GMP('99999999999999999999'), $read->gmp);
        }, '{"gmp":"99999999999999999999"}', Type::object(DummyWithGmpNumber::class));
    }

    public function testReadObjectWithUids()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithUids::class, $read);
            $this->assertEquals(Uuid::fromString('a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40'), $read->uuid);
            $this->assertEquals(UuidV7::fromString('018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b'), $read->uuidV7);
            $this->assertEquals(Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV'), $read->ulid);
        }, '{"uuid":"a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40","uuidV7":"018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b","ulid":"01ARZ3NDEKTSV4RRFFQ69G5FAV"}', Type::object(DummyWithUids::class));
    }

    public function testReadObjectWithUidsUsingNonCanonicalFormat()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $uuid = Uuid::fromString('a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40');
        $uuidV7 = UuidV7::fromString('018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b');
        $ulid = Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $this->assertRead($reader, function (mixed $read) use ($uuid, $uuidV7, $ulid) {
            $this->assertInstanceOf(DummyWithUids::class, $read);
            $this->assertEquals($uuid, $read->uuid);
            $this->assertEquals($uuidV7, $read->uuidV7);
            $this->assertEquals($ulid, $read->ulid);
        }, \sprintf('{"uuid":"%s","uuidV7":"%s","ulid":"%s"}', $uuid->toBase58(), $uuidV7->toBase58(), $ulid->toBase58()), Type::object(DummyWithUids::class));
    }

    public function testReadUnion()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithNameAttributes::class, $read);
            $this->assertSame(10, $read->id);
            $this->assertSame('dummy', $read->name);
        }, '{"@id": 10, "name": "dummy"}', Type::union(Type::int(), Type::list(Type::enum(DummyBackedEnum::class)), Type::object(DummyWithNameAttributes::class)));

        $this->assertRead($reader, [DummyBackedEnum::ONE, DummyBackedEnum::TWO], '[1, 2]', Type::union(Type::int(), Type::list(Type::enum(DummyBackedEnum::class)), Type::object(DummyWithNameAttributes::class)));
    }

    public function testReadIntIntoUnionWithFloat()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1.0, $read), '1', Type::union(Type::float(), Type::object(ClassicDummy::class)));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(1, $read), '1', Type::union(Type::float(), Type::int(), Type::object(ClassicDummy::class)));
        $this->assertRead($reader, DummyBackedEnum::ONE, '1', Type::union(Type::float(), Type::enum(DummyBackedEnum::class)));
    }

    public function testReadUnionWithRepeatedObjectListType()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::union(Type::object(ClassicDummy::class), Type::list(Type::object(ClassicDummy::class)));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(ClassicDummy::class, $read[0]);
            $this->assertSame(10, $read[0]->id);
            $this->assertSame('dummy', $read[0]->name);
        }, '[{"id":10,"name":"dummy"}]', $type);
    }

    public function testReadUnionWithRepeatedObjectDictType()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::union(Type::object(ClassicDummy::class), Type::dict(Type::object(ClassicDummy::class)));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(ClassicDummy::class, $read['key']);
            $this->assertSame(10, $read['key']->id);
            $this->assertSame('dummy', $read['key']->name);
        }, '{"key":{"id":10,"name":"dummy"}}', $type);
    }

    public function testReadUnionOfListAndDict()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $type = Type::union(Type::list(Type::int()), Type::dict(Type::object(ClassicDummy::class)));
        $this->assertRead($reader, [1, 2], '[1,2]', $type);
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(10, $read['a']->id), '{"a":{"id":10,"name":"dummy"}}', $type);
        $this->assertRead($reader, [], '[]', $type);
        $this->assertRead($reader, [], '{}', $type);

        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::array(Type::int(), Type::int()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(10, $read[0]->id), '[{"id":10,"name":"dummy"}]', $type);
        $this->assertRead($reader, [3 => 1], '{"3":1}', $type);
        $this->assertRead($reader, [], '[]', $type);
        $this->assertRead($reader, [], '{}', $type);
    }

    public function testReadUnionOfTypesThatCannotBeToldApart()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $box = static fn (Type $type): Type => Type::generic(Type::object(DummyWithGenerics::class), $type);
        $assertItems = function (iterable $items) {
            $items = iterator_to_array($items);

            $this->assertSame(1, $items[array_key_first($items)]);
            $this->assertInstanceOf(ClassicDummy::class, $items[array_key_last($items)]);
            $this->assertSame(10, $items[array_key_last($items)]->id);
        };

        $type = Type::union($box(Type::object(ClassicDummy::class)), $box(Type::int()));
        $this->assertRead($reader, static fn (mixed $read) => $assertItems($read->dummies), '{"dummies":[1,{"id":10,"name":"dummy"}]}', $type);
        $this->assertRead($reader, null, 'null', Type::nullable($type));

        $type = Type::union($box(Type::object()), $box(Type::object(ClassicDummy::class)));
        $this->assertRead($reader, fn (mixed $read) => $this->assertInstanceOf(ClassicDummy::class, $read->dummies[0]), '{"dummies":[{"id":10,"name":"dummy"}]}', $type);

        $type = Type::union($box($box(Type::object(ClassicDummy::class))), $box($box(Type::int())));
        $this->assertRead($reader, static fn (mixed $read) => $assertItems($read->dummies[0]->dummies), '{"dummies":[{"dummies":[1,{"id":10,"name":"dummy"}]}]}', $type);

        $this->assertRead($reader, $assertItems, '[1,{"id":10,"name":"dummy"}]', Type::union(Type::list(Type::object(ClassicDummy::class)), Type::list(Type::int())));
        $this->assertRead($reader, $assertItems, '{"a":1,"b":{"id":10,"name":"dummy"}}', Type::union(Type::dict(Type::object(ClassicDummy::class)), Type::dict(Type::int())));
        $this->assertRead($reader, $assertItems, '{"3":1,"5":{"id":10,"name":"dummy"}}', Type::union(Type::array(Type::object(ClassicDummy::class), Type::int()), Type::array(Type::int(), Type::int())));

        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::array(Type::object(DummyWithNameAttributes::class), Type::int()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertInstanceOf(DummyWithNameAttributes::class, $read[3]), '{"3":{"@id":10,"name":"dummy"}}', $type);
    }

    public function testReadObjectWithSyntheticProperties()
    {
        $reader = new JsonStreamReader(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithSyntheticProperties::class, $read);
            $this->assertSame([], get_object_vars($read));
        }, '{"synthetic":true}', Type::object(DummyWithSyntheticProperties::class));
    }

    public function testReadObjectWithVirtualProperties()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithVirtualProperties::class, $read);
            $this->assertSame('Bob', $read->name);
        }, '{"upperName":"ALICE","writeOnlyName":"Bob"}', Type::object(DummyWithVirtualProperties::class));
    }

    public function testReadVirtualPropertiesSharingStreamedName()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(DummyWithVirtualPropertiesSharingStreamedName::class, $read);
            $this->assertSame('Bob', $read->name);
        }, '{"displayName":"Bob"}', Type::object(DummyWithVirtualPropertiesSharingStreamedName::class));
    }

    public function testCreateStreamReaderFile()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $reader->read('true', Type::bool());

        $this->assertFileExists($this->streamReadersDir);
        $this->assertCount(1, glob($this->streamReadersDir.'/*'));
    }

    public function testReadAfterStreamReaderFileIsDeleted()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $this->assertTrue($reader->read('true', Type::bool()));

        array_map('unlink', glob($this->streamReadersDir.'/*'));

        $this->assertTrue($reader->read('true', Type::bool()));
    }

    public function testCheckStreamReaderFreshnessOncePerPath()
    {
        $cacheFactory = $this->createMock(ConfigCacheFactoryInterface::class);
        $cacheFactory->expects($this->exactly(3))->method('cache')->willReturnCallback(static fn (string $file, callable $callback): ConfigCacheInterface => (new ConfigCacheFactory(true))->cache($file, $callback));

        $reader = new JsonStreamReader(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamReadersDir, $cacheFactory);

        $this->assertTrue($reader->read('true', Type::bool()));
        $this->assertTrue($reader->read('true', Type::bool()));
        $this->assertTrue($reader->read('true', Type::bool(), ['cache_variant' => 'other']));
        $this->assertTrue($reader->read('true', Type::bool(), ['cache_variant' => 'other']));
        $this->assertSame(1, $reader->read('1', Type::int()));
        $this->assertSame(1, $reader->read('1', Type::int()));
    }

    public function testGenerateStreamReaderAgainWhenItCouldNotBeLoaded()
    {
        $calls = 0;
        $cacheFactory = $this->createStub(ConfigCacheFactoryInterface::class);
        $cacheFactory->method('cache')->willReturnCallback(function (string $file, callable $callback) use (&$calls): ConfigCacheInterface {
            return 1 === ++$calls ? $this->createStub(ConfigCacheInterface::class) : (new ConfigCacheFactory(true))->cache($file, $callback);
        });

        $reader = new JsonStreamReader(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamReadersDir, $cacheFactory);

        set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message, 0, $type));

        try {
            try {
                $reader->read('true', Type::bool());
                $this->fail('The stream reader should not have been loaded.');
            } catch (\ErrorException) {
            }

            $this->assertTrue($reader->read('true', Type::bool()));
        } finally {
            restore_error_handler();
        }
    }

    public function testCreateStreamReaderFileOnlyIfNotExists()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        if (!file_exists($this->streamReadersDir)) {
            mkdir($this->streamReadersDir, recursive: true);
        }

        file_put_contents(
            \sprintf('%s%s%s.json.php', $this->streamReadersDir, \DIRECTORY_SEPARATOR, hash('xxh128', StreamerDumper::FORMAT_VERSION.Type::bool())),
            '<?php return static function () { return "CACHED"; };'
        );

        $this->assertSame('CACHED', $reader->read('true', Type::bool()));
    }

    public function testIgnoreStreamReadersGeneratedByPreviousVersions()
    {
        mkdir($this->streamReadersDir, recursive: true);

        foreach (['json', 'json.stream'] as $suffix) {
            file_put_contents(
                \sprintf('%s%s%s.%s.php', $this->streamReadersDir, \DIRECTORY_SEPARATOR, hash('xxh128', (string) Type::bool()), $suffix),
                '<?php return static function () { return "STALE"; };'
            );
        }

        $this->assertRead(JsonStreamReader::create([], $this->streamReadersDir), $this->assertTrue(...), 'true', Type::bool());
    }

    public function testReadNestedStream()
    {
        $longText = str_repeat('A', 8192);
        $json = <<<JSON
            {
              "customProperty": "text",
              "dummies": [
                {
                  "id": 1,
                  "name": "{$longText}"
                },
                {
                  "id": 2,
                  "name": "{$longText}"
                }
              ],
              "a": ["{$longText}", "{$longText}"]
            }
            JSON;

        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (DummyWithIterable $read) {
            $this->assertEquals(2, iterator_count($read->dummies));
        }, $json, Type::object(DummyWithIterable::class));
    }

    public function testReadStreamCollectionItemsAtOnce()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"id":1,"name":"a"},{"id":2,"name":"b"}]'), Type::list(Type::object(ClassicDummy::class)));

        $this->assertFalse((new \ReflectionClass(ClassicDummy::class))->isUninitializedLazyObject($list[0]));
        $this->assertSame([1, 2], \array_map(static fn (ClassicDummy $d): int => $d->id, $list));

        $object = $reader->read($this->createStream('{"dummies":[{"id":1,"name":"a"}],"dummy":{"id":2,"name":"b"}}'), Type::object(DummyWithDummiesAndDummy::class));

        $this->assertTrue((new \ReflectionClass(DummyWithDummiesAndDummy::class))->isUninitializedLazyObject($object));
        $this->assertFalse((new \ReflectionClass(ClassicDummy::class))->isUninitializedLazyObject($object->dummies[0]));
        $this->assertSame(1, $object->dummies[0]->id);
        $this->assertSame(2, $object->dummy->id);

        $object = $reader->read($this->createStream('{"dummy":{"id":2,"name":"b"},"dummies":[{"id":1,"name":"a"}]}'), Type::object(DummyWithDummyAndDummies::class));

        $this->assertFalse((new \ReflectionClass(ClassicDummy::class))->isUninitializedLazyObject($object->dummies[0]));
        $this->assertSame(1, $object->dummies[0]->id);
        $this->assertSame(2, $object->dummy->id);
    }

    public function testReadStreamCollectionItemsWithoutCallingRequiredConstructor()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"id":7}]'), Type::list(Type::object(DummyWithRequiredConstructor::class)));

        $this->assertSame(7, $list[0]->id);
        $this->assertFalse((new \ReflectionClass(DummyWithRequiredConstructor::class))->isUninitializedLazyObject($list[0]));
    }

    public function testReadStreamCollectionItemsWithoutCallingPrivateConstructor()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"id":7}]'), Type::list(Type::object(DummyWithPrivateConstructor::class)));

        $this->assertSame(7, $list[0]->id);
        $this->assertFalse((new \ReflectionClass(DummyWithPrivateConstructor::class))->isUninitializedLazyObject($list[0]));
    }

    public function testReadStreamCollectionItemsWithoutCallingConstructor()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"id":7}]'), Type::list(Type::object(DummyWithConstructor::class)));

        $this->assertSame(7, $list[0]->id);
        $this->assertFalse((new \ReflectionClass(DummyWithConstructor::class))->isUninitializedLazyObject($list[0]));
    }

    #[DataProvider('readStreamCollectionItemsAtOnceWithInvalidItemDataProvider')]
    public function testReadStreamCollectionItemsAtOnceWithInvalidItem(string $json, Type $type, string $message)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        $reader->read($this->createStream($json), $type);
    }

    /**
     * @return iterable<array{0: string, 1: Type, 2: string}>
     */
    public static function readStreamCollectionItemsAtOnceWithInvalidItemDataProvider(): iterable
    {
        yield ['[1]', Type::list(Type::object(ClassicDummy::class)), \sprintf('Unexpected "int" value for "%s".', ClassicDummy::class)];
        yield ['[[1]]', Type::list(Type::object(ClassicDummy::class)), \sprintf('Unexpected "array" value for "%s".', ClassicDummy::class)];
        yield ['[{"dummy":[1]}]', Type::list(Type::object(DummyWithDummyAndDummies::class)), \sprintf('Unexpected "array" value for "%s".', ClassicDummy::class)];
        yield ['[{"dummies":{"a":{}}}]', Type::list(Type::object(DummyWithDummyAndDummies::class)), \sprintf('Unexpected "stdClass" value for "list<%s>".', ClassicDummy::class)];
        yield ['[{"0":1}]', Type::list(Type::list(Type::int())), 'Unexpected "stdClass" value for "list<int>".'];
        yield ['[[1]]', Type::list(Type::dict(Type::int())), 'Unexpected "array" value for "array<string, int>".'];
        yield ['[[1]]', Type::list(Type::nullable(Type::object(ClassicDummy::class))), \sprintf('Unexpected "array" value for "%s|null".', ClassicDummy::class)];
        yield ['[{"id":{"a":1}}]', Type::list(Type::object(ClassicDummy::class)), 'Unexpected "stdClass" value for "int".'];
        yield ['[[{"a":1}]]', Type::list(Type::list(Type::int())), 'Unexpected "stdClass" value for "int".'];
        yield ['[[[{"a":1}]]]', Type::list(Type::list(Type::int())), 'Unexpected "array" value for "int".'];
        yield ['[{"a":{"b":1}}]', Type::list(Type::dict(Type::union(Type::int(), Type::string()))), 'Unexpected "stdClass" value for "int|string".'];
        yield ['[null]', Type::list(Type::object(ClassicDummy::class)), \sprintf('Unexpected "null" value for "%s".', ClassicDummy::class)];
        yield ['[{"immutable":{}}]', Type::list(Type::object(DummyWithDateTimes::class)), 'Unexpected "stdClass" value for "DateTimeImmutable".'];
    }

    public function testReadStreamCollectionItemsContainingMixedValues()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"a":{"b":[{"c":1}]}}]'), Type::list(Type::dict(Type::mixed())));

        $this->assertSame([['a' => ['b' => [['c' => 1]]]]], $list);
    }

    public function testReadStreamCollectionItemsAtOnceSetNullValues()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"name":null},{}]'), Type::list(Type::object(DummyWithNullablePropertyWithDefault::class)));

        $this->assertNull($list[0]->name);
        $this->assertSame('default', $list[1]->name);
    }

    public function testReadStreamCollectionItemsContainingIterableLazily()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $list = $reader->read($this->createStream('[{"customProperty":"foo","dummies":[{"id":1,"name":"a"}]}]'), Type::list(Type::object(DummyWithIterable::class)));

        $this->assertTrue((new \ReflectionClass(DummyWithIterable::class))->isUninitializedLazyObject($list[0]));
        $this->assertSame('foo', $list[0]->customProperty);
        $this->assertSame(1, iterator_to_array($list[0]->dummies)[0]->id);
    }

    public function testReadStreamSelfReferencingCollectionItemsAtOnce()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $object = $reader->read($this->createStream('{"items":{"a":{"items":{"b":{"items":{}}}}}}'), Type::object(SelfReferencingDummyList::class));

        $this->assertInstanceOf(SelfReferencingDummyList::class, $object->items['a']->items['b']);
        $this->assertSame([], $object->items['a']->items['b']->items);
    }

    #[DataProvider('streamScalarCollectionItemsCrossingChunksDataProvider')]
    public function testReadStreamScalarCollectionItemsCrossingChunks(array $items, Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertSame($items, $reader->read($this->createStream(json_encode($items)), $type));
    }

    public static function streamScalarCollectionItemsCrossingChunksDataProvider(): iterable
    {
        // some items cross the boundaries of the 64 KiB chunks read from the stream
        $items = [str_repeat('a', 65530), 'b"c', str_repeat('d', 70000), 'e'];

        yield 'list' => [$items, Type::list(Type::string())];
        yield 'dict' => [array_combine(['k', 'l', 'm', 'n'], $items), Type::dict(Type::string())];
    }

    /**
     * @return resource
     */
    private function createStream(string $json)
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $json);
        rewind($stream);

        return $stream;
    }

    #[DataProvider('streamCollectionItemsWithNulKeysDataProvider')]
    public function testReadStreamCollectionItemsWithNulKeys(string $json, Type $type, ?string $dictKey = null)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $items = $reader->read($this->createStream($json), $type);
        $item = null === $dictKey ? $items[0] : $items[0][$dictKey];

        $this->assertSame(3, $item->id);
    }

    public static function streamCollectionItemsWithNulKeysDataProvider(): iterable
    {
        yield ['[{"id":3,"\\u0000extra":1}]', Type::list(Type::object(ClassicDummy::class))];
        yield ['[{"id":3,"extra":{"\\u0000key":1}}]', Type::list(Type::object(ClassicDummy::class))];
        yield ['[{"\\u0000key":{"id":3}}]', Type::list(Type::dict(Type::object(ClassicDummy::class))), "\0key"];
        yield ['[{"\\u0000id":3}]', Type::list(Type::object(DummyWithNulName::class))];
        yield ['[{"id":3,"\\u0000extra":1}]', Type::list(Type::object(DummyWithRequiredConstructor::class))];
    }

    #[DataProvider('genericStreamItemCollectionsDataProvider')]
    public function testReadStreamCollectionItemsContainingGenericCollections(string $json, array $ids)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $list = $reader->read($this->createStream($json), Type::list(Type::object(DummyWithGenericDummies::class)));

        $this->assertSame($ids, \array_map(static fn (ClassicDummy $dummy): int => $dummy->id, $list[0]->dummies));
    }

    public static function genericStreamItemCollectionsDataProvider(): iterable
    {
        yield ['[{"dummies":[{"id":1},{"id":2}]}]', [1, 2]];
        yield ['[{"dummies":{"first":{"id":1},"second":{"id":2}}}]', ['first' => 1, 'second' => 2]];
    }

    #[DataProvider('duplicateStreamItemKeysDataProvider')]
    public function testReadStreamCollectionItemsRejectDuplicateKeys(string $json, Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage('dict key twice');

        set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message, 0, $type));

        try {
            $reader->read($this->createStream($json), $type);
        } finally {
            restore_error_handler();
        }
    }

    public static function duplicateStreamItemKeysDataProvider(): iterable
    {
        yield ['[{"id":1,"id":2}]', Type::list(Type::object(ClassicDummy::class))];
        yield ['[{"id":1,"\\u0069d":2}]', Type::list(Type::object(ClassicDummy::class))];
        yield ['[{"id":1,"name":"a:b","id":2}]', Type::list(Type::object(ClassicDummy::class))];
        yield ['{"first":{"id":1,"id":2}}', Type::dict(Type::object(ClassicDummy::class))];
        yield ['[{"dummy":{"id":1,"id":2}}]', Type::list(Type::object(DummyWithDummyAndDummies::class))];
        yield ['[{"dummies":[{"id":1,"id":2}]}]', Type::list(Type::object(DummyWithDummiesAndDummy::class))];
        yield ['[[{"id":1,"id":2}]]', Type::list(Type::list(Type::object(ClassicDummy::class)))];
        yield ['[{"left":{"id":1},"left":{"id":2}}]', Type::list(Type::dict(Type::object(ClassicDummy::class)))];
        yield ['[{"3":{"id":1,"id":2}}]', Type::list(Type::array(Type::object(ClassicDummy::class), Type::int()))];
        yield ['[{"id":1,"id":2}]', Type::list(Type::nullable(Type::object(ClassicDummy::class)))];
        yield ['[{"dummies":{"first":{"id":1,"id":2}}}]', Type::list(Type::object(DummyWithGenericDummies::class))];
        yield ['[{"items":{"a":{"items":{"b":{"items":{},"items":{}}}}}}]', Type::list(Type::object(SelfReferencingDummyList::class))];
        yield ['[{"dummies":[{"id":1}],"dummies":[]}]', Type::list(Type::object(DummyWithDummiesAndDummy::class))];
        yield ['[{"dummies":{"first":{"id":1}},"dummies":[]}]', Type::list(Type::object(DummyWithGenericDummies::class))];
        yield ['[{"items":{"a":{"items":{}}},"items":{"a":{}}}]', Type::list(Type::object(SelfReferencingDummyList::class))];
        // the padding makes the collection that contains the duplicated key large enough to be skipped when splitting its parent
        yield ['[{"items":{"a":{"items":{"b":{"items":{},"items":{}}},"unmapped":['.str_repeat('[],', 200).'[]]}}}]', Type::list(Type::object(SelfReferencingDummyDict::class))];
        yield ['[{"@self":null,"@self":{}}]', Type::list(Type::object(SelfReferencingDummy::class))];
        yield ['[{"dummy":null,"dummy":{"id":1}}]', Type::list(Type::object(DummyWithDummyAndDummies::class))];
        yield ['[{"dummies":null,"dummies":[]}]', Type::list(Type::object(DummyWithDummyAndDummies::class))];
    }

    public function testReadStreamCollectionItemsRejectDuplicateKeysWhenReadLazily()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage('dict key twice');

        // keys starting with a NUL byte cannot be decoded at once, so the item is read lazily
        json_encode($reader->read($this->createStream('[{"id":3,"\\u0000extra":1,"\\u0000extra":2}]'), Type::list(Type::object(ClassicDummy::class))), \JSON_THROW_ON_ERROR);
    }

    public function testReadStreamCollectionItemsWithNumericStreamedObject()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $type = Type::list(Type::object(DummyWithNumericStreamedObject::class));
        $list = $reader->read($this->createStream('[{"0":{"id":3}}]'), $type);

        $this->assertSame(3, $list[0]->dummy->id);
        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage('dict key twice');

        $reader->read($this->createStream('[{"0":{"id":1,"id":2}}]'), $type);
    }

    public function testReadStreamCollectionItemsAllowDuplicateKeysInUnknownValues()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);
        $list = $reader->read($this->createStream('[{"unknown":{"id":1,"id":2},"id":3}]'), Type::list(Type::object(ClassicDummy::class)));

        $this->assertSame(3, $list[0]->id);
        $this->assertFalse((new \ReflectionClass(ClassicDummy::class))->isUninitializedLazyObject($list[0]));
    }

    public function testReadStreamCollectionItemsWithDuplicateKeysInUnknownValuesRejectInvalidValues()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Cannot assign string to property');

        $reader->read($this->createStream('[{"id":"notint","unknown":{"a":1,"a":2}}]'), Type::list(Type::object(ClassicDummy::class)));
    }

    public function testReadValueTransformerInput()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (DummyWithTypedValueTransformers $read) {
            $this->assertSame('FOO', $read->name);
            $this->assertSame('1', $read->id);
            $this->assertSame(2.0, $read->ratio);
            $this->assertSame('1', $read->code);
            $this->assertSame('false', $read->flag);
            $this->assertSame(-1, $read->count);
        }, '{"name": "foo", "id": 1, "ratio": 2, "code": 1, "flag": false, "count": null}', Type::object(DummyWithTypedValueTransformers::class));

        // values decoded from streams cannot be passed by reference
        $this->assertSame('a', $reader->read('{"reference": "a"}', Type::object(DummyWithTypedValueTransformers::class))->reference);

        $this->assertRead($reader, function (DummyWithTypedValueTransformers $read) {
            $this->assertSame(0.0, $read->ratio);
        }, '{"ratio": null}', Type::object(DummyWithTypedValueTransformers::class));
    }

    #[DataProvider('throwWhenValueTransformerInputHasWrongTypeDataProvider')]
    public function testThrowWhenValueTransformerInputHasWrongType(string $json, string $message)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        foreach ([$json, $resource] as $input) {
            try {
                // objects are read lazily from streams
                $reader->read($input, Type::object(DummyWithTypedValueTransformers::class))->name;

                $this->fail('An exception should have been thrown.');
            } catch (UnexpectedValueException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<array{0: string, 1: string}>
     */
    public static function throwWhenValueTransformerInputHasWrongTypeDataProvider(): iterable
    {
        yield ['{"name": 1}', \sprintf('Unexpected "int" value for "%s::$name".', DummyWithTypedValueTransformers::class)];
        yield ['{"id": "1"}', \sprintf('Unexpected "string" value for "%s::$id".', DummyWithTypedValueTransformers::class)];
        yield ['{"ratio": "1"}', \sprintf('Unexpected "string" value for "%s::$ratio".', DummyWithTypedValueTransformers::class)];
        yield ['{"code": true}', \sprintf('Unexpected "bool" value for "%s::$code".', DummyWithTypedValueTransformers::class)];
        yield ['{"flag": true}', \sprintf('Unexpected "bool" value for "%s::$flag".', DummyWithTypedValueTransformers::class)];
        yield ['{"count": "1"}', \sprintf('Unexpected "string" value for "%s::$count".', DummyWithTypedValueTransformers::class)];
    }

    #[DataProvider('throwWhenReadingInvalidBackedEnumValueDataProvider')]
    public function testThrowWhenReadingInvalidBackedEnumValue(string $json, Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        foreach ([$json, $resource] as $input) {
            try {
                $read = $reader->read($input, $type);

                // collections and objects are read lazily from streams
                match (true) {
                    $read instanceof \Traversable => iterator_to_array($read),
                    \is_object($read) && property_exists($read, 'enum') => $read->enum,
                    default => $read,
                };

                $this->fail('An exception should have been thrown.');
            } catch (UnexpectedValueException $e) {
                $this->assertStringContainsString(DummyBackedEnum::class, $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<array{0: string, 1: Type}>
     */
    public static function throwWhenReadingInvalidBackedEnumValueDataProvider(): iterable
    {
        yield ['5', Type::enum(DummyBackedEnum::class)];
        yield ['"1"', Type::enum(DummyBackedEnum::class)];
        yield ['[5]', Type::list(Type::enum(DummyBackedEnum::class))];
        yield ['{"enum": 5}', Type::object(DummyWithNullableProperties::class)];
        yield ['{"enum": "1"}', Type::object(DummyWithNonNullableProperties::class)];
        yield ['1.0', Type::enum(DummyBackedEnum::class)];
        yield ['5', Type::union(Type::enum(DummyBackedEnum::class), Type::enum(DummyOtherBackedEnum::class))];
    }

    public function testReadUnionOfBackedEnumAndBackingTypeWithInvalidBackingValue()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, DummyBackedEnum::ONE, '1', Type::union(Type::enum(DummyBackedEnum::class), Type::int()));
        $this->assertRead($reader, 5, '5', Type::union(Type::enum(DummyBackedEnum::class), Type::int()));
        $this->assertRead($reader, [DummyBackedEnum::ONE, 5], '[1, 5]', Type::list(Type::union(Type::enum(DummyBackedEnum::class), Type::int())));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame('zz', $read), '"zz"', Type::union(Type::enum(DummyBackedEnumWithInterface::class), Type::string()));
        $this->assertRead($reader, DummyOtherBackedEnum::THREE, '3', Type::union(Type::enum(DummyBackedEnum::class), Type::enum(DummyOtherBackedEnum::class)));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(5.0, $read), '5', Type::union(Type::enum(DummyBackedEnum::class), Type::float()));
        $this->assertRead($reader, fn (mixed $read) => $this->assertSame(5, $read), '5', Type::union(Type::enum(DummyBackedEnum::class), Type::float(), Type::int()));
    }

    /**
     * @param class-string $className
     */
    #[DataProvider('throwWhenTypesCannotBeResolvedDataProvider')]
    public function testThrowWhenTypesCannotBeResolvedOnRead(string $className, string $message)
    {
        $this->expectException(ExceptionInterface::class);
        $this->expectExceptionMessage($message);

        JsonStreamReader::create([], $this->streamReadersDir)->read('{}', Type::object($className));
    }

    /**
     * @return iterable<array{0: class-string, 1: string}>
     */
    public static function throwWhenTypesCannotBeResolvedDataProvider(): iterable
    {
        yield [DummyWithUnresolvableType::class, \sprintf('"%s::$value"', DummyWithUnresolvableType::class)];
        yield [DummyWithInvalidGenerics::class, \sprintf('but 0 templates are defined in "%s"', ClassicDummy::class)];
        yield [DummyWithUnresolvableValueTransformerType::class, \sprintf('"%s::$value"', DummyWithUnresolvableValueTransformerType::class)];
    }

    #[DataProvider('throwWhenReadingValueObjectFromNonScalarDataProvider')]
    public function testThrowWhenReadingValueObjectFromNonScalar(string $json, Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);

        foreach ([$json, $resource] as $input) {
            try {
                $read = $reader->read($input, $type);

                // collections and objects are read lazily from streams
                match (true) {
                    $read instanceof \Traversable => iterator_to_array($read),
                    $read instanceof DummyWithDateTimes => $read->immutable,
                    default => $read,
                };

                $this->fail('An exception should have been thrown.');
            } catch (UnexpectedValueException $e) {
                $this->assertStringStartsWith('Unexpected "array" value for "DateTime', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<array{0: string, 1: Type}>
     */
    public static function throwWhenReadingValueObjectFromNonScalarDataProvider(): iterable
    {
        yield ['[]', Type::object(\DateTimeImmutable::class)];
        yield ['{"a": 1}', Type::object(\DateTimeImmutable::class)];
        yield ['[[]]', Type::list(Type::object(\DateTimeImmutable::class))];
        yield ['{"interface": [], "immutable": []}', Type::object(DummyWithDateTimes::class)];
    }

    public function testReadSelfReferencingObjects()
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(SelfReferencingDummy::class, $read->self->self);
            $this->assertNull($read->self->self->self);
        }, '{"@self": {"@self": {"@self": null}}}', Type::object(SelfReferencingDummy::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(SelfReferencingDummy::class, $read->self->self);
            $this->assertNull($read->self->self->self);
        }, '{"@self": {"@self": {}}}', Type::nullable(Type::object(SelfReferencingDummy::class)));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertCount(2, $read->items);
            $this->assertInstanceOf(SelfReferencingDummyList::class, $read->items[1]->items[0]);
            $this->assertSame([], $read->items[1]->items[0]->items);
        }, '{"items": [{"items": []}, {"items": [{"items": []}]}]}', Type::object(SelfReferencingDummyList::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertSame(['a', 'b'], array_keys($read->items));
            $this->assertSame(['c'], array_keys($read->items['b']->items));
        }, '{"items": {"a": {"items": {}}, "b": {"items": {"c": {"items": {}}}}}}', Type::object(SelfReferencingDummyDict::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(SelfReferencingDummyWithUnion::class, $read->value[0]->value);
            $this->assertNull($read->value[0]->value->value);
            $this->assertSame([], $read->value[1]->value);
        }, '{"value": [{"value": {"value": null}}, {"value": []}]}', Type::object(SelfReferencingDummyWithUnion::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(SelfReferencingDummyWithCollectionUnion::class, $read->value[0]->value['a']);
            $this->assertSame([], $read->value[0]->value['a']->value);
            $this->assertSame([], $read->value[1]->value);
        }, '{"value": [{"value": {"a": {"value": {}}}}, {"value": []}]}', Type::object(SelfReferencingDummyWithCollectionUnion::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(MutuallyReferencingDummy::class, $read->referenced->referencing);
            $this->assertNull($read->referenced->referencing->referenced);
        }, '{"referenced": {"referencing": {"referenced": null}}}', Type::object(MutuallyReferencingDummy::class));

        $this->assertRead($reader, function (mixed $read) {
            $this->assertInstanceOf(SelfReferencingDummy::class, $read->nullable->self);
            $this->assertInstanceOf(SelfReferencingDummy::class, $read->nonNullable->self);
        }, '{"nullable": {"@self": {}}, "nonNullable": {"@self": {}}}', Type::object(DummyWithSelfReferencingDummies::class));
    }

    #[DataProvider('provideScalarRoots')]
    public function testReadScalarRootAsObjectFromStream(string $json, string $message)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException(InvalidStreamException::class);
        $this->expectExceptionMessage($message);

        $reader->read($this->createStream($json), Type::object(ClassicDummy::class));
    }

    public static function provideScalarRoots(): iterable
    {
        yield ['"foo"', 'Unexpected JSON string, expected a JSON object.'];
        yield ['true', 'Unexpected JSON boolean, expected a JSON object.'];
        yield ['12345', 'Unexpected JSON number, expected a JSON object.'];
    }

    #[DataProvider('provideInvalidSelfReferencingObjects')]
    public function testReadInvalidSelfReferencingObjectFromStream(string $exception, string $message, string $json, Type $type)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        for ($read = $reader->read($this->createStream($json), $type); null !== $read; $read = $read instanceof SelfReferencingDummyWithUnion ? $read->value : $read->self) {
        }
    }

    public static function provideInvalidSelfReferencingObjects(): iterable
    {
        yield 'duplicated key' => [InvalidStreamException::class, 'Got "@self" dict key twice.', '{"@self": {"@self": {"@self": null, "@self": {}}}}', Type::object(SelfReferencingDummy::class)];
        yield 'duplicated key under a nullable root' => [InvalidStreamException::class, 'Got "@self" dict key twice.', '{"@self": {"@self": {"@self": null, "@self": {}}}}', Type::nullable(Type::object(SelfReferencingDummy::class))];
        yield 'empty object decoded as a list' => [UnexpectedValueException::class, 'Unexpected JSON object, expected a JSON array.', '{"value": {"value": {}}}', Type::object(SelfReferencingDummyWithUnion::class)];
        yield 'object with duplicated keys decoded as a list' => [UnexpectedValueException::class, 'Unexpected JSON object, expected a JSON array.', '{"value": {"value": {"0": null, "0": null}}}', Type::object(SelfReferencingDummyWithUnion::class)];
        yield 'invalid value nested in a nullable property' => [InvalidStreamException::class, 'Unexpected "1" token.', '{"@self": {"@self": {"@self": {"a" 1}}}}', Type::object(SelfReferencingDummy::class)];
        yield 'nested too deep' => [InvalidStreamException::class, 'Maximum stack depth of 512 exceeded.', str_repeat('{"@self":', 520).'{}'.str_repeat('}', 520), Type::object(SelfReferencingDummy::class)];
    }

    #[DataProvider('provideDeeplyNestedSelfReferencingDocuments')]
    #[DataProvider('provideDeeplyNestedSelfReferencingItems')]
    #[DataProvider('provideDeeplyNestedSelfReferencingItemsWithNulKeys')]
    public function testReadTimeOfSelfReferencingObjectsFromStreamDoesNotDependOnDepth(Type $type, \Closure $document, \Closure $walk)
    {
        $reader = JsonStreamReader::create([], $this->streamReadersDir);

        $cpuTimeOfRead = static function (int $depth) use ($reader, $type, $document, $walk): float {
            $resource = fopen('php://temp', 'w');
            // a padding nested at the deepest level, that each level would otherwise read again
            fwrite($resource, $document($depth, '['.substr(str_repeat('[],', 6000), 0, -1).']'));
            rewind($resource);

            $start = getrusage();
            $walk($reader->read($resource, $type));
            $end = getrusage();

            return $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ($end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec']) / 1e6;
        };

        $cpuTimeOfRead(1);

        $shallowTime = $cpuTimeOfRead(20);
        $deepTime = $cpuTimeOfRead(200);

        // reading each level again would make 10 times as many levels cost about 10 times as much
        $this->assertLessThan(4 * $shallowTime + 0.1, $deepTime, \sprintf('Reading 200 levels took %.2fs, against %.2fs for 20 levels.', $deepTime, $shallowTime));
    }

    public static function provideDeeplyNestedSelfReferencingDocuments(): iterable
    {
        $nest = static fn (string $open, string $close): \Closure => static fn (int $depth, string $padding): string => str_repeat($open, $depth).'{"padding":'.$padding.'}'.str_repeat($close, $depth);
        $walkSelf = static function (?SelfReferencingDummy $dummy): void {
            while (null !== $dummy) {
                $dummy = $dummy->self;
            }
        };
        $walkUnion = static function (mixed $value): void {
            while ($value instanceof SelfReferencingDummyWithUnion || \is_array($value)) {
                $value = \is_array($value) ? ($value[0] ?? null) : $value->value;
            }
        };

        yield 'nullable property' => [Type::object(SelfReferencingDummy::class), $nest('{"@self":', '}'), $walkSelf];
        yield 'nullable root' => [Type::nullable(Type::object(SelfReferencingDummy::class)), $nest('{"@self":', '}'), $walkSelf];
        yield 'union with a collection first' => [Type::union(Type::object(SelfReferencingDummy::class), Type::list(Type::object(SelfReferencingDummy::class))), $nest('{"@self":', '}'), $walkSelf];
        yield 'union with a list first, objects' => [Type::object(SelfReferencingDummyWithUnion::class), $nest('{"value":', '}'), $walkUnion];
        yield 'union with a list first, lists' => [Type::object(SelfReferencingDummyWithUnion::class), $nest('{"value":[', ']}'), $walkUnion];
        yield 'list property' => [Type::object(SelfReferencingDummyList::class), $nest('{"items":[', ']}'), static function (SelfReferencingDummyList $dummy): void {
            while ($dummy->items) {
                $dummy = $dummy->items[0];
            }
        }];
        yield 'dict property' => [Type::object(SelfReferencingDummyDict::class), $nest('{"items":{"a":', '}}'), static function (SelfReferencingDummyDict $dummy): void {
            while ($dummy->items) {
                $dummy = $dummy->items['a'];
            }
        }];
        yield 'iterable property' => [Type::object(SelfReferencingDummyIterable::class), $nest('{"items":[', ']}'), static function (?SelfReferencingDummyIterable $dummy): void {
            while (null !== $dummy) {
                $items = $dummy->items;
                $dummy = null;
                foreach ($items as $dummy) {
                }
            }
        }];
        yield 'mutual references' => [Type::object(MutuallyReferencingDummy::class), $nest('{"referenced":{"referencing":', '}}'), static function (?MutuallyReferencingDummy $dummy): void {
            while (null !== $dummy) {
                $dummy = $dummy->referenced?->referencing;
            }
        }];
    }

    public static function provideDeeplyNestedSelfReferencingItems(): iterable
    {
        foreach (self::provideDeeplyNestedSelfReferencingDocuments() as $name => [$type, $document, $walk]) {
            // a duplicated key in an unmapped value is accepted, but it makes the reader validate the items that it reads at once
            yield 'items with duplicated keys, '.$name => [Type::list($type), static fn (int $depth, string $padding): string => '['.$document($depth, $padding.',"unmapped":{"a":1,"a":2}').']', static fn (array $items) => $walk($items[0])];
        }
    }

    public static function provideDeeplyNestedSelfReferencingItemsWithNulKeys(): iterable
    {
        foreach (self::provideDeeplyNestedSelfReferencingDocuments() as $name => [$type, $document, $walk]) {
            // keys starting with a NUL byte cannot be decoded as object properties, so the items fall back to their stream providers
            yield 'items with NUL keys, '.$name => [Type::list($type), static fn (int $depth, string $padding): string => '['.$document($depth, '{"\\u0000unmapped":1,"padding":'.$padding.'}').']', static fn (array $items) => $walk($items[0])];
        }
    }

    private function assertRead(JsonStreamReader $reader, mixed $readOrAssert, string $json, Type $type, array $options = []): void
    {
        $assert = \is_callable($readOrAssert, syntax_only: true) ? $readOrAssert : fn (mixed $read) => $this->assertEquals($readOrAssert, $read);

        $assert($reader->read($json, $type, $options));

        $resource = fopen('php://temp', 'w');
        fwrite($resource, $json);
        rewind($resource);
        $assert($reader->read($resource, $type, $options));
    }
}
