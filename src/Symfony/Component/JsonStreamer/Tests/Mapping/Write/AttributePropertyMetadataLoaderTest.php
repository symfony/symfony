<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\Mapping\Write;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Attribute\StreamedName;
use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadata;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoaderInterface;
use Symfony\Component\JsonStreamer\Mapping\Write\AttributePropertyMetadataLoader;
use Symfony\Component\JsonStreamer\NameConverter\NameConverterInterface;
use Symfony\Component\JsonStreamer\NameConverter\SnakeCaseNameConverter;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithStreamedNameCollision;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueObjectTransformerAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithValueTransformerAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\BooleanToStringValueTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\DoubleIntAndCastToStringValueTransformer;
use Symfony\Component\JsonStreamer\Tests\ServiceContainer;
use Symfony\Component\JsonStreamer\Transformer\DateTimeValueObjectTransformer;
use Symfony\Component\JsonStreamer\Transformer\PropertyValueTransformerInterface;
use Symfony\Component\JsonStreamer\Transformer\ValueObjectTransformerInterface;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface as SerializerNameConverterInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

class AttributePropertyMetadataLoaderTest extends TestCase
{
    public function testRetrieveStreamedName()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), TypeResolver::create());

        $this->assertSame(['@id', 'name'], array_keys($loader->load(DummyWithNameAttributes::class)));
    }

    public function testThrowWhenStreamedNamesCollide()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), TypeResolver::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "id" and "name" properties of "%s" have the same "id" streamed name.', DummyWithStreamedNameCollision::class));

        $loader->load(DummyWithStreamedNameCollision::class);
    }

    public function testRetrieveValueTransformer()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer([
            DoubleIntAndCastToStringValueTransformer::class => new DoubleIntAndCastToStringValueTransformer(),
            BooleanToStringValueTransformer::class => new BooleanToStringValueTransformer(),
        ]), TypeResolver::create());

        $metadata = $loader->load(DummyWithValueTransformerAttributes::class);

        $this->assertSame(['id', 'active', 'name', 'range'], array_keys($metadata));
        $this->assertEquals(new PropertyMetadata('id', Type::string(), [DoubleIntAndCastToStringValueTransformer::class]), $metadata['id']);
        $this->assertEquals(new PropertyMetadata('active', Type::string(), [BooleanToStringValueTransformer::class]), $metadata['active']);

        $this->assertSame('name', $metadata['name']->getName());
        $this->assertEquals(Type::string(), $metadata['name']->getType());
        $this->assertCount(1, $metadata['name']->getValueTransformers());
        $this->assertSame('foo', $metadata['name']->getValueTransformers()[0]('FOO'));

        $this->assertSame('range', $metadata['range']->getName());
        $this->assertEquals(Type::string(), $metadata['range']->getType());
        $this->assertCount(1, $metadata['range']->getValueTransformers());
        $this->assertSame('10..20', $metadata['range']->getValueTransformers()[0]([10, 20]));
    }

    public function testThrowWhenCannotRetrieveValueTransformer()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), TypeResolver::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('You have requested a non-existent property value transformer service "%s". Did you implement "%s"?', DoubleIntAndCastToStringValueTransformer::class, PropertyValueTransformerInterface::class));

        $loader->load(DummyWithValueTransformerAttributes::class);
    }

    public function testThrowWhenValueObjectTransformer()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer([
            DateTimeValueObjectTransformer::class => new DateTimeValueObjectTransformer(),
        ]), TypeResolver::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" is a "%s" and must not be specified as a property value transformer.', DateTimeValueObjectTransformer::class, ValueObjectTransformerInterface::class));

        $loader->load(DummyWithValueObjectTransformerAttributes::class);
    }

    public function testThrowWhenInvalidValueTransformer()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer([
            DoubleIntAndCastToStringValueTransformer::class => true,
            BooleanToStringValueTransformer::class => new BooleanToStringValueTransformer(),
        ]), TypeResolver::create());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" property value transformer service does not implement "%s".', DoubleIntAndCastToStringValueTransformer::class, PropertyValueTransformerInterface::class));

        $loader->load(DummyWithValueTransformerAttributes::class);
    }

    #[DataProvider('provideNameConverters')]
    public function testNameConverterDoesNotOverrideStreamedName(NameConverterInterface|SerializerNameConverterInterface $nameConverter)
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), TypeResolver::create(), $nameConverter);

        $object = new class {
            public string $firstName;
            #[StreamedName('ownerId')]
            public int $ownerIdentifier;
        };

        $this->assertSame(['first_name', 'ownerId'], array_keys($loader->load($object::class)));
    }

    public static function provideNameConverters(): iterable
    {
        yield 'JsonStreamer' => [new SnakeCaseNameConverter()];
        yield 'Serializer' => [new CamelCaseToSnakeCaseNameConverter()];
    }

    public function testNameConverterDoesNotOverrideNameOfDecoratedLoader()
    {
        $object = new class {
            public string $firstName;
        };

        $decorated = $this->createStub(PropertyMetadataLoaderInterface::class);
        $decorated->method('load')->willReturn(['givenName' => new PropertyMetadata('firstName', Type::string())]);

        $loader = new AttributePropertyMetadataLoader($decorated, new ServiceContainer(), TypeResolver::create(), new SnakeCaseNameConverter());

        $this->assertSame(['givenName'], array_keys($loader->load($object::class)));
    }

    public function testThrowWhenConvertedNamesCollide()
    {
        $loader = new AttributePropertyMetadataLoader(new PropertyMetadataLoader(TypeResolver::create()), new ServiceContainer(), TypeResolver::create(), new SnakeCaseNameConverter());

        $object = new class {
            public string $fooBar;
            public string $foo_bar;
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('have the same "foo_bar" streamed name.');

        $loader->load($object::class);
    }
}
