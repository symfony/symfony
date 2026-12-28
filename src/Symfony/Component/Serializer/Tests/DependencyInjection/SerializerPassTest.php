<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mime\Email;
use Symfony\Component\Serializer\DataCollector\SerializerDataCollector;
use Symfony\Component\Serializer\Debug\TraceableEncoder;
use Symfony\Component\Serializer\Debug\TraceableNormalizer;
use Symfony\Component\Serializer\Debug\TraceableSerializer;
use Symfony\Component\Serializer\DependencyInjection\NamedSerializerNestedNormalizersPass;
use Symfony\Component\Serializer\DependencyInjection\SerializerPass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\MimeMessageNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Serializer\Tests\Fixtures\DeepObjectPopulateChildDummy;
use Symfony\Component\Serializer\Tests\Fixtures\DeepObjectPopulateChildNormalizer;
use Symfony\Component\Serializer\Tests\Fixtures\DeepObjectPopulateChildTypedNormalizer;

/**
 * Tests for the SerializerPass class.
 *
 * @author Javier Lopez <f12loalf@gmail.com>
 */
class SerializerPassTest extends TestCase
{
    public function testThrowExceptionWhenNoNormalizers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->register('serializer');

        $serializerPass = new SerializerPass();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You must tag at least one service as "serializer.normalizer" to use the "serializer" service');

        $serializerPass->process($container);
    }

    public function testThrowExceptionWhenNoEncoders()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->register('serializer')
            ->addArgument([])
            ->addArgument([]);
        $container->register('normalizer')->addTag('serializer.normalizer');

        $serializerPass = new SerializerPass();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You must tag at least one service as "serializer.encoder" to use the "serializer" service');

        $serializerPass->process($container);
    }

    public function testServicesAreOrderedAccordingToPriority()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $definition = $container->register('serializer')->setArguments([null, null]);
        $container->register('n2')->addTag('serializer.normalizer', ['priority' => 100])->addTag('serializer.encoder', ['priority' => 100]);
        $container->register('n1')->addTag('serializer.normalizer', ['priority' => 200])->addTag('serializer.encoder', ['priority' => 200]);
        $container->register('n3')->addTag('serializer.normalizer')->addTag('serializer.encoder');

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $expected = [
            new Reference('n1'),
            new Reference('n2'),
            new Reference('n3'),
        ];
        $this->assertEquals($expected, $definition->getArgument(0));
        $this->assertEquals($expected, $definition->getArgument(1));
    }

    public function testBindSerializerDefaultContext()
    {
        $context = ['enable_max_depth' => true];

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->register('serializer')->setArguments([null, null, []]);
        $container->setParameter('serializer.default_context', ['enable_max_depth' => true]);
        $definition = $container->register('n1')->addTag('serializer.normalizer')->addTag('serializer.encoder');

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $bindings = $definition->getBindings();
        $this->assertEquals($bindings['array $defaultContext'], new BoundArgument($context, false));
        $this->assertEquals($context, $container->getDefinition('serializer')->getArgument('$defaultContext'));
    }

    #[TestWith([[], []])]
    #[TestWith([['serializer.default_context' => ['enable_max_depth' => true]], ['enable_max_depth' => true]])]
    #[TestWith([['.serializer.circular_reference_handler' => 'foo'], ['circular_reference_handler' => 'foo']])]
    #[TestWith([['.serializer.max_depth_handler' => 'bar'], ['max_depth_handler' => 'bar']])]
    #[TestWith([['serializer.default_context' => ['enable_max_depth' => true], '.serializer.circular_reference_handler' => 'foo', '.serializer.max_depth_handler' => 'bar'], ['enable_max_depth' => true, 'circular_reference_handler' => 'foo', 'max_depth_handler' => 'bar']])]
    public function testBindObjectNormalizerDefaultContext(array $parameters, array $context)
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->register('serializer')->setArguments([null, null, []]);
        $container->getParameterBag()->add($parameters);
        $definition = $container->register('serializer.normalizer.object')
            ->setClass(ObjectNormalizer::class)
            ->addTag('serializer.normalizer')
            ->addTag('serializer.encoder')
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $bindings = $definition->getBindings();
        $this->assertEquals($bindings['array $defaultContext'], new BoundArgument($context, false));
    }

    public function testNormalizersAndEncodersAreDecoratedAndOrderedWhenCollectingData()
    {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', true);
        $container->register('serializer.data_collector');

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')->addTag('serializer.normalizer');
        $container->register('e')->addTag('serializer.encoder');

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $traceableNormalizerDefinition = $container->getDefinition('.debug.serializer.normalizer.n');
        $traceableEncoderDefinition = $container->getDefinition('.debug.serializer.encoder.e');

        $this->assertEquals(TraceableNormalizer::class, $traceableNormalizerDefinition->getClass());
        $this->assertEquals(new Reference('n'), $traceableNormalizerDefinition->getArgument(0));
        $this->assertEquals(new Reference('serializer.data_collector'), $traceableNormalizerDefinition->getArgument(1));
        $this->assertSame('default', $traceableNormalizerDefinition->getArgument(2));

        $this->assertEquals(TraceableEncoder::class, $traceableEncoderDefinition->getClass());
        $this->assertEquals(new Reference('e'), $traceableEncoderDefinition->getArgument(0));
        $this->assertEquals(new Reference('serializer.data_collector'), $traceableEncoderDefinition->getArgument(1));
        $this->assertSame('default', $traceableEncoderDefinition->getArgument(2));
    }

    #[DataProvider('provideDefaultSerializerTagsData')]
    public function testDefaultSerializerTagsAreResolvedCorrectly(
        array $normalizerTagAttributes,
        array $encoderTagAttributes,
        array $expectedNormalizerTags,
        array $expectedEncoderTags,
    ) {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', []);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer', ['serializer' => 'default']);
        $container->register('e0')->addTag('serializer.encoder', ['serializer' => 'default']);

        $normalizerDefinition = $container->register('n1')->addTag('serializer.normalizer', $normalizerTagAttributes);
        $encoderDefinition = $container->register('e1')->addTag('serializer.encoder', $encoderTagAttributes);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertSame($expectedNormalizerTags, $normalizerDefinition->getTag('serializer.normalizer.default'));
        $this->assertSame($expectedEncoderTags, $encoderDefinition->getTag('serializer.encoder.default'));
    }

    public static function provideDefaultSerializerTagsData(): iterable
    {
        yield 'include no name' => [
            [],
            [],
            [[]],
            [[]],
        ];

        yield 'include name' => [
            ['serializer' => 'default'],
            ['serializer' => 'default'],
            [[]],
            [[]],
        ];

        yield 'include built-in with different name' => [
            ['built_in' => true, 'serializer' => 'api'],
            ['built_in' => true, 'serializer' => 'api'],
            [[]],
            [[]],
        ];

        yield 'include no name with priority' => [
            ['priority' => 200],
            ['priority' => 100],
            [['priority' => 200]],
            [['priority' => 100]],
        ];

        yield 'include name with priority' => [
            ['serializer' => 'default', 'priority' => 200],
            ['serializer' => 'default', 'priority' => 100],
            [['priority' => 200]],
            [['priority' => 100]],
        ];

        yield 'include wildcard' => [
            ['serializer' => '*'],
            ['serializer' => '*'],
            [[]],
            [[]],
        ];

        yield 'is unique when built-in with name' => [
            ['built_in' => true, 'serializer' => 'default'],
            ['built_in' => true, 'serializer' => 'default'],
            [[]],
            [[]],
        ];

        yield 'do not include different name' => [
            ['serializer' => 'api'],
            ['serializer' => 'api'],
            [],
            [],
        ];
    }

    #[DataProvider('provideNamedSerializerTagsData')]
    public function testNamedSerializerTagsAreResolvedCorrectly(
        array $config,
        array $normalizerTagAttributes,
        array $encoderTagAttributes,
        array $expectedNormalizerTags,
        array $expectedEncoderTags,
    ) {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => $config]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer', ['serializer' => ['default', 'api']]);
        $container->register('e0')->addTag('serializer.encoder', ['serializer' => ['default', 'api']]);

        $normalizerDefinition = $container->register('n1')->addTag('serializer.normalizer', $normalizerTagAttributes);
        $encoderDefinition = $container->register('e1')->addTag('serializer.encoder', $encoderTagAttributes);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertSame($expectedNormalizerTags, $normalizerDefinition->getTag('serializer.normalizer.api'));
        $this->assertSame($expectedEncoderTags, $encoderDefinition->getTag('serializer.encoder.api'));
    }

    public static function provideNamedSerializerTagsData(): iterable
    {
        yield 'include built-in' => [
            ['include_built_in_normalizers' => true, 'include_built_in_encoders' => true],
            ['built_in' => true],
            ['built_in' => true],
            [[]],
            [[]],
        ];

        yield 'include built-in normalizers only' => [
            ['include_built_in_normalizers' => true, 'include_built_in_encoders' => false],
            ['built_in' => true],
            ['built_in' => true],
            [[]],
            [],
        ];

        yield 'include built-in encoders only' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => true],
            ['built_in' => true],
            ['built_in' => true],
            [],
            [[]],
        ];

        yield 'include name' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => false],
            ['serializer' => 'api'],
            ['serializer' => 'api'],
            [[]],
            [[]],
        ];

        yield 'include name with priority' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => false],
            ['serializer' => 'api', 'priority' => 200],
            ['serializer' => 'api', 'priority' => 100],
            [['priority' => 200]],
            [['priority' => 100]],
        ];

        yield 'include wildcard' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => false],
            ['serializer' => '*'],
            ['serializer' => '*'],
            [[]],
            [[]],
        ];

        yield 'do not include when include built-in not set' => [
            [],
            ['built_in' => true],
            ['built_in' => true],
            [],
            [],
        ];

        yield 'do not include not built-in and no name' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => false],
            [],
            [],
            [],
            [],
        ];

        yield 'do not include different name' => [
            ['include_built_in_normalizers' => false, 'include_built_in_encoders' => false],
            ['serializer' => 'api2'],
            ['serializer' => 'api2'],
            [],
            [],
        ];
    }

    public function testMultipleNamedSerializerTagsAreResolvedCorrectly()
    {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
            'api2' => [],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer', ['serializer' => 'default']);
        $container->register('e0')->addTag('serializer.encoder', ['serializer' => 'default']);

        $normalizerDefinition = $container->register('n1')->addTag('serializer.normalizer', ['serializer' => ['api', 'api2']]);
        $encoderDefinition = $container->register('e1')
            ->addTag('serializer.encoder', ['serializer' => ['api', 'api2']])
            ->addTag('serializer.encoder', ['serializer' => ['api', 'api2'], 'priority' => 100])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertTrue($normalizerDefinition->hasTag('serializer.normalizer.api'));
        $this->assertCount(1, $normalizerDefinition->getTag('serializer.normalizer.api'));
        $this->assertTrue($normalizerDefinition->hasTag('serializer.normalizer.api2'));
        $this->assertCount(1, $normalizerDefinition->getTag('serializer.normalizer.api2'));

        $this->assertTrue($encoderDefinition->hasTag('serializer.encoder.api'));
        $this->assertCount(2, $encoderDefinition->getTag('serializer.encoder.api'));
        $this->assertTrue($encoderDefinition->hasTag('serializer.encoder.api2'));
        $this->assertCount(2, $encoderDefinition->getTag('serializer.encoder.api2'));
    }

    #[DataProvider('provideEmptyTagsData')]
    public function testEmptyTagsAreIgnoredWhenNonEmptyArePresent(array $tagAttributesList, array $expectedDefaultTags, array $expectedApiTags)
    {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => []]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer', ['serializer' => ['default', 'api']]);
        $container->register('e0')->addTag('serializer.encoder', ['serializer' => ['default', 'api']]);

        $normalizerDefinition = $container->register('n1')->setTags(['serializer.normalizer' => $tagAttributesList]);
        $encoderDefinition = $container->register('e1')->setTags(['serializer.encoder' => $tagAttributesList]);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertSame($expectedDefaultTags, $normalizerDefinition->getTag('serializer.normalizer.default'));
        $this->assertSame($expectedApiTags, $normalizerDefinition->getTag('serializer.normalizer.api'));
        $this->assertSame($expectedDefaultTags, $encoderDefinition->getTag('serializer.encoder.default'));
        $this->assertSame($expectedApiTags, $encoderDefinition->getTag('serializer.encoder.api'));
    }

    public static function provideEmptyTagsData(): iterable
    {
        yield 'with default name' => [
            [[], ['serializer' => 'default']],
            [[]],
            [],
        ];

        yield 'with non-default name' => [
            [[], ['serializer' => 'api']],
            [],
            [[]],
        ];

        yield 'with wildcard' => [
            [[], ['serializer' => '*']],
            [[]],
            [[]],
        ];

        yield 'with priority and no name' => [
            [[], ['priority' => 100]],
            [['priority' => 100]],
            [],
        ];
    }

    public function testThrowExceptionWhenNoNormalizersForNamedSerializers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer');
        $container->register('e0')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The named serializer "api" requires at least one registered normalizer. Tag the normalizers as "serializer.normalizer" with the "serializer" attribute set to "api".');

        $serializerPass->process($container);
    }

    public function testThrowExceptionWhenNoEncodersForNamedSerializers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n0')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e0')->addTag('serializer.encoder');

        $serializerPass = new SerializerPass();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The named serializer "api" requires at least one registered encoder. Tag the encoders as "serializer.encoder" with the "serializer" attribute set to "api".');

        $serializerPass->process($container);
    }

    #[TestWith([null])]
    #[TestWith(['some.converter'])]
    public function testChildNameConverterIsNotBuiltWhenExpected(?string $nameConverter)
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.name_converter', $nameConverter);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['name_converter' => $nameConverter],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertFalse($container->hasDefinition('serializer.name_converter.metadata_aware.'.ContainerBuilder::hash($nameConverter)));
    }

    #[DataProvider('provideChildNameConverterCases')]
    public function testChildNameConverterIsBuiltWhenExpected(
        ?string $defaultSerializerNameConverter,
        ?string $namedSerializerNameConverter,
        string $nameConverterIdExists,
        string $nameConverterIdDoesNotExist,
        array $nameConverterArguments,
    ) {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.name_converter', $defaultSerializerNameConverter);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['name_converter' => $namedSerializerNameConverter],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertFalse($container->hasDefinition($nameConverterIdExists));
        $this->assertTrue($container->hasDefinition($nameConverterIdDoesNotExist));
        $this->assertEquals($nameConverterArguments, $container->getDefinition($nameConverterIdDoesNotExist)->getArguments());
    }

    public static function provideChildNameConverterCases(): iterable
    {
        $withNull = 'serializer.name_converter.metadata_aware.'.ContainerBuilder::hash(null);
        $withConverter = 'serializer.name_converter.metadata_aware.'.ContainerBuilder::hash('some.converter');

        yield [null, 'some.converter', $withNull, $withConverter, [new Reference('some.converter')]];
        yield ['some.converter', null, $withConverter, $withNull, []];
    }

    #[DataProvider('provideDifferentNamedSerializerConfigsCases')]
    public function testNamedSerializersCreateNewServices(
        array $defaultSerializerDefaultContext,
        ?string $defaultSerializerNameConverter,
        array $namedSerializerConfig,
        string $nameConverterId,
    ) {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('serializer.default_context', $defaultSerializerDefaultContext);
        $container->setParameter('.serializer.name_converter', $defaultSerializerNameConverter);
        $container->setParameter('.serializer.named_serializers', [
            'api' => $namedSerializerConfig,
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')
            ->addArgument(new Reference('serializer.name_converter.metadata_aware'))
            ->addTag('serializer.normalizer', ['serializer' => '*'])
        ;
        $container->register('e')
            ->addArgument(new Reference('serializer.name_converter.metadata_aware'))
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertEquals([new Reference('n.api')], $container->getDefinition('serializer.api')->getArgument(0));
        $this->assertEquals(new Reference($nameConverterId), $container->getDefinition('n.api')->getArgument(0));
        $this->assertEquals([new Reference('e.api')], $container->getDefinition('serializer.api')->getArgument(1));
        $this->assertEquals(new Reference($nameConverterId), $container->getDefinition('e.api')->getArgument(0));
    }

    public static function provideDifferentNamedSerializerConfigsCases(): iterable
    {
        yield [
            ['a' => true, 'b' => 3],
            null,
            ['default_context' => ['c' => 3, 'a' => true]],
            'serializer.name_converter.metadata_aware',
        ];
        yield [
            [],
            'some.converter',
            ['name_converter' => null],
            'serializer.name_converter.metadata_aware.'.ContainerBuilder::hash(null),
        ];
        yield [
            ['a' => true, 'b' => 3],
            null,
            ['default_context' => ['c' => 3, 'a' => true], 'name_converter' => 'some.converter'],
            'serializer.name_converter.metadata_aware.'.ContainerBuilder::hash('some.converter'),
        ];
    }

    public function testServicesAreOrderedAccordingToPriorityForNamedSerializers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n2')
            ->addTag('serializer.normalizer', ['serializer' => '*', 'priority' => 100])
            ->addTag('serializer.encoder', ['serializer' => '*', 'priority' => 100])
        ;
        $container->register('n1')
            ->addTag('serializer.normalizer', ['serializer' => 'api', 'priority' => 200])
            ->addTag('serializer.encoder', ['serializer' => 'api', 'priority' => 200])
        ;
        $container->register('n3')
            ->addTag('serializer.normalizer', ['serializer' => 'api'])
            ->addTag('serializer.encoder', ['serializer' => 'api'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertTrue($container->hasDefinition('serializer.api'));
        $definition = $container->getDefinition('serializer.api');

        $expected = [
            new Reference('n1.api'),
            new Reference('n2.api'),
            new Reference('n3.api'),
        ];
        $this->assertEquals($expected, $definition->getArgument(0));
        $this->assertEquals($expected, $definition->getArgument(1));
    }

    public function testBindSerializerDefaultContextToNamedSerializers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => $defaultContext = ['enable_max_depth' => true]],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $definition = $container->register('n1')
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $bindings = $definition->getBindings();
        $this->assertArrayHasKey('array $defaultContext', $bindings);
        $this->assertEquals($bindings['array $defaultContext'], new BoundArgument([], false));

        $bindings = $container->getDefinition('n1.api')->getBindings();
        $this->assertArrayHasKey('array $defaultContext', $bindings);
        $this->assertEquals($bindings['array $defaultContext'], new BoundArgument($defaultContext, false));
        $this->assertArrayNotHasKey('$defaultContext', $container->getDefinition('serializer')->getArguments());
        $this->assertEquals($defaultContext, $container->getDefinition('serializer.api')->getArgument('$defaultContext'));
    }

    #[TestWith([[], [], []])]
    #[TestWith([['enable_max_depth' => true], [], ['enable_max_depth' => true]])]
    #[TestWith([[], ['.serializer.circular_reference_handler' => 'foo'], ['circular_reference_handler' => 'foo']])]
    #[TestWith([[], ['.serializer.max_depth_handler' => 'bar'], ['max_depth_handler' => 'bar']])]
    #[TestWith([['enable_max_depth' => true], ['.serializer.circular_reference_handler' => 'foo', '.serializer.max_depth_handler' => 'bar'], ['enable_max_depth' => true, 'circular_reference_handler' => 'foo', 'max_depth_handler' => 'bar']])]
    public function testBindNamedSerializerObjectNormalizerDefaultContext(array $defaultContext, array $parameters, array $context)
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => $defaultContext],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->getParameterBag()->add($parameters);
        $container->register('serializer.normalizer.object')
            ->setClass(ObjectNormalizer::class)
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $bindings = $container->getDefinition('serializer.normalizer.object.api')->getBindings();
        $this->assertArrayHasKey('array $defaultContext', $bindings);
        $this->assertEquals($bindings['array $defaultContext'], new BoundArgument($context, false));
    }

    public function testNamedSerializersDoNotShareTheCacheOfTheDefaultSerializer()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => []]);

        $container->register('serializer')->setArguments([null, null])->setArgument('$sharedCacheKey', 'build_id');
        $container->register('n')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertSame('build_id', $container->getDefinition('serializer')->getArgument('$sharedCacheKey'));
        $this->assertNull($container->getDefinition('serializer.api')->getArgument('$sharedCacheKey'));
    }

    public function testNormalizersOfNamedSerializersKeepTheirResetTag()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => []]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertSame([['method' => 'reset']], $container->getDefinition('n.api')->getTag('kernel.reset'));
        $this->assertSame([], $container->getDefinition('e.api')->getTag('kernel.reset'));
    }

    public function testNamedSerializersAreRegistered()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
            'api2' => [],
        ]);

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->assertFalse($container->hasAlias(\sprintf('%s $defaultSerializer', SerializerInterface::class)));
        $this->assertSame([['name' => 'default']], $container->getDefinition('serializer')->getTag('serializer'));

        $this->assertTrue($container->hasDefinition('serializer.api'));
        $this->assertSame([['name' => 'api']], $container->getDefinition('serializer.api')->getTag('serializer'));
        $this->assertTrue($container->hasAlias(\sprintf('%s $apiSerializer', SerializerInterface::class)));
        $this->assertTrue($container->hasDefinition('serializer.api2'));
        $this->assertSame([['name' => 'api2']], $container->getDefinition('serializer.api2')->getTag('serializer'));
        $this->assertTrue($container->hasAlias(\sprintf('%s $api2Serializer', SerializerInterface::class)));
        $this->assertTrue($container->hasAlias(\sprintf('%s $api2Normalizer', NormalizerInterface::class)));
        $this->assertTrue($container->hasAlias(\sprintf('%s $api2Denormalizer', DenormalizerInterface::class)));
    }

    public function testNormalizersAndEncodersAreDecoratedAndOrderedWhenCollectingDataForNamedSerializers()
    {
        $container = new ContainerBuilder();

        $container->setParameter('kernel.debug', true);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => ['enable_max_depth' => true]],
        ]);
        $container->register('serializer.data_collector');

        $container->register('serializer')->setArguments([null, null]);
        $container->register('n')->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('e')->addTag('serializer.encoder', ['serializer' => '*']);

        $container->register('debug.serializer', TraceableSerializer::class)
            ->setDecoratedService('serializer')
            ->setArguments([
                new Reference('debug.serializer.inner'),
                new Reference('serializer.data_collector'),
                'default',
            ])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $traceableNormalizerDefinition = $container->getDefinition('.debug.serializer.normalizer.n.api');
        $traceableEncoderDefinition = $container->getDefinition('.debug.serializer.encoder.e.api');

        $traceableSerializerDefinition = $container->getDefinition('debug.serializer.api');
        $this->assertSame('serializer.api', $traceableSerializerDefinition->getDecoratedService()[0]);
        $this->assertEquals(new Reference('debug.serializer.api.inner'), $traceableSerializerDefinition->getArgument(0));
        $this->assertSame('api', $traceableSerializerDefinition->getArgument(2));

        $this->assertEquals(TraceableNormalizer::class, $traceableNormalizerDefinition->getClass());
        $this->assertEquals(new Reference('n.api'), $traceableNormalizerDefinition->getArgument(0));
        $this->assertEquals(new Reference('serializer.data_collector'), $traceableNormalizerDefinition->getArgument(1));
        $this->assertSame('api', $traceableNormalizerDefinition->getArgument(2));

        $this->assertEquals(TraceableEncoder::class, $traceableEncoderDefinition->getClass());
        $this->assertEquals(new Reference('e.api'), $traceableEncoderDefinition->getArgument(0));
        $this->assertEquals(new Reference('serializer.data_collector'), $traceableEncoderDefinition->getArgument(1));
        $this->assertSame('api', $traceableEncoderDefinition->getArgument(2));
    }

    public function testBindObjectNormalizerDefaultContextForChildDefinitions()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.circular_reference_handler', 'foo');
        $container->setParameter('.serializer.max_depth_handler', 'bar');

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.object', ObjectNormalizer::class);
        $definition = $container->registerChild('app.normalizer.object', 'serializer.normalizer.object')
            ->addTag('serializer.normalizer')
            ->addTag('serializer.encoder')
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $context = ['circular_reference_handler' => new Reference('foo'), 'max_depth_handler' => new Reference('bar')];

        $bindings = $definition->getBindings();
        $this->assertEquals(new BoundArgument($context, false), $bindings['array $defaultContext']);
    }

    public function testBindNamedSerializerObjectNormalizerDefaultContextForChildDefinitions()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.circular_reference_handler', 'foo');
        $container->setParameter('.serializer.max_depth_handler', 'bar');
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.object', ObjectNormalizer::class);
        $container->registerChild('app.normalizer.object', 'serializer.normalizer.object')
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $context = ['circular_reference_handler' => new Reference('foo'), 'max_depth_handler' => new Reference('bar')];

        $bindings = $container->getDefinition('app.normalizer.object.api')->getBindings();
        $this->assertEquals(new BoundArgument($context, false), $bindings['array $defaultContext']);
    }

    public function testNamedSerializerChildDefinitionsInheritTheClassOfTheirParents()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.circular_reference_handler', 'foo');
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.object', ObjectNormalizer::class);
        $container->setAlias('app.normalizer.alias', 'serializer.normalizer.object');
        $container->registerChild('app.normalizer.abstract', 'app.normalizer.alias')->setAbstract(true);
        $container->registerChild('app.normalizer.object', 'app.normalizer.abstract')
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);
        (new ResolveChildDefinitionsPass())->process($container);

        $definition = $container->getDefinition('app.normalizer.object.api');
        $this->assertSame(ObjectNormalizer::class, $definition->getClass());
        $this->assertEquals(new BoundArgument(['circular_reference_handler' => new Reference('foo')], false), $definition->getBindings()['array $defaultContext']);
    }

    public function testNamedSerializerNameConverterIsInjectedIntoChildDefinitions()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['name_converter' => 'some.converter'],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.name_converter.metadata_aware.abstract');
        $container->register('n', ObjectNormalizer::class)
            ->setArguments([null, new Reference('serializer.name_converter.metadata_aware')])
        ;
        $container->registerChild('n.inherited', 'n')
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;
        $container->registerChild('n.replaced', 'n')
            ->replaceArgument(1, new Reference('serializer.name_converter.metadata_aware'))
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;
        $container->registerChild('n.overridden', 'n')
            ->replaceArgument(1, new Reference('app.name_converter'))
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;
        $container->register('n.abstract', ObjectNormalizer::class)->setAbstract(true);
        $container->registerChild('n.appended', 'n.abstract')
            ->setArguments([null, new Reference('serializer.name_converter.metadata_aware')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);
        (new ResolveChildDefinitionsPass())->process($container);

        $nameConverter = new Reference('serializer.name_converter.metadata_aware.'.ContainerBuilder::hash('some.converter'));
        $this->assertEquals($nameConverter, $container->getDefinition('n.inherited.api')->getArgument(1));
        $this->assertEquals($nameConverter, $container->getDefinition('n.replaced.api')->getArgument(1));
        $this->assertEquals(new Reference('app.name_converter'), $container->getDefinition('n.overridden.api')->getArgument(1));
        $this->assertEquals($nameConverter, $container->getDefinition('n.appended.api')->getArgument(1));
        $this->assertEquals(new Reference('serializer.name_converter.metadata_aware'), $container->getDefinition('n.inherited')->getArgument(1));
    }

    public function testNamedSerializerNormalizersGetTheirOwnInstanceOfTheNormalizersTheyDependOn()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['name_converter' => 'some.converter'],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.name_converter.metadata_aware.abstract');
        $container->register('serializer.normalizer.property', PropertyNormalizer::class)
            ->setArguments([null, new Reference('serializer.name_converter.metadata_aware')])
        ;
        $container->register('n')
            ->setArguments([new Reference('serializer.normalizer.property')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        self::processNamedSerializers($container);

        $this->assertEquals(new Reference('serializer.normalizer.property'), $container->getDefinition('n')->getArgument(0));
        $this->assertEquals(new Reference('serializer.normalizer.property.api'), $container->getDefinition('n.api')->getArgument(0));
        $this->assertEquals([new Reference('n.api')], $container->getDefinition('serializer.api')->getArgument(0));

        $nameConverter = new Reference('serializer.name_converter.metadata_aware.'.ContainerBuilder::hash('some.converter'));
        $this->assertEquals($nameConverter, $container->getDefinition('serializer.normalizer.property.api')->getArgument(1));
    }

    #[TestWith([10])]
    #[TestWith([-10])]
    public function testNamedSerializerNormalizersShareTheNormalizersTheyDependOnWithTheNamedSerializer(int $priority)
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => ['foo' => 'bar']],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.property', PropertyNormalizer::class)
            ->addTag('serializer.normalizer', ['serializer' => '*', 'priority' => $priority])
            ->addTag('serializer.encoder', ['serializer' => '*', 'priority' => $priority])
        ;
        $container->register('n')
            ->setArguments([new Reference('serializer.normalizer.property')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        self::processNamedSerializers($container);

        $this->assertEquals(new Reference('serializer.normalizer.property.api'), $container->getDefinition('n.api')->getArgument(0));
        $this->assertContainsEquals(new Reference('serializer.normalizer.property.api'), $container->getDefinition('serializer.api')->getArgument(0));

        $bindings = $container->getDefinition('serializer.normalizer.property.api')->getBindings();
        $this->assertEquals(new BoundArgument(['foo' => 'bar'], false), $bindings['array $defaultContext']);
    }

    public function testNamedSerializerDefaultContextIsSetOnTheNormalizersItsNormalizersDependOn()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => ['foo' => 'api']],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.property', PropertyNormalizer::class)
            ->setBindings(['array $defaultContext' => new BoundArgument(['foo' => 'default'], false)])
        ;
        $container->register('n')
            ->setArguments([new Reference('serializer.normalizer.property')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        self::processNamedSerializers($container);

        $this->assertEquals(new BoundArgument(['foo' => 'default'], false), $container->getDefinition('serializer.normalizer.property')->getBindings()['array $defaultContext']);
        $this->assertSame([], $container->getDefinition('serializer.normalizer.property')->getArguments());
        $this->assertSame([null, null, null, null, null, ['foo' => 'api']], $container->getDefinition('serializer.normalizer.property.api')->getArguments());
    }

    public function testNamedSerializerKeepsTheExplicitDefaultContextOfTheNormalizersItsNormalizersDependOn()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['default_context' => ['foo' => 'api']],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('serializer.normalizer.property', PropertyNormalizer::class)
            ->setArguments([null, null, null, null, null, ['foo' => 'explicit']])
            ->setBindings(['array $defaultContext' => new BoundArgument(['foo' => 'default'], false)])
        ;
        $container->register('n')
            ->setArguments([new Reference('serializer.normalizer.property')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        self::processNamedSerializers($container);

        $this->assertSame(['foo' => 'explicit'], $container->getDefinition('serializer.normalizer.property.api')->getArgument(5));
    }

    public function testNamedSerializerNormalizersKeepReferencesToSerializers()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer', Serializer::class)->setArguments([null, null, []]);
        $container->register('app.serializer', Serializer::class);
        $container->register('n')
            ->setArguments([new Reference('serializer'), new Reference('app.serializer')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;

        self::processNamedSerializers($container);

        $this->assertEquals([new Reference('serializer'), new Reference('app.serializer')], $container->getDefinition('n.api')->getArguments());
        $this->assertFalse($container->hasDefinition('serializer.api.api'));
        $this->assertFalse($container->hasDefinition('app.serializer.api'));
    }

    public function testNamedSerializerNormalizersKeepTheBehaviorOfReferencesToSharedDependencies()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => []]);
        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('dependency', PropertyNormalizer::class);
        $container->register('n')
            ->setArguments([
                new Reference('dependency', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE),
                new Reference('dependency', ContainerBuilder::NULL_ON_INVALID_REFERENCE),
                new Reference('dependency'),
            ])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*']);

        self::processNamedSerializers($container);

        $arguments = $container->getDefinition('n.api')->getArguments();
        $this->assertSame(ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE, $arguments[0]->getInvalidBehavior());
        $this->assertSame(ContainerBuilder::NULL_ON_INVALID_REFERENCE, $arguments[1]->getInvalidBehavior());
        $this->assertSame(ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE, $arguments[2]->getInvalidBehavior());
        $this->assertSame(['dependency.api', 'dependency.api', 'dependency.api'], \array_map(\strval(...), $arguments));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNamedSerializerMimeMessageNormalizersDoNotShareState(bool $namedSerializerFirst)
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [
                'name_converter' => 'some.converter',
                'default_context' => ['datetime_format' => 'Y', 'skip_null_values' => true],
            ],
        ]);

        $container->register('serializer', Serializer::class)->setArguments([[], [], []])->setPublic(true);
        $container->register('metadata.loader', AttributeLoader::class);
        $container->register('metadata.factory', ClassMetadataFactory::class)->setArguments([new Reference('metadata.loader')]);
        $container->register('serializer.name_converter.metadata_aware.abstract', MetadataAwareNameConverter::class)
            ->setAbstract(true)
            ->setArguments([new Reference('metadata.factory')]);
        $container->registerChild('serializer.name_converter.metadata_aware', 'serializer.name_converter.metadata_aware.abstract');
        $container->register('some.converter', CamelCaseToSnakeCaseNameConverter::class);
        $container->register('serializer.normalizer.property', PropertyNormalizer::class)
            ->setArguments([null, new Reference('serializer.name_converter.metadata_aware'), null, null, null]);
        $container->register('serializer.normalizer.mime_message', MimeMessageNormalizer::class)
            ->setArguments([new Reference('serializer.normalizer.property')])
            ->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('serializer.normalizer.datetime', DateTimeNormalizer::class)
            ->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('serializer.encoder.json', JsonEncoder::class)
            ->setArguments([null, null])
            ->addTag('serializer.encoder', ['serializer' => '*']);

        (new SerializerPass())->process($container);
        $container->getDefinition('serializer.api')->setPublic(true);
        $container->addCompilerPass(new NamedSerializerNestedNormalizersPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $container->get($namedSerializerFirst ? 'serializer.api' : 'serializer');
        $container->get($namedSerializerFirst ? 'serializer' : 'serializer.api');

        $email = (new Email())->text('Body')->date(new \DateTimeImmutable('2020-01-02 03:04:05 +00:00'));
        $defaultData = $container->get('serializer')->normalize($email);
        $namedData = $container->get('serializer.api')->normalize($email);

        $this->assertArrayHasKey('textCharset', $defaultData);
        $this->assertArrayHasKey('html', $defaultData);
        $this->assertSame('2020-01-02T03:04:05+00:00', $defaultData['headers']['date'][0]['dateTime']);
        $this->assertArrayHasKey('text_charset', $namedData);
        $this->assertArrayNotHasKey('html', $namedData);
        $this->assertSame('2020', $namedData['headers']['date'][0]['date_time']);
    }

    #[TestWith([false, ['serializer.api']])]
    #[TestWith([false, ['serializer', 'serializer.api']])]
    #[TestWith([false, ['serializer.api', 'serializer']])]
    #[TestWith([true, ['serializer.api']])]
    #[TestWith([true, ['serializer', 'serializer.api']])]
    #[TestWith([true, ['serializer.api', 'serializer']])]
    public function testNamedSerializerIsSetOnItsCopiesOfTheNormalizersItDoesNotInclude(bool $debug, array $serializerIds)
    {
        $container = self::createContainerWithObjectNormalizer($debug, false);
        $container->register('app.normalizer', DeepObjectPopulateChildNormalizer::class)
            ->setArguments([new Reference('serializer.normalizer.object')])
            ->addTag('serializer.normalizer', ['serializer' => '*']);

        $this->assertEachSerializerNormalizesWithItsOwnContext($container, $serializerIds);
    }

    #[DataProvider('provideAutowiredNestedNormalizers')]
    public function testNamedSerializerGetsItsOwnInstanceOfAutowiredNestedNormalizers(string $class, bool $includeBuiltInNormalizers, bool $lazy, bool $debug, array $serializerIds)
    {
        $container = self::createContainerWithObjectNormalizer($debug, $includeBuiltInNormalizers);
        $container->getDefinition('serializer.normalizer.object')->setLazy($lazy);
        $container->setAlias(ObjectNormalizer::class, 'serializer.normalizer.object');
        $container->register('app.normalizer', $class)
            ->setAutowired(true)
            ->addTag('serializer.normalizer', ['serializer' => '*']);

        $this->assertEachSerializerNormalizesWithItsOwnContext($container, $serializerIds);
    }

    public static function provideAutowiredNestedNormalizers(): iterable
    {
        foreach ([DeepObjectPopulateChildTypedNormalizer::class, DeepObjectPopulateChildNormalizer::class] as $class) {
            foreach ([false, true] as $debug) {
                foreach ([['serializer.api'], ['serializer', 'serializer.api'], ['serializer.api', 'serializer']] as $serializerIds) {
                    yield [$class, false, false, $debug, $serializerIds];
                }
            }

            yield [$class, true, false, false, ['serializer.api']];

            yield [$class, false, true, false, ['serializer.api', 'serializer']];
        }
    }

    #[TestWith([['serializer.api']])]
    #[TestWith([['serializer', 'serializer.api']])]
    #[TestWith([['serializer.api', 'serializer']])]
    public function testNamedSerializerGetsItsOwnInstanceOfDecoratedNestedNormalizers(array $serializerIds)
    {
        $container = self::createContainerWithObjectNormalizer(false, false);
        $container->register('serializer.data_collector', SerializerDataCollector::class);
        $container->register('app.decorator', TraceableNormalizer::class)
            ->setDecoratedService('serializer.normalizer.object')
            ->setArguments([new Reference('app.decorator.inner'), new Reference('serializer.data_collector'), 'default']);
        $container->register('app.normalizer', DeepObjectPopulateChildNormalizer::class)
            ->setAutowired(true)
            ->addTag('serializer.normalizer', ['serializer' => '*']);

        $this->assertEachSerializerNormalizesWithItsOwnContext($container, $serializerIds);
        $this->assertArrayHasKey('app.decorator.api', $container->getRemovedIds());
        $this->assertArrayHasKey('app.decorator.inner.api', $container->getRemovedIds());
    }

    public function testNamedSerializerIsSetOnItsCopiesOfTheNormalizersItDoesNotIncludeThroughTheirAwareInterfaces()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', ['api' => []]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->register('dependency', TraceableNormalizer::class);
        $container->register('denormalizer', ArrayDenormalizer::class);
        $container->register('n')
            ->setArguments([new Reference('dependency'), new Reference('denormalizer')])
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*']);

        self::processNamedSerializers($container);

        $serializer = new Reference('serializer.api');
        $this->assertEquals([['setSerializer', [$serializer]], ['setDenormalizer', [$serializer]], ['setNormalizer', [$serializer]]], $container->getDefinition('dependency.api')->getMethodCalls());
        $this->assertEquals([['setDenormalizer', [$serializer]]], $container->getDefinition('denormalizer.api')->getMethodCalls());
        $this->assertSame([], $container->getDefinition('n.api')->getMethodCalls());
        $this->assertSame([], $container->getDefinition('dependency')->getMethodCalls());
    }

    public function testCircularParentDefinitionsAreLeftToResolveChildDefinitionsPass()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('.serializer.named_serializers', [
            'api' => [],
        ]);

        $container->register('serializer')->setArguments([null, null, []]);
        $container->setDefinition('n1', new ChildDefinition('n2'))
            ->addTag('serializer.normalizer', ['serializer' => '*'])
            ->addTag('serializer.encoder', ['serializer' => '*'])
        ;
        $container->setDefinition('n2', new ChildDefinition('n1'));

        $serializerPass = new SerializerPass();
        $serializerPass->process($container);

        $this->expectException(ServiceCircularReferenceException::class);

        (new ResolveChildDefinitionsPass())->process($container);
    }

    private static function processNamedSerializers(ContainerBuilder $container): void
    {
        (new SerializerPass())->process($container);
        (new ResolveChildDefinitionsPass())->process($container);
        (new NamedSerializerNestedNormalizersPass())->process($container);
    }

    private static function createContainerWithObjectNormalizer(bool $debug, bool $includeBuiltInNormalizers): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('.serializer.named_serializers', [
            'api' => ['include_built_in_normalizers' => $includeBuiltInNormalizers, 'default_context' => ['datetime_format' => 'Y']],
        ]);

        $container->register('serializer', Serializer::class)->setArguments([[], [], []])->setPublic(true);
        $container->register('serializer.normalizer.object', ObjectNormalizer::class)
            ->setArguments([null, null, null, null, null, null])
            ->addTag('serializer.normalizer', ['built_in' => true, 'priority' => -1000]);
        $container->register('serializer.normalizer.datetime', DateTimeNormalizer::class)
            ->addTag('serializer.normalizer', ['serializer' => '*']);
        $container->register('serializer.encoder.json', JsonEncoder::class)
            ->setArguments([null, null])
            ->addTag('serializer.encoder', ['serializer' => '*']);

        if ($debug) {
            $container->register('serializer.data_collector', SerializerDataCollector::class);
            $container->register('debug.serializer', TraceableSerializer::class)
                ->setDecoratedService('serializer')
                ->setArguments([new Reference('debug.serializer.inner'), new Reference('serializer.data_collector'), 'default']);
        }

        return $container;
    }

    private function assertEachSerializerNormalizesWithItsOwnContext(ContainerBuilder $container, array $serializerIds): void
    {
        (new SerializerPass())->process($container);
        $container->getDefinition('serializer.api')->setPublic(true);
        $container->addCompilerPass(new NamedSerializerNestedNormalizersPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $class = 'NamedSerializerContainer'.md5($this->name().$this->dataName());
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $child = new DeepObjectPopulateChildDummy();
        $child->foo = new \DateTimeImmutable('2020-01-02 03:04:05 +00:00');
        $expected = [
            'serializer' => ['foo' => '2020-01-02T03:04:05+00:00', 'bar' => null],
            'serializer.api' => ['foo' => '2020', 'bar' => null],
        ];

        foreach ([new $class(), $container] as $compiledContainer) {
            foreach ($serializerIds as $id) {
                $compiledContainer->get($id);
            }

            foreach ($serializerIds as $id) {
                $this->assertSame($expected[$id], $compiledContainer->get($id)->normalize($child));
            }
        }
    }
}
