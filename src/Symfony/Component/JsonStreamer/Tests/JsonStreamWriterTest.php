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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\Config\ConfigCacheInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\JsonStreamer\Exception\ExceptionInterface;
use Symfony\Component\JsonStreamer\Exception\NotEncodableValueException;
use Symfony\Component\JsonStreamer\JsonStreamReader;
use Symfony\Component\JsonStreamer\JsonStreamWriter;
use Symfony\Component\JsonStreamer\NameConverter\SnakeCaseNameConverter;
use Symfony\Component\JsonStreamer\StreamerDumper;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnumWithInterface;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyJsonSerializableBackedEnum;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Mapping\SyntheticPropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\CamelCaseDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummyChild;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyInterface;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithArray;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithArrayOfDictsValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBcMathNumber;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithBoundGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithConcreteInheritedGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithCountedValueTransformers;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateIntervals;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimeZones;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDictValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDollarNamedProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithGmpNumber;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithInheritedGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithInvalidGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithList;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithMixedNullableProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedArray;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedDictDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedGenerics;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedList;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNestedListDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableRepeatedDummies;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNumericStreamedNames;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithPhpDoc;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithQuotes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSelfReferencingDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSpecialCharacterNamedProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithStaticProperty;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithSyntheticProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUids;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnionProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnresolvableType;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnresolvableValueTransformerType;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueObjects;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueTransformerAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithVirtualProperties;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithVirtualPropertiesSharingStreamedName;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyDict;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyList;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithCollections;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\SelfReferencingDummyWithOtherDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\BooleanToStringValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\DoubleIntAndCastToStringValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\HeightValueObjectTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\ValueObject\Height;
use Symfony\Component\JsonStreamer\Transformer\DateIntervalValueObjectTransformer;
use Symfony\Component\JsonStreamer\Transformer\DateTimeValueObjectTransformer;
use Symfony\Component\JsonStreamer\Transformer\PropertyValueTransformerInterface;
use Symfony\Component\JsonStreamer\Transformer\UuidValueObjectTransformer;
use Symfony\Component\JsonStreamer\Transformer\ValueObjectTransformerInterface;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

class JsonStreamWriterTest extends TestCase
{
    private string $streamWritersDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->streamWritersDir = sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_writer';

        if (is_dir($this->streamWritersDir)) {
            \array_map('unlink', glob($this->streamWritersDir.'/*'));
            rmdir($this->streamWritersDir);
        }
    }

    public function testCreateUsesADirectorySpecificToTheInstallationByDefault()
    {
        $dir = sys_get_temp_dir().'/json_streamer_'.hash('xxh128', \dirname(__DIR__)).'/write';
        $filesystem = new Filesystem();
        $filesystem->remove($dir);

        try {
            JsonStreamWriter::create()->write(1, Type::int());

            $this->assertNotEmpty(glob($dir.'/*.php'));
        } finally {
            $filesystem->remove($dir);
        }
    }

    public function testDifferentConfigurationsOfTheSameNameConverterDoNotShareGeneratedCode()
    {
        $type = Type::object(CamelCaseDummy::class);
        $dummy = new CamelCaseDummy();
        $dummy->firstName = 'Jane';
        $dummy->owner = 1;
        $snakeCase = new CamelCaseToSnakeCaseNameConverter(['firstName']);
        $camelCase = new CamelCaseToSnakeCaseNameConverter(['owner']);
        $dirs = [StreamerDumper::getDefaultCacheDir($snakeCase).'/write', StreamerDumper::getDefaultCacheDir($camelCase).'/write'];
        $filesystem = new Filesystem();
        $filesystem->remove($dirs);

        try {
            $this->assertSame('{"first_name":"Jane","ownerId":1}', (string) JsonStreamWriter::create([], null, $snakeCase)->write($dummy, $type));
            $this->assertSame('{"firstName":"Jane","ownerId":1}', (string) JsonStreamWriter::create([], null, $camelCase)->write($dummy, $type));
        } finally {
            $filesystem->remove($dirs);
        }
    }

    public function testCreateWithNameConverterUsesItsOwnDirectoryByDefault()
    {
        $dirs = array_map(static fn (string $class): string => sys_get_temp_dir().'/json_streamer_'.hash('xxh128', \dirname(__DIR__).$class).'/write', ['', SnakeCaseNameConverter::class]);
        $filesystem = new Filesystem();
        $filesystem->remove($dirs);

        try {
            $dummy = new CamelCaseDummy();
            $dummy->firstName = 'Jane';
            $dummy->owner = 1;
            $type = Type::object(CamelCaseDummy::class);

            $this->assertSame('{"firstName":"Jane","ownerId":1}', (string) JsonStreamWriter::create()->write($dummy, $type));
            $this->assertSame('{"first_name":"Jane","ownerId":1}', (string) JsonStreamWriter::create(nameConverter: new SnakeCaseNameConverter())->write($dummy, $type));

            $this->assertNotEmpty(glob($dirs[0].'/*.php'));
            $this->assertNotEmpty(glob($dirs[1].'/*.php'));
        } finally {
            $filesystem->remove($dirs);
        }
    }

    public function testReturnTraversableAndStringable()
    {
        $writer = JsonStreamWriter::create(streamWritersDir: $this->streamWritersDir);

        $this->assertSame(['true'], iterator_to_array($writer->write(true, Type::bool())));
        $this->assertSame('true', (string) $writer->write(true, Type::bool()));
    }

    public function testWriteScalar()
    {
        $this->assertWritten('null', null, Type::null());
        $this->assertWritten('true', true, Type::bool());
        $this->assertWritten('[{"foo":1,"bar":2},{"foo":3}]', [['foo' => 1, 'bar' => 2], ['foo' => 3]], Type::list());
        $this->assertWritten('{"foo":"bar"}', (object) ['foo' => 'bar'], Type::object());
        $this->assertWritten('1', DummyBackedEnum::ONE, Type::enum(DummyBackedEnum::class));
        $this->assertWritten('[1,2]', [DummyBackedEnum::ONE, DummyBackedEnum::TWO], Type::list(Type::enum(DummyBackedEnum::class)));
        $this->assertWritten('{"a":"one"}', ['a' => DummyBackedEnumWithInterface::ONE], Type::dict(Type::enum(DummyBackedEnumWithInterface::class)));
        $this->assertWritten('[{"a":"one"}]', [['a' => DummyBackedEnumWithInterface::ONE]], Type::list(Type::dict(Type::enum(DummyBackedEnumWithInterface::class))));
    }

    public function testWriteJsonSerializableBackedEnumAsItsValue()
    {
        $this->assertWritten('"one"', DummyJsonSerializableBackedEnum::ONE, Type::enum(DummyJsonSerializableBackedEnum::class));
        $this->assertWritten('["one"]', [DummyJsonSerializableBackedEnum::ONE], Type::list(Type::enum(DummyJsonSerializableBackedEnum::class)));
        $this->assertWritten('{"a":"one"}', ['a' => DummyJsonSerializableBackedEnum::ONE], Type::dict(Type::enum(DummyJsonSerializableBackedEnum::class)));
    }

    public function testWriteEmptyOrNumericKeyedDictionaryInUnionWithBackedEnumAsObject()
    {
        $type = Type::union(Type::dict(Type::string()), Type::enum(DummyBackedEnum::class));

        $this->assertWritten('{}', [], $type);
        $this->assertWritten('{"0":"a"}', ['0' => 'a'], $type);
        $this->assertWritten('[{},1]', [[], DummyBackedEnum::ONE], Type::list($type));
        $this->assertWritten('{"a":{},"b":1}', ['a' => [], 'b' => DummyBackedEnum::ONE], Type::dict($type));
    }

    public function testWriteNullableInteger()
    {
        $type = Type::nullable(Type::int());
        $this->assertWritten('null', null, $type);
        $this->assertWritten((string) \PHP_INT_MIN, \PHP_INT_MIN, $type);
        $this->assertWritten('[0,null,-1]', new \ArrayIterator([0, null, -1]), Type::iterable($type, Type::int()));

        $row = new class {
            public ?int $quantity = 0;
        };
        $type = Type::object($row::class);
        $this->assertWritten('{"quantity":0}', $row, $type);
        $row->quantity = null;
        $this->assertWritten('{}', $row, $type);
        $this->assertWritten('{"quantity":null}', $row, $type, ['include_null_properties' => true]);
    }

    public function testWriteIntegerReadsThePropertyOnceAndPreservesRuntimeType()
    {
        $row = new class {
            private int $reads = 0;

            public int $id {
                get {
                    ++$this->reads;

                    return \PHP_INT_MIN;
                }
            }

            /** @var int */
            public mixed $numericString = '42';

            public function getReads(): int
            {
                return $this->reads;
            }
        };

        $this->assertWritten('{"id":'.\PHP_INT_MIN.',"numericString":"42"}', $row, Type::object($row::class));
        $this->assertSame(1, $row->getReads());
    }

    public function testWriteReadableJsonByDefault()
    {
        $this->assertWritten('{"url":"https://symfony.com/école","ratio":1.0}', ['url' => 'https://symfony.com/école', 'ratio' => 1.0], Type::dict());
    }

    public function testWriteReadableDictionaryKeysByDefault()
    {
        $this->assertWritten(
            '{"https://symfony.com/école":{"id":1,"name":"dummy"}}',
            ['https://symfony.com/école' => new ClassicDummy()],
            Type::dict(Type::object(ClassicDummy::class)),
        );
    }

    public function testWriteReadablePropertyNamesByDefault()
    {
        $this->assertWritten(
            '{"https://symfony.com/école":1,"line\\u2028separator":2}',
            new DummyWithSpecialCharacterNamedProperties(),
            Type::object(DummyWithSpecialCharacterNamedProperties::class),
        );
    }

    public function testWriteDictionaryWithNumericStringKeys()
    {
        $this->assertWritten(
            '{"0":{"id":1,"name":"dummy"},"42":{"id":1,"name":"dummy"},"1234":{"id":1,"name":"dummy"},"-5":{"id":1,"name":"dummy"},"01":{"id":1,"name":"dummy"}}',
            [
                '0' => new ClassicDummy(),
                '42' => new ClassicDummy(),
                '1234' => new ClassicDummy(),
                '-5' => new ClassicDummy(),
                '01' => new ClassicDummy(),
            ],
            Type::dict(Type::object(ClassicDummy::class)),
        );
    }

    public function testWriteDictionaryOfScalarsAsObject()
    {
        $this->assertWritten('{"0":"a","1":"b"}', ['0' => 'a', '1' => 'b'], Type::dict(Type::string()));
        $this->assertWritten('{}', [], Type::dict(Type::int()));
        $this->assertWritten('{}', [], Type::nullable(Type::dict(Type::int())));
        $this->assertWritten('{"a":{},"b":{"0":1}}', ['a' => [], 'b' => ['0' => 1]], Type::dict(Type::dict(Type::int())));
        $this->assertWritten('[{"a":1},{},{"0":2}]', [['a' => 1], [], ['0' => 2]], Type::list(Type::dict(Type::int())));
        $this->assertWritten('{}', [], Type::iterable(Type::int(), Type::string()));
        $this->assertWritten('[{},{"a":1}]', [[], ['a' => 1]], Type::iterable(Type::dict(Type::int()), Type::int()));
    }

    public function testWriteDictionaryOfCollectionsOrMixedValues()
    {
        $this->assertWritten('{"a":[1,2],"b":[]}', ['a' => [1, 2], 'b' => []], Type::dict(Type::list(Type::int())));
        $this->assertWritten('{"a":[1,2],"b":[]}', ['a' => [1, 2], 'b' => []], Type::dict());
        $this->assertWritten('[{"a":1},{}]', [['a' => 1], []], Type::list(Type::dict()));
        $this->assertWritten('[{"a":1}]', [['a' => 1]], Type::array(Type::dict(Type::int())));
        $this->assertWritten('[[{"a":1}]]', [[['a' => 1]]], Type::array(Type::list(Type::dict(Type::int()))));
    }

    public function testWriteEmptyOrNumericKeyedDictionaryOfCollectionsOrMixedValuesAsObject()
    {
        $this->assertWritten('{}', [], Type::dict(Type::list(Type::int())));
        $this->assertWritten('{"0":[1],"1":[]}', ['0' => [1], '1' => []], Type::dict(Type::list(Type::int())));
        $this->assertWritten('{}', [], Type::dict());
        $this->assertWritten('{"0":1,"1":[2]}', ['0' => 1, '1' => [2]], Type::dict());
        $this->assertWritten('{"a":{},"b":{"0":[1]}}', ['a' => [], 'b' => ['0' => [1]]], Type::dict(Type::dict(Type::list(Type::int()))));
        $this->assertWritten('{}', [], Type::nullable(Type::dict(Type::list(Type::int()))));
        $this->assertWritten('{}', [], Type::union(Type::dict(), Type::string()));
        $this->assertWritten('[{},null,{"0":1}]', [[], null, ['0' => 1]], Type::list(Type::nullable(Type::dict())));
        $this->assertWritten('{}', [], Type::iterable(Type::list(Type::int()), Type::string()));
        $this->assertWritten('{"\u0000a":1}', ["\0a" => 1], Type::dict());
    }

    public function testWriteEmptyOrNumericKeyedDictionaryInArrayAsObject()
    {
        $this->assertWritten('[{}]', [[]], Type::array(Type::dict()));
        $this->assertWritten('[{}]', [[]], Type::nullable(Type::array(Type::dict())));
        $this->assertWritten('{"a":{}}', ['a' => []], Type::array(Type::dict(Type::int())));
        $this->assertWritten('[{"0":1},{}]', [['0' => 1], []], Type::array(Type::dict(Type::int())));
        $this->assertWritten('{"1":{},"a":{"0":[1]}}', [1 => [], 'a' => ['0' => [1]]], Type::array(Type::dict(Type::list(Type::int()))));
        $this->assertWritten('[[{}]]', [[[]]], Type::array(Type::array(Type::dict())));
        $this->assertWritten('[[{}]]', [[[]]], Type::array(Type::list(Type::dict())));
        $this->assertWritten('[{},1]', [[], 1], Type::array(Type::union(Type::dict(Type::int()), Type::int())));
        $this->assertWritten('[{}]', [[]], Type::iterable(Type::dict(Type::int())));
        $this->assertWritten('{"0":{}}', new \ArrayObject([[]]), Type::iterable(Type::dict(Type::int())));
        $this->assertWritten('[]', [], Type::array(Type::dict()));
    }

    public function testWriteUnionOfListAndDictionaryOfMixedValues()
    {
        $this->assertWritten('[1,2]', [1, 2], Type::union(Type::list(Type::int()), Type::dict()));
        $this->assertWritten('{"a":1}', ['a' => 1], Type::union(Type::list(Type::int()), Type::dict()));
        $this->assertWritten('[1,2]', [1, 2], Type::nullable(Type::union(Type::list(Type::int()), Type::dict(Type::list(Type::int())))));
        $this->assertWritten('[1,2]', [1, 2], Type::union(Type::list(Type::int()), Type::dict(Type::list(Type::dict()))));
    }

    public function testWriteDictionaryOfMixedValuesFromValueTransformerOnce()
    {
        DummyWithDictValueTransformer::$calls = 0;

        $this->assertWritten('{"id":{"0":1}}', new DummyWithDictValueTransformer(), Type::object(DummyWithDictValueTransformer::class));
        $this->assertSame(1, DummyWithDictValueTransformer::$calls);
    }

    public function testWriteValueTransformerResultsOnce()
    {
        DummyWithCountedValueTransformers::$calls = 0;

        $this->assertWritten('{"nullable":1,"object":{"id":1,"name":"dummy"},"union":1,"child":{"id":1},"iterable":[1]}', new DummyWithCountedValueTransformers(), Type::object(DummyWithCountedValueTransformers::class));
        $this->assertSame(6, DummyWithCountedValueTransformers::$calls);
    }

    public function testWriteArrayOfDictionariesFromValueTransformerOnce()
    {
        DummyWithArrayOfDictsValueTransformer::$calls = 0;

        $this->assertWritten('{"id":[{"0":1}]}', new DummyWithArrayOfDictsValueTransformer(), Type::object(DummyWithArrayOfDictsValueTransformer::class));
        $this->assertSame(1, DummyWithArrayOfDictsValueTransformer::$calls);
    }

    public function testWrittenEmptyDictionaryCanBeReadFromStream()
    {
        $resource = fopen('php://temp', 'w+');
        foreach (JsonStreamWriter::create([], $this->streamWritersDir)->write([], Type::dict(Type::int())) as $chunk) {
            fwrite($resource, $chunk);
        }
        rewind($resource);

        $reader = JsonStreamReader::create([], sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_reader');

        $this->assertSame([], $reader->read($resource, Type::dict(Type::int())));
    }

    public function testThrowWhenDictionaryKeyCannotBeEncoded()
    {
        $writer = JsonStreamWriter::create(streamWritersDir: $this->streamWritersDir);

        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('Malformed UTF-8 characters, possibly incorrectly encoded');

        (string) $writer->write(["invalid\xB1key" => new ClassicDummy()], Type::dict(Type::object(ClassicDummy::class)));
    }

    public function testWriteUnion()
    {
        $this->assertWritten(
            '[1,true,["foo","bar"]]',
            [DummyBackedEnum::ONE, true, ['foo', 'bar']],
            Type::list(Type::union(Type::enum(DummyBackedEnum::class), Type::bool(), Type::list(Type::string()))),
        );

        $dummy = new DummyWithUnionProperties();
        $dummy->value = DummyBackedEnum::ONE;
        $this->assertWritten('{"value":1}', $dummy, Type::object(DummyWithUnionProperties::class));

        $dummy->value = 'foo';
        $this->assertWritten('{"value":"foo"}', $dummy, Type::object(DummyWithUnionProperties::class));

        $dummy->value = null;
        $this->assertWritten('{}', $dummy, Type::object(DummyWithUnionProperties::class));
    }

    public function testWriteUnionOfListAndDict()
    {
        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::dict(Type::object(ClassicDummy::class)));

        $this->assertWritten('[{"id":1,"name":"dummy"}]', [new ClassicDummy()], $type);
        $this->assertWritten('{"a":{"id":1,"name":"dummy"}}', ['a' => new ClassicDummy()], $type);
        $this->assertWritten('[]', [], $type);
        $this->assertWritten('[{"id":1,"name":"dummy"}]', [new ClassicDummy()], Type::nullable(Type::union(Type::list(Type::object(ClassicDummy::class)), Type::dict(Type::int()))));

        $type = Type::union(Type::array(Type::object(ClassicDummy::class), Type::int()), Type::dict(Type::object(ClassicDummy::class)));
        $this->assertWritten('[{"id":1,"name":"dummy"}]', [new ClassicDummy()], $type);
        $this->assertWritten('{"a":{"id":1,"name":"dummy"}}', ['a' => new ClassicDummy()], $type);

        $this->assertWritten('[{"id":1,"name":"dummy"}]', [1 => new ClassicDummy()], Type::nullable(Type::union(Type::list(Type::object(ClassicDummy::class)), Type::list(Type::int()))));
    }

    public function testWriteUnionOfClassAndSubclass()
    {
        $type = Type::union(Type::object(ClassicDummy::class), Type::object(ClassicDummyChild::class), Type::int());

        $this->assertWritten('{"child":true,"id":1,"name":"dummy"}', new ClassicDummyChild(), $type);
        $this->assertWritten('{"id":1,"name":"dummy"}', new ClassicDummy(), $type);
        $this->assertWritten('1', 1, $type);
    }

    public function testWriteUnionOfInterfaceAndImplementations()
    {
        $type = Type::union(Type::object(DummyInterface::class), Type::object(ClassicDummyChild::class), Type::enum(DummyBackedEnumWithInterface::class));

        $this->assertWritten('{"child":true,"id":1,"name":"dummy"}', new ClassicDummyChild(), $type);
        $this->assertWritten('"one"', DummyBackedEnumWithInterface::ONE, $type);
    }

    #[DataProvider('writeUnionOfTypesThatCannotBeToldApartDataProvider')]
    public function testWriteUnionOfTypesThatCannotBeToldApart(string $expectedJson, mixed $data, Type $type)
    {
        $this->assertWritten($expectedJson, $data, $type);
    }

    /**
     * @return iterable<array{0: string, 1: mixed, 2: Type}>
     */
    public static function writeUnionOfTypesThatCannotBeToldApartDataProvider(): iterable
    {
        $box = static fn (Type $type): Type => Type::generic(Type::object(DummyWithGenerics::class), $type);
        $boxed = static function (mixed ...$items): DummyWithGenerics {
            $dummy = new DummyWithGenerics();
            $dummy->dummies = $items;

            return $dummy;
        };

        $type = Type::union($box(Type::object(ClassicDummy::class)), $box(Type::object(DummyWithNameAttributes::class)));
        yield ['{"dummies":[{"id":1,"name":"dummy"}]}', $boxed(new ClassicDummy()), $type];
        yield ['{"dummies":[{"@id":1,"name":"dummy"}]}', $boxed(new DummyWithNameAttributes()), $type];
        yield ['{"dummies":[{"id":1,"name":"dummy"},{"@id":1,"name":"dummy"}]}', $boxed(new ClassicDummy(), new DummyWithNameAttributes()), $type];
        yield ['null', null, Type::nullable($type)];

        $type = Type::union($box($box(Type::object(ClassicDummy::class))), $box($box(Type::object(DummyWithNameAttributes::class))));
        yield ['{"dummies":[{"dummies":[{"@id":1,"name":"dummy"}]}]}', $boxed($boxed(new DummyWithNameAttributes())), $type];

        $type = Type::union($box(Type::int()), $box(Type::string()));
        yield ['{"dummies":[1,"a"]}', $boxed(1, 'a'), $type];

        yield ['{"dummies":[true]}', $boxed(true), Type::union($box(Type::true()), $box(Type::false()))];
        yield ['{"dummies":[false]}', $boxed(false), Type::union($box(Type::bool()), $box(Type::true()))];
        yield ['{"dummies":[1]}', $boxed(1), Type::union($box(Type::never()), $box(Type::int()))];
        yield ['{"dummies":[1]}', $boxed(1), Type::union($box(Type::void()), $box(Type::int()))];
        yield ['{"dummies":[{"id":1,"name":"dummy"}]}', $boxed(new ClassicDummy()), Type::union($box(Type::object()), $box(Type::object(ClassicDummy::class)))];
        yield ['{"dummies":[[]]}', $boxed([]), Type::union($box(Type::list(Type::int())), $box(Type::dict(Type::int())))];

        $inherited = new DummyWithInheritedGenerics();
        $inherited->extra = 'a';
        $inherited->dummies = [new DummyWithNameAttributes()];
        $type = Type::union(Type::generic(Type::object(DummyWithInheritedGenerics::class), Type::int(), Type::object(ClassicDummy::class)), Type::generic(Type::object(DummyWithInheritedGenerics::class), Type::string(), Type::object(DummyWithNameAttributes::class)));
        yield ['{"extra":"a","dummies":[{"@id":1,"name":"dummy"}]}', $inherited, $type];

        yield ['[true,false]', [true, false], Type::union(Type::list(Type::true()), Type::list(Type::false()))];
        yield ['[{"id":1,"name":"dummy"}]', [new ClassicDummy()], Type::union(Type::list(Type::object()), Type::list(Type::object(ClassicDummy::class)))];
        yield ['[1,{"id":1,"name":"dummy"}]', new \ArrayIterator([1, new ClassicDummy()]), Type::union(Type::iterable(Type::object(ClassicDummy::class), Type::int()), Type::iterable(Type::int(), Type::int()))];

        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::list(Type::int()));
        yield ['[1,{"id":1,"name":"dummy"}]', [1, new ClassicDummy()], $type];

        $type = Type::union(Type::dict(Type::object(ClassicDummy::class)), Type::dict(Type::int()));
        yield ['{"a":1,"b":{"id":1,"name":"dummy"}}', ['a' => 1, 'b' => new ClassicDummy()], $type];
        yield ['{}', [], $type];

        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::array(Type::object(DummyWithNameAttributes::class), Type::int()));
        yield ['[{"id":1,"name":"dummy"}]', [new ClassicDummy()], $type];
        yield ['[{"@id":1,"name":"dummy"}]', [new DummyWithNameAttributes()], $type];
        yield ['{"3":{"@id":1,"name":"dummy"}}', [3 => new DummyWithNameAttributes()], $type];

        $type = Type::union(Type::list(Type::object(ClassicDummy::class)), Type::list(Type::int()), Type::dict(Type::object(ClassicDummy::class)), Type::dict(Type::int()));
        yield ['[1,{"id":1,"name":"dummy"}]', [1, new ClassicDummy()], $type];
        yield ['{"a":1,"b":{"id":1,"name":"dummy"}}', ['a' => 1, 'b' => new ClassicDummy()], $type];
    }

    public function testWriteCollection()
    {
        $this->assertWritten(
            '{"0":{"id":1,"name":"dummy"},"1":{"id":1,"name":"dummy"}}',
            [new ClassicDummy(), new ClassicDummy()],
            Type::array(Type::object(ClassicDummy::class)),
        );

        $this->assertWritten(
            '[{"id":1,"name":"dummy"},{"id":1,"name":"dummy"}]',
            [new ClassicDummy(), new ClassicDummy()],
            Type::list(Type::object(ClassicDummy::class)),
        );

        $this->assertWritten(
            '{"0":{"id":1,"name":"dummy"},"1":{"id":1,"name":"dummy"}}',
            new \ArrayObject([new ClassicDummy(), new ClassicDummy()]),
            Type::iterable(Type::object(ClassicDummy::class)),
        );

        $this->assertWritten(
            '[{"id":1,"name":"dummy"},{"id":1,"name":"dummy"}]',
            new \ArrayObject([new ClassicDummy(), new ClassicDummy()]),
            Type::iterable(Type::object(ClassicDummy::class), Type::int()),
        );
    }

    public function testWriteIntKeyedArrayThatIsNotListAsObject()
    {
        $type = Type::array(Type::object(ClassicDummy::class), Type::int());
        $this->assertWritten('{"3":{"id":1,"name":"dummy"}}', [3 => new ClassicDummy()], $type);
        $this->assertWritten('[{"id":1,"name":"dummy"}]', [new ClassicDummy()], $type);
        $this->assertWritten('[]', [], $type);
        $this->assertWritten('[{"id":1,"name":"dummy"}]', new \ArrayObject([3 => new ClassicDummy()]), $type);
        $this->assertWritten('{"3":{"id":1,"name":"dummy"}}', [3 => new ClassicDummy()], Type::nullable($type));
        $this->assertWritten('{"3":{"a":1}}', [3 => ['a' => 1]], Type::array(Type::dict(Type::int()), Type::int()));
        $this->assertWritten('{"3":1}', [3 => 1], Type::array(Type::union(Type::int(), Type::object(ClassicDummy::class)), Type::int()));
        $this->assertWritten('{"1":{"3":{"id":1,"name":"dummy"}}}', [1 => [3 => new ClassicDummy()]], Type::array($type, Type::int()));

        $unionType = Type::union($type, Type::dict(Type::object(ClassicDummy::class)));
        $this->assertWritten('{"3":{"id":1,"name":"dummy"}}', [3 => new ClassicDummy()], $unionType);
        $this->assertWritten('[{"id":1,"name":"dummy"}]', [new ClassicDummy()], $unionType);

        $type = Type::iterable(Type::object(ClassicDummy::class), Type::int());
        $this->assertWritten('{"3":{"id":1,"name":"dummy"}}', [3 => new ClassicDummy()], $type);
        $this->assertWritten('[{"id":1,"name":"dummy"}]', new \ArrayObject([3 => new ClassicDummy()]), $type);

        $this->assertWritten('[{"id":1,"name":"dummy"}]', [3 => new ClassicDummy()], Type::list(Type::object(ClassicDummy::class)));
    }

    public function testWriteScalarIterable()
    {
        $this->assertWritten('["foo","bar"]', ['foo', 'bar'], Type::iterable(Type::string()));
        $this->assertWritten('[]', [], Type::iterable(Type::string()));
        $this->assertWritten('{"a":"foo","b":"bar"}', ['a' => 'foo', 'b' => 'bar'], Type::iterable(Type::string()));

        $this->assertWritten(
            '{"0":"foo","1":"bar"}',
            (static function () {
                yield 'foo';
                yield 'bar';
            })(),
            Type::iterable(Type::string()),
        );

        $this->assertWritten(
            '["foo","bar"]',
            (static function () {
                yield 'foo';
                yield 'bar';
            })(),
            Type::iterable(Type::string(), Type::int()),
        );

        $this->assertWritten(
            '{"a":1,"b":2}',
            new \ArrayIterator(['a' => 1, 'b' => 2]),
            Type::iterable(Type::int(), Type::string()),
        );

        $this->assertWritten(
            '["foo","bar"]',
            new \ArrayObject(['foo', 'bar']),
            Type::collection(Type::object(\ArrayObject::class), Type::string(), Type::int()),
        );

        $this->assertWritten(
            '[["foo","bar"],["baz"]]',
            [
                (static function () {
                    yield 'foo';
                    yield 'bar';
                })(),
                (static function () {
                    yield 'baz';
                })(),
            ],
            Type::list(Type::iterable(Type::string(), Type::int())),
        );
    }

    public function testWriteObjectWithQuotedStreamedNameAndValueTransformerId()
    {
        $this->assertWritten('{"it\'s \\\\\' quoted":1,"transformed":"20"}', new DummyWithQuotes(), Type::object(DummyWithQuotes::class), ['scale' => 1], ["double'it" => new DoubleIntAndCastToStringValueTransformer()]);
    }

    public function testWriteTypeWithUnsupportedCharacters()
    {
        $type = Type::arrayShape(['foo*/bar' => Type::int()]);

        $this->assertWritten('{"foo*/bar":1}', ['foo*/bar' => 1], $type);
    }

    public function testWriteNestedCollection()
    {
        $dummyWithArray1 = new DummyWithArray();
        $dummyWithArray1->dummies = [new ClassicDummy()];
        $dummyWithArray1->customProperty = 'customProperty1';

        $dummyWithArray2 = new DummyWithArray();
        $dummyWithArray2->dummies = [new ClassicDummy()];
        $dummyWithArray2->customProperty = 'customProperty2';

        $this->assertWritten(
            '[{"dummies":{"0":{"id":1,"name":"dummy"}},"customProperty":"customProperty1"},{"dummies":{"0":{"id":1,"name":"dummy"}},"customProperty":"customProperty2"}]',
            [$dummyWithArray1, $dummyWithArray2],
            Type::list(Type::object(DummyWithArray::class)),
        );

        $dummyWithNestedArray1 = new DummyWithNestedArray();
        $dummyWithNestedArray1->dummies = [$dummyWithArray1];
        $dummyWithNestedArray1->stringProperty = 'stringProperty1';

        $dummyWithNestedArray2 = new DummyWithNestedArray();
        $dummyWithNestedArray2->dummies = [$dummyWithArray2];
        $dummyWithNestedArray2->stringProperty = 'stringProperty2';

        $this->assertWritten(
            '[{"dummies":{"0":{"dummies":{"0":{"id":1,"name":"dummy"}},"customProperty":"customProperty1"}},"stringProperty":"stringProperty1"},{"dummies":{"0":{"dummies":{"0":{"id":1,"name":"dummy"}},"customProperty":"customProperty2"}},"stringProperty":"stringProperty2"}]',
            [$dummyWithNestedArray1, $dummyWithNestedArray2],
            Type::list(Type::object(DummyWithNestedArray::class)),
        );

        $dummyWithList1 = new DummyWithList();
        $dummyWithList1->dummies = [new ClassicDummy()];
        $dummyWithList1->customProperty = 'customProperty1';

        $dummyWithList2 = new DummyWithList();
        $dummyWithList2->dummies = [new ClassicDummy()];
        $dummyWithList2->customProperty = 'customProperty2';

        $this->assertWritten(
            '[{"dummies":[{"id":1,"name":"dummy"}],"customProperty":"customProperty1"},{"dummies":[{"id":1,"name":"dummy"}],"customProperty":"customProperty2"}]',
            [$dummyWithList1, $dummyWithList2],
            Type::list(Type::object(DummyWithList::class)),
        );

        $dummyWithNestedList1 = new DummyWithNestedList();
        $dummyWithNestedList1->dummies = [$dummyWithList1];
        $dummyWithNestedList1->stringProperty = 'stringProperty1';

        $dummyWithNestedList2 = new DummyWithNestedList();
        $dummyWithNestedList2->dummies = [$dummyWithList2];
        $dummyWithNestedList2->stringProperty = 'stringProperty2';

        $this->assertWritten(
            '[{"dummies":[{"dummies":[{"id":1,"name":"dummy"}],"customProperty":"customProperty1"}],"stringProperty":"stringProperty1"},{"dummies":[{"dummies":[{"id":1,"name":"dummy"}],"customProperty":"customProperty2"}],"stringProperty":"stringProperty2"}]',
            [$dummyWithNestedList1, $dummyWithNestedList2],
            Type::list(Type::object(DummyWithNestedList::class)),
        );
    }

    public function testWriteObject()
    {
        $dummy = new ClassicDummy();
        $dummy->id = 10;
        $dummy->name = 'dummy name';

        $this->assertWritten('{"id":10,"name":"dummy name"}', $dummy, Type::object(ClassicDummy::class));
    }

    public function testWriteObjectWithStaticProperty()
    {
        $this->assertWritten('{"id":1}', new DummyWithStaticProperty(), Type::object(DummyWithStaticProperty::class));
    }

    public function testWriteObjectWithVirtualProperties()
    {
        $this->assertWritten('{"name":"Alice","upperName":"ALICE"}', new DummyWithVirtualProperties(), Type::object(DummyWithVirtualProperties::class));
    }

    public function testWriteVirtualPropertiesSharingStreamedName()
    {
        $this->assertWritten('{"name":"Alice","displayName":"ALICE"}', new DummyWithVirtualPropertiesSharingStreamedName(), Type::object(DummyWithVirtualPropertiesSharingStreamedName::class));
    }

    public function testWriteArrayShapeWithDifferentTypes()
    {
        $dummy = new DummyWithNameAttributes();
        $dummy->id = 10;
        $dummy->name = 'dummy name';

        $this->assertWritten(
            '{"dummy":{"@id":10,"name":"dummy name"},"date":"2024-11-20T00:00:00+00:00","extra":{"foo":"bar"},"scores":{}}',
            ['dummy' => $dummy, 'date' => new \DateTimeImmutable('2024-11-20T00:00:00+00:00'), 'extra' => ['foo' => 'bar'], 'scores' => []],
            Type::arrayShape(['dummy' => Type::object(DummyWithNameAttributes::class), 'date' => Type::object(\DateTimeImmutable::class), 'extra' => Type::mixed(), 'scores' => Type::dict(Type::int())]),
        );

        $this->assertWritten(
            '[{"@id":10,"name":"dummy name"},{"foo":"bar"}]',
            [$dummy, ['foo' => 'bar']],
            Type::arrayShape([Type::object(DummyWithNameAttributes::class), Type::mixed()]),
        );

        // a value that doesn't have the type of its key is written like the "mixed" ones
        $this->assertWritten(
            '{"dummy":{"foo":"bar"},"extra":1}',
            ['dummy' => ['foo' => 'bar'], 'extra' => 1],
            Type::arrayShape(['dummy' => Type::nullable(Type::object(DummyWithNameAttributes::class)), 'extra' => Type::mixed()]),
        );
    }

    public function testWriteArrayShapeWithDifferentCollections()
    {
        $dummy = new DummyWithNameAttributes();
        $dummy->id = 10;
        $dummy->name = 'dummy name';

        $this->assertWritten(
            '{"first":{"1":5,"foo":"bar"},"second":{"dummy":{"@id":10,"name":"dummy name"}}}',
            ['first' => [1 => 5, 'foo' => 'bar'], 'second' => ['dummy' => $dummy]],
            Type::arrayShape(['first' => Type::arrayShape([1 => Type::int(), 'foo' => Type::string()]), 'second' => Type::arrayShape(['dummy' => Type::object(DummyWithNameAttributes::class)])]),
        );
    }

    public function testWriteObjectWithGenerics()
    {
        $nestedDummy = new DummyWithNameAttributes();
        $nestedDummy->id = 10;
        $nestedDummy->name = 'dummy name';

        $dummy = new DummyWithGenerics();
        $dummy->dummies = [$nestedDummy];

        $this->assertWritten('{"dummies":[{"id":10,"name":"dummy name"}]}', $dummy, Type::generic(Type::object(DummyWithGenerics::class), Type::object(ClassicDummy::class)));
    }

    public function testWriteGenericObjectWithoutTypeArguments()
    {
        $nestedDummy = new DummyWithNameAttributes();
        $nestedDummy->id = 10;
        $nestedDummy->name = 'dummy name';

        $dummy = new DummyWithBoundGenerics();
        $dummy->dummies = [$nestedDummy];

        $this->assertWritten('{"dummies":[{"id":10,"name":"dummy name"}]}', $dummy, Type::object(DummyWithBoundGenerics::class));
        $this->assertWritten('{"dummies":[{"id":10,"name":"dummy name"}]}', $dummy, Type::nullable(Type::object(DummyWithBoundGenerics::class)));
    }

    public function testWriteObjectWithConcreteInheritedGenerics()
    {
        $nestedDummy = new DummyWithNameAttributes();
        $nestedDummy->id = 10;
        $nestedDummy->name = 'dummy name';

        $dummy = new DummyWithConcreteInheritedGenerics();
        $dummy->extra = 1;
        $dummy->dummies = [$nestedDummy];

        $this->assertWritten('{"extra":1,"dummies":[{"id":10,"name":"dummy name"}]}', $dummy, Type::object(DummyWithConcreteInheritedGenerics::class));
    }

    public function testWriteObjectWithNestedGenerics()
    {
        $generic = static function (object ...$dummies): DummyWithGenerics {
            $dummy = new DummyWithGenerics();
            $dummy->dummies = $dummies;

            return $dummy;
        };

        $dummy = new DummyWithNestedGenerics();
        $dummy->dummies = $generic(new ClassicDummy());
        $dummy->dummiesList = [$generic(new ClassicDummy())];
        $dummy->nullableDummies = $generic(new ClassicDummy());
        $dummy->nestedDummies = $generic($generic(new ClassicDummy()));
        $dummy->namedDummies = $generic(new DummyWithNameAttributes());

        $this->assertWritten('{"dummies":{"dummies":[{"id":1,"name":"dummy"}]},"dummiesList":[{"dummies":[{"id":1,"name":"dummy"}]}],"nullableDummies":{"dummies":[{"id":1,"name":"dummy"}]},"nestedDummies":{"dummies":[{"dummies":[{"id":1,"name":"dummy"}]}]},"namedDummies":{"dummies":[{"@id":1,"name":"dummy"}]}}', $dummy, Type::object(DummyWithNestedGenerics::class));
    }

    public function testWriteObjectWithStreamedName()
    {
        $dummy = new DummyWithNameAttributes();
        $dummy->id = 10;
        $dummy->name = 'dummy name';

        $this->assertWritten('{"@id":10,"name":"dummy name"}', $dummy, Type::object(DummyWithNameAttributes::class));
    }

    public function testWriteObjectWithNumericStreamedNames()
    {
        $this->assertWritten('{"0":1,"1":2,"12":"three"}', new DummyWithNumericStreamedNames(), Type::object(DummyWithNumericStreamedNames::class));
    }

    public function testWriteObjectWithValueTransformer()
    {
        $dummy = new DummyWithValueTransformerAttributes();
        $dummy->id = 10;
        $dummy->active = true;

        $this->assertWritten(
            '{"id":"20","active":"true","name":"dummy","range":"10..20"}',
            $dummy,
            Type::object(DummyWithValueTransformerAttributes::class),
            options: ['scale' => 1],
            transformers: [
                BooleanToStringValueTransformer::class => new BooleanToStringValueTransformer(),
                DoubleIntAndCastToStringValueTransformer::class => new DoubleIntAndCastToStringValueTransformer(),
            ],
        );
    }

    public function testValueTransformerHasAccessToCurrentObject()
    {
        $dummy = new DummyWithValueTransformerAttributes();
        $dummy->id = 10;
        $dummy->active = true;

        $this->assertWritten(
            '{"id":"20","active":"true","name":"dummy","range":"10..20"}',
            $dummy,
            Type::object(DummyWithValueTransformerAttributes::class),
            options: ['scale' => 1],
            transformers: [
                BooleanToStringValueTransformer::class => new class($this) implements PropertyValueTransformerInterface {
                    public function __construct(
                        private JsonStreamWriterTest $test,
                    ) {
                    }

                    public function transform(mixed $value, array $options = []): mixed
                    {
                        $this->test->assertArrayHasKey('_current_object', $options);
                        $this->test->assertInstanceof(DummyWithValueTransformerAttributes::class, $options['_current_object']);

                        return (new BooleanToStringValueTransformer())->transform($value, $options);
                    }

                    public static function getStreamValueType(): Type
                    {
                        return BooleanToStringValueTransformer::getStreamValueType();
                    }
                },
                DoubleIntAndCastToStringValueTransformer::class => new DoubleIntAndCastToStringValueTransformer(),
            ],
        );
    }

    public function testWriteObjectWithValueObject()
    {
        $dummy = new DummyWithValueObjects();
        $dummy->height = new Height(10, 'm');
        $dummy->nullableHeight = new Height(10, 'dm');
        $dummy->unionHeight = new Height(10, 'cm');

        $this->assertWritten(
            '{"height":"10 m","nullableHeight":"10 dm","unionHeight":"10 cm"}',
            $dummy,
            Type::object(DummyWithValueObjects::class),
            transformers: [
                Height::class => new HeightValueObjectTransformer(),
            ],
        );

        $dummy->nullableHeight = null;
        $dummy->unionHeight = 10;

        $this->assertWritten(
            '{"height":"10 m","unionHeight":10}',
            $dummy,
            Type::object(DummyWithValueObjects::class),
            transformers: [
                Height::class => new HeightValueObjectTransformer(),
            ],
        );
    }

    public function testWriteObjectWithPhpDoc()
    {
        $dummy = new DummyWithPhpDoc();
        $dummy->arrayOfDummies = ['key' => new DummyWithNameAttributes()];

        $this->assertWritten('{"arrayOfDummies":{"key":{"@id":1,"name":"dummy"}},"array":[]}', $dummy, Type::object(DummyWithPhpDoc::class));
    }

    public function testWriteObjectWithNullableRepeatedObjects()
    {
        $dummy = new DummyWithNullableRepeatedDummies();
        $dummy->first = new ClassicDummy();
        $dummy->second = new ClassicDummy();
        $dummy->second->id = 2;

        $this->assertWritten('{"first":{"id":1,"name":"dummy"},"second":{"id":2,"name":"dummy"}}', $dummy, Type::object(DummyWithNullableRepeatedDummies::class));

        $dummy->first = null;
        $this->assertWritten('{"first":null,"second":{"id":2,"name":"dummy"}}', $dummy, Type::object(DummyWithNullableRepeatedDummies::class), ['include_null_properties' => true]);

        $dummy->first = new ClassicDummy();
        $dummy->second = null;
        $this->assertWritten('{"first":{"id":1,"name":"dummy"}}', $dummy, Type::object(DummyWithNullableRepeatedDummies::class));
    }

    public function testWriteObjectWithNullableProperties()
    {
        $dummy = new DummyWithNullableProperties();

        $this->assertWritten('{}', $dummy, Type::object(DummyWithNullableProperties::class));

        $dummy->name = 'name';

        $this->assertWritten('{"name":"name"}', $dummy, Type::object(DummyWithNullableProperties::class));
        $this->assertWritten('{"name":"name","enum":null}', $dummy, Type::object(DummyWithNullableProperties::class), options: ['include_null_properties' => true]);

        $dummy->name = null;
        $dummy->enum = DummyBackedEnum::ONE;

        $this->assertWritten('{"enum":1}', $dummy, Type::object(DummyWithNullableProperties::class));
        $this->assertWritten('{"name":null,"enum":1}', $dummy, Type::object(DummyWithNullableProperties::class), options: ['include_null_properties' => true]);
    }

    public function testWriteObjectWithMixedNullableProperties()
    {
        $dummy = new DummyWithMixedNullableProperties();
        $type = Type::object(DummyWithMixedNullableProperties::class);

        $this->assertWritten('{"id":1}', $dummy, $type);
        $this->assertWritten('{"first":null,"id":1,"last":null}', $dummy, $type, ['include_null_properties' => true]);

        $dummy->first = 'first';

        $this->assertWritten('{"first":"first","id":1}', $dummy, $type);
        $this->assertWritten('{"first":"first","id":1,"last":null}', $dummy, $type, ['include_null_properties' => true]);

        $dummy->first = null;
        $dummy->last = 'last';

        $this->assertWritten('{"id":1,"last":"last"}', $dummy, $type);
        $this->assertWritten('{"first":null,"id":1,"last":"last"}', $dummy, $type, ['include_null_properties' => true]);

        $dummy->first = 'first';

        $this->assertWritten('{"first":"first","id":1,"last":"last"}', $dummy, $type);
    }

    public function testWriteInBoundedChunks()
    {
        $dummies = [];
        for ($i = 0; $i < 10_000; ++$i) {
            $dummy = new ClassicDummy();
            $dummy->id = $i;
            $dummies[] = $dummy;
        }

        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $chunks = iterator_to_array($writer->write($dummies, Type::list(Type::object(ClassicDummy::class))), false);

        $this->assertSame(json_encode($dummies), implode('', $chunks));
        $this->assertLessThan(\count($dummies) / 100, \count($chunks));

        $itemMaxLength = \strlen(json_encode(end($dummies))) + 1;
        foreach (\array_slice($chunks, 0, -1) as $chunk) {
            $this->assertGreaterThanOrEqual(8192, \strlen($chunk));
            $this->assertLessThan(8192 + $itemMaxLength, \strlen($chunk));
        }
    }

    public function testWriteRecursiveObjectInBoundedChunks()
    {
        $dummy = new SelfReferencingDummyList();
        $current = $dummy;
        for ($i = 0; $i < 3; ++$i) {
            $current->items = ['a' => new SelfReferencingDummyList(), 'b' => $next = new SelfReferencingDummyList()];
            $current = $next;
        }

        for ($i = 0; $i < 10_000; ++$i) {
            $current->items["item$i"] = new SelfReferencingDummyList();
        }

        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $chunks = iterator_to_array($writer->write($dummy, Type::object(SelfReferencingDummyList::class)), false);

        $this->assertSame(json_encode($dummy, \JSON_FORCE_OBJECT), implode('', $chunks));
        $this->assertLessThan(10_000 / 100, \count($chunks));

        foreach (\array_slice($chunks, 0, -1) as $chunk) {
            $this->assertGreaterThanOrEqual(8192, \strlen($chunk));
        }
    }

    public function testWriteObjectWithDateTimes()
    {
        $dummy = new DummyWithDateTimes();
        $dummy->interface = new \DateTimeImmutable('2024-11-20');
        $dummy->immutable = new \DateTimeImmutable('2025-11-20');
        $dummy->union = new \DateTimeImmutable('2026-11-20');

        $this->assertWritten(
            '{"interface":"2024-11-20","immutable":"2025-11-20","union":"2026-11-20"}',
            $dummy,
            Type::object(DummyWithDateTimes::class),
            options: [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d'],
        );

        $dummy->union = 10;

        $this->assertWritten(
            '{"interface":"2024-11-20","immutable":"2025-11-20","union":10}',
            $dummy,
            Type::object(DummyWithDateTimes::class),
            options: [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d'],
        );
    }

    public function testWriteObjectWithDateIntervals()
    {
        $dummy = new DummyWithDateIntervals();
        $dummy->interval = new \DateInterval('P2Y6M1DT12H30M5S');

        $this->assertWritten(
            '{"interval":"P2Y6M1DT12H30M5S"}',
            $dummy,
            Type::object(DummyWithDateIntervals::class),
            options: [DateIntervalValueObjectTransformer::FORMAT_KEY => 'P%yY%mM%dDT%hH%iM%sS'],
        );
    }

    public function testWriteObjectWithDateTimeZones()
    {
        $dummy = new DummyWithDateTimeZones();
        $dummy->timezone = new \DateTimeZone('Asia/Tokyo');

        $this->assertWritten(
            '{"timezone":"Asia/Tokyo"}',
            $dummy,
            Type::object(DummyWithDateTimeZones::class),
        );
    }

    #[RequiresPhpExtension('bcmath')]
    public function testWriteObjectWithBcMathNumber()
    {
        $dummy = new DummyWithBcMathNumber();
        $dummy->number = new \BcMath\Number('3.14');

        $this->assertWritten('{"number":"3.14"}', $dummy, Type::object(DummyWithBcMathNumber::class));
    }

    #[RequiresPhpExtension('gmp')]
    public function testWriteObjectWithGmpNumber()
    {
        $dummy = new DummyWithGmpNumber();
        $dummy->gmp = new \GMP('99999999999999999999');

        $this->assertWritten('{"gmp":"99999999999999999999"}', $dummy, Type::object(DummyWithGmpNumber::class));
    }

    public function testWriteObjectWithUids()
    {
        $dummy = new DummyWithUids();
        $dummy->uuid = Uuid::fromString('a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40');
        $dummy->uuidV7 = UuidV7::fromString('018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b');
        $dummy->ulid = Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $this->assertWritten('{"uuid":"a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40","uuidV7":"018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b","ulid":"01ARZ3NDEKTSV4RRFFQ69G5FAV"}', $dummy, Type::object(DummyWithUids::class));
    }

    public function testWriteObjectWithUidsUsingFormat()
    {
        $dummy = new DummyWithUids();
        $dummy->uuid = Uuid::fromString('a7613e0a-5986-4f29-b3f8-3b6f8e5e6b40');
        $dummy->uuidV7 = UuidV7::fromString('018f7a5e-3c1e-7a4e-8b1a-2c3d4e5f6a7b');
        $dummy->ulid = Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $this->assertWritten(
            \sprintf('{"uuid":"%s","uuidV7":"%s","ulid":"%s"}', $dummy->uuid->toBase32(), $dummy->uuidV7->toBase32(), $dummy->ulid->toBase32()),
            $dummy,
            Type::object(DummyWithUids::class),
            options: [UuidValueObjectTransformer::FORMAT_KEY => UuidValueObjectTransformer::FORMAT_BASE32],
        );
    }

    public function testWriteObjectWithDollarNamedProperties()
    {
        $this->assertWritten('{"$foo":true,"{$foo->bar}":true}', new DummyWithDollarNamedProperties(), Type::object(DummyWithDollarNamedProperties::class));
    }

    public function testWriteObjectWithSyntheticProperty()
    {
        $writer = new JsonStreamWriter(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamWritersDir);

        $this->assertSame('{"synthetic":true}', (string) $writer->write(new DummyWithSyntheticProperties(), Type::object(DummyWithSyntheticProperties::class)));
    }

    public function testWriteSelfReferencingWithOtherDummy()
    {
        $dummy = new DummyWithSelfReferencingDummy();
        $dummy->otherDummy = new ClassicDummy();
        $dummy->selfReferencing = new SelfReferencingDummyWithOtherDummy();
        $dummy->selfReferencing->otherDummy = new ClassicDummy();
        $dummy->selfReferencing->self = new SelfReferencingDummyWithOtherDummy();
        $dummy->selfReferencing->self->otherDummy = new ClassicDummy();

        $this->assertWritten(
            '{"otherDummy":{"id":1,"name":"dummy"},"selfReferencing":{"otherDummy":{"id":1,"name":"dummy"},"self":{"otherDummy":{"id":1,"name":"dummy"}}}}',
            $dummy,
            Type::object(DummyWithSelfReferencingDummy::class),
        );
    }

    public function testWriteNestedSelfList()
    {
        $dummy = new SelfReferencingDummyList();
        $dummy->items = [new SelfReferencingDummyList(), new SelfReferencingDummyList(), new SelfReferencingDummyList()];

        $this->assertWritten(
            '{"items":{"0":{"items":{}},"1":{"items":{}},"2":{"items":{}}}}',
            $dummy,
            Type::object(SelfReferencingDummyList::class)
        );

        $dummy = new DummyWithNestedListDummies();
        $dummy->dummies = [new DummyWithNestedListDummies(), new DummyWithNestedListDummies(), new DummyWithNestedListDummies()];

        $this->assertWritten(
            '{"dummies":{"0":{"dummies":{}},"1":{"dummies":{}},"2":{"dummies":{}}}}',
            $dummy,
            Type::object(DummyWithNestedListDummies::class)
        );
    }

    public function testWriteNestedSelfDict()
    {
        $dummy = new SelfReferencingDummyDict();
        $dummy->items = [
            'first' => new SelfReferencingDummyDict(),
            'second' => new SelfReferencingDummyDict(),
            'third' => new SelfReferencingDummyDict(),
        ];

        $this->assertWritten(
            '{"items":{"first":{"items":{}},"second":{"items":{}},"third":{"items":{}}}}',
            $dummy,
            Type::object(SelfReferencingDummyDict::class)
        );

        $dummy = new DummyWithNestedDictDummies();
        $dummy->dummies = [
            'first' => new DummyWithNestedDictDummies(),
            'second' => new DummyWithNestedDictDummies(),
            'third' => new DummyWithNestedDictDummies(),
        ];

        $this->assertWritten(
            '{"dummies":{"first":{"dummies":{}},"second":{"dummies":{}},"third":{"dummies":{}}}}',
            $dummy,
            Type::object(DummyWithNestedDictDummies::class)
        );
    }

    public function testWriteSelfReferencingObjectWithConsecutiveContainerValues()
    {
        $dummy = new SelfReferencingDummyWithCollections();
        $dummy->mixed = [1];
        $dummy->otherMixed = ['k' => 2];
        $dummy->self = new SelfReferencingDummyWithCollections();
        $dummy->self->mixed = [3];
        $dummy->self->otherMixed = ['k' => 4];

        $this->assertWritten(
            '{"self":{"mixed":[3],"otherMixed":{"k":4}},"mixed":[1],"otherMixed":{"k":2}}',
            $dummy,
            Type::object(SelfReferencingDummyWithCollections::class),
        );
    }

    public function testWriteNestedSelfListAtMaxDepth()
    {
        $dummy = new SelfReferencingDummyList();
        for ($i = 0; $i < 255; ++$i) {
            $tmp = new SelfReferencingDummyList();
            $tmp->items = [$dummy];
            $dummy = $tmp;
        }

        $this->assertWritten(
            str_repeat('{"items":{"0":', 255).'{"items":{}}'.str_repeat('}}', 255),
            $dummy,
            Type::object(SelfReferencingDummyList::class),
        );
    }

    #[DataProvider('writeSelfReferencingDummyWithCollectionsAtMaxDepthDataProvider')]
    public function testWriteSelfReferencingDummyWithCollectionsAtMaxDepth(SelfReferencingDummyWithCollections $data)
    {
        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $json = (string) $writer->write($data, Type::object(SelfReferencingDummyWithCollections::class));

        $depth = $maxDepth = 0;
        foreach (str_split($json) as $char) {
            match ($char) {
                '{', '[' => $maxDepth = max($maxDepth, ++$depth),
                '}', ']' => --$depth,
                default => null,
            };
        }

        $this->assertSame(512, $maxDepth);
    }

    /**
     * @return iterable<string, array{0: SelfReferencingDummyWithCollections}>
     */
    public static function writeSelfReferencingDummyWithCollectionsAtMaxDepthDataProvider(): iterable
    {
        yield from self::selfReferencingDummiesWithCollections(512);
        yield 'scalar in mixed' => [self::selfReferencingDummyWithCollectionsChain(512, static fn ($d) => $d->mixed = 1)];
    }

    #[DataProvider('throwWhenMaxDepthIsReachedDataProvider')]
    public function testThrowWhenMaxDepthIsReached(Type $type, mixed $data)
    {
        $writer = JsonStreamWriter::create(streamWritersDir: $this->streamWritersDir);

        $this->expectException(NotEncodableValueException::class);
        $this->expectExceptionMessage('Maximum stack depth exceeded');

        (string) $writer->write($data, $type);
    }

    /**
     * @return iterable<array{0: Type, 1: mixed}>
     */
    public static function throwWhenMaxDepthIsReachedDataProvider(): iterable
    {
        $dummy = new SelfReferencingDummy();
        for ($i = 0; $i < 512; ++$i) {
            $tmp = new SelfReferencingDummy();
            $tmp->self = $dummy;
            $dummy = $tmp;
        }

        yield [Type::object(SelfReferencingDummy::class), $dummy];

        $dummy = new SelfReferencingDummy();
        for ($i = 0; $i < 511; ++$i) {
            $tmp = new SelfReferencingDummy();
            $tmp->self = $dummy;
            $dummy = $tmp;
        }

        yield [Type::list(Type::object(SelfReferencingDummy::class)), [$dummy]];
        yield [Type::dict(Type::object(SelfReferencingDummy::class)), ['k' => $dummy]];

        $dummy = new SelfReferencingDummyList();
        for ($i = 0; $i < 256; ++$i) {
            $tmp = new SelfReferencingDummyList();
            $tmp->items = [$dummy];
            $dummy = $tmp;
        }

        yield [Type::object(SelfReferencingDummyList::class), $dummy];

        $dummy = new SelfReferencingDummyDict();
        for ($i = 0; $i < 256; ++$i) {
            $tmp = new SelfReferencingDummyDict();
            $tmp->items = ['k' => $dummy];
            $dummy = $tmp;
        }

        yield [Type::object(SelfReferencingDummyDict::class), $dummy];

        foreach (self::selfReferencingDummiesWithCollections(513) as [$dummy]) {
            yield [Type::object(SelfReferencingDummyWithCollections::class), $dummy];
        }
    }

    public function testThrowWhenEncodeError()
    {
        $writer = JsonStreamWriter::create([], $this->streamWritersDir);

        try {
            (string) $writer->write(\INF, Type::int());
        } catch (NotEncodableValueException $e) {
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
            $this->assertSame(\JSON_ERROR_INF_OR_NAN, $e->getPrevious()->getCode());
            $this->assertSame('Inf and NaN cannot be JSON encoded', $e->getPrevious()->getMessage());
            $this->assertSame('Cannot encode "int" to JSON: '.$e->getPrevious()->getMessage(), $e->getMessage());

            return;
        }

        $this->fail('An encoding exception should have been thrown.');
    }

    #[DataProvider('throwWhenEncodeErrorWithSpecialCharactersInTypeDataProvider')]
    public function testThrowWhenEncodeErrorWithSpecialCharactersInType(string $key)
    {
        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $type = Type::arrayShape([$key => Type::float()]);

        try {
            (string) $writer->write([$key => \INF], $type);
        } catch (NotEncodableValueException $e) {
            $this->assertSame('Cannot encode "'.$type.'" to JSON: Inf and NaN cannot be JSON encoded', $e->getMessage());

            return;
        }

        $this->fail('An encoding exception should have been thrown.');
    }

    public function testPreserveEncodingError()
    {
        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $exception = new \JsonException('Encoding failed: "%s".');
        $data = new class($exception) implements \JsonSerializable {
            public function __construct(private \JsonException $exception)
            {
            }

            public function jsonSerialize(): mixed
            {
                throw $this->exception;
            }
        };

        try {
            (string) $writer->write($data, Type::mixed());
        } catch (NotEncodableValueException $e) {
            $this->assertSame($exception, $e->getPrevious());
            $this->assertSame('Cannot encode "mixed" to JSON: Encoding failed: "%s".', $e->getMessage());

            return;
        }

        $this->fail('An encoding exception should have been thrown.');
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function throwWhenEncodeErrorWithSpecialCharactersInTypeDataProvider(): iterable
    {
        yield ['a"b'];
        yield ['{$e->getLine()}'];
        yield ["a'b\\c"];
    }

    public function testCreateStreamWriterFile()
    {
        $writer = JsonStreamWriter::create(streamWritersDir: $this->streamWritersDir);

        $writer->write(true, Type::bool());

        $this->assertFileExists($this->streamWritersDir);
        $this->assertCount(1, glob($this->streamWritersDir.'/*'));
    }

    public function testWriteAfterStreamWriterFileIsDeleted()
    {
        $writer = JsonStreamWriter::create([], $this->streamWritersDir);
        $this->assertSame('true', (string) $writer->write(true, Type::bool()));

        array_map('unlink', glob($this->streamWritersDir.'/*'));

        $this->assertSame('true', (string) $writer->write(true, Type::bool()));
    }

    public function testCheckStreamWriterFreshnessOncePerPath()
    {
        $cacheFactory = $this->createMock(ConfigCacheFactoryInterface::class);
        $cacheFactory->expects($this->exactly(3))->method('cache')->willReturnCallback(static fn (string $file, callable $callback): ConfigCacheInterface => (new ConfigCacheFactory(true))->cache($file, $callback));

        $writer = new JsonStreamWriter(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamWritersDir, $cacheFactory);

        $this->assertSame('true', (string) $writer->write(true, Type::bool()));
        $this->assertSame('true', (string) $writer->write(true, Type::bool()));
        $this->assertSame('true', (string) $writer->write(true, Type::bool(), ['cache_variant' => 'other']));
        $this->assertSame('true', (string) $writer->write(true, Type::bool(), ['cache_variant' => 'other']));
        $this->assertSame('1', (string) $writer->write(1, Type::int()));
        $this->assertSame('1', (string) $writer->write(1, Type::int()));
    }

    public function testGenerateStreamWriterAgainWhenItCouldNotBeLoaded()
    {
        $calls = 0;
        $cacheFactory = $this->createStub(ConfigCacheFactoryInterface::class);
        $cacheFactory->method('cache')->willReturnCallback(function (string $file, callable $callback) use (&$calls): ConfigCacheInterface {
            return 1 === ++$calls ? $this->createStub(ConfigCacheInterface::class) : (new ConfigCacheFactory(true))->cache($file, $callback);
        });

        $writer = new JsonStreamWriter(new Container(), new SyntheticPropertyMetadataLoader(), $this->streamWritersDir, $cacheFactory);

        set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message, 0, $type));

        try {
            try {
                $writer->write(true, Type::bool());
                $this->fail('The stream writer should not have been loaded.');
            } catch (\ErrorException) {
            }

            $this->assertSame('true', (string) $writer->write(true, Type::bool()));
        } finally {
            restore_error_handler();
        }
    }

    public function testCreateStreamWriterFileOnlyIfNotExists()
    {
        $writer = JsonStreamWriter::create(streamWritersDir: $this->streamWritersDir);

        if (!file_exists($this->streamWritersDir)) {
            mkdir($this->streamWritersDir, recursive: true);
        }

        file_put_contents(
            \sprintf('%s%s%s.json.php', $this->streamWritersDir, \DIRECTORY_SEPARATOR, hash('xxh128', StreamerDumper::FORMAT_VERSION.Type::bool())),
            '<?php return static function ($data): \Traversable { yield "CACHED"; };'
        );

        $this->assertSame('CACHED', (string) $writer->write(true, Type::bool()));
    }

    public function testIgnoreStreamWritersGeneratedByPreviousVersions()
    {
        mkdir($this->streamWritersDir, recursive: true);

        file_put_contents(
            \sprintf('%s%s%s.json.php', $this->streamWritersDir, \DIRECTORY_SEPARATOR, hash('xxh128', (string) Type::bool())),
            '<?php return static function ($data): \Traversable { yield "STALE"; };'
        );

        $this->assertWritten('true', true, Type::bool());
    }

    /**
     * @param class-string $className
     */
    #[DataProvider('throwWhenTypesCannotBeResolvedDataProvider')]
    public function testThrowWhenTypesCannotBeResolvedOnWrite(string $className, string $message)
    {
        $this->expectException(ExceptionInterface::class);
        $this->expectExceptionMessage($message);

        (string) JsonStreamWriter::create([], $this->streamWritersDir)->write(new $className(), Type::object($className));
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

    /**
     * @param array<string, mixed>                                                             $options
     * @param array<string, PropertyValueTransformerInterface|ValueObjectTransformerInterface> $transformers
     */
    private function assertWritten(string $json, mixed $data, Type $type, array $options = [], array $transformers = []): void
    {
        $writer = JsonStreamWriter::create($transformers, $this->streamWritersDir);
        $this->assertSame($json, (string) $writer->write($data, $type, $options));
    }

    /**
     * @return iterable<string, array{0: SelfReferencingDummyWithCollections}>
     */
    private static function selfReferencingDummiesWithCollections(int $depth): iterable
    {
        $dict = 1;
        for ($i = 0; $i < 256; ++$i) {
            $dict = ['k' => $dict];
        }

        yield 'json_encode() collection' => [self::selfReferencingDummyWithCollectionsChain($depth - 256, static fn ($d) => $d->dict = $dict)];
        yield 'container in mixed' => [self::selfReferencingDummyWithCollectionsChain($depth - 1, static fn ($d) => $d->mixed = [1])];
        yield 'looped collection' => [self::selfReferencingDummyWithCollectionsChain($depth - 2, static fn ($d) => $d->listOfDicts = [['k' => 1]])];
        yield 'empty looped collection' => [self::selfReferencingDummyWithCollectionsChain($depth - 1, static fn ($d) => $d->listOfDicts = [])];
        yield 'inlined object' => [self::selfReferencingDummyWithCollectionsChain($depth - 3, static fn ($d) => $d->listsOfObjects = [[new ClassicDummy()]])];
    }

    private static function selfReferencingDummyWithCollectionsChain(int $length, \Closure $fillInnermost): SelfReferencingDummyWithCollections
    {
        $fillInnermost($dummy = new SelfReferencingDummyWithCollections());
        for ($i = 1; $i < $length; ++$i) {
            $tmp = new SelfReferencingDummyWithCollections();
            $tmp->self = $dummy;
            $dummy = $tmp;
        }

        return $dummy;
    }
}
