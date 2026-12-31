<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\NotDenormalizable;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\Tests\Fixtures\AbstractNormalizerDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\IgnoreDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Dummy;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithUploadedFile;
use Symfony\Component\Serializer\Tests\Fixtures\DummyWithWithVariadicParameterConstructor;
use Symfony\Component\Serializer\Tests\Fixtures\NullableConstructorArgumentDummy;
use Symfony\Component\Serializer\Tests\Fixtures\NullableOptionalConstructorArgumentDummy;
use Symfony\Component\Serializer\Tests\Fixtures\StaticConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\StaticConstructorNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\UnitEnumDummy;
use Symfony\Component\Serializer\Tests\Fixtures\VariadicConstructorTypedArgsDummy;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectInner;
use Symfony\Component\Serializer\Tests\Normalizer\Features\ObjectOuter;

/**
 * Provides a dummy Normalizer which extends the AbstractNormalizer.
 *
 * @author Konstantin S. M. Möllers <ksm.moellers@gmail.com>
 */
class AbstractNormalizerTest extends TestCase
{
    private AbstractNormalizerDummy $normalizer;
    private ClassMetadataFactoryInterface $classMetadata;

    protected function setUp(): void
    {
        $this->classMetadata = $this->createStub(ClassMetadataFactoryInterface::class);
        $this->normalizer = new AbstractNormalizerDummy($this->classMetadata);
    }

    public function testGetAllowedAttributesAsString()
    {
        $classMetadata = new ClassMetadata('c');

        $a1 = new AttributeMetadata('a1');
        $classMetadata->addAttributeMetadata($a1);

        $a2 = new AttributeMetadata('a2');
        $a2->addGroup('test');
        $classMetadata->addAttributeMetadata($a2);

        $a3 = new AttributeMetadata('a3');
        $a3->addGroup('other');
        $classMetadata->addAttributeMetadata($a3);

        $a4 = new AttributeMetadata('a4');
        $a4->addGroup('test');
        $a4->addGroup('other');
        $a4->addGroup('ignore');
        $classMetadata->addAttributeMetadata($a4);

        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['test']], true);
        $this->assertEquals(['a2', 'a4'], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['other']], true);
        $this->assertEquals(['a3', 'a4'], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['*']], true);
        $this->assertEquals(['a1', 'a2', 'a3', 'a4'], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['test'], AbstractNormalizer::IGNORED_GROUPS => ['ignore']], true);
        $this->assertEquals(['a2'], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['*'], AbstractNormalizer::IGNORED_GROUPS => ['ignore']], true);
        $this->assertEquals(['a1', 'a2', 'a3'], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::IGNORED_GROUPS => ['ignore']], true);
        $this->assertEquals(['a1', 'a2', 'a3'], $result);
    }

    public function testIgnoringTheDefaultGroupExcludesUngroupedAttributesWhenDefaultGroupsAreEnabled()
    {
        $classMetadata = new ClassMetadata('c');
        $a1 = new AttributeMetadata('a1');
        $classMetadata->addAttributeMetadata($a1);
        $a2 = new AttributeMetadata('a2');
        $a2->addGroup('g');
        $classMetadata->addAttributeMetadata($a2);

        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $context = [AbstractNormalizer::ENABLE_DEFAULT_GROUPS => true, AbstractNormalizer::IGNORED_GROUPS => ['Default']];
        // the synthesized groups count for exclusion too: a1 belongs to them, a2 keeps its own group
        $this->assertEquals(['a2'], array_values($this->normalizer->getAllowedAttributes('c', $context + [AbstractNormalizer::GROUPS => ['g']], true)));
        // without explicit groups every non-ignored attribute stays allowed; only a1 is excluded through the synthesized groups
        $this->assertEquals(['a2'], array_values($this->normalizer->getAllowedAttributes('c', $context, true)));
        $this->assertEquals(['a2'], array_values($this->normalizer->getAllowedAttributes('c', $context + [AbstractNormalizer::GROUPS => ['*']], true)));
    }

    public function testGetAllowedAttributesWithDefaultGroupsAndCustomGroups()
    {
        $classMetadata = new ClassMetadata('c');
        $a1 = new AttributeMetadata('a1');
        $classMetadata->addAttributeMetadata($a1);
        $a2 = new AttributeMetadata('a2');
        $a2->addGroup('g');
        $classMetadata->addAttributeMetadata($a2);
        $a3 = new AttributeMetadata('a3');
        $a3->addGroup('other');
        $classMetadata->addAttributeMetadata($a3);

        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $context = [AbstractNormalizer::ENABLE_DEFAULT_GROUPS => true];
        $this->assertEquals(['a1', 'a2'], $this->normalizer->getAllowedAttributes('c', $context + [AbstractNormalizer::GROUPS => ['Default', 'g']], true));
        $this->assertEquals(['a1', 'a2'], $this->normalizer->getAllowedAttributes('c', $context + [AbstractNormalizer::GROUPS => ['c', 'g']], true));
        $this->assertEquals(['a2'], $this->normalizer->getAllowedAttributes('c', $context + [AbstractNormalizer::GROUPS => ['g']], true));
    }

    public function testGetAllowedAttributesWithWildcardGroupAndNoMetadata()
    {
        $classMetadata = new ClassMetadata('c');

        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['*']], true);
        $this->assertFalse($result);
    }

    public function testGetAllowedAttributesAsObjects()
    {
        $classMetadata = new ClassMetadata('c');

        $a1 = new AttributeMetadata('a1');
        $classMetadata->addAttributeMetadata($a1);

        $a2 = new AttributeMetadata('a2');
        $a2->addGroup('test');
        $classMetadata->addAttributeMetadata($a2);

        $a3 = new AttributeMetadata('a3');
        $a3->addGroup('other');
        $classMetadata->addAttributeMetadata($a3);

        $a4 = new AttributeMetadata('a4');
        $a4->addGroup('test');
        $a4->addGroup('other');
        $a4->addGroup('ignore');
        $classMetadata->addAttributeMetadata($a4);

        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['test']], false);
        $this->assertEquals([$a2, $a4], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => 'test'], false);
        $this->assertEquals([$a2, $a4], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['other']], false);
        $this->assertEquals([$a3, $a4], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::GROUPS => ['*']], false);
        $this->assertEquals([$a1, $a2, $a3, $a4], $result);

        $result = $this->normalizer->getAllowedAttributes('c', [AbstractNormalizer::IGNORED_GROUPS => ['ignore']], false);
        $this->assertEquals([$a1, $a2, $a3], $result);
    }

    public function testObjectWithStaticConstructor()
    {
        $normalizer = new StaticConstructorNormalizer();
        $dummy = $normalizer->denormalize(['foo' => 'baz'], StaticConstructorDummy::class);

        $this->assertInstanceOf(StaticConstructorDummy::class, $dummy);
        $this->assertEquals('baz', $dummy->quz);
        $this->assertNull($dummy->foo);
    }

    public function testObjectWithNullableConstructorArgument()
    {
        $normalizer = new ObjectNormalizer();
        $dummy = $normalizer->denormalize(['foo' => null], NullableOptionalConstructorArgumentDummy::class);

        $this->assertNull($dummy->getFoo());
    }

    public function testObjectWithNullableConstructorArgumentWithoutInput()
    {
        $normalizer = new ObjectNormalizer();
        $dummy = $normalizer->denormalize([], NullableOptionalConstructorArgumentDummy::class);

        $this->assertNull($dummy->getFoo());
    }

    public function testObjectWithNullableNonOptionalConstructorArgument()
    {
        $normalizer = new ObjectNormalizer();
        $dummy = $normalizer->denormalize(['foo' => null], NullableConstructorArgumentDummy::class);

        $this->assertNull($dummy->getFoo());
    }

    public function testObjectWithNullableNonOptionalConstructorArgumentWithoutInput()
    {
        $normalizer = new ObjectNormalizer();
        $dummy = $normalizer->denormalize([], NullableConstructorArgumentDummy::class);

        $this->assertNull($dummy->getFoo());
    }

    public function testObjectWithNullableNonOptionalConstructorArgumentWithoutInputAndRequireAllProperties()
    {
        $normalizer = new ObjectNormalizer();

        $this->expectException(MissingConstructorArgumentsException::class);

        $normalizer->denormalize([], NullableConstructorArgumentDummy::class, null, [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true]);
    }

    #[DataProvider('getNormalizer')]
    #[DataProvider('getNormalizerWithCustomNameConverter')]
    public function testObjectWithVariadicConstructorTypedArguments(AbstractNormalizer $normalizer)
    {
        $d1 = new Dummy();
        $d1->foo = 'Foo';
        $d1->bar = 'Bar';
        $d1->baz = 'Baz';
        $d1->qux = 'Quz';
        $d2 = new Dummy();
        $d2->foo = 'FOO';
        $d2->bar = 'BAR';
        $d2->baz = 'BAZ';
        $d2->qux = 'QUZ';
        $obj = new VariadicConstructorTypedArgsDummy($d1, $d2);

        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);
        $normalizer->setSerializer($serializer);
        $data = $serializer->serialize($obj, 'json');
        $dummy = $normalizer->denormalize(json_decode($data, true), VariadicConstructorTypedArgsDummy::class);
        $this->assertInstanceOf(VariadicConstructorTypedArgsDummy::class, $dummy);
        $this->assertCount(2, $dummy->getFoo());
        foreach ($dummy->getFoo() as $foo) {
            $this->assertInstanceOf(Dummy::class, $foo);
        }

        $dummy = $serializer->deserialize($data, VariadicConstructorTypedArgsDummy::class, 'json');
        $this->assertInstanceOf(VariadicConstructorTypedArgsDummy::class, $dummy);
        $this->assertCount(2, $dummy->getFoo());
        foreach ($dummy->getFoo() as $foo) {
            $this->assertInstanceOf(Dummy::class, $foo);
        }
    }

    #[DataProvider('getNormalizer')]
    public function testVariadicSerializationWithPreservingKeys(AbstractNormalizer $normalizer)
    {
        $d1 = new Dummy();
        $d1->foo = 'Foo';
        $d1->bar = 'Bar';
        $d1->baz = 'Baz';
        $d1->qux = 'Quz';
        $d2 = new Dummy();
        $d2->foo = 'FOO';
        $d2->bar = 'BAR';
        $d2->baz = 'BAZ';
        $d2->qux = 'QUZ';
        $arr = ['d1' => $d1, 'd2' => $d2];
        $obj = new VariadicConstructorTypedArgsDummy(...$arr);

        $serializer = new Serializer([$normalizer], [new JsonEncoder()]);
        $normalizer->setSerializer($serializer);
        $this->assertEquals(
            '{"foo":{"d1":{"foo":"Foo","bar":"Bar","baz":"Baz","qux":"Quz"},"d2":{"foo":"FOO","bar":"BAR","baz":"BAZ","qux":"QUZ"}}}',
            $data = $serializer->serialize($obj, 'json')
        );

        $dummy = $normalizer->denormalize(json_decode($data, true), VariadicConstructorTypedArgsDummy::class);
        $this->assertInstanceOf(VariadicConstructorTypedArgsDummy::class, $dummy);
        $this->assertEquals($arr, $dummy->getFoo());
    }

    public static function getNormalizer()
    {
        $extractor = new PhpDocExtractor();

        yield [new PropertyNormalizer()];
        yield [new PropertyNormalizer(null, null, $extractor)];
        yield [new ObjectNormalizer()];
        yield [new ObjectNormalizer(null, null, null, $extractor)];
    }

    public function testVariadicConstructorDenormalization()
    {
        $data = [
            'foo' => 'woo',
            'baz' => [
                ['foo' => null, 'bar' => null, 'baz' => null, 'qux' => null],
                ['foo' => null, 'bar' => null, 'baz' => null, 'qux' => null],
            ],
        ];

        $normalizer = new ObjectNormalizer();
        $normalizer->setSerializer(new Serializer([$normalizer]));

        $expected = new DummyWithWithVariadicParameterConstructor('woo', 1, new Dummy(), new Dummy());
        $actual = $normalizer->denormalize($data, DummyWithWithVariadicParameterConstructor::class);

        $this->assertEquals($expected, $actual);
    }

    public static function getNormalizerWithCustomNameConverter()
    {
        $extractor = new PhpDocExtractor();
        $nameConverter = new class implements NameConverterInterface {
            public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return ucfirst($propertyName);
            }

            public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
            {
                return lcfirst($propertyName);
            }
        };

        yield [new PropertyNormalizer(null, $nameConverter, $extractor)];
        yield [new ObjectNormalizer(null, $nameConverter, null, $extractor)];
    }

    public function testIgnore()
    {
        $classMetadata = new ClassMetadata(IgnoreDummy::class);
        $attributeMetadata = new AttributeMetadata('ignored1');
        $attributeMetadata->setIgnore(true);
        $classMetadata->addAttributeMetadata($attributeMetadata);
        $this->classMetadata->method('getMetadataFor')->willReturn($classMetadata);

        $dummy = new IgnoreDummy();
        $dummy->ignored1 = 'hello';

        $normalizer = new PropertyNormalizer($this->classMetadata);

        $this->assertSame([], $normalizer->normalize($dummy));
    }

    public function testDenormalizeWhenObjectNotInstantiable()
    {
        $this->expectException(NotNormalizableValueException::class);

        $normalizer = new ObjectNormalizer();

        $normalizer->denormalize('{}', UnitEnumDummy::class);
    }

    public function testNestedAttributesInDefaultContext()
    {
        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor(), null, null, [AbstractNormalizer::ATTRIBUTES => ['bar', 'inner' => ['foo']]]);
        $serializer = new Serializer([$normalizer]);

        $inner = new ObjectInner();
        $inner->foo = 'innerFoo';
        $inner->bar = 'innerBar';

        $outer = new ObjectOuter();
        $outer->foo = 'foo';
        $outer->bar = 'bar';
        $outer->setInner($inner);

        $this->assertEquals(['bar' => 'bar', 'inner' => ['foo' => 'innerFoo']], $serializer->normalize($outer));

        $outer = $serializer->denormalize(['foo' => 'foo', 'bar' => 'bar', 'inner' => ['foo' => 'innerFoo', 'bar' => 'innerBar']], ObjectOuter::class);

        $this->assertNull($outer->foo);
        $this->assertSame('bar', $outer->bar);
        $this->assertSame('innerFoo', $outer->getInner()->foo);
        $this->assertNull($outer->getInner()->bar);
    }

    #[DataProvider('provideFileObjectsFromData')]
    public function testDenormalizeFileObjectFromData(AbstractNormalizer $normalizer, string $type, array $data)
    {
        $serializer = new Serializer([$normalizer]);

        try {
            $serializer->denormalize($data, $type, null, ['deserialization_path' => 'file']);
            $this->fail('A file object must not be built from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame([$type], $e->getExpectedTypes());
            $this->assertSame('file', $e->getPath());
            $this->assertTrue($e->canUseMessageForUser());
        }
    }

    public static function provideFileObjectsFromData(): iterable
    {
        $uploadedFile = ['path' => __FILE__, 'originalName' => 'test.gif', 'test' => true];

        foreach ([new ObjectNormalizer(), new GetSetMethodNormalizer()] as $normalizer) {
            $name = $normalizer::class;
            yield $name.' UploadedFile' => [$normalizer, UploadedFile::class, $uploadedFile];
            yield $name.' File' => [$normalizer, File::class, ['path' => __FILE__]];
            yield $name.' SplFileInfo' => [$normalizer, \SplFileInfo::class, ['filename' => __FILE__]];
            yield $name.' SplFileObject' => [$normalizer, \SplFileObject::class, ['filename' => __FILE__]];

            foreach ([
                \CURLFile::class => ['filename' => __FILE__],
                \mysqli::class => ['hostname' => 'localhost'],
                \PDO::class => ['dsn' => 'sqlite::memory:'],
                \SimpleXMLElement::class => ['data' => '<a/>'],
                \SoapClient::class => ['wsdl' => __FILE__],
                \SQLite3::class => ['filename' => ':memory:'],
            ] as $class => $data) {
                if (class_exists($class, false) && $normalizer->supportsDenormalization($data, $class)) {
                    yield $name.' '.$class => [$normalizer, $class, $data];
                }
            }
        }

        // the other file classes have no properties, so PropertyNormalizer doesn't support them
        yield PropertyNormalizer::class.' UploadedFile' => [new PropertyNormalizer(), UploadedFile::class, $uploadedFile];
    }

    public function testDenormalizeNestedFileObjectFromData()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('Data expected to be an instance of "%s" ("array" given).', UploadedFile::class));

        $serializer->denormalize(['file' => ['path' => __FILE__, 'originalName' => 'test.gif', 'test' => true]], DummyWithUploadedFile::class);
    }

    #[RequiresPhpExtension('curl')]
    #[DataProvider('provideNormalizersThatSetProperties')]
    public function testDenormalizeIntoExistingCurlFile(AbstractNormalizer $normalizer)
    {
        $dummy = new DummyWithCurlFile();
        $dummy->file = new \CURLFile(__FILE__);

        try {
            (new Serializer([$normalizer]))->denormalize(['file' => ['name' => 'other.txt']], DummyWithCurlFile::class, null, [AbstractNormalizer::OBJECT_TO_POPULATE => $dummy, AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true]);
            $this->fail('A file object must not be changed from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame([\CURLFile::class], $e->getExpectedTypes());
            $this->assertSame(__FILE__, $dummy->file->getFilename());
        }
    }

    public static function provideNormalizersThatSetProperties(): iterable
    {
        $extractor = new PhpDocExtractor();

        yield [new ObjectNormalizer(null, null, null, $extractor)];
        yield [new PropertyNormalizer(null, null, $extractor)];
    }

    public function testDenormalizeSplFileObjectFromDataDoesNotOpenTheFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_serializer_');
        file_put_contents($file, 'content');

        try {
            (new Serializer([new ObjectNormalizer()]))->denormalize(['filename' => $file, 'mode' => 'w'], \SplFileObject::class);
            $this->fail('A file object must not be built from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertStringEqualsFile($file, 'content');
        } finally {
            unlink($file);
        }
    }

    public function testDenormalizeUploadedFileIntoExistingObject()
    {
        $serializer = new Serializer([new PropertyNormalizer(null, null, new ReflectionExtractor())]);
        $dummy = new DummyWithUploadedFile(new UploadedFile(__FILE__, 'test.txt', null, \UPLOAD_ERR_PARTIAL));

        try {
            $serializer->denormalize(['file' => ['originalName' => '../other.txt', 'error' => \UPLOAD_ERR_OK, 'test' => true]], DummyWithUploadedFile::class, null, [AbstractNormalizer::OBJECT_TO_POPULATE => $dummy, AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true]);
            $this->fail('A file object must not be populated from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame([UploadedFile::class], $e->getExpectedTypes());
            $this->assertSame('test.txt', $dummy->file->getClientOriginalName());
            $this->assertFalse($dummy->file->isValid());
        }
    }

    #[DataProvider('provideObjectNormalizers')]
    public function testDenormalizeNotDenormalizableClassFromData(AbstractNormalizer $normalizer)
    {
        $serializer = new Serializer([$normalizer]);

        try {
            $serializer->denormalize(['path' => __FILE__], NotDenormalizableDummy::class, null, ['deserialization_path' => 'handle']);
            $this->fail('A class that has the NotDenormalizable attribute must not be built from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame(\sprintf('Data expected to be an instance of "%s" ("array" given).', NotDenormalizableDummy::class), $e->getMessage());
            $this->assertSame([NotDenormalizableDummy::class], $e->getExpectedTypes());
            $this->assertSame('handle', $e->getPath());
            $this->assertTrue($e->canUseMessageForUser());
        }
    }

    public static function provideObjectNormalizers(): iterable
    {
        yield [new ObjectNormalizer()];
        yield [new GetSetMethodNormalizer()];
        yield [new PropertyNormalizer()];
    }

    public function testDenormalizeChildOfNotDenormalizableClass()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);

        $this->assertEquals(new NotDenormalizableDummyChild('file.txt'), $serializer->denormalize(['path' => 'file.txt'], NotDenormalizableDummyChild::class));
    }

    public function testDenormalizeNestedNotDenormalizableClassFromData()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('Data expected to be an instance of "%s" ("array" given).', NotDenormalizableDummy::class));

        $serializer->denormalize(['handle' => ['path' => __FILE__]], DummyWithNotDenormalizable::class);
    }

    public function testDenormalizeNotDenormalizableClassIntoExistingObject()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $dummy = new DummyWithNotDenormalizable(new NotDenormalizableDummy(__FILE__));

        try {
            $serializer->denormalize(['handle' => ['path' => 'other.txt']], DummyWithNotDenormalizable::class, null, [AbstractNormalizer::OBJECT_TO_POPULATE => $dummy, AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true]);
            $this->fail('An object whose class has the NotDenormalizable attribute must not be populated from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame([NotDenormalizableDummy::class], $e->getExpectedTypes());
            $this->assertSame(__FILE__, $dummy->handle->path);
        }
    }

    public function testDenormalizeNotDenormalizableCollectionFromData()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new PhpDocExtractor())]);

        try {
            $serializer->denormalize(['paths' => ['file.txt']], DummyWithNotDenormalizableCollection::class);
            $this->fail('A collection whose class has the NotDenormalizable attribute must not be built from data.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame(\sprintf('Data expected to be an instance of "%s" ("array" given).', NotDenormalizableCollection::class), $e->getMessage());
            $this->assertSame([NotDenormalizableCollection::class], $e->getExpectedTypes());
            $this->assertSame('paths', $e->getPath());
            $this->assertTrue($e->canUseMessageForUser());
        }
    }
}

#[NotDenormalizable]
class NotDenormalizableDummy
{
    public function __construct(public string $path)
    {
    }
}

class NotDenormalizableDummyChild extends NotDenormalizableDummy
{
}

class DummyWithNotDenormalizable
{
    public function __construct(public ?NotDenormalizableDummy $handle = null)
    {
    }
}

#[NotDenormalizable]
class NotDenormalizableCollection extends \ArrayObject
{
}

class DummyWithNotDenormalizableCollection
{
    /**
     * @var NotDenormalizableCollection<int, string>
     */
    public NotDenormalizableCollection $paths;
}

class DummyWithCurlFile
{
    /** @var \CURLFile|null */
    public $file;
}
