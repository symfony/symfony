<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Compiler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Symfony\Component\DependencyInjection\Attribute\AutowireMethodOf;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\RegisterAutoconfigureAttributesPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AbstractConstantTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AbstractDelegatingResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AbstractDelegatingTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AbstractResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AbstractResourceTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Attribute\CustomAnyAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Attribute\CustomAutoconfiguration;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Attribute\CustomMethodAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Attribute\CustomParameterAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Attribute\CustomPropertyAttribute;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AutoconfiguredInterface2;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AutoconfiguredService1;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AutoconfiguredService2;
use Symfony\Component\DependencyInjection\Tests\Fixtures\AutowireLocatorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarResourceTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarTagClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ChildResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ChildTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\EnumResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooBarTaggedClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooBarTaggedForDefaultPriorityClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooResourceTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooResourceTaggedWithClosureMarker;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooTagClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\FooTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\NestedAutowireLocatorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\PrivateConstructorResourceTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\PrivateConstructorResourceTaggedWithClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\PrivateConstructorTaggedWithCallable;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\ClosureConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\DecoratingLoaders;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\ExporterConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\ExporterInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\Exporters;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\IncompleteDecorator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\IteratorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\Loaders;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\LocatorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\PdfExporter;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ResourceTaggedWithCallableInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ResourceTaggedWithClosureInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ResourceTaggedWithClosureMarkerInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\ServiceSubscriberWithAutowireLocator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\StaticMethodTag;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedClassMapConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedConsumerWithExclude;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedIteratorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedIteratorConsumerWithDefaultIndexMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedIteratorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedIteratorConsumerWithDefaultPriorityMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerConsumer;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerFactory;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerWithDefaultIndexMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerWithDefaultPriorityMethod;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerWithoutIndex;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedLocatorConsumerWithServiceSubscriber;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService1;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService2;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService3;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService3Configurator;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService4;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedService5;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedWithCallableInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedWithClosureInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\TaggedWithClosureLocatorConsumer;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

/**
 * This class tests the integration of the different compiler passes.
 */
class IntegrationTest extends TestCase
{
    /**
     * This tests that dependencies are correctly processed.
     *
     * We're checking that:
     *
     *   * A is public, B/C are private
     *   * A -> C
     *   * B -> C
     */
    public function testProcessRemovesAndInlinesRecursively()
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);

        $a = $container
            ->register('a', '\stdClass')
            ->addArgument(new Reference('c'))
            ->setPublic(true)
        ;

        $container
            ->register('b', '\stdClass')
            ->addArgument(new Reference('c'))
        ;

        $c = $container
            ->register('c', '\stdClass')
        ;

        $container->compile();

        $this->assertTrue($container->hasDefinition('a'));
        $arguments = $a->getArguments();
        $this->assertSame($c, $arguments[0]);
        $this->assertFalse($container->hasDefinition('b'));
        $this->assertFalse($container->hasDefinition('c'));
    }

    public function testProcessInlinesReferencesToAliases()
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);

        $a = $container
            ->register('a', '\stdClass')
            ->addArgument(new Reference('b'))
            ->setPublic(true)
        ;

        $container->setAlias('b', new Alias('c', false));

        $c = $container
            ->register('c', '\stdClass')
        ;

        $container->compile();

        $this->assertTrue($container->hasDefinition('a'));
        $arguments = $a->getArguments();
        $this->assertSame($c, $arguments[0]);
        $this->assertFalse($container->hasAlias('b'));
        $this->assertFalse($container->hasDefinition('c'));
    }

    public function testProcessInlinesWhenThereAreMultipleReferencesButFromTheSameDefinition()
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);

        $container
            ->register('a', '\stdClass')
            ->addArgument(new Reference('b'))
            ->addMethodCall('setC', [new Reference('c')])
            ->setPublic(true)
        ;

        $container
            ->register('b', '\stdClass')
            ->addArgument(new Reference('c'))
        ;

        $container
            ->register('c', '\stdClass')
        ;

        $container->compile();

        $this->assertTrue($container->hasDefinition('a'));
        $this->assertFalse($container->hasDefinition('b'));
        $this->assertFalse($container->hasDefinition('c'), 'Service C was not inlined.');
    }

    public function testCanDecorateServiceSubscriberUsingBinding()
    {
        $container = new ContainerBuilder();
        $container->register(ServiceSubscriberStub::class)
            ->addTag('container.service_subscriber')
            ->setPublic(true);

        $container->register(DecoratedServiceSubscriber::class)
            ->setProperty('inner', new Reference(DecoratedServiceSubscriber::class.'.inner'))
            ->setDecoratedService(ServiceSubscriberStub::class);

        $container->compile();

        $this->assertInstanceOf(DecoratedServiceSubscriber::class, $container->get(ServiceSubscriberStub::class));
        $this->assertInstanceOf(ServiceSubscriberStub::class, $container->get(ServiceSubscriberStub::class)->inner);
        $this->assertInstanceOf(ServiceLocator::class, $container->get(ServiceSubscriberStub::class)->inner->container);
    }

    public function testCanDecorateServiceSubscriberReplacingArgument()
    {
        $container = new ContainerBuilder();
        $container->register(ServiceSubscriberStub::class)
            ->setArguments([new Reference(ContainerInterface::class)])
            ->addTag('container.service_subscriber')
            ->setPublic(true);

        $container->register(DecoratedServiceSubscriber::class)
            ->setProperty('inner', new Reference(DecoratedServiceSubscriber::class.'.inner'))
            ->setDecoratedService(ServiceSubscriberStub::class);

        $container->compile();

        $this->assertInstanceOf(DecoratedServiceSubscriber::class, $container->get(ServiceSubscriberStub::class));
        $this->assertInstanceOf(ServiceSubscriberStub::class, $container->get(ServiceSubscriberStub::class)->inner);
        $this->assertInstanceOf(ServiceLocator::class, $container->get(ServiceSubscriberStub::class)->inner->container);
    }

    public function testCanDecorateServiceLocator()
    {
        $container = new ContainerBuilder();

        $container->register('foo', 'stdClass')->setPublic(true);

        $container->register(ServiceLocator::class)
            ->addTag('container.service_locator')
            ->setArguments([[new Reference('foo')]])
        ;

        $container->register(DecoratedServiceLocator::class)
            ->setDecoratedService(ServiceLocator::class)
            ->setPublic(true)
            ->setArguments([new Reference(DecoratedServiceLocator::class.'.inner')])
        ;

        $container->compile();

        $this->assertInstanceOf(DecoratedServiceLocator::class, $container->get(DecoratedServiceLocator::class));
        $this->assertSame($container->get('foo'), $container->get(DecoratedServiceLocator::class)->get('foo'));
    }

    public function testAliasDecoratedService()
    {
        $container = new ContainerBuilder();

        $container->register('service', ServiceLocator::class)
            ->setPublic(true)
            ->setArguments([[]])
        ;
        $container->register('decorator', DecoratedServiceLocator::class)
            ->setDecoratedService('service')
            ->setAutowired(true)
            ->setPublic(true)
        ;
        $container->setAlias(ServiceLocator::class, 'decorator.inner')
            ->setPublic(true)
        ;
        $container->register('user_service', DecoratedServiceLocator::class)
            ->setAutowired(true)
        ;

        $container->compile();

        $this->assertInstanceOf(DecoratedServiceLocator::class, $container->get('service'));
        $this->assertInstanceOf(ServiceLocator::class, $container->get(ServiceLocator::class));
        $this->assertSame($container->get('service'), $container->get('decorator'));
    }

    #[DataProvider('getYamlCompileTests')]
    public function testYamlContainerCompiles($directory, $actualServiceId, $expectedServiceId, ?ContainerBuilder $mainContainer = null)
    {
        // allow a container to be passed in, which might have autoconfigure settings
        $container = $mainContainer ?? new ContainerBuilder();
        $container->setResourceTracking(false);
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Fixtures/yaml/integration/'.$directory));
        $loader->load('main.yml');
        $container->compile();
        $actualService = $container->getDefinition($actualServiceId);

        // create a fresh ContainerBuilder, to avoid autoconfigure stuff
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Fixtures/yaml/integration/'.$directory));
        $loader->load('expected.yml');
        $container->compile();
        $expectedService = $container->getDefinition($expectedServiceId);

        // reset changes, we don't care if these differ
        $actualService->setChanges([]);
        $expectedService->setChanges([]);

        $this->assertEquals($expectedService, $actualService);
    }

    public static function getYamlCompileTests()
    {
        $container = new ContainerBuilder();
        $container->registerForAutoconfiguration(IntegrationTestStub::class);
        yield [
            'autoconfigure_child_not_applied',
            'child_service',
            'child_service_expected',
            $container,
        ];

        $container = new ContainerBuilder();
        $container->registerForAutoconfiguration(IntegrationTestStub::class);
        yield [
            'autoconfigure_parent_child',
            'child_service',
            'child_service_expected',
            $container,
        ];

        $container = new ContainerBuilder();
        $container->registerForAutoconfiguration(IntegrationTestStub::class)
            ->addTag('from_autoconfigure');
        yield [
            'autoconfigure_parent_child_tags',
            'child_service',
            'child_service_expected',
            $container,
        ];

        yield [
            'child_parent',
            'child_service',
            'child_service_expected',
        ];

        yield [
            'defaults_child_tags',
            'child_service',
            'child_service_expected',
        ];

        yield [
            'defaults_instanceof_importance',
            'main_service',
            'main_service_expected',
        ];

        yield [
            'defaults_parent_child',
            'child_service',
            'child_service_expected',
        ];

        yield [
            'instanceof_parent_child',
            'child_service',
            'child_service_expected',
        ];

        $container = new ContainerBuilder();
        $container->registerForAutoconfiguration(IntegrationTestStub::class)
            ->addMethodCall('setSunshine', ['supernova']);
        yield [
            'instanceof_and_calls',
            'main_service',
            'main_service_expected',
            $container,
        ];
    }

    public function testAutoconfiguredTagWithClosureAttributes()
    {
        if (\PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Closures in constant expressions require PHP 8.5.');
        }

        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithClosure::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->register('bar', BarTaggedWithClosure::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(TaggedWithClosureInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['key' => 'foo']], $container->getDefinition('foo')->getTag('app.handler'));
        $this->assertSame([['key' => 'bar']], $container->getDefinition('bar')->getTag('app.handler'));
    }

    public function testAutoconfiguredTagWithClosureAttributesViaLocator()
    {
        if (\PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Closures in constant expressions require PHP 8.5.');
        }

        $container = new ContainerBuilder();
        $container->register(TaggedWithClosureInterface::class)
            ->setAbstract(true)
            ->setAutoconfigured(true)
        ;
        $container->register('foo', FooTaggedWithClosure::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->register('bar', BarTaggedWithClosure::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->register(TaggedWithClosureLocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $locator = $container->get(TaggedWithClosureLocatorConsumer::class)->getLocator();

        $this->assertSame($container->get('foo'), $locator->get('foo'));
        $this->assertSame($container->get('bar'), $locator->get('bar'));
    }

    public function testAutoconfiguredTagWithCallableArrayAttributes()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->register('bar', BarTaggedWithCallable::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;

        $container->register('private', PrivateConstructorTaggedWithCallable::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(TaggedWithCallableInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['key' => 'foo']], $container->getDefinition('foo')->getTag('app.handler'));
        $this->assertSame([['key' => 'bar']], $container->getDefinition('bar')->getTag('app.handler'));
        $this->assertSame([['key' => 'private']], $container->getDefinition('private')->getTag('app.handler'));
    }

    public function testAutoconfiguredTagWithCallableArrayAttributesSkipsAbstractClassesThatCannotComputeThem()
    {
        $container = new ContainerBuilder();
        $container->register('child', ChildTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('abstract', AbstractDelegatingTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('abstract_constant', AbstractConstantTaggedWithCallable::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(TaggedWithCallableInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['key' => 'child']], $container->getDefinition('child')->getTag('app.handler'));
        $this->assertFalse($container->getDefinition('abstract')->hasTag('app.handler'));
        $this->assertFalse($container->getDefinition('abstract_constant')->hasTag('app.handler'));
        $this->assertSame([
            ResolveInstanceofConditionalsPass::class.': Skipping tag "app.handler" on service "abstract" because its attributes cannot be computed on abstract class "'.AbstractDelegatingTaggedWithCallable::class.'": Cannot call abstract method '.AbstractDelegatingTaggedWithCallable::class.'::getKey()',
            ResolveInstanceofConditionalsPass::class.': Skipping tag "app.handler" on service "abstract_constant" because its attributes cannot be computed on abstract class "'.AbstractConstantTaggedWithCallable::class.'": Undefined constant '.AbstractConstantTaggedWithCallable::class.'::KEY',
        ], $container->getCompiler()->getLog());
    }

    public function testAutoconfiguredTagAttributesDoNotSilenceErrorsOnConcreteClasses()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)->setAutoconfigured(true);
        $container->registerForAutoconfiguration(TaggedWithCallableInterface::class)
            ->addTag('app.handler', [static fn (string $class): array => ['key' => $class::KEY]])
        ;

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Undefined constant '.FooTaggedWithCallable::class.'::KEY');
        (new ResolveInstanceofConditionalsPass())->process($container);
    }

    public function testAutoconfiguredResourceTagWithClosureAttributes()
    {
        if (\PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Closures in constant expressions require PHP 8.5.');
        }

        $container = new ContainerBuilder();
        $container->register('foo', FooResourceTaggedWithClosure::class)->setAutoconfigured(true);
        $container->register('bar', BarResourceTaggedWithClosure::class)->setAutoconfigured(true);
        $container->register('private', PrivateConstructorResourceTaggedWithClosure::class)->setAutoconfigured(true);
        $container->register('abstract', AbstractResourceTaggedWithClosure::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(ResourceTaggedWithClosureInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['foo' => 'foo']], $container->getDefinition('foo')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('foo')->hasTag('container.excluded'));
        $this->assertSame([['foo' => 'bar']], $container->getDefinition('bar')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('bar')->hasTag('container.excluded'));
        $this->assertSame([['foo' => 'private']], $container->getDefinition('private')->getTag('foo_bar'));

        // closures cannot be introspected: abstract classes are skipped, only the marker tag is added
        $this->assertFalse($container->getDefinition('abstract')->hasTag('foo_bar'));
        $this->assertTrue($container->getDefinition('abstract')->hasTag('container.excluded'));
    }

    public function testAutoconfiguredResourceTagWithClosureAttributesOnMarkerInterface()
    {
        if (\PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('Closures in constant expressions require PHP 8.5.');
        }

        $container = new ContainerBuilder();
        $container->register('foo', FooResourceTaggedWithClosureMarker::class)->setAutoconfigured(true);
        $container->register('interface', ResourceTaggedWithClosureMarkerInterface::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(ResourceTaggedWithClosureMarkerInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['class' => FooResourceTaggedWithClosureMarker::class]], $container->getDefinition('foo')->getTag('foo_bar'));

        // an interface without methods is not reported abstract by reflection, closures must not run on it either
        $this->assertFalse($container->getDefinition('interface')->hasTag('foo_bar'));
        $this->assertTrue($container->getDefinition('interface')->hasTag('container.excluded'));
    }

    public function testAutoconfiguredResourceTagWithCallableArrayAttributes()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('bar', BarResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('private', PrivateConstructorResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('enum', EnumResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('abstract', AbstractResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('interface', ResourceTaggedWithCallableInterface::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(ResourceTaggedWithCallableInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['foo' => 'foo']], $container->getDefinition('foo')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('foo')->hasTag('container.excluded'));
        $this->assertSame([['foo' => 'bar']], $container->getDefinition('bar')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('bar')->hasTag('container.excluded'));
        $this->assertSame([['foo' => 'private']], $container->getDefinition('private')->getTag('foo_bar'));
        $this->assertSame([['foo' => 'enum']], $container->getDefinition('enum')->getTag('foo_bar'));
        $this->assertSame([['foo' => 'abstract']], $container->getDefinition('abstract')->getTag('foo_bar'));

        // on the interface itself the method is abstract: the tag is skipped, only the marker tag is added
        $this->assertFalse($container->getDefinition('interface')->hasTag('foo_bar'));
        $this->assertTrue($container->getDefinition('interface')->hasTag('container.excluded'));
    }

    public function testAutoconfiguredResourceTagWithCallableArrayAttributesSkipsAbstractClassesThatCannotComputeThem()
    {
        $container = new ContainerBuilder();
        $container->register('child', ChildResourceTaggedWithCallable::class)->setAutoconfigured(true);
        $container->register('abstract', AbstractDelegatingResourceTaggedWithCallable::class)->setAutoconfigured(true);

        (new RegisterAutoconfigureAttributesPass())->processClass($container, new \ReflectionClass(ResourceTaggedWithCallableInterface::class));
        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['foo' => 'child']], $container->getDefinition('child')->getTag('foo_bar'));
        $this->assertSame(['child' => [['foo' => 'child']]], $container->findTaggedResourceIds('foo_bar', false));

        $this->assertFalse($container->getDefinition('abstract')->hasTag('foo_bar'));
        $this->assertTrue($container->getDefinition('abstract')->hasTag('container.excluded'));
        $this->assertSame([ResolveInstanceofConditionalsPass::class.': Skipping tag "foo_bar" on service "abstract" because its attributes cannot be computed on abstract class "'.AbstractDelegatingResourceTaggedWithCallable::class.'": Cannot call abstract method '.AbstractDelegatingResourceTaggedWithCallable::class.'::getFoo()'], $container->getCompiler()->getLog());
    }

    public function testAutoconfiguredResourceTagWithCallableArrayAttributesViaClassMap()
    {
        $container = new ContainerBuilder();
        $container->register(ResourceTaggedWithCallableInterface::class)
            ->setAbstract(true)
            ->setAutoconfigured(true)
        ;
        $container->register(FooResourceTaggedWithCallable::class, FooResourceTaggedWithCallable::class)
            ->setAutoconfigured(true)
        ;
        $container->register(BarResourceTaggedWithCallable::class, BarResourceTaggedWithCallable::class)
            ->setAutoconfigured(true)
        ;
        $container->register(TaggedClassMapConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $this->assertSame([
            'foo' => FooResourceTaggedWithCallable::class,
            'bar' => BarResourceTaggedWithCallable::class,
        ], $container->get(TaggedClassMapConsumer::class)->getParam());
    }

    public function testAutoconfiguredTagWithCallableArrayAttributesFromYaml()
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Fixtures/yaml'));
        $loader->load('services_with_callable_tag_attributes.yml');

        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['key' => 'foo']], $container->getDefinition('foo')->getTag('app.handler'));
        $this->assertSame([['key' => 'bar']], $container->getDefinition('bar')->getTag('app.handler'));
    }

    public function testAutoconfiguredResourceTagWithCallableArrayAttributesFromYaml()
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Fixtures/yaml'));
        $loader->load('services_with_callable_resource_tag_attributes.yml');

        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['foo' => 'foo']], $container->getDefinition('foo')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('foo')->hasTag('container.excluded'));
        $this->assertSame([['foo' => 'bar']], $container->getDefinition('bar')->getTag('foo_bar'));
        $this->assertTrue($container->getDefinition('bar')->hasTag('container.excluded'));
    }

    public function testAutoconfiguredTagAttributesCanComputePriority()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->register('bar', BarTaggedWithCallable::class)
            ->setAutoconfigured(true)
            ->setPublic(true)
        ;
        $container->registerForAutoconfiguration(TaggedWithCallableInterface::class)
            ->addTag('app.handler', [static fn (string $class): array => $class::getTagAttributes() + ['priority' => FooTaggedWithCallable::class === $class ? 10 : 20]])
        ;

        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertSame([['key' => 'foo', 'priority' => 10]], $container->getDefinition('foo')->getTag('app.handler'));
        $this->assertSame([['key' => 'bar', 'priority' => 20]], $container->getDefinition('bar')->getTag('app.handler'));
    }

    public function testAutoconfiguredTagAttributesMustReturnArray()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)
            ->setAutoconfigured(true)
        ;
        $container->registerForAutoconfiguration(TaggedWithCallableInterface::class)
            ->addTag('app.handler', [static fn (string $class) => 'not-an-array'])
        ;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must return an array of attributes, "string" returned.');
        (new ResolveInstanceofConditionalsPass())->process($container);
    }

    public function testAutoconfiguredTagWithCallableArrayDoesNotSilenceMethodTypos()
    {
        // The method name is not validated upfront, so a typo is reported when the tag is
        // resolved instead of being silently treated as a literal attributes array.
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)
            ->setAutoconfigured(true)
        ;
        $container->registerForAutoconfiguration(TaggedWithCallableInterface::class)
            ->addTag('app.handler', [TaggedWithCallableInterface::class, 'getTagAttribiutes'])
        ;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('because that method does not exist');
        (new ResolveInstanceofConditionalsPass())->process($container);
    }

    public function testAutoconfiguredTagCallableRejectsNonSubtypeDeclaringClass()
    {
        $container = new ContainerBuilder();
        $container->register('foo', FooTaggedWithCallable::class)
            ->setAutoconfigured(true)
        ;
        // The declaring class must be a supertype of the tagged service, otherwise the static
        // method would not be reachable on it; this is reported instead of failing silently.
        $container->registerForAutoconfiguration(TaggedWithCallableInterface::class)
            ->addTag('app.handler', [BarTaggedWithCallable::class, 'getTagAttributes'])
        ;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot tag "'.FooTaggedWithCallable::class.'" through "'.BarTaggedWithCallable::class.'::getTagAttributes()" because it is not a subtype of');
        (new ResolveInstanceofConditionalsPass())->process($container);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceWithIndexAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'bar'])
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooBarTaggedClass::class)
            ->addArgument(new TaggedIteratorArgument('foo_bar', 'foo'))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(FooBarTaggedClass::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame(['bar' => $container->get(BarTagClass::class), 'foo_tag_class' => $container->get(FooTagClass::class)], $param);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceWithIndexAttributeAndDefaultMethod()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(FooBarTaggedClass::class)
            ->addArgument(new TaggedIteratorArgument('foo_bar', 'foo', 'getFooBar'))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(FooBarTaggedClass::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame(['bar_tab_class_with_defaultmethod' => $container->get(BarTagClass::class), 'foo' => $container->get(FooTagClass::class)], $param);
    }

    public function testLocatorConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->setParameter('some.parameter', 'foo');
        $container->register(BarTagClass::class)
            ->setPublic(true)
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
        ;
        $container->register(AutowireLocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var AutowireLocatorConsumer $s */
        $s = $container->get(AutowireLocatorConsumer::class);

        self::assertSame($container->get(BarTagClass::class), $s->locator->get(BarTagClass::class));
        self::assertSame($container->get(FooTagClass::class), $s->locator->get('with_key'));
        self::assertFalse($s->locator->has('nullable'));
        self::assertSame('foo', $s->locator->get('subscribed'));
        self::assertSame('foo', $s->locator->get('subscribed1'));
    }

    public function testNestedLocatorConfiguredViaAttribute()
    {
        if (!property_exists(SubscribedService::class, 'attributes')) {
            $this->markTestSkipped('Requires symfony/service-contracts >= 3.2');
        }

        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'bar'])
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'foo'])
        ;
        $container->register(NestedAutowireLocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var NestedAutowireLocatorConsumer $s */
        $s = $container->get(NestedAutowireLocatorConsumer::class);

        $nestedLocator = $s->locator->get('nested_locator');
        self::assertSame(['bar', 'foo'], array_keys($nestedLocator->getProvidedServices()));
        self::assertSame($container->get(BarTagClass::class), $nestedLocator->get('bar'));
        self::assertSame($container->get(FooTagClass::class), $nestedLocator->get('foo'));

        self::assertSame([$container->get(BarTagClass::class), $container->get(FooTagClass::class)], iterator_to_array($s->locator->get('nested_iterator')));
    }

    public function testSubscribedServiceWithAutowireLocatorAttribute()
    {
        if (!property_exists(SubscribedService::class, 'attributes')) {
            $this->markTestSkipped('Requires symfony/service-contracts >= 3.2');
        }

        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'bar'])
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'foo'])
        ;
        $container->register(ServiceSubscriberWithAutowireLocator::class)
            ->setAutowired(true)
            ->setPublic(true)
            ->addTag('container.service_subscriber')
        ;

        $container->compile();

        /** @var ServiceSubscriberWithAutowireLocator $s */
        $s = $container->get(ServiceSubscriberWithAutowireLocator::class);

        $nestedLocator = $s->container->get('nested_locator');
        self::assertSame(['bar', 'foo'], array_keys($nestedLocator->getProvidedServices()));
        self::assertSame($container->get(BarTagClass::class), $nestedLocator->get('bar'));
        self::assertSame($container->get(FooTagClass::class), $nestedLocator->get('foo'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceWithIndexAttributeAndDefaultMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'bar_tab_class_with_defaultmethod'])
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(TaggedIteratorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(TaggedIteratorConsumer::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame(['bar_tab_class_with_defaultmethod' => $container->get(BarTagClass::class), 'foo' => $container->get(FooTagClass::class)], $param);
    }

    public function testTaggedClassMapConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class, BarTagClass::class)
            ->addResourceTag('foo_bar', ['foo' => 'bar'])
        ;
        $container->register(FooTagClass::class, FooTagClass::class)
            ->addResourceTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(TaggedClassMapConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(TaggedClassMapConsumer::class);

        $this->assertSame(['bar' => BarTagClass::class, 'foo' => FooTagClass::class], $s->getParam());
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedIteratorWithDefaultIndexMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedIteratorConsumerWithDefaultIndexMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(TaggedIteratorConsumerWithDefaultIndexMethod::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame(['bar_tag_class' => $container->get(BarTagClass::class), 'foo_tag_class' => $container->get(FooTagClass::class)], $param);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedIteratorWithDefaultPriorityMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedIteratorConsumerWithDefaultPriorityMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(TaggedIteratorConsumerWithDefaultPriorityMethod::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame([0 => $container->get(FooTagClass::class), 1 => $container->get(BarTagClass::class)], $param);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedIteratorWithDefaultIndexMethodAndWithDefaultPriorityMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedIteratorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(TaggedIteratorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame(['foo_tag_class' => $container->get(FooTagClass::class), 'bar_tag_class' => $container->get(BarTagClass::class)], $param);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedLocatorConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'bar_tab_class_with_defaultmethod'])
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(TaggedLocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumer $s */
        $s = $container->get(TaggedLocatorConsumer::class);

        $locator = $s->getLocator();
        self::assertSame($container->get(BarTagClass::class), $locator->get('bar_tab_class_with_defaultmethod'));
        self::assertSame($container->get(FooTagClass::class), $locator->get('foo'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedLocatorConfiguredViaAttributeWithoutIndex()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedLocatorConsumerWithoutIndex::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithoutIndex $s */
        $s = $container->get(TaggedLocatorConsumerWithoutIndex::class);

        $locator = $s->getLocator();
        self::assertSame($container->get(BarTagClass::class), $locator->get(BarTagClass::class));
        self::assertSame($container->get(FooTagClass::class), $locator->get(FooTagClass::class));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedLocatorWithDefaultIndexMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedLocatorConsumerWithDefaultIndexMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithoutIndex $s */
        $s = $container->get(TaggedLocatorConsumerWithDefaultIndexMethod::class);

        $locator = $s->getLocator();
        self::assertSame($container->get(BarTagClass::class), $locator->get('bar_tag_class'));
        self::assertSame($container->get(FooTagClass::class), $locator->get('foo_tag_class'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedLocatorWithDefaultPriorityMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedLocatorConsumerWithDefaultPriorityMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithoutIndex $s */
        $s = $container->get(TaggedLocatorConsumerWithDefaultPriorityMethod::class);

        $locator = $s->getLocator();

        // We need to check priority of instances in the factories
        $factories = (new \ReflectionClass($locator))->getProperty('factories');

        self::assertSame([FooTagClass::class, BarTagClass::class], array_keys($factories->getValue($locator)));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedLocatorWithDefaultIndexMethodAndWithDefaultPriorityMethodConfiguredViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(TaggedLocatorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithoutIndex $s */
        $s = $container->get(TaggedLocatorConsumerWithDefaultIndexMethodAndWithDefaultPriorityMethod::class);

        $locator = $s->getLocator();

        // We need to check priority of instances in the factories
        $factories = (new \ReflectionClass($locator))->getProperty('factories');

        self::assertSame(['foo_tag_class', 'bar_tag_class'], array_keys($factories->getValue($locator)));
        self::assertSame($container->get(BarTagClass::class), $locator->get('bar_tag_class'));
        self::assertSame($container->get(FooTagClass::class), $locator->get('foo_tag_class'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testNestedDefinitionWithAutoconfiguredConstructorArgument()
    {
        $container = new ContainerBuilder();
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(TaggedLocatorConsumerConsumer::class)
            ->setPublic(true)
            ->setArguments([
                (new Definition(TaggedLocatorConsumer::class))
                    ->setAutowired(true),
            ])
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerConsumer $s */
        $s = $container->get(TaggedLocatorConsumerConsumer::class);

        $locator = $s->getLocatorConsumer()->getLocator();
        self::assertSame($container->get(FooTagClass::class), $locator->get('foo'));
    }

    public function testFactoryWithAutoconfiguredArgument()
    {
        $container = new ContainerBuilder();
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'my_service'])
        ;
        $container->register(TaggedLocatorConsumerFactory::class);
        $container->register(TaggedLocatorConsumer::class)
            ->setPublic(true)
            ->setAutowired(true)
            ->setFactory(new Reference(TaggedLocatorConsumerFactory::class))
        ;

        $container->compile();

        /** @var TaggedLocatorConsumer $s */
        $s = $container->get(TaggedLocatorConsumer::class);

        $locator = $s->getLocator();
        self::assertSame($container->get(FooTagClass::class), $locator->get('my_service'));
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceWithDefaultPriorityMethod()
    {
        $container = new ContainerBuilder();
        $container->register(BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register(FooBarTaggedForDefaultPriorityClass::class)
            ->addArgument(new TaggedIteratorArgument('foo_bar', null, null, false, 'getPriority'))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get(FooBarTaggedForDefaultPriorityClass::class);

        $param = iterator_to_array($s->getParam()->getIterator());
        $this->assertSame([$container->get(FooTagClass::class), $container->get(BarTagClass::class)], $param);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceLocatorWithIndexAttribute()
    {
        $container = new ContainerBuilder();
        $container->register('bar_tag', BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'bar'])
        ;
        $container->register('foo_tag', FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register('foo_bar_tagged', FooBarTaggedClass::class)
            ->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('foo_bar', 'foo', true)))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get('foo_bar_tagged');

        /** @var ServiceLocator $serviceLocator */
        $serviceLocator = $s->getParam();
        $this->assertTrue($s->getParam() instanceof ServiceLocator, \sprintf('Wrong instance, should be an instance of ServiceLocator, %s given', get_debug_type($serviceLocator)));

        $same = [
            'bar' => $serviceLocator->get('bar'),
            'foo_tag_class' => $serviceLocator->get('foo_tag_class'),
        ];
        $this->assertSame(['bar' => $container->get('bar_tag'), 'foo_tag_class' => $container->get('foo_tag')], $same);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceLocatorWithMultipleIndexAttribute()
    {
        $container = new ContainerBuilder();
        $container->register('bar_tag', BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'bar'])
            ->addTag('foo_bar', ['foo' => 'bar_duplicate'])
        ;
        $container->register('foo_tag', FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
            ->addTag('foo_bar')
        ;
        $container->register('foo_bar_tagged', FooBarTaggedClass::class)
            ->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('foo_bar', 'foo', true)))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get('foo_bar_tagged');

        /** @var ServiceLocator $serviceLocator */
        $serviceLocator = $s->getParam();
        $this->assertTrue($s->getParam() instanceof ServiceLocator, \sprintf('Wrong instance, should be an instance of ServiceLocator, %s given', get_debug_type($serviceLocator)));

        $same = [
            'bar' => $serviceLocator->get('bar'),
            'bar_duplicate' => $serviceLocator->get('bar_duplicate'),
            'foo_tag_class' => $serviceLocator->get('foo_tag_class'),
        ];
        $this->assertSame(['bar' => $container->get('bar_tag'), 'bar_duplicate' => $container->get('bar_tag'), 'foo_tag_class' => $container->get('foo_tag')], $same);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testTaggedServiceLocatorWithIndexAttributeAndDefaultMethod()
    {
        $container = new ContainerBuilder();
        $container->register('bar_tag', BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register('foo_tag', FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['foo' => 'foo'])
        ;
        $container->register('foo_bar_tagged', FooBarTaggedClass::class)
            ->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('foo_bar', 'foo', 'getFooBar', true)))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get('foo_bar_tagged');

        /** @var ServiceLocator $serviceLocator */
        $serviceLocator = $s->getParam();
        $this->assertTrue($s->getParam() instanceof ServiceLocator, \sprintf('Wrong instance, should be an instance of ServiceLocator, %s given', get_debug_type($serviceLocator)));

        $same = [
            'bar_tab_class_with_defaultmethod' => $serviceLocator->get('bar_tab_class_with_defaultmethod'),
            'foo' => $serviceLocator->get('foo'),
        ];
        $this->assertSame(['bar_tab_class_with_defaultmethod' => $container->get('bar_tag'), 'foo' => $container->get('foo_tag')], $same);
    }

    public function testTaggedServiceLocatorWithFallback()
    {
        $container = new ContainerBuilder();
        $container->register('bar_tag', BarTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar')
        ;
        $container->register('foo_bar_tagged', FooBarTaggedClass::class)
            ->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('foo_bar', null, true)))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get('foo_bar_tagged');

        /** @var ServiceLocator $serviceLocator */
        $serviceLocator = $s->getParam();
        $this->assertTrue($s->getParam() instanceof ServiceLocator, \sprintf('Wrong instance, should be an instance of ServiceLocator, %s given', get_debug_type($serviceLocator)));

        $expected = [
            'bar_tag' => $container->get('bar_tag'),
        ];
        $this->assertSame($expected, ['bar_tag' => $serviceLocator->get('bar_tag')]);
    }

    public function testTaggedServiceLocatorWithDefaultIndex()
    {
        $container = new ContainerBuilder();
        $container->register('bar_tag', BarTagClass::class)
            ->setPublic(true)
            ->addTag('app.foo_bar', ['foo_bar' => 'baz'])
        ;
        $container->register('foo_bar_tagged', FooBarTaggedClass::class)
            ->addArgument(new ServiceLocatorArgument(new TaggedIteratorArgument('app.foo_bar', null, true)))
            ->setPublic(true)
        ;

        $container->compile();

        $s = $container->get('foo_bar_tagged');

        /** @var ServiceLocator $serviceLocator */
        $serviceLocator = $s->getParam();
        $this->assertTrue($s->getParam() instanceof ServiceLocator, \sprintf('Wrong instance, should be an instance of ServiceLocator, %s given', get_debug_type($serviceLocator)));

        $expected = [
            'baz' => $container->get('bar_tag'),
        ];
        $this->assertSame($expected, ['baz' => $serviceLocator->get('baz')]);
    }

    public function testTagsViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomAutoconfiguration::class,
            static function (ChildDefinition $definition, CustomAutoconfiguration $attribute, \ReflectionClass $reflector): void {
                $definition->addTag('app.custom_tag', get_object_vars($attribute) + ['class' => $reflector->getName()]);
            }
        );

        $container->register('one', TaggedService1::class)
            ->setPublic(true)
            ->setAutoconfigured(true);
        $container->register('two', TaggedService2::class)
            ->addTag('app.custom_tag', ['info' => 'This tag is not autoconfigured'])
            ->setPublic(true)
            ->setAutoconfigured(true);

        $collector = new TagCollector();
        $container->addCompilerPass($collector);

        $container->compile();

        self::assertSame([
            'one' => [
                ['someAttribute' => 'one', 'priority' => 0, 'class' => TaggedService1::class],
                ['someAttribute' => 'two', 'priority' => 0, 'class' => TaggedService1::class],
            ],
            'two' => [
                ['info' => 'This tag is not autoconfigured'],
                ['someAttribute' => 'prio 100', 'priority' => 100, 'class' => TaggedService2::class],
            ],
        ], $collector->collectedTags);
    }

    public function testAttributesAreIgnored()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomAutoconfiguration::class,
            static function (Definition $definition, CustomAutoconfiguration $attribute): void {
                $definition->addTag('app.custom_tag', get_object_vars($attribute));
            }
        );

        $container->register('one', TaggedService1::class)
            ->setPublic(true)
            ->addTag('container.ignore_attributes')
            ->setAutoconfigured(true);
        $container->register('two', TaggedService2::class)
            ->setPublic(true)
            ->setAutoconfigured(true);

        $collector = new TagCollector();
        $container->addCompilerPass($collector);

        $container->compile();

        self::assertSame([
            'two' => [
                ['someAttribute' => 'prio 100', 'priority' => 100],
            ],
        ], $collector->collectedTags);
    }

    public function testTagsViaAttributeOnPropertyMethodAndParameter()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomMethodAttribute::class,
            static function (ChildDefinition $definition, CustomMethodAttribute $attribute, \ReflectionMethod $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                $tagAttributes['method'] = $reflector->getName();

                $definition->addTag('app.custom_tag', $tagAttributes);
            }
        );
        $container->registerAttributeForAutoconfiguration(
            CustomPropertyAttribute::class,
            static function (ChildDefinition $definition, CustomPropertyAttribute $attribute, \ReflectionProperty $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                $tagAttributes['property'] = $reflector->getName();

                $definition->addTag('app.custom_tag', $tagAttributes);
            }
        );
        $container->registerAttributeForAutoconfiguration(
            CustomParameterAttribute::class,
            static function (ChildDefinition $definition, CustomParameterAttribute $attribute, \ReflectionParameter $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                $tagAttributes['parameter'] = $reflector->getName();

                $definition->addTag('app.custom_tag', $tagAttributes);
            }
        );
        $container->registerAttributeForAutoconfiguration(
            CustomAnyAttribute::class,
            static function (ChildDefinition $definition, CustomAnyAttribute $attribute, \ReflectionClass|\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $reflector): void {
                $tagAttributes = get_object_vars($attribute);
                if ($reflector instanceof \ReflectionClass) {
                    $tagAttributes['class'] = $reflector->getName();
                } elseif ($reflector instanceof \ReflectionMethod) {
                    $tagAttributes['method'] = $reflector->getName();
                } elseif ($reflector instanceof \ReflectionProperty) {
                    $tagAttributes['property'] = $reflector->getName();
                } elseif ($reflector instanceof \ReflectionParameter) {
                    $tagAttributes['parameter'] = $reflector->getName();
                }

                $definition->addTag('app.custom_tag', $tagAttributes);
            }
        );

        $container->register(TaggedService4::class)
            ->setPublic(true)
            ->setAutoconfigured(true);

        $container->register(TaggedService5::class)
            ->setPublic(true)
            ->setAutoconfigured(true);

        $container->register('failing_factory', \stdClass::class);
        $container->register('ccc', TaggedService4::class)
            ->setFactory([new Reference('failing_factory'), 'create'])
            ->setAutoconfigured(true);

        $collector = new TagCollector();
        $container->addCompilerPass($collector);

        $container->compile();

        self::assertSame([
            TaggedService4::class => [
                ['class' => TaggedService4::class],
                ['parameter' => 'param1'],
                ['someAttribute' => 'on param1 in constructor', 'priority' => 0, 'parameter' => 'param1'],
                ['parameter' => 'param2'],
                ['someAttribute' => 'on param2 in constructor', 'priority' => 0, 'parameter' => 'param2'],
                ['method' => 'fooAction'],
                ['someAttribute' => 'on fooAction', 'priority' => 0, 'method' => 'fooAction'],
                ['someAttribute' => 'on param1 in fooAction', 'priority' => 0, 'parameter' => 'param1'],
                ['method' => 'barAction'],
                ['someAttribute' => 'on barAction', 'priority' => 0, 'method' => 'barAction'],
                ['property' => 'name'],
                ['someAttribute' => 'on name', 'priority' => 0, 'property' => 'name'],
            ],
            TaggedService5::class => [
                ['class' => TaggedService5::class],
                ['parameter' => 'param1'],
                ['method' => 'fooAction'],
                ['property' => 'name'],
            ],
            'ccc' => [
                ['class' => TaggedService4::class],
                ['method' => 'fooAction'],
                ['someAttribute' => 'on fooAction', 'priority' => 0, 'method' => 'fooAction'],
                ['parameter' => 'param1'],
                ['someAttribute' => 'on param1 in fooAction', 'priority' => 0, 'parameter' => 'param1'],
                ['method' => 'barAction'],
                ['someAttribute' => 'on barAction', 'priority' => 0, 'method' => 'barAction'],
                ['property' => 'name'],
                ['someAttribute' => 'on name', 'priority' => 0, 'property' => 'name'],
            ],
        ], $collector->collectedTags);
    }

    public function testAutoconfigureViaAttribute()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomAutoconfiguration::class,
            static function (ChildDefinition $definition): void {
                $definition
                    ->addMethodCall('doSomething', [1, 2, 3])
                    ->setBindings(['string $foo' => 'bar'])
                    ->setConfigurator(new Reference('my_configurator'))
                ;
            }
        );

        $container->register('my_configurator', TaggedService3Configurator::class);
        $container->register('three', TaggedService3::class)
            ->setPublic(true)
            ->setAutoconfigured(true);

        $container->compile();

        /** @var TaggedService3 $service */
        $service = $container->get('three');

        self::assertSame('bar', $service->foo);
        self::assertSame(6, $service->sum);
        self::assertTrue($service->hasBeenConfigured);
    }

    public function testAttributeAutoconfigurationOnStaticMethod()
    {
        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomMethodAttribute::class,
            static function (ChildDefinition $d, CustomMethodAttribute $a, \ReflectionMethod $_r): void {
                $d->addTag('custom_tag', ['attribute' => $a->someAttribute]);
            }
        );

        $container->register('service', StaticMethodTag::class)
            ->setPublic(true)
            ->setAutoconfigured(true);

        $container->compile();

        $definition = $container->getDefinition('service');
        self::assertEquals([['attribute' => 'static']], $definition->getTag('custom_tag'));

        $container->get('service');
    }

    public function testTaggedIteratorAndLocatorWithExclude()
    {
        $container = new ContainerBuilder();

        $container->register(AutoconfiguredService1::class)
            ->addTag(AutoconfiguredInterface2::class)
            ->setPublic(true)
        ;
        $container->register(AutoconfiguredService2::class)
            ->addTag(AutoconfiguredInterface2::class)
            ->setPublic(true)
        ;
        $container->register(TaggedConsumerWithExclude::class)
            ->addTag(AutoconfiguredInterface2::class)
            ->setAutoconfigured(true)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $this->assertTrue($container->getDefinition(AutoconfiguredService1::class)->hasTag(AutoconfiguredInterface2::class));
        $this->assertTrue($container->getDefinition(AutoconfiguredService2::class)->hasTag(AutoconfiguredInterface2::class));
        $this->assertTrue($container->getDefinition(TaggedConsumerWithExclude::class)->hasTag(AutoconfiguredInterface2::class));

        $s = $container->get(TaggedConsumerWithExclude::class);

        $items = iterator_to_array($s->items->getIterator());
        $this->assertCount(2, $items);
        $this->assertInstanceOf(AutoconfiguredService1::class, $items[0]);
        $this->assertInstanceOf(AutoconfiguredService2::class, $items[1]);

        $locator = $s->locator;
        $this->assertTrue($locator->has(AutoconfiguredService1::class));
        $this->assertTrue($locator->has(AutoconfiguredService2::class));
        $this->assertFalse($locator->has(TaggedConsumerWithExclude::class));
    }

    public function testAutowireAttributeHasPriorityOverBindings()
    {
        $container = new ContainerBuilder();
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'tagged_service'])
        ;
        $container->register(TaggedLocatorConsumerWithServiceSubscriber::class)
            ->setBindings([
                '$locator' => new BoundArgument(new Reference('service_container'), false),
            ])
            ->setPublic(true)
            ->setAutowired(true)
            ->addTag('container.service_subscriber')
        ;
        $container->register('subscribed_service', \stdClass::class)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithServiceSubscriber $s */
        $s = $container->get(TaggedLocatorConsumerWithServiceSubscriber::class);

        self::assertInstanceOf(ContainerInterface::class, $subscriberLocator = $s->getContainer());
        self::assertTrue($subscriberLocator->has('subscribed_service'));
        self::assertNotSame($subscriberLocator, $taggedLocator = $s->getLocator());
        self::assertInstanceOf(ContainerInterface::class, $taggedLocator);
        self::assertTrue($taggedLocator->has('tagged_service'));
    }

    public function testBindingsWithAutowireAttributeAndAutowireFalse()
    {
        $container = new ContainerBuilder();
        $container->register(FooTagClass::class)
            ->setPublic(true)
            ->addTag('foo_bar', ['key' => 'tagged_service'])
        ;
        $container->register(TaggedLocatorConsumerWithServiceSubscriber::class)
            ->setBindings([
                '$locator' => new BoundArgument(new Reference('service_container'), false),
            ])
            ->setPublic(true)
            ->setAutowired(false)
            ->addTag('container.service_subscriber')
        ;
        $container->register('subscribed_service', \stdClass::class)
            ->setPublic(true)
        ;

        $container->compile();

        /** @var TaggedLocatorConsumerWithServiceSubscriber $s */
        $s = $container->get(TaggedLocatorConsumerWithServiceSubscriber::class);

        self::assertNull($s->getContainer());
        self::assertInstanceOf(ContainerInterface::class, $taggedLocator = $s->getLocator());
        self::assertSame($container, $taggedLocator);
    }

    public function testAttributeAutoconfigurationOnAnonymousClass()
    {
        $anonymousClass = new class {
            #[CustomMethodAttribute('static')]
            public function aMethod()
            {
            }
        };

        $container = new ContainerBuilder();
        $container->registerAttributeForAutoconfiguration(
            CustomMethodAttribute::class,
            static function (ChildDefinition $d, CustomMethodAttribute $a, \ReflectionMethod $_r): void {
                $d->addTag('app.custom_tag', ['attribute' => $a->someAttribute]);
            }
        );

        $container->register('test', $anonymousClass::class)
            ->setPublic(true)
            ->setSynthetic(true)
            ->setAutoconfigured(true);

        $collector = new TagCollector();
        $container->addCompilerPass($collector);

        $container->compile();

        self::assertSame(['test' => [['attribute' => 'static']]], $collector->collectedTags);
    }

    public function testAClosureServiceCanBeInjected()
    {
        $container = new ContainerBuilder();
        $container->register('app.loaders', Loaders::class)->setAutoconfigured(true);
        $container->register(ClosureConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        try {
            $consumer = $container->get(ClosureConsumer::class);

            $this->assertSame(0, Loaders::$instantiations);

            $this->assertTrue($consumer->loadAdults(20));
            $this->assertFalse($consumer->loadAdults(10));
            $this->assertSame(1, Loaders::$instantiations);
        } finally {
            Loaders::$instantiations = 0;
        }
    }

    public function testClosureServicesAreCollectedByALocator()
    {
        $container = new ContainerBuilder();
        $container->register('app.loaders', Loaders::class)->setAutoconfigured(true);
        $container->register(LocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        try {
            $loaders = $container->get(LocatorConsumer::class)->getLoaders();

            $this->assertSame(0, Loaders::$instantiations);

            $this->assertTrue($loaders->get('adult')(20));
            $this->assertTrue($loaders->get('minor')(10));

            // a method declaring the tag twice is reachable under either key
            $this->assertTrue($loaders->get('young')(10));
            $this->assertSame(1, Loaders::$instantiations);
        } finally {
            Loaders::$instantiations = 0;
        }
    }

    public function testClosureServicesAreCollectedByAnIterator()
    {
        $container = new ContainerBuilder();
        $container->register('app.loaders', Loaders::class)->setAutoconfigured(true);
        $container->register(IteratorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        try {
            $loaders = iterator_to_array($container->get(IteratorConsumer::class)->getLoaders());

            // two services, although one of them declares the tag twice
            $this->assertCount(2, $loaders);
            $this->assertContainsOnlyInstancesOf(\Closure::class, $loaders);
            $this->assertSame(0, Loaders::$instantiations);
        } finally {
            Loaders::$instantiations = 0;
        }
    }

    public function testAClosureServiceCanBeAnAdapter()
    {
        $container = new ContainerBuilder();
        $container->register('app.exporters', Exporters::class)->setAutoconfigured(true);
        $container->register(PdfExporter::class)->addTag('app.exporter', ['format' => 'pdf']);
        $container->register(ExporterConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        try {
            $consumer = $container->get(ExporterConsumer::class);
            $exporters = iterator_to_array($consumer->exporters);
            ksort($exporters);

            $this->assertSame(['csv', 'pdf', 'tsv'], array_keys($exporters));
            $this->assertContainsOnlyInstancesOf(ExporterInterface::class, $exporters);
            $this->assertSame(0, Exporters::$instantiations);

            $this->assertSame('pdf:1', $exporters['pdf']->export([1]));
            $this->assertSame('tsv:2', $exporters['tsv']->export([1, 2]));
            $this->assertSame('csv:3', $consumer->csvExporter->export([1, 2, 3]));
            $this->assertSame('html:4', ($consumer->htmlExporter)([1, 2, 3, 4]));
            $this->assertSame(1, Exporters::$instantiations);
        } finally {
            Exporters::$instantiations = 0;
        }
    }

    public function testAClosureServiceCallsTheDecoratorOfItsOwner()
    {
        $container = new ContainerBuilder();
        $container->register('app.loaders', Loaders::class)->setAutoconfigured(true);
        $container->register('app.decorating_loaders', DecoratingLoaders::class)
            ->setDecoratedService('app.loaders')
            ->setArguments([new Reference('app.decorating_loaders.inner')])
        ;
        $container->register(LocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        try {
            $loaders = $container->get(LocatorConsumer::class)->getLoaders();

            // the closure holds the "app.loaders" id, which decoration now points at the decorator
            $this->assertFalse($loaders->get('adult')(20));
            $this->assertSame(1, Loaders::$instantiations);
        } finally {
            Loaders::$instantiations = 0;
        }
    }

    public function testAutowireCallablesAreLazyByDefault()
    {
        $container = new ContainerBuilder();
        foreach (['callable', 'method', 'eager_callable'] as $id) {
            $container->register($id, AutowireCallableTarget::class)->setPublic(true);
        }
        $container->register(AutowireCallableConsumer::class)->setAutowired(true)->setPublic(true);
        $container->compile();

        eval('?>'.(new PhpDumper($container))->dump(['class' => 'Symfony_DI_Integration_AutowireCallable_Lazy']));

        foreach ([$container, new \Symfony_DI_Integration_AutowireCallable_Lazy()] as $container) {
            $consumer = $container->get(AutowireCallableConsumer::class);

            self::assertFalse($container->initialized('callable'));
            self::assertFalse($container->initialized('method'));
            self::assertTrue($container->initialized('eager_callable'));
            self::assertSame('callable', ($consumer->callable)());
            self::assertSame('formatted', ($consumer->format)());
            self::assertSame('callable', ($consumer->eagerCallable)());
            self::assertTrue($container->initialized('callable'));
            self::assertTrue($container->initialized('method'));
        }
    }

    public function testAClosureServiceFailsWhenTheDecoratorDropsTheMethod()
    {
        $container = new ContainerBuilder();
        $container->register('app.loaders', Loaders::class)->setAutoconfigured(true);
        $container->register('app.incomplete_decorator', IncompleteDecorator::class)
            ->setDecoratedService('app.loaders')
            ->setArguments([new Reference('app.incomplete_decorator.inner')])
        ;
        $container->register(LocatorConsumer::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->compile();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot create lazy closure for service "app.loaders::loadAdults" because method "Symfony\Component\DependencyInjection\Tests\Fixtures\RegisterCallableServicesPass\IncompleteDecorator::loadAdults()" does not exist.');

        // the container no longer dumps, the adapter cannot be written for a method the decorator lacks
        (new PhpDumper($container))->dump();
    }
}

class ServiceSubscriberStub implements ServiceSubscriberInterface
{
    public ContainerInterface $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    public static function getSubscribedServices(): array
    {
        return [];
    }
}

class DecoratedServiceSubscriber
{
    public $inner;
}

class DecoratedServiceLocator implements ServiceProviderInterface
{
    private ServiceLocator $locator;

    public function __construct(ServiceLocator $locator)
    {
        $this->locator = $locator;
    }

    public function get($id): mixed
    {
        return $this->locator->get($id);
    }

    public function has($id): bool
    {
        return $this->locator->has($id);
    }

    public function getProvidedServices(): array
    {
        return $this->locator->getProvidedServices();
    }
}

class IntegrationTestStub extends IntegrationTestStubParent
{
}

class IntegrationTestStubParent
{
    public function enableSummer($enable)
    {
        // methods used in calls - added here to prevent errors for not existing
    }

    public function setSunshine($type)
    {
    }
}

final class TagCollector implements CompilerPassInterface
{
    public array $collectedTags;

    public function process(ContainerBuilder $container): void
    {
        $this->collectedTags = $container->findTaggedServiceIds('app.custom_tag');
    }
}

class AutowireCallableTarget
{
    public function __invoke(): string
    {
        return 'callable';
    }

    public function format(): string
    {
        return 'formatted';
    }
}

class AutowireCallableConsumer
{
    public function __construct(
        #[AutowireCallable(service: 'callable')]
        public \Closure $callable,
        #[AutowireMethodOf('method')]
        public \Closure $format,
        #[AutowireCallable(service: 'eager_callable', lazy: false)]
        public \Closure $eagerCallable,
    ) {
    }
}
