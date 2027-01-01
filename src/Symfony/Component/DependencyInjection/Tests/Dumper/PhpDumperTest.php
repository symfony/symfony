<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Dumper;

use Bar\FooLazyClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Argument\RewindableGenerator;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocator as ArgumentServiceLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\EnvParameterException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\ParameterCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\NullDumper;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DependencyInjection\Tests\Compiler\AAndIInterfaceConsumer;
use Symfony\Component\DependencyInjection\Tests\Compiler\AAndIInterfaceImplementation;
use Symfony\Component\DependencyInjection\Tests\Compiler\AInterface;
use Symfony\Component\DependencyInjection\Tests\Compiler\EInterface;
use Symfony\Component\DependencyInjection\Tests\Compiler\EnvAutowireWithMissingArgument;
use Symfony\Component\DependencyInjection\Tests\Compiler\F;
use Symfony\Component\DependencyInjection\Tests\Compiler\FinalLazyProxyImplementation;
use Symfony\Component\DependencyInjection\Tests\Compiler\Foo;
use Symfony\Component\DependencyInjection\Tests\Compiler\FooVoid;
use Symfony\Component\DependencyInjection\Tests\Compiler\IInterface;
use Symfony\Component\DependencyInjection\Tests\Compiler\LazyProxyTestInterface;
use Symfony\Component\DependencyInjection\Tests\Compiler\Listener1;
use Symfony\Component\DependencyInjection\Tests\Compiler\Listener2;
use Symfony\Component\DependencyInjection\Tests\Compiler\ListenerResolver;
use Symfony\Component\DependencyInjection\Tests\Compiler\MyCallable;
use Symfony\Component\DependencyInjection\Tests\Compiler\MyFactory;
use Symfony\Component\DependencyInjection\Tests\Compiler\MyInlineService;
use Symfony\Component\DependencyInjection\Tests\Compiler\NullableIntersectionLazyConsumer;
use Symfony\Component\DependencyInjection\Tests\Compiler\SingleMethodInterface;
use Symfony\Component\DependencyInjection\Tests\Compiler\Wither;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Bar;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarTagClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\CustomDefinition;
use Symfony\Component\DependencyInjection\Tests\Fixtures\DependencyContainer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\DependencyContainerInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooClassWithEnumAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooTagClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooWithAbstractArgument;
use Symfony\Component\DependencyInjection\Tests\Fixtures\NewInInitializer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ScalarFactory;
use Symfony\Component\DependencyInjection\Tests\Fixtures\StubbedTranslator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TestDefinition1;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TestServiceSubscriber;
use Symfony\Component\DependencyInjection\Tests\Fixtures\WitherStaticReturnType;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\VarExporter\LazyObjectInterface;

require_once __DIR__.'/../Fixtures/includes/autowiring_classes.php';
require_once __DIR__.'/../Fixtures/includes/classes.php';
require_once __DIR__.'/../Fixtures/includes/foo.php';
require_once __DIR__.'/../Fixtures/includes/foo_lazy.php';
require_once __DIR__.'/../Fixtures/includes/fixture_app_services.php';

class PhpDumperTest extends TestCase
{
    protected static string $fixturesPath;

    public static function setUpBeforeClass(): void
    {
        self::$fixturesPath = realpath(__DIR__.'/../Fixtures');
    }

    public function testDump()
    {
        $container = new ContainerBuilder();
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services1.php', $dumper->dump(), '->dump() dumps an empty container as an empty PHP class');
        $this->assertStringEqualsGeneratedFile('services1-1.php', $dumper->dump(['class' => 'Container', 'base_class' => 'AbstractContainer', 'namespace' => 'Symfony\Component\DependencyInjection\Dump']), '->dump() takes a class and a base_class options');
    }

    public function testDumpOptimizationString()
    {
        $definition = new Definition();
        $definition->setClass('stdClass');
        $definition->addArgument([
            'only dot' => '.',
            'concatenation as value' => '.\'\'.',
            'concatenation from the start value' => '\'\'.',
            '.' => 'dot as a key',
            '.\'\'.' => 'concatenation as a key',
            '\'\'.' => 'concatenation from the start key',
            'optimize concatenation' => 'string1%some_string%string2',
            'optimize concatenation with empty string' => 'string1%empty_value%string2',
            'optimize concatenation from the start' => '%empty_value%start',
            'optimize concatenation at the end' => 'end%empty_value%',
            'new line' => "string with \nnew line",
        ]);
        $definition->setPublic(true);

        $container = new ContainerBuilder();
        $container->setResourceTracking(false);
        $container->setDefinition('test', $definition);
        $container->setParameter('empty_value', '');
        $container->setParameter('some_string', '-');
        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services10.php', $dumper->dump(), '->dump() dumps an empty container as an empty PHP class');
    }

    public function testDumpRelativeDir()
    {
        $definition = new Definition();
        $definition->setClass('stdClass');
        $definition->addArgument('%foo%');
        $definition->addArgument(['%foo%' => '%buz%/']);
        $definition->setPublic(true);

        $container = new ContainerBuilder();
        $container->setDefinition('test', $definition);
        $container->setParameter('foo', 'file://'.\dirname(__DIR__));
        $container->setParameter('bar', __DIR__);
        $container->setParameter('baz', '%bar%/PhpDumperTest.php');
        $container->setParameter('buz', \dirname(__DIR__, 2));
        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services12.php', $dumper->dump(['file' => __FILE__]), '->dump() dumps __DIR__ relative strings');
    }

    public function testDumpCustomContainerClassWithoutConstructor()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('custom_container_class_without_constructor.php', $dumper->dump(['base_class' => 'NoConstructorContainer', 'namespace' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\Container']));
    }

    public function testDumpCustomContainerClassConstructorWithoutArguments()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('custom_container_class_constructor_without_arguments.php', $dumper->dump(['base_class' => 'ConstructorWithoutArgumentsContainer', 'namespace' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\Container']));
    }

    public function testDumpCustomContainerClassWithOptionalArgumentLessConstructor()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('custom_container_class_with_optional_constructor_arguments.php', $dumper->dump(['base_class' => 'ConstructorWithOptionalArgumentsContainer', 'namespace' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\Container']));
    }

    public function testDumpCustomContainerClassWithTypedParameterBagCanBeInstantiated()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);
        $code = $dumper->dump(['base_class' => 'ContainerWithTypedParameterBag', 'class' => 'CompiledContainerWithTypedParameterBag', 'namespace' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\Container']);

        // The compiled container must not assign null to a potentially typed $parameterBag property
        $this->assertStringNotContainsString('$this->parameterBag = null', $code);
        $this->assertStringContainsString('unset($this->parameterBag)', $code);

        // Verify the compiled container can actually be instantiated without TypeError
        eval('?>'.$code);
        $compiledContainer = new \Symfony\Component\DependencyInjection\Tests\Fixtures\Container\CompiledContainerWithTypedParameterBag();
        $this->assertTrue($compiledContainer->isCompiled());

        $this->assertInstanceOf(FrozenParameterBag::class, $compiledContainer->getParameterBag());
    }

    public function testDumpCustomContainerClassWithMandatoryArgumentLessConstructor()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('custom_container_class_with_mandatory_constructor_arguments.php', $dumper->dump(['base_class' => 'ConstructorWithMandatoryArgumentsContainer', 'namespace' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\Container']));
    }

    public function testAddParameters()
    {
        $container = include self::$fixturesPath.'/containers/container8.php';
        $container->compile();
        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services8.php', $dumper->dump(), '->dump() dumps parameters');
    }

    public function testAddServiceWithoutCompilation()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot dump an uncompiled container.');
        $container = include self::$fixturesPath.'/containers/container9.php';
        new PhpDumper($container);
    }

    public function testAddService()
    {
        $container = include self::$fixturesPath.'/containers/container9.php';
        $container->compile();
        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services9_compiled.php', str_replace(str_replace('\\', '\\\\', self::$fixturesPath.\DIRECTORY_SEPARATOR.'includes'.\DIRECTORY_SEPARATOR), '%path%', $dumper->dump()), '->dump() dumps services');

        $container = new ContainerBuilder();
        $container->register('foo', 'FooClass')->addArgument(new \stdClass())->setPublic(true);
        $container->compile();
        $dumper = new PhpDumper($container);
        try {
            $dumper->dump();
            $this->fail('->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
        } catch (\Exception $e) {
            $this->assertInstanceOf(RuntimeException::class, $e, '->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
            $this->assertEquals('Unable to dump a service container if a parameter is an object or a resource, got "stdClass".', $e->getMessage(), '->dump() throws a RuntimeException if the container to be dumped has reference to objects or resources');
        }
    }

    public function testDumpAsFiles()
    {
        $container = include self::$fixturesPath.'/containers/container9.php';
        $container->getDefinition('bar')->addTag('hot');
        $container->register('non_shared_foo', \Bar\FooClass::class)
            ->setFile(realpath(self::$fixturesPath.'/includes/foo.php'))
            ->setShared(false)
            ->setPublic(true);
        $container->register('throwing_one', \Bar\FooClass::class)
            ->addArgument(new Reference('errored_one', ContainerBuilder::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE))
            ->setPublic(true);
        $container->register('errored_one', 'stdClass')
            ->addError('No-no-no-no');
        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'hot_path_tag' => 'hot', 'inline_factories' => false, 'inline_class_loader' => false]), true);
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }
        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services9_as_files.txt', $dump);
    }

    public function testDumpAsFilesWithTypedReference()
    {
        $container = include self::$fixturesPath.'/containers/container10.php';
        $container->getDefinition('foo')->addTag('hot');
        $container->register('bar', 'stdClass');
        $container->register('closure', 'stdClass')
            ->setProperty('closures', [
                new ServiceClosureArgument(new TypedReference('foo', \stdClass::class, $container::IGNORE_ON_UNINITIALIZED_REFERENCE)),
            ])
            ->setPublic(true);
        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'hot_path_tag' => 'hot', 'inline_factories' => false, 'inline_class_loader' => false]), true);
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }

        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services10_as_files.txt', $dump);
    }

    public function testDumpAsFilesWithFactoriesInlined()
    {
        $container = include self::$fixturesPath.'/containers/container9.php';

        $container->getDefinition('bar')->addTag('hot');
        $container->register('non_shared_foo', \Bar\FooClass::class)
            ->setFile(realpath(self::$fixturesPath.'/includes/foo.php'))
            ->setShared(false)
            ->setPublic(true);
        $container->register('throwing_one', \Bar\FooClass::class)
            ->addArgument(new Reference('errored_one', ContainerBuilder::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE))
            ->setPublic(true);
        $container->register('errored_one', 'stdClass')
            ->addError('No-no-no-no');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'hot_path_tag' => 'hot', 'build_time' => 1563381341, 'inline_factories' => true, 'inline_class_loader' => true]), true);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }
        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services9_inlined_factories.txt', $dump);
    }

    public function testDumpAsFilesWithFactoriesInlinedWithTaggedIterator()
    {
        $container = new ContainerBuilder();
        $container
            ->register('foo', FooClass::class)
            ->addMethodCall('setOtherInstances', [new TaggedIteratorArgument('foo')])
            ->setShared(false)
            ->setPublic(true);

        $container
            ->register('Bar', 'Bar')
            ->addTag('foo');

        $container
            ->register('stdClass', '\stdClass')
            ->addTag('foo');

        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'hot_path_tag' => 'hot', 'build_time' => 1563381341, 'inline_factories' => true, 'inline_class_loader' => true]), true);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }

        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services9_inlined_factories_with_tagged_iterrator.txt', $dump);
    }

    public function testTaggedIteratorServicesRemainSharedWhenUsedByFactory()
    {
        PhpDumperTest_TaggedIteratorService::reset();

        $container = new ContainerBuilder();
        $container
            ->register('tagged_service', PhpDumperTest_TaggedIteratorService::class)
            ->addTag('tag1');
        $container
            ->register('wrapper', PhpDumperTest_TaggedIteratorWrapper::class)
            ->setFactory([new Reference('wrapper_factory'), 'create'])
            ->setPublic(true);
        $container
            ->register('wrapper_factory', PhpDumperTest_TaggedIteratorWrapperFactory::class)
            ->setArguments([new TaggedIteratorArgument('tag1')]);

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Tagged_Iterator_Factory']));

        $compiled = new \Symfony_DI_PhpDumper_Test_Tagged_Iterator_Factory();
        $wrapper = $compiled->get('wrapper');

        $firstIteration = iterator_to_array($wrapper->getTaggedServices(), false);
        $secondIteration = iterator_to_array($wrapper->getTaggedServices(), false);

        $this->assertCount(1, $firstIteration);
        $this->assertSame($firstIteration, $secondIteration);
        $this->assertSame(1, PhpDumperTest_TaggedIteratorService::$constructed);
    }

    public function testTaggedClassMapArgument()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class, BarTagClass::class)->addResourceTag('my_tag', ['key' => 'bar']);
        $container->register(FooTagClass::class, FooTagClass::class)->addResourceTag('my_tag', ['key' => 'foo']);
        $container->register('tagged_class_map', 'stdClass')
            ->setProperty('classMap', new TaggedClassMapArgument('my_tag', 'key'))
            ->setPublic(true);

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Tagged_Class_Map']));

        $compiled = new \Symfony_DI_PhpDumper_Test_Tagged_Class_Map();

        $this->assertSame(['bar' => BarTagClass::class, 'foo' => FooTagClass::class], $compiled->get('tagged_class_map')->classMap);
    }

    public function testDumpAsFilesWithLazyFactoriesInlined()
    {
        $container = new ContainerBuilder();
        $container->setParameter('lazy_foo_class', \Bar\FooClass::class);
        $container->setParameter('container.dumper.inline_factories', true);
        $container->setParameter('container.dumper.inline_class_loader', true);

        $container->register('lazy_foo', \Bar\FooClass::class)
            ->addArgument(new Definition(FooLazyClass::class))
            ->setPublic(true)
            ->setLazy(true);

        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'hot_path_tag' => 'hot', 'build_time' => 1563381341, 'inline_factories' => true, 'inline_class_loader' => true]), true);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }
        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services9_lazy_inlined_factories.txt', $dump);
    }

    public function testServicesWithAnonymousFactories()
    {
        $container = include self::$fixturesPath.'/containers/container19.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services19.php', $dumper->dump(), '->dump() dumps services with anonymous factories');
    }

    public function testAddServiceIdWithUnsupportedCharacters()
    {
        $class = 'Symfony_DI_PhpDumper_Test_Unsupported_Characters';
        $container = new ContainerBuilder();
        $container->setParameter("'", 'oh-no');
        $container->register('foo*/oh-no', 'FooClass')->setPublic(true);
        $container->register('bar$', 'FooClass')->setPublic(true);
        $container->register('bar$!', 'FooClass')->setPublic(true);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_unsupported_characters.php', $dumper->dump(['class' => $class]));

        require_once self::$fixturesPath.'/php/services_unsupported_characters.php';

        $this->assertTrue(method_exists($class, 'getFooOhNoService'));
        $this->assertTrue(method_exists($class, 'getBarService'));
        $this->assertTrue(method_exists($class, 'getBar2Service'));
    }

    public function testDeprecatedAliasWithUnsupportedCharacters()
    {
        $class = 'Symfony_DI_PhpDumper_Test_Deprecated_Alias_With_Unsupported_Characters';
        $container = new ContainerBuilder();
        $container->register('foo*/target', \stdClass::class)->setPublic(true);
        $container->setAlias('foo*/alias', 'foo*/target')->setPublic(true)->setDeprecated('foo/bar', '1.0', '');
        $container->compile();
        $dumper = new PhpDumper($container);
        $code = $dumper->dump(['class' => $class]);

        $this->assertStringContainsString("     * Gets the public 'foo*\\/alias' alias.\n     *\n     * @return object The \"foo*\\/target\" service.\n     */\n", $code);

        eval('?>'.$code);

        $this->assertTrue((new $class())->has('foo*/alias'));
    }

    public function testConflictingServiceIds()
    {
        $class = 'Symfony_DI_PhpDumper_Test_Conflicting_Service_Ids';
        $container = new ContainerBuilder();
        $container->register('foo_bar', 'FooClass')->setPublic(true);
        $container->register('foobar', 'FooClass')->setPublic(true);
        $container->compile();
        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class]));

        $this->assertTrue(method_exists($class, 'getFooBarService'));
        $this->assertTrue(method_exists($class, 'getFoobar2Service'));
    }

    public function testConflictingMethodsWithParent()
    {
        $class = 'Symfony_DI_PhpDumper_Test_Conflicting_Method_With_Parent';
        $container = new ContainerBuilder();
        $container->register('bar', 'FooClass')->setPublic(true);
        $container->register('foo_bar', 'FooClass')->setPublic(true);
        $container->compile();
        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump([
            'class' => $class,
            'base_class' => 'Symfony\Component\DependencyInjection\Tests\Fixtures\containers\CustomContainer',
        ]));

        $this->assertTrue(method_exists($class, 'getBar2Service'));
        $this->assertTrue(method_exists($class, 'getFoobar2Service'));
    }

    #[DataProvider('provideInvalidFactories')]
    public function testInvalidFactories($factory)
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot dump definition');
        $container = new ContainerBuilder();
        $def = new Definition('stdClass');
        $def->setPublic(true);
        $def->setFactory($factory);
        $container->setDefinition('bar', $def);
        $container->compile();
        $dumper = new PhpDumper($container);
        $dumper->dump();
    }

    public static function provideInvalidFactories()
    {
        return [
            [['', 'method']],
            [['class', '']],
            [['...', 'method']],
            [['class', '...']],
        ];
    }

    public function testAliases()
    {
        $container = include self::$fixturesPath.'/containers/container9.php';
        $container->setParameter('foo_bar', 'foo_bar');
        $container->compile();
        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Aliases']));

        $container = new \Symfony_DI_PhpDumper_Test_Aliases();
        $foo = $container->get('foo');
        $this->assertSame($foo, $container->get('alias_for_foo'));
        $this->assertSame($foo, $container->get('alias_for_alias'));
    }

    public function testFrozenContainerWithoutAliases()
    {
        $container = new ContainerBuilder();
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Frozen_No_Aliases']));

        $container = new \Symfony_DI_PhpDumper_Test_Frozen_No_Aliases();
        $this->assertFalse($container->has('foo'));
    }

    public function testOverrideServiceWhenUsingADumpedContainer()
    {
        require_once self::$fixturesPath.'/php/services9_compiled.php';

        $container = new \ProjectServiceContainer();
        $container->get('decorator_service');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "decorator_service" service is already initialized, you cannot replace it.');
        $container->set('decorator_service', new \stdClass());
    }

    public function testDumpAutowireData()
    {
        $container = include self::$fixturesPath.'/containers/container24.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services24.php', $dumper->dump());
    }

    /**
     * The test must be marked as ignoring deprecations as it always expects a deprecation.
     */
    #[IgnoreDeprecations]
    public function testDeprecatedParameters()
    {
        $container = include self::$fixturesPath.'/containers/container_deprecated_parameters.php';

        $this->expectUserDeprecationMessage('Since symfony/test 6.3: The parameter "foo_class" is deprecated.');
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_deprecated_parameters.php', $dumper->dump());
    }

    /**
     * The test must be marked as ignoring deprecations as it always expects a deprecation.
     */
    #[IgnoreDeprecations]
    public function testDeprecatedParametersAsFiles()
    {
        $container = include self::$fixturesPath.'/containers/container_deprecated_parameters.php';

        $this->expectUserDeprecationMessage('Since symfony/test 6.3: The parameter "foo_class" is deprecated.');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'inline_factories_parameter' => false, 'inline_class_loader_parameter' => false]), true);

        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services_deprecated_parameters_as_files.txt', $dump);
    }

    public function testNonEmptyParameters()
    {
        $container = include self::$fixturesPath.'/containers/container_nonempty_parameters.php';
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_nonempty_parameters.php', $dumper->dump());
    }

    public function testNonEmptyParametersAsFiles()
    {
        $container = include self::$fixturesPath.'/containers/container_nonempty_parameters.php';
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__, 'inline_factories_parameter' => false, 'inline_class_loader_parameter' => false]), true);

        $this->assertStringMatchesFormatFile(self::$fixturesPath.'/php/services_nonempty_parameters_as_files.txt', $dump);
    }

    public function testEnvInId()
    {
        $container = include self::$fixturesPath.'/containers/container_env_in_id.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_env_in_id.php', $dumper->dump());
    }

    public function testEnvParameter()
    {
        $rand = mt_rand();
        putenv('Baz='.$rand);
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services26.yml');
        $container->setParameter('env(json_file)', self::$fixturesPath.'/array.json');
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services26.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_EnvParameters', 'file' => self::$fixturesPath.'/php/services26.php', 'inline_factories' => false, 'inline_class_loader' => false]));

        require self::$fixturesPath.'/php/services26.php';
        $container = new \Symfony_DI_PhpDumper_Test_EnvParameters();
        $this->assertSame($rand, $container->getParameter('baz'));
        $this->assertSame([123, 'abc'], $container->getParameter('json'));
        $this->assertSame('sqlite:///foo/bar/var/data.db', $container->getParameter('db_dsn'));
        putenv('Baz');
    }

    public function testEnvParameterWithDot()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(dynamic.var)', 'test_value');
        $container->setParameter('test_with_dot', '%env(dynamic.var)%');
        $container->compile();
        $dumper = new PhpDumper($container);
        $dumped = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_EnvWithDot']);

        $this->assertStringContainsString("'test_with_dot' => \$container->getEnv('dynamic.var')", $dumped, 'Parameter with dot should be in getDynamicParameter');

        if (preg_match('/protected function getDefaultParameters\(\): array\s*\{\s*return \[(.*?)\];/s', $dumped, $matches)) {
            $this->assertStringNotContainsString("'test_with_dot'", $matches[1], 'Parameter with dot should be dynamic in getDynamicParameter');
        }
    }

    public function testResolvedBase64EnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', base64_encode('world'));
        $container->setParameter('hello', '%env(base64:foo)%');
        $container->compile(true);

        $expected = [
            'env(foo)' => 'd29ybGQ=',
            'hello' => 'world',
        ];
        $this->assertSame($expected, $container->getParameterBag()->all());
    }

    public function testDumpedBase64EnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', base64_encode('world'));
        $container->setParameter('hello', '%env(base64:foo)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_base64_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Base64Parameters']));

        require self::$fixturesPath.'/php/services_base64_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_Base64Parameters();
        $this->assertSame('world', $container->getParameter('hello'));
    }

    public function testDumpedCsvEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', 'foo,bar');
        $container->setParameter('hello', '%env(csv:foo)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_csv_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_CsvParameters']));

        require self::$fixturesPath.'/php/services_csv_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_CsvParameters();
        $this->assertSame(['foo', 'bar'], $container->getParameter('hello'));
    }

    public function testDumpedDefaultEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('fallback_param', 'baz');
        $container->setParameter('fallback_env', '%env(foobar)%');
        $container->setParameter('env(foobar)', 'foobaz');
        $container->setParameter('env(foo)', '{"foo": "bar"}');
        $container->setParameter('hello', '%env(default:fallback_param:bar)%');
        $container->setParameter('hello-bar', '%env(default:fallback_env:key:baz:json:foo)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_default_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_DefaultParameters']));

        require self::$fixturesPath.'/php/services_default_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_DefaultParameters();
        $this->assertSame('baz', $container->getParameter('hello'));
        $this->assertSame('foobaz', $container->getParameter('hello-bar'));
    }

    public function testDumpedUrlEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', 'postgres://user@localhost:5432/database?sslmode=disable');
        $container->setParameter('hello', '%env(url:foo)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_url_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_UrlParameters']));

        require self::$fixturesPath.'/php/services_url_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_UrlParameters();
        $this->assertSame([
            'scheme' => 'postgres',
            'host' => 'localhost',
            'port' => 5432,
            'user' => 'user',
            'path' => 'database',
            'query' => 'sslmode=disable',
            'pass' => null,
            'fragment' => null,
        ], $container->getParameter('hello'));
    }

    public function testDumpedQueryEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', 'foo=bar&baz[]=qux');
        $container->setParameter('hello', '%env(query_string:foo)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_query_string_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_QueryStringParameters']));

        require self::$fixturesPath.'/php/services_query_string_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_QueryStringParameters();
        $this->assertSame([
            'foo' => 'bar',
            'baz' => ['qux'],
        ], $container->getParameter('hello'));
    }

    public function testDumpedJsonEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', '["foo","bar"]');
        $container->setParameter('env(bar)', 'null');
        $container->setParameter('hello', '%env(json:foo)%');
        $container->setParameter('hello-bar', '%env(json:bar)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_json_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_JsonParameters']));

        putenv('foobar="hello"');
        require self::$fixturesPath.'/php/services_json_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_JsonParameters();
        $this->assertSame(['foo', 'bar'], $container->getParameter('hello'));
        $this->assertNull($container->getParameter('hello-bar'));
    }

    public function testCustomEnvParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', str_rot13('world'));
        $container->setParameter('hello', '%env(rot13:foo)%');
        $container->register(Rot13EnvVarProcessor::class)->addTag('container.env_var_processor')->setPublic(true);
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_rot13_env.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Rot13Parameters']));

        require self::$fixturesPath.'/php/services_rot13_env.php';
        $container = new \Symfony_DI_PhpDumper_Test_Rot13Parameters();
        $this->assertSame('world', $container->getParameter('hello'));
    }

    public function testFileEnvProcessor()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(foo)', __FILE__);
        $container->setParameter('random', '%env(file:foo)%');
        $container->compile(true);

        $this->assertStringEqualsFile(__FILE__, $container->getParameter('random'));
    }

    public function testUnusedEnvParameter()
    {
        $this->expectException(EnvParameterException::class);
        $this->expectExceptionMessage('Environment variables "FOO" are never used. Please, check your container\'s configuration.');
        $container = new ContainerBuilder();
        $container->getParameter('env(FOO)');
        $container->compile();
        $dumper = new PhpDumper($container);
        $dumper->dump();
    }

    public function testEnvInAbstractDefinitionIsIgnoredWhenDefinitionIsRemoved()
    {
        $container = new ContainerBuilder();
        $container->register('abstract_service', Bar::class)
            ->setAbstract(true)
            ->setArgument('$quz', '%env(FOO)%')
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertGreaterThan(0, $container->getEnvCounters()['FOO']);
    }

    public function testEnvUsedByRemovedAutowiredServiceIsNotReportedAsNeverUsed()
    {
        $container = new ContainerBuilder();
        $container->register('foo', EnvAutowireWithMissingArgument::class)
            ->setAutowired(true)
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertGreaterThan(0, $container->getEnvCounters()['SOME_ENV']);
    }

    public function testEnvInDecoratorOfMissingServiceIsIgnored()
    {
        $container = new ContainerBuilder();
        $container->register('decorator', Bar::class)
            ->setDecoratedService('missing', null, 0, SymfonyContainerInterface::IGNORE_ON_INVALID_REFERENCE)
            ->setArgument('$quz', '%env(int:FOO)%')
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertGreaterThan(0, $container->getEnvCounters()['int:FOO']);
    }

    public function testEnvInMethodCallWithMissingServiceIsIgnored()
    {
        $container = new ContainerBuilder();
        $container->register('service', \ArrayObject::class)
            ->setPublic(true)
            ->addMethodCall('offsetSet', [new Reference('missing', SymfonyContainerInterface::IGNORE_ON_INVALID_REFERENCE), '%env(int:FOO)%'])
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertGreaterThan(0, $container->getEnvCounters()['int:FOO']);
    }

    public function testCircularDynamicEnv()
    {
        $this->expectException(ParameterCircularReferenceException::class);
        $this->expectExceptionMessage('Circular reference detected for parameter "env(resolve:DUMMY_ENV_VAR)" ("env(resolve:DUMMY_ENV_VAR)" > "env(resolve:DUMMY_ENV_VAR)").');
        $container = new ContainerBuilder();
        $container->setParameter('foo', '%bar%');
        $container->setParameter('bar', '%env(resolve:DUMMY_ENV_VAR)%');
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => $class = __FUNCTION__]);

        eval('?>'.$dump);
        $container = new $class();

        putenv('DUMMY_ENV_VAR=%foo%');
        try {
            $container->getParameter('bar');
        } finally {
            putenv('DUMMY_ENV_VAR');
        }
    }

    public function testInlinedDefinitionReferencingServiceContainer()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->addMethodCall('add', [new Reference('service_container')]);
        $container->register('bar', 'stdClass')->addArgument(new Reference('foo'))->setPublic(true);
        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services13.php', $dumper->dump(), '->dump() dumps inline definitions which reference service_container');
    }

    public function testNonSharedLazy()
    {
        $container = new ContainerBuilder();

        $container
            ->register('foo', FooLazyClass::class)
            ->setFile(realpath(self::$fixturesPath.'/includes/foo_lazy.php'))
            ->setShared(false)
            ->setLazy(true)
            ->setPublic(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Service_Non_Shared_Lazy',
            'file' => __DIR__,
            'inline_factories' => false,
            'inline_class_loader' => false,
        ]);
        $this->assertStringEqualsFile(
            self::$fixturesPath.'/php/services_non_shared_lazy_public.php',
            '\\' === \DIRECTORY_SEPARATOR ? str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump) : $dump
        );
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_Non_Shared_Lazy();

        $foo1 = $container->get('foo');
        $this->assertTrue((new \ReflectionClass($foo1))->isUninitializedLazyObject($foo1));

        $foo2 = $container->get('foo');
        $this->assertTrue((new \ReflectionClass($foo2))->isUninitializedLazyObject($foo2));

        $this->assertNotSame($foo1, $foo2);
    }

    public function testNonSharedLazyAsFiles()
    {
        $container = new ContainerBuilder();

        $container
            ->register('non_shared_foo', FooLazyClass::class)
            ->setFile(realpath(self::$fixturesPath.'/includes/foo_lazy.php'))
            ->setShared(false)
            ->setLazy(true)
            ->setPublic(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dumps = $dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Service_Non_Shared_Lazy_As_File',
            'as_files' => true,
            'inline_factories' => false,
            'inline_class_loader' => false,
        ]);

        $stringDump = print_r($dumps, true);
        $this->assertStringMatchesFormatFile(
            self::$fixturesPath.'/php/services_non_shared_lazy_as_files.txt',
            '\\' === \DIRECTORY_SEPARATOR ? str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $stringDump) : $stringDump
        );

        $lastDump = array_pop($dumps);
        foreach (array_reverse($dumps) as $dump) {
            eval('?>'.$dump);
        }

        $container = eval('?>'.$lastDump);

        $foo1 = $container->get('non_shared_foo');
        $this->assertTrue((new \ReflectionClass($foo1))->isUninitializedLazyObject($foo1));

        $foo2 = $container->get('non_shared_foo');
        $this->assertTrue((new \ReflectionClass($foo2))->isUninitializedLazyObject($foo2));

        $this->assertNotSame($foo1, $foo2);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNonSharedLazyDefinitionReferences(bool $asGhostObject)
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setShared(false)->setLazy(true);
        $container->register('bar', 'stdClass')->addArgument(new Reference('foo', ContainerBuilder::EXCEPTION_ON_INVALID_REFERENCE))->setPublic(true);
        $container->compile();

        $dumper = new PhpDumper($container);

        if (!$asGhostObject) {
            $dumper->setProxyDumper(new \DummyProxyDumper());
        }

        $this->assertStringEqualsGeneratedFile('services_non_shared_lazy'.($asGhostObject ? '_ghost' : '').'.php', $dumper->dump());
    }

    public function testNonSharedDuplicates()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setShared(false);
        $container->register('baz', 'stdClass')->setPublic(true)
            ->addArgument(new ServiceLocatorArgument(['foo' => new Reference('foo')]));
        $container->register('bar', 'stdClass')->setPublic(true)
            ->addArgument(new Reference('foo'))
            ->addArgument(new Reference('foo'))
        ;
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_non_shared_duplicates.php', $dumper->dump());
    }

    public function testNonSharedResettable()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')
            ->setShared(false)
            ->setPublic(true)
            ->addTag('container.tracked_for_reset', ['method' => 'reset']);
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_non_shared_resettable.php', $dumper->dump());
    }

    public function testNonSharedResettableMultipleMethods()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')
            ->setShared(false)
            ->setPublic(true)
            ->addTag('container.tracked_for_reset', ['method' => 'reset'])
            ->addTag('container.tracked_for_reset', ['method' => 'clear']);
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_non_shared_resettable_multiple.php', $dumper->dump());
    }

    public function testNonSharedResettableAsArgument()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')
            ->setShared(false)
            ->addTag('container.tracked_for_reset', ['method' => 'reset']);
        $container->register('bar', 'stdClass')
            ->setPublic(true)
            ->addArgument(new Reference('foo'));
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_non_shared_resettable_as_arg.php', $dumper->dump());
    }

    public function testInitializePropertiesBeforeMethodCalls()
    {
        require_once self::$fixturesPath.'/includes/classes.php';

        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setPublic(true);
        $container->register('bar', 'MethodCallClass')
            ->setPublic(true)
            ->setProperty('simple', 'bar')
            ->setProperty('complex', new Reference('foo'))
            ->addMethodCall('callMe');
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Properties_Before_Method_Calls']));

        $container = new \Symfony_DI_PhpDumper_Test_Properties_Before_Method_Calls();
        $this->assertTrue($container->get('bar')->callPassed(), '->dump() initializes properties before method calls');
    }

    public function testCircularReferenceAllowanceForLazyServices()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->addArgument(new Reference('bar'))->setPublic(true);
        $container->register('bar', 'stdClass')->setLazy(true)->addArgument(new Reference('foo'))->setPublic(true);
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->addToAssertionCount(1);

        $dumper = new PhpDumper($container);
        $dumper->setProxyDumper(new NullDumper());

        $message = 'Circular reference detected for service "foo", path: "foo -> bar -> foo".';
        $this->expectException(ServiceCircularReferenceException::class);
        $this->expectExceptionMessage($message);

        $dumper->dump();
    }

    public function testLazyServicesReferencingThemselvesInTheirConstructor()
    {
        $container = new ContainerBuilder();
        $container->register('ghost', PhpDumperTest_ConstructorSelfReference::class)
            ->setPublic(true)
            ->setLazy(true)
            ->addArgument(new Reference('ghost'));
        $container->register('non_shared_ghost', PhpDumperTest_ConstructorSelfReference::class)
            ->setPublic(true)
            ->setShared(false)
            ->setLazy(true)
            ->addArgument(new Reference('non_shared_ghost'));
        $container->register('proxy', PhpDumperTest_ConstructorSelfReference::class)
            ->setPublic(true)
            ->setLazy(true)
            ->setFactory([PhpDumperTest_ConstructorSelfReference::class, 'create'])
            ->addArgument(new Reference('proxy'));
        $container->compile();
        $dumper = new PhpDumper($container);

        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Lazy_Constructor_Self_Reference']));

        foreach ([$container, new $class()] as $container) {
            foreach (['ghost', 'non_shared_ghost', 'proxy'] as $id) {
                $service = $container->get($id);
                $this->assertSame($service, $service->self);
            }
        }
    }

    public function testInlinedServiceReferencingItsConsumerDirectlyAndLazily()
    {
        $container = new ContainerBuilder();
        $container->register('foo', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([new Reference('bar')]);
        $container->register('bar', \stdClass::class)
            ->setProperty('foo', new Reference('foo'))
            ->setProperty('lazyFoo', new ServiceClosureArgument(new Reference('foo')));
        $container->compile();
        $dumper = new PhpDumper($container);

        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Inlined_Service_Referencing_Its_Consumer']));

        $foo = (new $class())->get('foo');
        $this->assertInstanceOf(\ArrayObject::class, $foo);
        $this->assertSame($foo, $foo[0]->foo);
        $this->assertSame($foo, ($foo[0]->lazyFoo)());
    }

    public function testDedupLazyProxy()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setLazy(true)->setPublic(true);
        $container->register('bar', 'stdClass')->setLazy(true)->setPublic(true);
        $container->register('baz', 'stdClass')->setLazy(true)->setPublic(true)->setFactory('foo_bar');
        $container->register('buz', 'stdClass')->setLazy(true)->setPublic(true)->setFactory('foo_bar');
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_dedup_lazy.php', $dumper->dump());
    }

    public function testDedupLazyProxyWithDifferentInterfaces()
    {
        $container = new ContainerBuilder();
        $container->register('foo', F::class)
            ->setLazy(true)
            ->setPublic(true)
            ->addTag('proxy', ['interface' => EInterface::class]);
        $container->register('bar', F::class)
            ->setLazy(true)
            ->setPublic(true)
            ->addTag('proxy', ['interface' => IInterface::class]);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_Dedup_Lazy_Proxy_Interfaces']));

        $container = new \Symfony_DI_PhpDumper_Service_Dedup_Lazy_Proxy_Interfaces();

        $this->assertInstanceOf(EInterface::class, $container->get('foo'));
        $this->assertInstanceOf(IInterface::class, $container->get('bar'));
    }

    public function testLazyArgumentProvideGenerator()
    {
        require_once self::$fixturesPath.'/includes/classes.php';

        $container = new ContainerBuilder();
        $container->register('lazy_referenced', 'stdClass')->setPublic(true);
        $container
            ->register('lazy_context', 'LazyContext')
            ->setPublic(true)
            ->setArguments([
                new IteratorArgument(['k1' => new Reference('lazy_referenced'), 'k2' => new Reference('service_container')]),
                new IteratorArgument([]),
            ])
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Argument_Provide_Generator']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Argument_Provide_Generator();
        $lazyContext = $container->get('lazy_context');

        $this->assertInstanceOf(RewindableGenerator::class, $lazyContext->lazyValues);
        $this->assertInstanceOf(RewindableGenerator::class, $lazyContext->lazyEmptyValues);
        $this->assertCount(2, $lazyContext->lazyValues);
        $this->assertCount(0, $lazyContext->lazyEmptyValues);

        $i = -1;
        foreach ($lazyContext->lazyValues as $k => $v) {
            switch (++$i) {
                case 0:
                    $this->assertEquals('k1', $k);
                    $this->assertInstanceOf(\stdClass::class, $v);
                    break;
                case 1:
                    $this->assertEquals('k2', $k);
                    $this->assertInstanceOf(\Symfony_DI_PhpDumper_Test_Lazy_Argument_Provide_Generator::class, $v);
                    break;
            }
        }

        $this->assertSame([], iterator_to_array($lazyContext->lazyEmptyValues));
    }

    public function testNormalizedId()
    {
        $container = include self::$fixturesPath.'/containers/container33.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services33.php', $dumper->dump());
    }

    public function testDumpContainerBuilderWithFrozenConstructorIncludingPrivateServices()
    {
        $container = new ContainerBuilder();
        $container->register('foo_service', 'stdClass')->setArguments([new Reference('baz_service')])->setPublic(true);
        $container->register('bar_service', 'stdClass')->setArguments([new Reference('baz_service')])->setPublic(true);
        $container->register('baz_service', 'stdClass');
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_private_frozen.php', $dumper->dump());
    }

    public function testServiceLocator()
    {
        $container = new ContainerBuilder();
        $container->register('foo_service', ServiceLocator::class)
            ->setPublic(true)
            ->addArgument([
                'bar' => new ServiceClosureArgument(new Reference('bar_service')),
                'baz' => new ServiceClosureArgument(new TypedReference('baz_service', 'stdClass')),
                'nil' => $nil = new ServiceClosureArgument(new Reference('nil')),
            ])
        ;

        // no method calls
        $container->register('translator.loader_1', 'stdClass')->setPublic(true);
        $container->register('translator.loader_1_locator', ServiceLocator::class)
            ->addArgument([
                'translator.loader_1' => new ServiceClosureArgument(new Reference('translator.loader_1')),
            ]);
        $container->register('translator_1', StubbedTranslator::class)
            ->setPublic(true)
            ->addArgument(new Reference('translator.loader_1_locator'));

        // one method calls
        $container->register('translator.loader_2', 'stdClass')->setPublic(true);
        $container->register('translator.loader_2_locator', ServiceLocator::class)
            ->addArgument([
                'translator.loader_2' => new ServiceClosureArgument(new Reference('translator.loader_2')),
            ]);
        $container->register('translator_2', StubbedTranslator::class)
            ->setPublic(true)
            ->addArgument(new Reference('translator.loader_2_locator'))
            ->addMethodCall('addResource', ['db', new Reference('translator.loader_2'), 'nl']);

        // two method calls
        $container->register('translator.loader_3', 'stdClass')->setPublic(true);
        $container->register('translator.loader_3_locator', ServiceLocator::class)
            ->addArgument([
                'translator.loader_3' => new ServiceClosureArgument(new Reference('translator.loader_3')),
            ]);
        $container->register('translator_3', StubbedTranslator::class)
            ->setPublic(true)
            ->addArgument(new Reference('translator.loader_3_locator'))
            ->addMethodCall('addResource', ['db', new Reference('translator.loader_3'), 'nl'])
            ->addMethodCall('addResource', ['db', new Reference('translator.loader_3'), 'en']);

        $nil->setValues([null]);
        $container->register('bar_service', 'stdClass')->setArguments([new Reference('baz_service')])->setPublic(true);
        $container->register('baz_service', 'stdClass');
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_locator.php', $dumper->dump());
    }

    public function testServiceSubscriber()
    {
        $container = new ContainerBuilder();
        $container->register('foo_service', TestServiceSubscriber::class)
            ->setPublic(true)
            ->setAutowired(true)
            ->addArgument(new Reference(ContainerInterface::class))
            ->addTag('container.service_subscriber', [
                'key' => 'bar',
                'id' => TestServiceSubscriber::class,
            ])
        ;
        $container->register(TestServiceSubscriber::class, TestServiceSubscriber::class)->setPublic(true);

        $container->register(CustomDefinition::class, CustomDefinition::class);

        $container->register(TestDefinition1::class, TestDefinition1::class)->setPublic(true);

        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->setDefinition('late_alias', new Definition(TestDefinition1::class))->setPublic(true);
                $container->setAlias(TestDefinition1::class, 'late_alias')->setPublic(true);
            }
        }, PassConfig::TYPE_AFTER_REMOVING);

        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_subscriber.php', $dumper->dump());
    }

    public function testPrivateWithIgnoreOnInvalidReference()
    {
        require_once self::$fixturesPath.'/includes/classes.php';

        $container = new ContainerBuilder();
        $container->register('not_invalid', 'BazClass');
        $container->register('bar', 'BarClass')
            ->setPublic(true)
            ->addMethodCall('setBaz', [new Reference('not_invalid', SymfonyContainerInterface::IGNORE_ON_INVALID_REFERENCE)]);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Private_With_Ignore_On_Invalid_Reference']));

        $container = new \Symfony_DI_PhpDumper_Test_Private_With_Ignore_On_Invalid_Reference();
        $this->assertInstanceOf(\BazClass::class, $container->get('bar')->getBaz());
    }

    public function testEnvExpressionFunction()
    {
        $container = new ContainerBuilder();
        $container->register('bar', 'BarClass')
            ->setPublic(true)
            ->setProperty('foo', new Expression('env("BAR_FOO")'));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Env_Expression_Function']));

        $container = new \Symfony_DI_PhpDumper_Test_Env_Expression_Function();

        $_ENV['BAR_FOO'] = 'Foo value';

        $this->assertEquals('Foo value', $container->get('bar')->foo);
    }

    public function testArrayParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('array_1', [123]);
        $container->setParameter('array_2', [__DIR__]);
        $container->register('bar', 'BarClass')
            ->setPublic(true)
            ->addMethodCall('setBaz', ['%array_1%', '%array_2%', '%%array_1%%', [123]]);
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_array_params.php', str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dumper->dump(['file' => self::$fixturesPath.'/php/services_array_params.php', 'inline_factories' => false, 'inline_class_loader' => false])));
    }

    public function testExpressionReferencingPrivateService()
    {
        $container = new ContainerBuilder();
        $container->register('private_bar', 'stdClass');
        $container->register('private_foo', 'stdClass');
        $container->register('public_foo', 'stdClass')
            ->setPublic(true)
            ->addArgument(new Expression('service("private_foo").bar'));

        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_private_in_expression.php', $dumper->dump());
    }

    public function testUninitializedReference()
    {
        $container = include self::$fixturesPath.'/containers/container_uninitialized_ref.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('services_uninitialized_ref.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Uninitialized_Reference']));

        require self::$fixturesPath.'/php/services_uninitialized_ref.php';

        $container = new \Symfony_DI_PhpDumper_Test_Uninitialized_Reference();

        $bar = $container->get('bar');

        $this->assertNull($bar->foo1);
        $this->assertNull($bar->foo2);
        $this->assertNull($bar->foo3);
        $this->assertNull($bar->closures[0]());
        $this->assertNull($bar->closures[1]());
        $this->assertNull($bar->closures[2]());
        $this->assertSame([], iterator_to_array($bar->iter));

        $container = new \Symfony_DI_PhpDumper_Test_Uninitialized_Reference();

        $container->get('foo1');
        $container->get('baz');

        $bar = $container->get('bar');

        $this->assertEquals(new \stdClass(), $bar->foo1);
        $this->assertNull($bar->foo2);
        $this->assertEquals(new \stdClass(), $bar->foo3);
        $this->assertEquals(new \stdClass(), $bar->closures[0]());
        $this->assertNull($bar->closures[1]());
        $this->assertEquals(new \stdClass(), $bar->closures[2]());
        $this->assertEquals(['foo1' => new \stdClass(), 'foo3' => new \stdClass()], iterator_to_array($bar->iter));
    }

    #[DataProvider('provideAlmostCircular')]
    public function testAlmostCircular($visibility)
    {
        $container = include self::$fixturesPath.'/containers/container_almost_circular.php';
        $container->compile();
        $dumper = new PhpDumper($container);
        $dumper->setProxyDumper(new NullDumper());

        $container = 'Symfony_DI_PhpDumper_Test_Almost_Circular_'.ucfirst($visibility);
        $this->assertStringEqualsGeneratedFile('services_almost_circular_'.$visibility.'.php', $dumper->dump(['class' => $container]));

        require self::$fixturesPath.'/php/services_almost_circular_'.$visibility.'.php';

        $container = new $container();

        $entityManager = $container->get('doctrine.entity_manager');
        $this->assertEquals(new \stdClass(), $entityManager);

        $pA = $container->get('pA');
        $this->assertEquals(new \stdClass(), $pA);

        $logger = $container->get('monolog.logger');
        $this->assertEquals(new \stdClass(), $logger->handler);

        $logger_inline = $container->get('monolog_inline.logger');
        $this->assertEquals(new \stdClass(), $logger_inline->handler);

        $foo = $container->get('foo');
        $this->assertSame($foo, $foo->bar->foobar->foo);

        $foo2 = $container->get('foo2');
        $this->assertSame($foo2, $foo2->bar->foobar->foo);

        $this->assertSame([], (array) $container->get('foobar4'));

        $foo5 = $container->get('foo5');
        $this->assertSame($foo5, $foo5->bar->foo);

        $manager = $container->get('manager');
        $this->assertEquals(new \stdClass(), $manager);

        $manager = $container->get('manager2');
        $this->assertEquals(new \stdClass(), $manager);

        $foo6 = $container->get('foo6');
        $this->assertEquals((object) ['bar6' => (object) []], $foo6);

        $this->assertInstanceOf(\stdClass::class, $container->get('root'));

        $manager3 = $container->get('manager3');
        $listener3 = $container->get('listener3');
        $this->assertSame($manager3, $listener3->manager);

        $listener4 = $container->get('listener4');
        $this->assertInstanceOf(\stdClass::class, $listener4);

        $loop6 = $container->get('loop6');
        $this->assertSame($loop6, $loop6['loop2']['loop3']['loop1']['loop6']);
    }

    public static function provideAlmostCircular()
    {
        yield ['public'];
        yield ['private'];
    }

    public function testDeepServiceGraph()
    {
        $container = new ContainerBuilder();

        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services_deep_graph.yml');

        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();

        $this->assertStringEqualsGeneratedFile('services_deep_graph.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Deep_Graph']));

        require self::$fixturesPath.'/php/services_deep_graph.php';

        $container = new \Symfony_DI_PhpDumper_Test_Deep_Graph();

        $this->assertInstanceOf(FooForDeepGraph::class, $container->get('foo'));
        $this->assertEquals((object) ['p2' => (object) ['p3' => (object) []]], $container->get('foo')->bClone);
    }

    public function testInlineSelfRef()
    {
        $container = new ContainerBuilder();

        $bar = (new Definition('App\Bar'))
            ->setProperty('foo', new Reference('App\Foo'));

        $baz = (new Definition('App\Baz'))
            ->setProperty('bar', $bar)
            ->addArgument($bar);

        $container->register('App\Foo', 'App\Foo')
            ->setPublic(true)
            ->addArgument($baz);

        $container->getCompiler()->getPassConfig();
        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services_inline_self_ref.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Inline_Self_Ref']));
    }

    public function testHotPathOptimizations()
    {
        $container = include self::$fixturesPath.'/containers/container_inline_requires.php';
        $container->compile();
        $dumper = new PhpDumper($container);

        $dump = $dumper->dump(['hot_path_tag' => 'container.hot_path', 'inline_class_loader' => true, 'file' => self::$fixturesPath.'/php/services_inline_requires.php']);
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $dump = str_replace("'.\\DIRECTORY_SEPARATOR.'", '/', $dump);
        }

        $this->assertStringEqualsGeneratedFile('services_inline_requires.php', $dump);
    }

    public function testDumpHandlesLiteralClassWithRootNamespace()
    {
        $container = new ContainerBuilder();
        $container->register('foo', '\\stdClass')->setPublic(true);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Literal_Class_With_Root_Namespace']));

        $container = new \Symfony_DI_PhpDumper_Test_Literal_Class_With_Root_Namespace();

        $this->assertInstanceOf(\stdClass::class, $container->get('foo'));
    }

    public function testDumpHandlesObjectClassNames()
    {
        $container = new ContainerBuilder(new ParameterBag([
            'class' => 'stdClass',
        ]));

        $container->setDefinition('foo', new Definition('%class%'));
        $container->setDefinition('bar', new Definition('stdClass', [
            new Reference('foo'),
        ]))->setPublic(true);

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Test_Object_Class_Name',
            'inline_class_loader' => true,
        ]));

        $container = new \Symfony_DI_PhpDumper_Test_Object_Class_Name();

        $this->assertInstanceOf(\stdClass::class, $container->get('bar'));
    }

    public function testNewInInitializer()
    {
        $container = new ContainerBuilder();
        $container
            ->register('foo', NewInInitializer::class)
            ->setPublic(true)
            ->setAutowired(true)
            ->setArguments(['$bar' => 234]);

        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services_new_in_initializer.php', $dumper->dump());
    }

    public function testDumpHandlesEnumeration()
    {
        $container = new ContainerBuilder();
        $container
            ->register('foo', FooClassWithEnumAttribute::class)
            ->setPublic(true)
            ->addArgument(FooUnitEnum::BAR);
        $container
            ->register('bar', \stdClass::class)
            ->setPublic(true)
            ->addArgument('%unit_enum%')
            ->addArgument('%enum_array%');

        $container->setParameter('unit_enum', FooUnitEnum::BAR);
        $container->setParameter('enum_array', [FooUnitEnum::BAR, FooUnitEnum::FOO]);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumpedContainer = $dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Test_Enumeration',
        ]));

        /** @var Container $container */
        $container = new \Symfony_DI_PhpDumper_Test_Enumeration();

        $this->assertSame(FooUnitEnum::BAR, $container->get('foo')->getBar());
        $this->assertSame(FooUnitEnum::BAR, $container->getParameter('unit_enum'));
        $this->assertSame([FooUnitEnum::BAR, FooUnitEnum::FOO], $container->getParameter('enum_array'));
        $this->assertStringMatchesFormat(<<<'PHP'
            %A
                protected static function getBarService($container)
                {
                    return $container->services['bar'] = new \stdClass(\Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum::BAR, $container->getParameter('enum_array'));
                }
            %A
                private function getDynamicParameter(string $name)
                {
                    $container = $this;
                    $value = match ($name) {
                        'unit_enum' => \Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum::BAR,
                        'enum_array' => [
                            0 => \Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum::BAR,
                            1 => \Symfony\Component\DependencyInjection\Tests\Fixtures\FooUnitEnum::FOO,
                        ],
                        default => throw new ParameterNotFoundException($name),
                    };
            %A
            PHP,
            $dumpedContainer
        );
    }

    public function testUninitializedSyntheticReference()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setPublic(true)->setSynthetic(true);
        $container->register('bar', 'stdClass')->setPublic(true)->setShared(false)
            ->setProperty('foo', new Reference('foo', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE));

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Test_UninitializedSyntheticReference',
        ]));

        $container = new \Symfony_DI_PhpDumper_Test_UninitializedSyntheticReference();

        $this->assertEquals((object) ['foo' => null], $container->get('bar'));

        $container->set('foo', (object) [123]);
        $this->assertEquals((object) ['foo' => (object) [123]], $container->get('bar'));
    }

    public function testSyntheticServiceWithNullOnInvalidReference()
    {
        $container = new ContainerBuilder();
        $container->register('synthetic_service', 'stdClass')->setPublic(true)->setSynthetic(true);
        // Reference the synthetic service twice so the dumper creates a variable for it
        $container->register('bar', 'stdClass')->setPublic(true)->setShared(false)
            ->setProperty('synth', new Reference('synthetic_service', ContainerBuilder::NULL_ON_INVALID_REFERENCE))
            ->setProperty('synth2', new Reference('synthetic_service', ContainerBuilder::NULL_ON_INVALID_REFERENCE));

        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = $dumper->dump([
            'class' => 'Symfony_DI_PhpDumper_Test_SyntheticNullOnInvalid',
        ]);

        // The dumped code should pass the behavior (2 = NULL_ON_INVALID_REFERENCE) when getting the synthetic service
        $this->assertStringContainsString("->get('synthetic_service', 2)", $dump);

        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Test_SyntheticNullOnInvalid();

        // Without the synthetic service being set, bar should still be instantiable with synth=null
        $bar = $container->get('bar');
        $this->assertNull($bar->synth);

        // After setting the synthetic service, it should be injected
        $container->set('synthetic_service', (object) ['test' => 123]);
        $bar2 = $container->get('bar');
        $this->assertEquals((object) ['test' => 123], $bar2->synth);
    }

    public function testAdawsonContainer()
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(self::$fixturesPath.'/yaml'));
        $loader->load('services_adawson.yml');
        $container->compile();

        $dumper = new PhpDumper($container);
        $this->assertStringEqualsGeneratedFile('services_adawson.php', $dumper->dump());
    }

    public function testParameterWithMixedCase()
    {
        $container = new ContainerBuilder(new ParameterBag(['Foo' => 'bar', 'BAR' => 'foo']));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Parameter_With_Mixed_Case']));

        $container = new \Symfony_DI_PhpDumper_Test_Parameter_With_Mixed_Case();

        $this->assertSame('bar', $container->getParameter('Foo'));
        $this->assertSame('foo', $container->getParameter('BAR'));
    }

    public function testPercentSpansWithWhitespaceAreNotParameters()
    {
        $container = new ContainerBuilder();
        $container->setParameter('foo', 'bar');
        $container->register('foo', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([
                '50% of 100%',
                '%a b%',
                "%a\tb%",
                "%a\nb%",
                "x%a\fb%y",
                "50%\n%%x",
                '%foo% is 50% of 100%% and %%foo%%',
            ]);
        $container->compile();

        $expected = [
            '50% of 100%',
            '%a b%',
            "%a\tb%",
            "%a\nb%",
            "x%a\fb%y",
            "50%\n%x",
            'bar is 50% of 100% and %foo%',
        ];
        $this->assertSame($expected, $container->get('foo')->getArrayCopy());

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Percent_Spans_With_Whitespace']));

        $container = new \Symfony_DI_PhpDumper_Test_Percent_Spans_With_Whitespace();

        $this->assertSame($expected, $container->get('foo')->getArrayCopy());
    }

    public function testErroredDefinition()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Service "errored_definition" is broken.');
        $container = include self::$fixturesPath.'/containers/container9.php';
        $container->setParameter('foo_bar', 'foo_bar');
        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Errored_Definition']);
        $this->assertStringEqualsGeneratedFile('services_errored_definition.php', str_replace(str_replace('\\', '\\\\', self::$fixturesPath.\DIRECTORY_SEPARATOR.'includes'.\DIRECTORY_SEPARATOR), '%path%', $dump));
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Errored_Definition();
        $container->get('runtime_error');
    }

    public function testServiceLocatorArgument()
    {
        $container = include self::$fixturesPath.'/containers/container_service_locator_argument.php';
        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_Locator_Argument']);
        $this->assertStringEqualsGeneratedFile('services_service_locator_argument.php', str_replace(str_replace('\\', '\\\\', self::$fixturesPath.\DIRECTORY_SEPARATOR.'includes'.\DIRECTORY_SEPARATOR), '%path%', $dump));
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_Locator_Argument();
        $locator = $container->get('bar')->locator;

        $this->assertInstanceOf(ArgumentServiceLocator::class, $locator);
        $this->assertSame($container->get('foo1'), $locator->get('foo1'));
        $this->assertEquals(new \stdClass(), $locator->get('foo2'));
        $this->assertSame($locator->get('foo2'), $locator->get('foo2'));
        $this->assertEquals(new \stdClass(), $locator->get('foo3'));
        $this->assertNotSame($locator->get('foo3'), $locator->get('foo3'));

        try {
            $locator->get('foo4');
            $this->fail('RuntimeException expected.');
        } catch (RuntimeException $e) {
            $this->assertSame('BOOM', $e->getMessage());
        }

        $this->assertNull($locator->get('foo5'));

        $container->set('foo5', $foo5 = new \stdClass());
        $this->assertSame($foo5, $locator->get('foo5'));
    }

    public function testScalarService()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'string')
            ->setFactory([ScalarFactory::class, 'getSomeValue'])
        ;
        $container->register('bar', 'stdClass')
            ->setProperty('foo', new Reference('foo'))
            ->setPublic(true)
        ;
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Scalar_Service']));

        $container = new \Symfony_DI_PhpDumper_Test_Scalar_Service();

        $this->assertSame('some value', $container->get('bar')->foo);
    }

    public function testAliasCanBeFoundInTheDumpedContainerWhenBothTheAliasAndTheServiceArePublic()
    {
        $container = new ContainerBuilder();

        $container->register('foo', 'stdClass')->setPublic(true);
        $container->setAlias('bar', 'foo')->setPublic(true);

        $container->compile();

        // Bar is found in the compiled container
        $service_ids = $container->getServiceIds();
        $this->assertContains('bar', $service_ids);

        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_AliasesCanBeFoundInTheDumpedContainer']);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_AliasesCanBeFoundInTheDumpedContainer();

        // Bar should still be found in the compiled container
        $service_ids = $container->getServiceIds();
        $this->assertContains('bar', $service_ids);
    }

    public function testWitherAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class)
            ->setAutowired(true);

        $container
            ->register('wither', Wither::class)
            ->setPublic(true)
            ->setAutowired(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_Wither']);
        $this->assertStringEqualsGeneratedFile('services_wither.php', $dump);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_Wither();

        $wither = $container->get('wither');
        $this->assertInstanceOf(Foo::class, $wither->foo);
    }

    public function testLazyWither()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);

        $container
            ->register('wither', Wither::class)
            ->setLazy(true)
            ->setPublic(true)
            ->setAutowired(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_Wither_Lazy']);
        $this->assertStringEqualsGeneratedFile('services_wither_lazy.php', $dump);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_Wither_Lazy();

        $wither = $container->get('wither');
        $this->assertTrue((new \ReflectionClass($wither))->isUninitializedLazyObject($wither));
        $this->assertInstanceOf(Foo::class, $wither->foo);
    }

    public function testLazyWitherNonShared()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);

        $container
            ->register('wither', Wither::class)
            ->setShared(false)
            ->setLazy(true)
            ->setPublic(true)
            ->setAutowired(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_Wither_Lazy_Non_Shared']);
        $this->assertStringEqualsGeneratedFile('services_wither_lazy_non_shared.php', $dump);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_Wither_Lazy_Non_Shared();

        $wither1 = $container->get('wither');
        $this->assertTrue((new \ReflectionClass($wither1))->isUninitializedLazyObject($wither1));
        $this->assertInstanceOf(Foo::class, $wither1->foo);

        $wither2 = $container->get('wither');
        $this->assertTrue((new \ReflectionClass($wither2))->isUninitializedLazyObject($wither2));
        $this->assertInstanceOf(Foo::class, $wither2->foo);

        $this->assertNotSame($wither1, $wither2);
    }

    public function testWitherWithStaticReturnType()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);

        $container
            ->register('wither', WitherStaticReturnType::class)
            ->setPublic(true)
            ->setAutowired(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_WitherStaticReturnType']);
        $this->assertStringEqualsGeneratedFile('services_wither_staticreturntype.php', $dump);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_WitherStaticReturnType();

        $wither = $container->get('wither');
        $this->assertInstanceOf(Foo::class, $wither->foo);
    }

    public function testCircularWitherWithBackslashesInServiceIdIsShared()
    {
        $container = new ContainerBuilder();
        $container->register('a\\\\b', PhpDumperTest_CircularWither::class)
            ->setPublic(true)
            ->addMethodCall('withB', [new Reference('c')], true);
        $container->register('c', PhpDumperTest_CircularSetterB::class)
            ->setPublic(true)
            ->addMethodCall('setA', [new Reference('a\\\\b')]);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Circular_Wither_Backslashes']));

        $dumpedContainer = new $class();

        $this->assertSame($dumpedContainer->get('a\\\\b'), $dumpedContainer->get('a\\\\b'));
    }

    public function testCircularReferencesWithIntegerLikeIds()
    {
        $container = new ContainerBuilder();
        $container->register('1', \stdClass::class)->setPublic(true)->setProperty('two', new Reference('2'))->setProperty('three', new Reference('3'));
        $container->register('2', \stdClass::class)->setPublic(true)->setProperty('one', new Reference('1'));
        $container->register('3', \stdClass::class)->setPublic(true)->setProperty('two', new Reference('2'));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Circular_Integer_Like_Ids']));

        $dumpedContainer = new $class();
        $one = $dumpedContainer->get('1');

        $this->assertSame($one, $one->two->one);
        $this->assertSame($one->two, $one->three->two);
    }

    public function testCloningLazyGhostWithDependency()
    {
        $container = new ContainerBuilder();
        $container->register('dependency', \stdClass::class);
        $container->register(DependencyContainer::class)
            ->addArgument(new Reference('dependency'))
            ->setLazy(true)
            ->setPublic(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_CloningLazyGhostWithDependency']);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_CloningLazyGhostWithDependency();

        $bar = $container->get(DependencyContainer::class);
        $this->assertInstanceOf(DependencyContainer::class, $bar);

        $first_clone = clone $bar;
        $second_clone = clone $bar;

        $this->assertSame($first_clone->dependency, $second_clone->dependency);
    }

    public function testCloningProxyWithDependency()
    {
        $container = new ContainerBuilder();
        $container->register('dependency', \stdClass::class);
        $container->register(DependencyContainer::class)
            ->addArgument(new Reference('dependency'))
            ->setLazy(true)
            ->addTag('proxy', [
                'interface' => DependencyContainerInterface::class,
            ])
            ->setPublic(true);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_CloningProxyWithDependency']);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_CloningProxyWithDependency();

        $bar = $container->get(DependencyContainer::class);
        $this->assertInstanceOf(DependencyContainerInterface::class, $bar);

        $first_clone = clone $bar;
        $second_clone = clone $bar;

        $this->assertSame($first_clone->getDependency(), $second_clone->getDependency());
    }

    public function testCurrentFactoryInlining()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);

        $container
            ->register('inlined_current', Foo::class)
            ->setFactory('current')
            ->setPublic(true)
            ->setArguments([[new Reference(Foo::class)]]);

        $container
            ->register('not_inlined_current', Foo::class)
            ->setFactory('current')
            ->setPublic(true)
            ->setArguments([[new Reference(Foo::class), 123]]);

        $container->compile();
        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Service_CurrentFactoryInlining']);
        $this->assertStringEqualsGeneratedFile('services_current_factory_inlining.php', $dump);
        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Service_CurrentFactoryInlining();

        $foo = $container->get('inlined_current');
        $this->assertInstanceOf(Foo::class, $foo);
        $this->assertSame($foo, $container->get('not_inlined_current'));
    }

    public function testDumpServiceWithAbstractArgument()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Argument "$baz" of service "Symfony\Component\DependencyInjection\Tests\Fixtures\FooWithAbstractArgument" is abstract: should be defined by Pass.');

        $container = new ContainerBuilder();

        $container->register(FooWithAbstractArgument::class, FooWithAbstractArgument::class)
            ->setArgument('$baz', new AbstractArgument('should be defined by Pass'))
            ->setArgument('$bar', 'test')
            ->setPublic(true);

        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->dump();
    }

    public function testDotPrefixedParametersAreNotAccessibleInDumpedContainer()
    {
        $container = new ContainerBuilder();
        $container->setParameter('.build_param', 'internal_value');
        $container->setParameter('regular_param', 'public_value');
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Dot_Prefixed']));

        $dumped = new \Symfony_DI_PhpDumper_Test_Dot_Prefixed();

        $this->assertTrue($dumped->hasParameter('regular_param'));
        $this->assertSame('public_value', $dumped->getParameter('regular_param'));
        $this->assertFalse($dumped->hasParameter('.build_param'));
        $this->expectException(ParameterNotFoundException::class);
        $dumped->getParameter('.build_param');
    }

    /**
     * The test must be marked as ignoring deprecations as it always expects a deprecation.
     */
    #[IgnoreDeprecations]
    public function testDirectlyAccessingDeprecatedPublicService()
    {
        $this->expectUserDeprecationMessage('Since foo/bar 3.8: Accessing the "bar" service directly from the container is deprecated, use dependency injection instead.');

        $container = new ContainerBuilder();
        $container
            ->register('bar', \BarClass::class)
            ->setPublic(true)
            ->addTag('container.private', ['package' => 'foo/bar', 'version' => '3.8']);

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Directly_Accessing_Deprecated_Public_Service']));

        $container = new \Symfony_DI_PhpDumper_Test_Directly_Accessing_Deprecated_Public_Service();

        $container->get('bar');
    }

    public function testReferencingDeprecatedPublicService()
    {
        $container = new ContainerBuilder();
        $container
            ->register('bar', \BarClass::class)
            ->setPublic(true)
            ->addTag('container.private', ['package' => 'foo/bar', 'version' => '3.8']);
        $container
            ->register('bar_user', \BarUserClass::class)
            ->setPublic(true)
            ->addArgument(new Reference('bar'));

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Referencing_Deprecated_Public_Service']));

        $container = new \Symfony_DI_PhpDumper_Test_Referencing_Deprecated_Public_Service();

        // No deprecation should be triggered.
        $container->get('bar_user');

        $this->addToAssertionCount(1);
    }

    public function testDecoratedFactoryServiceKeepsReentrantInstance()
    {
        ReentrantFactory::reset();

        $container = new ContainerBuilder();
        $container
            ->register('decorated_service', \stdClass::class)
            ->setPublic(true);
        $container
            ->register('decorated_service.reentrant', \stdClass::class)
            ->setPublic(true)
            ->setDecoratedService('decorated_service')
            ->setFactory([ReentrantFactory::class, 'create'])
            ->setArguments([
                new ServiceLocatorArgument(['decorated_service' => new Reference('decorated_service')]),
                new Reference('decorated_service.reentrant.inner'),
            ]);

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Reentrant_Service']));

        $compiled = new \Symfony_DI_PhpDumper_Test_Reentrant_Service();

        $service = $compiled->get('decorated_service');

        $this->assertInstanceOf(\stdClass::class, ReentrantFactory::$reentrantInstance);
        $this->assertSame(ReentrantFactory::$reentrantInstance, $service);
    }

    public function testExpressionInFactory()
    {
        $container = new ContainerBuilder();
        $container
            ->register('foo', 'stdClass')
            ->setPublic(true)
            ->setProperty('bar', new Reference('bar'))
        ;
        $container
            ->register('bar', 'string')
            ->setFactory('@=arg(0) + args.get(0) + args.count()')
            ->addArgument(123)
        ;

        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Expression_In_Factory']));

        $container = new \Symfony_DI_PhpDumper_Test_Expression_In_Factory();

        $this->assertSame(247, $container->get('foo')->bar);
    }

    public function testClosureProxy()
    {
        $container = new ContainerBuilder();
        $container->register('closure_proxy', SingleMethodInterface::class)
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setArguments([[new Reference('foo'), 'cloneFoo']])
            ->setLazy(true);
        $container->register('foo', Foo::class);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('closure_proxy.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Closure_Proxy']));

        require self::$fixturesPath.'/php/closure_proxy.php';

        $container = new \Symfony_DI_PhpDumper_Test_Closure_Proxy();

        $this->assertInstanceOf(SingleMethodInterface::class, $container->get('closure_proxy'));
        $this->assertInstanceOf(Foo::class, $container->get('closure_proxy')->theMethod());
    }

    public function testClosure()
    {
        $container = new ContainerBuilder();
        $container->register('closure', 'Closure')
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setArguments([new Reference('bar')]);
        $container->register('bar', 'stdClass');
        $container->register('closure_of_service_closure', 'Closure')
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setArguments([new ServiceClosureArgument(new Reference('bar2'))]);
        $container->register('bar2', 'stdClass');
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('closure.php', $dumper->dump());
    }

    public function testClosureOfStaticMethodString()
    {
        $container = new ContainerBuilder();
        $container->register('closure', 'Closure')
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setArguments([BarTagClass::class.'::getDefaultFooName']);
        $container->compile();
        $dumper = new PhpDumper($container);

        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Closure_Of_Static_Method_String']));

        $container = new \Symfony_DI_PhpDumper_Test_Closure_Of_Static_Method_String();

        $this->assertSame('bar_tag_class', $container->get('closure')());
    }

    public function testAutowireClosure()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(FOO)', 'foo');
        $container->setParameter('env(BAR)', 'foo');
        $container->setParameter('env(HOST)', 'example.com');
        $container->setParameter('env(PORT)', '6379');
        $container->setParameter('dsn_template', 'redis://%env(HOST)%:%env(PORT)%');
        $container->register('foo', Foo::class)
            ->setPublic(true);
        $container->register('my_callable', MyCallable::class)
            ->setPublic(true);
        $container->register('baz', \Closure::class)
            ->setFactory(['Closure', 'fromCallable'])
            ->setArguments(['var_dump'])
            ->setPublic(true);
        $container->register('bar', LazyClosureConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('autowire_closure.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Autowire_Closure']));

        require self::$fixturesPath.'/php/autowire_closure.php';

        $container = new \Symfony_DI_PhpDumper_Test_Autowire_Closure();

        $this->assertInstanceOf(Foo::class, $container->get('foo'));
        $this->assertInstanceOf(LazyClosureConsumer::class, $bar = $container->get('bar'));
        $this->assertInstanceOf(\Closure::class, $bar->foo);
        $this->assertInstanceOf(\Closure::class, $bar->baz);
        $this->assertInstanceOf(\Closure::class, $bar->buz);
        $this->assertInstanceOf(\Closure::class, $bar->getFoo);
        $this->assertInstanceOf(\Stringable::class, $bar->getBar);
        $this->assertInstanceOf(\Stringable::class, $bar->getDsn);
        $this->assertInstanceOf(\Stringable::class, $bar->getDsnFromParam);
        $this->assertSame($container->get('foo'), ($bar->foo)());
        $this->assertSame($container->get('baz'), $bar->baz);
        $this->assertInstanceOf(Foo::class, $fooClone = ($bar->buz)());
        $this->assertNotSame($container->get('foo'), $fooClone);
        $this->assertSame('foo', ($bar->getFoo)());
        $this->assertSame('foo', (string) $bar->getBar);
        $this->assertSame('redis://example.com:6379', (string) $bar->getDsn);
        $this->assertSame('redis://example.com:6379', (string) $bar->getDsnFromParam);
    }

    public function testEnvClosureUnescapesPercentSigns()
    {
        $container = new ContainerBuilder();
        $container->setParameter('env(FOO)', 'p%%ss');
        $container->register('consumer', EnvClosurePercentSignConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();

        eval('?>'.(new PhpDumper($container))->dump(['class' => 'Symfony_DI_PhpDumper_Test_Env_Closure_Percent_Sign']));

        $consumer = (new \Symfony_DI_PhpDumper_Test_Env_Closure_Percent_Sign())->get('consumer');

        $this->assertSame('p%ss', ($consumer->getFoo)());
        $this->assertSame('100%-p%ss', (string) $consumer->getTemplate);
    }

    public function testLazyClosure()
    {
        $container = new ContainerBuilder();
        $container->register('closure1', 'Closure')
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setLazy(true)
            ->setArguments([[new Reference('foo'), 'cloneFoo']]);
        $container->register('closure2', 'Closure')
            ->setPublic(true)
            ->setFactory(['Closure', 'fromCallable'])
            ->setLazy(true)
            ->setArguments([[new Reference('foo_void'), '__invoke']]);
        $container->register('foo', Foo::class);
        $container->register('foo_void', FooVoid::class);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('lazy_closure.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Closure']));

        require self::$fixturesPath.'/php/lazy_closure.php';

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Closure();

        $cloned = Foo::$counter;
        $this->assertInstanceOf(\Closure::class, $container->get('closure1'));
        $this->assertSame($cloned, Foo::$counter);
        $this->assertInstanceOf(Foo::class, $container->get('closure1')());
        $this->assertSame(1 + $cloned, Foo::$counter);
        $this->assertSame(1, (new \ReflectionFunction($container->get('closure1')))->getNumberOfParameters());

        $counter = FooVoid::$counter;
        $this->assertInstanceOf(\Closure::class, $container->get('closure2'));
        $this->assertSame($counter, FooVoid::$counter);
        $container->get('closure2')('Hello');
        $this->assertSame(1 + $counter, FooVoid::$counter);
        $this->assertSame(1, (new \ReflectionFunction($container->get('closure2')))->getNumberOfParameters());
    }

    public function testLazyClosureInCircularReference()
    {
        $container = new ContainerBuilder();
        $container->register('foo', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([new ServiceClosureArgument(new Reference('bar'))]);
        $container->register('bar', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([(new Definition('Closure'))
                ->setFactory(['Closure', 'fromCallable'])
                ->setLazy(true)
                ->setArguments([[new Reference('foo'), 'count']]),
            ]);
        $container->compile();
        $dumper = new PhpDumper($container);

        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Closure_In_Circular_Reference']));

        $container->get('bar');
        $this->assertFalse($container->initialized('foo'));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Closure_In_Circular_Reference();

        $bar = $container->get('bar');
        $this->assertFalse($container->initialized('foo'));
        $this->assertSame(1, $bar[0]());
        $this->assertTrue($container->initialized('foo'));
    }

    public function testLazyClosureInConstructorCircularReference()
    {
        $container = new ContainerBuilder();
        $container->register('foo', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([(new Definition('Closure'))
                ->setFactory(['Closure', 'fromCallable'])
                ->setLazy(true)
                ->setArguments([[new Reference('bar'), 'count']]),
            ]);
        $container->register('bar', \ArrayObject::class)
            ->setPublic(true)
            ->addArgument([new Reference('foo')]);
        $container->compile();
        $dumper = new PhpDumper($container);

        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Closure_In_Constructor_Circular_Reference']));

        $foo = $container->get('foo');
        $this->assertFalse($container->initialized('bar'));
        $this->assertSame(1, $foo[0]());
        $this->assertSame($foo, $container->get('bar')[0]);

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Closure_In_Constructor_Circular_Reference();

        $foo = $container->get('foo');
        $this->assertFalse($container->initialized('bar'));
        $this->assertSame(1, $foo[0]());
        $this->assertSame($foo, $container->get('bar')[0]);
    }

    public function testLazyAutowireAttribute()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class)
            ->setPublic(true);
        $container->setAlias(Foo::class, 'foo');
        $container->register('bar', LazyServiceConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('lazy_autowire_attribute.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute']));

        require self::$fixturesPath.'/php/lazy_autowire_attribute.php';

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute();

        $this->assertInstanceOf(Foo::class, $container->get('bar')->foo);
        $r = new \ReflectionClass(Foo::class);
        $this->assertTrue($r->isUninitializedLazyObject($container->get('bar')->foo));
        $this->assertSame($container->get('foo'), $r->initializeLazyObject($container->get('bar')->foo));
    }

    public function testLazyAutowireAttributeOnAlreadyLazyService()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class)
            ->setPublic(true)
            ->setLazy(true);
        $container->setAlias(Foo::class, 'foo');
        $container->register('bar', LazyServiceConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_Already_Lazy']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_Already_Lazy();

        $bar = $container->get('bar');
        $this->assertInstanceOf(Foo::class, $bar->foo);

        $r = new \ReflectionClass(Foo::class);
        $this->assertTrue($r->isUninitializedLazyObject($bar->foo));
        $this->assertSame(0, $bar->foo->foo);
        $this->assertFalse($r->isUninitializedLazyObject($bar->foo));
    }

    public function testLazyAutowireAttributeWithIntersection()
    {
        $container = new ContainerBuilder();
        $container->register('foo', AAndIInterfaceConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);

        $container->compile();

        $lazyId = \array_slice(array_keys($container->getDefinitions()), -1)[0];
        $this->assertStringStartsWith('.lazy.foo.', $lazyId);
        $definition = $container->getDefinition($lazyId);
        $this->assertSame('object', $definition->getClass());
        $this->assertSame([
            ['interface' => AInterface::class],
            ['interface' => IInterface::class],
        ], $definition->getTag('proxy'));

        $dumper = new PhpDumper($container);

        // The proxy trait depends on the installed VarExporter version.
        $this->assertStringEqualsGeneratedFile('lazy_autowire_attribute_with_intersection.php', str_replace('LazyInterfaceProxyTrait;', 'LazyDecoratorTrait;', $dumper->dump()));
    }

    public function testLazyProxyArgument()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class)
            ->setPublic(true);
        $container->register('bar', LazyProxyArgumentConsumer::class)
            ->setPublic(true)
            ->addArgument(new LazyProxyArgument(new Reference('foo')));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument();

        $bar = $container->get('bar');
        $this->assertInstanceOf(Foo::class, $bar->foo);

        $r = new \ReflectionClass(Foo::class);
        $this->assertTrue($r->isUninitializedLazyObject($bar->foo));
        $this->assertSame($container->get('foo'), $r->initializeLazyObject($bar->foo));
    }

    public function testLazyProxyArgumentWithInterface()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FinalLazyProxyImplementation::class)
            ->setPublic(true);
        $container->register('bar', LazyProxyInterfaceArgumentConsumer::class)
            ->setPublic(true)
            ->addArgument(new LazyProxyArgument(new Reference('foo'), LazyProxyTestInterface::class));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument_With_Interface']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument_With_Interface();

        $bar = $container->get('bar');
        $this->assertInstanceOf(LazyProxyTestInterface::class, $bar->foo);
        $this->assertNotInstanceOf(FinalLazyProxyImplementation::class, $bar->foo);
        $this->assertInstanceOf(LazyObjectInterface::class, $bar->foo);
        $this->assertFalse($bar->foo->isLazyObjectInitialized());
        $this->assertFalse($container->initialized('foo'));
        $this->assertSame($bar->foo, $bar->foo->getSelf());
        $this->assertTrue($bar->foo->isLazyObjectInitialized());
        $this->assertSame($container->get('foo'), $bar->foo->initializeLazyObject());
    }

    public function testLazyProxyArgumentInServiceLocator()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class)
            ->setPublic(true);
        $container->register('bar', 'stdClass')
            ->setPublic(true)
            ->setProperty('locator', new ServiceLocatorArgument(['foo' => new LazyProxyArgument(new Reference('foo'))]));
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument_In_Service_Locator']);

        $this->assertStringContainsString("'foo' => ['privates', '.lazy.foo.", $dump, 'The locator builds the proxy on demand, not upfront');

        eval('?>'.$dump);

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Proxy_Argument_In_Service_Locator();

        $locator = $container->get('bar')->locator;

        $foo = $locator->get('foo');
        $r = new \ReflectionClass(Foo::class);
        $this->assertTrue($r->isUninitializedLazyObject($foo));
        $this->assertSame($container->get('foo'), $r->initializeLazyObject($foo));
    }

    public function testUnresolvedLazyProxyArgumentCannotBeDumped()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class)
            ->setPublic(true);
        $container->register('bar', LazyProxyArgumentConsumer::class)
            ->setPublic(true)
            ->addArgument(new LazyProxyArgument(new Reference('foo')));
        $container->getCompilerPassConfig()->setOptimizationPasses([]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $dumper = new PhpDumper($container);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot dump an unresolved lazy proxy argument for service "foo"; run the "ResolveLazyProxyPass" compiler pass first.');

        $dumper->dump();
    }

    public function testLazyAutowireAttributeWithMissingNullableService()
    {
        $container = new ContainerBuilder();
        $container->register('bar', NullableLazyServiceConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();

        $this->assertNull($container->get('bar')->foo);
        $this->assertNull($container->get('bar')->bar);
        $this->assertNull($container->get('bar')->baz);

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_With_Missing_Nullable_Service']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_With_Missing_Nullable_Service();

        $this->assertNull($container->get('bar')->foo);
        $this->assertNull($container->get('bar')->bar);
        $this->assertNull($container->get('bar')->baz);
    }

    public function testLazyAutowireAttributeWithNullableIntersection()
    {
        $container = new ContainerBuilder();
        $container->register('foo', AAndIInterfaceImplementation::class)
            ->setPublic(true);
        $container->setAlias(AInterface::class, 'foo');
        $container->setAlias(IInterface::class, 'foo');
        $container->register('bar', NullableIntersectionLazyConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();

        $this->assertInstanceOf(AInterface::class, $container->get('bar')->foo);
        $this->assertInstanceOf(IInterface::class, $container->get('bar')->foo);
        $this->assertNotSame($container->get('foo'), $container->get('bar')->foo);

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_With_Nullable_Intersection']));

        $container = new \Symfony_DI_PhpDumper_Test_Lazy_Autowire_Attribute_With_Nullable_Intersection();

        $this->assertInstanceOf(AInterface::class, $container->get('bar')->foo);
        $this->assertInstanceOf(IInterface::class, $container->get('bar')->foo);
        $this->assertNotSame($container->get('foo'), $container->get('bar')->foo);
    }

    public function testCallableAdapterConsumer()
    {
        $container = new ContainerBuilder();
        $container->register('foo', Foo::class);
        $container->register('bar', CallableAdapterConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('callable_adapter_consumer.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Callable_Adapter_Consumer']));

        require self::$fixturesPath.'/php/callable_adapter_consumer.php';

        $container = new \Symfony_DI_PhpDumper_Test_Callable_Adapter_Consumer();

        $this->assertInstanceOf(SingleMethodInterface::class, $container->get('bar')->foo);
        $this->assertInstanceOf(Foo::class, $container->get('bar')->foo->theMethod());
    }

    public function testInlineAdapterConsumer()
    {
        $container = new ContainerBuilder();
        $container->setParameter('someParam', 123);
        $container->register('factory', MyFactory::class)
            ->setAutowired(true);
        $container->register('inlineService', MyInlineService::class)
            ->setAutowired(true);
        $container->register(InlineAdapterConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->register('foo', InlineAdapterConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->register('bar', InlineAdapterConsumer::class)
            ->setPublic(true)
            ->setAutowired(true);
        $container->compile();
        $dumper = new PhpDumper($container);

        $this->assertStringEqualsGeneratedFile('inline_adapter_consumer.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_Inline_Adapter_Consumer']));

        require self::$fixturesPath.'/php/inline_adapter_consumer.php';

        $container = new \Symfony_DI_PhpDumper_Test_Inline_Adapter_Consumer();

        $this->assertInstanceOf(InlineAdapterConsumer::class, $container->get(InlineAdapterConsumer::class));
        $fooService = $container->get('foo');
        $barService = $container->get('bar');
        $this->assertInstanceOf(InlineAdapterConsumer::class, $fooService);
        $this->assertInstanceOf(InlineAdapterConsumer::class, $barService);
        $this->assertNotSame($fooService, $barService);
        foreach ([$fooService, $barService] as $service) {
            $this->assertNotSame($service->inlined, $service->inlinedWithParams);
            $this->assertNotSame($service->inlinedWithParams, $service->factoredFromClass);
            $this->assertNotSame($service->factoredFromClass, $service->factoredFromClassWithParams);
            $this->assertNotSame($service->factoredFromClassWithParams, $service->factoredFromService);
            $this->assertNotSame($service->factoredFromService, $service->factoredFromClass);
            $this->assertNotSame($service->factoredFromService, $service->factoredFromServiceWithParam);
            $this->assertNotSame($service->factoredFromServiceWithParam, $service->inlined);
        }
        $this->assertNotSame($fooService->inlined, $barService->inlined);
        $this->assertNotSame($fooService->inlinedWithParams, $barService->inlinedWithParams);
        $this->assertNotSame($fooService->factoredFromClass, $barService->factoredFromClass);
        $this->assertNotSame($fooService->factoredFromClassWithParams, $barService->factoredFromClassWithParams);
        $this->assertNotSame($fooService->factoredFromService, $barService->factoredFromService);
        $this->assertNotSame($fooService->factoredFromService, $barService->factoredFromService);
        $this->assertNotSame($fooService->factoredFromServiceWithParam, $barService->factoredFromServiceWithParam);
    }

    public function testAutowireCallableWithServiceLocator()
    {
        $containerBuilder = new ContainerBuilder();

        $containerBuilder->register(MyInlineService::class, MyInlineService::class);
        $containerBuilder->register(\stdClass::class, \stdClass::class);

        $containerBuilder->register(Listener1::class, Listener1::class)
            ->setAutowired(true);

        $containerBuilder->register(Listener2::class, Listener2::class)
            ->setAutowired(true);

        $containerBuilder->register(ListenerResolver::class, ListenerResolver::class)
            ->addArgument(new ServiceLocatorArgument([
                Listener1::class => new TypedReference(Listener1::class, Listener1::class),
                Listener2::class => new TypedReference(Listener2::class, Listener2::class),
            ]))
            ->setPublic(true);

        $containerBuilder->compile();

        $dumper = new PhpDumper($containerBuilder);

        $this->assertStringEqualsFile(self::$fixturesPath.'/php/autowire_callable_with_service_locator.php', $dumper->dump(['class' => 'Symfony_DI_PhpDumper_Test_AutowireCallable_With_ServiceLocator']));

        require self::$fixturesPath.'/php/autowire_callable_with_service_locator.php';

        $container = new \Symfony_DI_PhpDumper_Test_AutowireCallable_With_ServiceLocator();

        $listenerResolver = $container->get(ListenerResolver::class);
        $this->assertTrue($listenerResolver->container->has(Listener1::class));
        $this->assertInstanceOf(\Closure::class, $listenerResolver->container->get(Listener1::class)->closure);
        $this->assertTrue($listenerResolver->container->has(Listener2::class));
        $this->assertInstanceOf(\Closure::class, $listenerResolver->container->get(Listener2::class)->closure);
    }

    #[DataProvider('getStripCommentsCodes')]
    public function testStripComments(string $source, string $expected)
    {
        $reflection = new \ReflectionClass(PhpDumper::class);
        $method = $reflection->getMethod('stripComments');

        $output = $method->invoke(null, $source);

        // Heredocs are preserved, making the output mixing Unix and Windows line
        // endings, switching to "\n" everywhere on Windows to avoid failure.
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $expected = str_replace("\r\n", "\n", $expected);
            $output = str_replace("\r\n", "\n", $output);
        }

        $this->assertEquals($expected, $output);
    }

    public static function getStripCommentsCodes(): array
    {
        return [
            ['<?php echo foo();', '<?php echo foo();'],
            ['<?php echo/**/foo();', '<?php echo foo();'],
            ['<?php echo/** bar */foo();', '<?php echo foo();'],
            ['<?php /**/echo foo();', '<?php echo foo();'],
            ['<?php echo \foo();', '<?php echo \foo();'],
            ['<?php echo/**/\foo();', '<?php echo \foo();'],
            ['<?php echo/** bar */\foo();', '<?php echo \foo();'],
            ['<?php /**/echo \foo();', '<?php echo \foo();'],
            [
                <<<'EOF'
                    <?php
                    include_once \dirname(__DIR__).'/foo.php';

                    $string = 'string should not be   modified';

                    $string = 'string should not be

                    modified';


                    $heredoc = <<<HD


                    Heredoc should not be   modified {$a[1+$b]}


                    HD;

                    $nowdoc = <<<'ND'


                    Nowdoc should not be   modified


                    ND;

                    /**
                     * some class comments to strip
                     */
                    class TestClass
                    {
                        /**
                         * some method comments to strip
                         */
                        public function doStuff()
                        {
                            // inline comment
                        }
                    }
                    EOF,
                <<<'EOF'
                    <?php
                    include_once \dirname(__DIR__).'/foo.php';
                    $string = 'string should not be   modified';
                    $string = 'string should not be

                    modified';
                    $heredoc = <<<HD


                    Heredoc should not be   modified {$a[1+$b]}


                    HD;
                    $nowdoc = <<<'ND'


                    Nowdoc should not be   modified


                    ND;
                    class TestClass
                    {
                        public function doStuff()
                        {
                            }
                    }
                    EOF,
            ],
        ];
    }

    public function testDumpServiceClosureWithNullableTypedReference()
    {
        $container = new ContainerBuilder();
        $container->register('bar', 'stdClass');
        $container->register('foo', 'stdClass')
            ->setPublic(true)
            ->setArguments([
                new ServiceClosureArgument(new TypedReference('bar', '?stdClass')),
            ]);

        $container->compile();

        $dumper = new PhpDumper($container);
        $code = $dumper->dump(['as_files' => false]);

        $this->assertStringNotContainsString(': \?stdClass', $code);
        $this->assertStringContainsString(': ?\stdClass', $code);
    }

    public function testSourceDateEpoch()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setPublic(true);
        $container->compile();

        $sourceDateEpoch = 1609459200; // 2021-01-01 00:00:00 UTC

        $_SERVER['SOURCE_DATE_EPOCH'] = $sourceDateEpoch;

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__]), true);

        $this->assertStringContainsString("'container.build_time' => {$sourceDateEpoch}", $dump);
    }

    public function testSourceDateEpochInvalid()
    {
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setPublic(true);
        $container->compile();

        $_SERVER['SOURCE_DATE_EPOCH'] = 'invalid';

        $dumper = new PhpDumper($container);
        $dump = print_r($dumper->dump(['as_files' => true, 'file' => __DIR__]), true);

        // Should fall back to time() when SOURCE_DATE_EPOCH is invalid
        $this->assertStringContainsString("'container.build_time' => ", $dump);
        $this->assertStringNotContainsString("'container.build_time' => 0", $dump);
    }

    public function testDumpedContainerEvictsSharedServiceOnMethodCallFailure()
    {
        PhpDumperTest_FailingSetup::$attempts = 0;
        $container = new ContainerBuilder();
        $container->register('foo', PhpDumperTest_FailingSetup::class)->setPublic(true)->addMethodCall('fail');
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Method_Call']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\RuntimeException $first) {
        }
        $this->assertSame('Setup failed.', $first?->getMessage(), '->get() should throw when a method call fails');

        $this->assertFalse($dumpedContainer->initialized('foo'));

        $second = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\RuntimeException $second) {
        }
        $this->assertSame('Setup failed.', $second?->getMessage(), '->get() should throw again instead of returning a partially-configured service');

        $this->assertSame(2, PhpDumperTest_FailingSetup::$attempts);
    }

    public function testDumpedContainerEvictsSharedServiceOnPropertyTypeError()
    {
        $container = new ContainerBuilder();
        $container->register('foo', PhpDumperTest_FailingSetup::class)->setPublic(true)->setProperty('count', 'not-a-number');
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Property_Type_Error']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\TypeError $first) {
        }
        $this->assertNotNull($first, '->get() should throw when injecting a property fails');

        $second = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\TypeError $second) {
        }
        $this->assertNotNull($second, '->get() should throw again instead of returning a partially-configured service');
    }

    public function testDumpedContainerEvictsSharedServiceOnConfiguratorFailure()
    {
        PhpDumperTest_FailingSetup::$attempts = 0;
        $container = new ContainerBuilder();
        $container->register('foo', 'stdClass')->setPublic(true)->setConfigurator([PhpDumperTest_FailingSetup::class, 'failToConfigure']);
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Configurator']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\RuntimeException $first) {
        }
        $this->assertSame('Configuration failed.', $first?->getMessage(), '->get() should throw when the configurator fails');

        $second = null;
        try {
            $dumpedContainer->get('foo');
        } catch (\RuntimeException $second) {
        }
        $this->assertSame('Configuration failed.', $second?->getMessage(), '->get() should throw again instead of returning a partially-configured service');

        $this->assertSame(2, PhpDumperTest_FailingSetup::$attempts);
    }

    public function testDumpedContainerEvictsPrivateSharedServiceOnFailure()
    {
        PhpDumperTest_FailingSetup::$attempts = 0;
        $container = new ContainerBuilder();
        $container->register('failer', PhpDumperTest_FailingSetup::class)->addMethodCall('fail');
        $container->register('consumer1', 'stdClass')->setPublic(true)->setProperty('failer', new Reference('failer'));
        $container->register('consumer2', 'stdClass')->setPublic(true)->setProperty('failer', new Reference('failer'));
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Private']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('consumer1');
        } catch (\RuntimeException $first) {
        }
        $this->assertSame('Setup failed.', $first?->getMessage(), '->get() should throw when building a private dependency fails');

        $second = null;
        try {
            $dumpedContainer->get('consumer1');
        } catch (\RuntimeException $second) {
        }
        $this->assertSame('Setup failed.', $second?->getMessage(), '->get() should throw again instead of returning a partially-configured service');

        $this->assertSame(2, PhpDumperTest_FailingSetup::$attempts);
    }

    public function testDumpedContainerEvictsCircularServicesOnFailure()
    {
        PhpDumperTest_FailsOnceConfigurator::$calls = 0;
        $container = new ContainerBuilder();
        $container->register('a', PhpDumperTest_CircularSetterA::class)->setPublic(true)->addMethodCall('setB', [new Reference('b')]);
        $container->register('b', PhpDumperTest_CircularSetterB::class)->setPublic(true)->addMethodCall('setA', [new Reference('a')])->setConfigurator([PhpDumperTest_FailsOnceConfigurator::class, 'configure']);
        $container->compile();

        $dumper = new PhpDumper($container);
        $dumper->setProxyDumper(new NullDumper());
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Circular']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('a');
        } catch (\RuntimeException $first) {
        }
        $this->assertSame('First attempt fails.', $first?->getMessage(), '->get() should throw when configuring a service of the circular graph fails');

        $this->assertFalse($dumpedContainer->initialized('a'));
        $this->assertFalse($dumpedContainer->initialized('b'));

        $a = $dumpedContainer->get('a');

        $this->assertInstanceOf(PhpDumperTest_CircularSetterB::class, $a->b);
        $this->assertSame($a, $a->b->a);
    }

    public function testDumpedContainerEvictsWitherServiceOnSetupFailure()
    {
        $container = new ContainerBuilder();
        $container->register('wither', PhpDumperTest_WitherFailingSetup::class)
            ->setPublic(true)
            ->addMethodCall('withNothing', [], true)
            ->addMethodCall('fail');
        $container->compile();

        $dumper = new PhpDumper($container);
        eval('?>'.$dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Evict_Wither']));

        $dumpedContainer = new $class();

        $first = null;
        try {
            $dumpedContainer->get('wither');
        } catch (\RuntimeException $first) {
        }
        $this->assertSame('Setup failed.', $first?->getMessage(), '->get() should throw when a method call fails after the last wither');

        $this->assertFalse($dumpedContainer->initialized('wither'));

        $second = null;
        try {
            $dumpedContainer->get('wither');
        } catch (\RuntimeException $second) {
        }
        $this->assertSame('Setup failed.', $second?->getMessage(), '->get() should throw again instead of returning a partially-configured service');
    }

    public function testDumpedContainerSharesBeforeSetupOnExpressionSelfReference()
    {
        $container = new ContainerBuilder();
        $container->register('configuration', PhpDumperTest_ExpressionSelfReference::class)
            ->setPublic(true)
            ->addMethodCall('setStrategy', [new Reference('strategy')]);
        $container->register('strategy', PhpDumperTest_ExpressionSelfReferenceStrategy::class)
            ->addArgument(new Reference('locator'));
        $container->register('locator', PhpDumperTest_ExpressionSelfReferenceLocator::class)
            ->addArgument(new Expression('service("configuration").getDirectory()'));
        $container->compile();

        $dumper = new PhpDumper($container);
        $dump = $dumper->dump(['class' => $class = 'Symfony_DI_PhpDumper_Test_Expression_Self_Reference']);

        // the expression dumps to a container lookup rather than to the local $instance,
        // so the service has to be shared before its setup runs
        $sharePosition = strpos($dump, '$container->services[\'configuration\'] = $instance;');
        $setupPosition = strpos($dump, '$instance->setStrategy(');

        $this->assertNotFalse($sharePosition);
        $this->assertNotFalse($setupPosition);
        $this->assertLessThan($setupPosition, $sharePosition);

        eval('?>'.$dump);

        $configuration = (new $class())->get('configuration');

        $this->assertInstanceOf(PhpDumperTest_ExpressionSelfReferenceStrategy::class, $configuration->strategy);
    }

    public function testConstructorExpressionSelfReferenceRemainsCircular()
    {
        $container = new ContainerBuilder();
        $container->register('configuration', PhpDumperTest_ExpressionSelfReference::class)
            ->setPublic(true)
            ->addArgument(new Expression('service("configuration").getDirectory()'));

        $this->expectException(ServiceCircularReferenceException::class);

        $container->compile();
    }

    #[DataProvider('provideMultilineAndConcatenatedEnvParameters')]
    public function testExportMultilineAndConcatenatedEnvParameters(string $parameter, mixed $expected, array $env, ?string $expectedExceptionMessage = null)
    {
        $container = new ContainerBuilder();
        $container->setParameter('param', $parameter);
        $container->compile();

        $class = 'Symfony_DI_PhpDumper_Test_Env_Export_'.md5($parameter);
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = $_ENV[$name] ?? null;
            $_ENV[$name] = $value;
        }

        try {
            $dumped = new $class();
            if (null !== $expectedExceptionMessage) {
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage($expectedExceptionMessage);
            }
            $this->assertSame($expected, $dumped->getParameter('param'));
        } finally {
            foreach ($previous as $name => $value) {
                if (null === $value) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $value;
                }
            }
        }
    }

    public static function provideMultilineAndConcatenatedEnvParameters(): iterable
    {
        yield 'leading newline and env' => ["\n%env(FOO)%", "\nbar", ['FOO' => 'bar']];
        yield 'surrounding newlines and env' => ["\n%env(FOO)%\n", "\nbar\n", ['FOO' => 'bar']];
        yield 'leading newline, text, and env' => ["\nhello world foo bar baz qux\n%env(FOO)%", "\nhello world foo bar baz qux\nbar", ['FOO' => 'bar']];
        yield 'env and trailing newline' => ["%env(FOO)%\n", "bar\n", ['FOO' => 'bar']];
        yield 'leading NUL byte and env' => ["\0%env(FOO)%", "\0bar", ['FOO' => 'bar']];
        yield 'adjacent envs' => ['%env(FOO)%%env(BAR)%', 'foobar', ['FOO' => 'foo', 'BAR' => 'bar']];
        yield 'pure non-scalar env' => ['%env(json:JSON_ENV)%', ['a'], ['JSON_ENV' => '["a"]']];
        yield 'non-scalar env with trailing newline' => ["%env(json:JSON_ENV)%\n", null, ['JSON_ENV' => '["a"]'], 'Non-scalar env var "json:JSON_ENV" cannot be cast to "string".'];
        yield 'non-scalar env concatenated with another env' => ['%env(json:JSON_ENV)%-%env(FOO)%', null, ['JSON_ENV' => '["a"]', 'FOO' => 'bar'], 'Non-scalar env var "json:JSON_ENV" cannot be cast to "string".'];
    }

    private static function assertStringEqualsGeneratedFile(string $expectedFile, string $dumpedCode): void
    {
        $expectedFile = self::$fixturesPath.'/php/'.$expectedFile;

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            file_put_contents($expectedFile, $dumpedCode);
            self::markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        self::assertStringEqualsFile($expectedFile, $dumpedCode);
    }
}

class Rot13EnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): mixed
    {
        return str_rot13($getEnv($name));
    }

    public static function getProvidedTypes(): array
    {
        return ['rot13' => 'string'];
    }
}

class FooForDeepGraph
{
    public $bClone;

    public function __construct(\stdClass $a, \stdClass $b)
    {
        // clone to verify that $b has been fully initialized before
        $this->bClone = clone $b;
    }
}

class LazyClosureConsumer
{
    public function __construct(
        #[AutowireServiceClosure('foo')]
        public \Closure $foo,
        #[Autowire(service: 'baz')]
        public \Closure $baz,
        #[AutowireCallable(service: 'foo', method: 'cloneFoo')]
        public \Closure $buz,
        #[AutowireCallable(service: 'my_callable')]
        public \Closure $bar,
        #[Autowire(env: 'FOO')]
        public string|\Closure|null $getFoo = null,
        #[Autowire(env: 'BAR')]
        public string|\Stringable $getBar = 'bar',
        #[Autowire('redis://%env(HOST)%:%env(PORT)%')]
        public ?\Stringable $getDsn = null,
        #[Autowire('%dsn_template%')]
        public ?\Stringable $getDsnFromParam = null,
    ) {
    }
}

class EnvClosurePercentSignConsumer
{
    public function __construct(
        #[Autowire(env: 'FOO')]
        public \Closure $getFoo,
        #[Autowire('100%%-%env(FOO)%')]
        public \Stringable $getTemplate,
    ) {
    }
}

class LazyServiceConsumer
{
    public function __construct(
        #[Autowire(lazy: true)]
        public Foo $foo,
    ) {
    }
}

class LazyProxyArgumentConsumer
{
    public function __construct(
        public Foo $foo,
    ) {
    }
}

class LazyProxyInterfaceArgumentConsumer
{
    public function __construct(
        public LazyProxyTestInterface $foo,
    ) {
    }
}

class NullableLazyServiceConsumer
{
    public function __construct(
        #[Autowire(lazy: true)]
        public ?Foo $foo,
        #[Autowire(service: 'missing', lazy: true)]
        public ?Foo $bar,
        #[Autowire(lazy: true)]
        public ?Foo $baz = null,
    ) {
    }
}

class CallableAdapterConsumer
{
    public function __construct(
        #[AutowireCallable(service: 'foo', method: 'cloneFoo')]
        public SingleMethodInterface $foo,
    ) {
    }
}

class ReentrantFactory
{
    public static ?object $reentrantInstance = null;
    private static bool $shouldReenter = true;

    public static function reset(): void
    {
        self::$reentrantInstance = null;
        self::$shouldReenter = true;
    }

    public static function create(ServiceLocator $locator, object $inner): \stdClass
    {
        if (self::$shouldReenter) {
            self::$shouldReenter = false;
            self::$reentrantInstance = $locator->get('decorated_service');
            self::$shouldReenter = true;
        }

        return (object) ['inner' => $inner];
    }
}

class PhpDumperTest_TaggedIteratorService
{
    public static int $constructed = 0;

    public function __construct()
    {
        ++self::$constructed;
    }

    public static function reset(): void
    {
        self::$constructed = 0;
    }
}

class PhpDumperTest_TaggedIteratorWrapper
{
    public function __construct(
        private iterable $taggedServices,
    ) {
    }

    public function getTaggedServices(): iterable
    {
        return $this->taggedServices;
    }
}

class PhpDumperTest_TaggedIteratorWrapperFactory
{
    public function __construct(
        private iterable $taggedServices,
    ) {
    }

    public function create(): PhpDumperTest_TaggedIteratorWrapper
    {
        return new PhpDumperTest_TaggedIteratorWrapper($this->taggedServices);
    }
}

class InlineAdapterConsumer
{
    public function __construct(
        #[AutowireInline(MyInlineService::class)]
        public MyInlineService $inlined,

        #[AutowireInline(MyInlineService::class, ['bar'])]
        public MyInlineService $inlinedWithParams,

        #[AutowireInline([MyFactory::class, 'staticCreateFoo'])]
        public MyInlineService $factoredFromClass,

        #[AutowireInline([MyFactory::class, 'staticCreateFooWithParam'], ['someParam'])]
        public MyInlineService $factoredFromClassWithParams,

        #[AutowireInline([new Reference('factory'), 'createFoo'])]
        public MyInlineService $factoredFromService,

        #[AutowireInline([new Reference('factory'), 'createFooWithParam'], ['someParam'])]
        public MyInlineService $factoredFromServiceWithParam,

        #[AutowireInline([new Reference('factory')])]
        public MyInlineService $factoredFromClassWithoutMethod,

        #[AutowireInline([new Reference('factory')], ['someParam'])]
        public MyInlineService $factoredFromClassWithoutMethodWithParams,

        #[AutowireInline(MyInlineService::class, calls: [['someMethod', []]])]
        public MyInlineService $inlinedWithCall,

        #[AutowireInline(MyInlineService::class, calls: [['someMethod1', []], ['someMethod2', []]])]
        public MyInlineService $inlinedWithCalls,

        #[AutowireInline(MyInlineService::class, calls: [['someMethod1', ['someArg']], ['someMethod2', []]])]
        public MyInlineService $inlinedWithCallsWithArgument,

        #[AutowireInline(MyInlineService::class, calls: [['someMethod1', [new Reference('factory')]], ['someMethod2', []]])]
        public MyInlineService $inlinedWithCallsWithReferenceArgument,

        #[AutowireInline(MyInlineService::class, calls: [['someMethod1', ['%someParam%']], ['someMethod2', []]])]
        public MyInlineService $inlinedWithCallsWithParamArgument,
    ) {
    }
}

class PhpDumperTest_FailingSetup
{
    public static int $attempts = 0;
    public int $count = 0;

    public function fail(): void
    {
        ++self::$attempts;

        throw new \RuntimeException('Setup failed.');
    }

    public static function failToConfigure(object $service): void
    {
        ++self::$attempts;

        throw new \RuntimeException('Configuration failed.');
    }
}

class PhpDumperTest_WitherFailingSetup
{
    public function withNothing(): static
    {
        return clone $this;
    }

    public function fail(): void
    {
        throw new \RuntimeException('Setup failed.');
    }
}

class PhpDumperTest_CircularSetterA
{
    public ?object $b = null;

    public function setB(object $b): void
    {
        $this->b = $b;
    }
}

class PhpDumperTest_CircularSetterB
{
    public ?object $a = null;

    public function setA(object $a): void
    {
        $this->a = $a;
    }
}

class PhpDumperTest_CircularWither
{
    public ?object $b = null;

    public function withB(object $b): static
    {
        $new = clone $this;
        $new->b = $b;

        return $new;
    }
}

class PhpDumperTest_FailsOnceConfigurator
{
    public static int $calls = 0;

    public static function configure(object $service): void
    {
        if (1 === ++self::$calls) {
            throw new \RuntimeException('First attempt fails.');
        }
    }
}

class PhpDumperTest_ExpressionSelfReference
{
    public $strategy;

    public function setStrategy(PhpDumperTest_ExpressionSelfReferenceStrategy $strategy): void
    {
        $this->strategy = $strategy;
    }

    public function getDirectory(): string
    {
        return '/tmp/proxies';
    }
}

class PhpDumperTest_ExpressionSelfReferenceStrategy
{
    public function __construct(public PhpDumperTest_ExpressionSelfReferenceLocator $locator)
    {
    }
}

class PhpDumperTest_ExpressionSelfReferenceLocator
{
    public function __construct(public string $directory)
    {
    }
}

class PhpDumperTest_ConstructorSelfReference
{
    public function __construct(public self $self)
    {
    }

    public static function create(self $self): self
    {
        return new self($self);
    }
}
