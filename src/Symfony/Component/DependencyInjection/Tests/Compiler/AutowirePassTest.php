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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\Config\Resource\ClassExistenceResource;
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowireAsDecoratorPass;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\CheckExceptionOnInvalidReferenceBehaviorPass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveLazyProxyPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\Compiler\TagDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\XmlDumper;
use Symfony\Component\DependencyInjection\Exception\AutowiringFailedException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Tests\Fixtures\BarInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\CaseSensitiveClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\includes\FooVariadic;
use Symfony\Component\DependencyInjection\Tests\Fixtures\OptionalParameter;
use Symfony\Component\DependencyInjection\Tests\Fixtures\WithoutTarget;
use Symfony\Component\DependencyInjection\Tests\Fixtures\WithTarget;
use Symfony\Component\DependencyInjection\Tests\Fixtures\WithTargetAndServiceClosure;
use Symfony\Component\DependencyInjection\Tests\Fixtures\WithTargetAnonymous;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\ExpressionLanguage\Expression;

require_once __DIR__.'/../Fixtures/includes/autowiring_classes.php';

class AutowirePassTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ClassExistsMock::register(AutowirePass::class);
    }

    public function testProcess()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class);
        $barDefinition = $container->register('bar', Bar::class);
        $barDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertCount(1, $container->getDefinition('bar')->getArguments());
        $this->assertEquals(Foo::class, (string) $container->getDefinition('bar')->getArgument(0));
    }

    public function testMissingTypeSuggestionsDoNotLeakBetweenContainers()
    {
        $pass = new AutowirePass();

        foreach (['first', 'second'] as $id) {
            $container = new ContainerBuilder();
            $container->register($id, \ArrayObject::class);
            $container->register('consumer', \stdClass::class)
                ->addArgument(new TypedReference(\Countable::class, \Countable::class));

            $pass->process($container);

            try {
                (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($container);
                $this->fail('The missing type should prevent compilation.');
            } catch (ServiceNotFoundException $e) {
                $this->assertSame('The service "consumer" has a dependency on a non-existent service "Countable". You should maybe alias this interface to the existing "'.$id.'" service.', $e->getMessage());
            }
        }
    }

    public function testMissingTypeSuggestionsAreLazy()
    {
        $unrelatedClass = __NAMESPACE__.'\\UnrelatedAutowiringCandidate';
        $loaded = false;
        $autoload = static function (string $class) use ($unrelatedClass, &$loaded) {
            if ($unrelatedClass === $class) {
                $loaded = true;
            }
        };
        spl_autoload_register($autoload);

        try {
            $container = new ContainerBuilder();
            $container->register('unrelated', $unrelatedClass);
            $container->register('consumer', \stdClass::class)
                ->addArgument(new TypedReference(\Countable::class, \Countable::class));

            (new AutowirePass())->process($container);

            $this->assertFalse($loaded);

            (new XmlDumper($container))->dump();

            $this->assertFalse($loaded);

            try {
                (new CheckExceptionOnInvalidReferenceBehaviorPass())->process($container);
                $this->fail('The missing type should prevent compilation.');
            } catch (ServiceNotFoundException $e) {
                $this->assertTrue($loaded);
            }
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testProcessNotExistingActionParam()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class);
        $barDefinition = $container->register(ElsaAction::class, ElsaAction::class);
        $barDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "Symfony\Component\DependencyInjection\Tests\Compiler\ElsaAction": argument "$notExisting" of method "__construct()" has type "Symfony\Component\DependencyInjection\Tests\Compiler\NotExisting" but this class was not found.', (string) $e->getMessage());
        }
    }

    public function testProcessVariadic()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);
        $definition = $container->register('fooVariadic', FooVariadic::class);
        $definition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertCount(1, $container->getDefinition('fooVariadic')->getArguments());
        $this->assertEquals(Foo::class, (string) $container->getDefinition('fooVariadic')->getArgument(0));
    }

    public function testProcessAutowireParent()
    {
        $container = new ContainerBuilder();

        $container->register(B::class);
        $cDefinition = $container->register('c', C::class);
        $cDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "c": argument "$a" of method "Symfony\Component\DependencyInjection\Tests\Compiler\C::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\A" but no such service exists. You should maybe alias this class to the existing "Symfony\Component\DependencyInjection\Tests\Compiler\B" service.', (string) $e->getMessage());
        }
    }

    public function testProcessAutowireInterface()
    {
        $container = new ContainerBuilder();

        $container->register(F::class);
        $gDefinition = $container->register('g', G::class);
        $gDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "g": argument "$d" of method "Symfony\Component\DependencyInjection\Tests\Compiler\G::__construct()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\DInterface" but no such service exists. You should maybe alias this interface to the existing "Symfony\Component\DependencyInjection\Tests\Compiler\F" service.', (string) $e->getMessage());
        }
    }

    public function testCompleteExistingDefinition()
    {
        $container = new ContainerBuilder();

        $container->register('b', B::class);
        $container->register(DInterface::class, F::class);
        $hDefinition = $container->register('h', H::class)->addArgument(new Reference('b'));
        $hDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertCount(2, $container->getDefinition('h')->getArguments());
        $this->assertSame('b', (string) $container->getDefinition('h')->getArgument(0));
        $this->assertEquals(DInterface::class, (string) $container->getDefinition('h')->getArgument(1));
    }

    public function testCompleteExistingDefinitionWithNotDefinedArguments()
    {
        $container = new ContainerBuilder();

        $container->register(B::class);
        $container->register(DInterface::class, F::class);
        $hDefinition = $container->register('h', H::class)->addArgument('')->addArgument('');
        $hDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertCount(2, $container->getDefinition('h')->getArguments());
        $this->assertEquals(B::class, (string) $container->getDefinition('h')->getArgument(0));
        $this->assertEquals(DInterface::class, (string) $container->getDefinition('h')->getArgument(1));
    }

    public function testPrivateConstructorThrowsAutowireException()
    {
        $container = new ContainerBuilder();

        $container->autowire('private_service', PrivateConstructor::class);

        $pass = new AutowirePass(true);
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Invalid service "private_service": constructor of class "Symfony\Component\DependencyInjection\Tests\Compiler\PrivateConstructor" must be public. Did you miss configuring a factory or a static constructor? Try using the "#[Autoconfigure(constructor: ...)]" attribute for the latter.', (string) $e->getMessage());
        }
    }

    public function testTypeCollision()
    {
        $container = new ContainerBuilder();

        $container->register('c1', CollisionA::class);
        $container->register('c2', CollisionB::class);
        $container->register('c3', CollisionB::class);
        $aDefinition = $container->register('a', CannotBeAutowired::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\CannotBeAutowired::__construct()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\CollisionInterface" but no such service exists. You should maybe alias this interface to one of these existing services: "c1", "c2", "c3".', (string) $e->getMessage());
        }
    }

    public function testTypeNotGuessable()
    {
        $container = new ContainerBuilder();

        $container->register('a1', Foo::class);
        $container->register('a2', Foo::class);
        $aDefinition = $container->register('a', NotGuessableArgument::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$k" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotGuessableArgument::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\Foo" but no such service exists. You should maybe alias this class to one of these existing services: "a1", "a2".', (string) $e->getMessage());
        }
    }

    public function testTypeNotGuessableWithSubclass()
    {
        $container = new ContainerBuilder();

        $container->register('a1', B::class);
        $container->register('a2', B::class);
        $aDefinition = $container->register('a', NotGuessableArgumentForSubclass::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$k" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotGuessableArgumentForSubclass::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\A" but no such service exists. You should maybe alias this class to one of these existing services: "a1", "a2".', (string) $e->getMessage());
        }
    }

    public function testTypeNotGuessableNoServicesFound()
    {
        $container = new ContainerBuilder();

        $aDefinition = $container->register('a', CannotBeAutowired::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\CannotBeAutowired::__construct()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\CollisionInterface" but no such service exists. Did you create an instantiable class that implements this interface?', (string) $e->getMessage());
        }
    }

    public function testTypeNotGuessableUnionType()
    {
        $container = new ContainerBuilder();

        $container->register(CollisionA::class);
        $container->register(CollisionB::class);

        $aDefinition = $container->register('a', UnionClasses::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "a": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\UnionClasses::__construct()" has type "Symfony\Component\DependencyInjection\Tests\Compiler\CollisionA|Symfony\Component\DependencyInjection\Tests\Compiler\CollisionB" but this class was not found.');
        $pass->process($container);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLegacyGuessableUnionType()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stcClass::class);
        $container->setAlias(CollisionA::class.' $collision', 'b');
        $container->setAlias(CollisionB::class.' $collision', 'b');

        $aDefinition = $container->register('a', UnionClasses::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertSame('b', (string) $aDefinition->getArgument(0));
    }

    public function testGuessableUnionType()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stdClass::class);
        $container->setAlias('.'.CollisionA::class.' $collision', 'b');
        $container->setAlias('.'.CollisionB::class.' $collision', 'b');

        $aDefinition = $container->register('a', UnionClassesWithTarget::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertSame('b', (string) $aDefinition->getArgument(0));
    }

    public function testTypeNotGuessableIntersectionType()
    {
        $container = new ContainerBuilder();

        $container->register(CollisionInterface::class);
        $container->register(AnotherInterface::class);

        $aDefinition = $container->register('a', IntersectionClasses::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "a": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\IntersectionClasses::__construct()" has type "Symfony\Component\DependencyInjection\Tests\Compiler\AnotherInterface&Symfony\Component\DependencyInjection\Tests\Compiler\CollisionInterface" but this class was not found.');
        $pass->process($container);
    }

    public function testTypeNotGuessableCompositeType()
    {
        $container = new ContainerBuilder();

        $container->register(CollisionInterface::class);
        $container->register(AnotherInterface::class);

        $aDefinition = $container->register('a', CompositeTypeClasses::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "a": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\CompositeTypeClasses::__construct()" has type "(Symfony\Component\DependencyInjection\Tests\Compiler\AnotherInterface&Symfony\Component\DependencyInjection\Tests\Compiler\CollisionInterface)|Symfony\Component\DependencyInjection\Tests\Compiler\YetAnotherInterface" but this class was not found.');
        $pass->process($container);
    }

    public function testGuessableIntersectionType()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stcClass::class);
        $container->setAlias(CollisionInterface::class, 'b');
        $container->setAlias(AnotherInterface::class, 'b');
        $container->setAlias(DummyInterface::class, 'b');

        $aDefinition = $container->register('a', IntersectionClasses::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertSame('b', (string) $aDefinition->getArgument(0));
    }

    public function testGuessableIntersectionTypeWithTarget()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stdClass::class);
        $container->registerAliasForArgument('b', CollisionInterface::class, 'foo.collision', 'foo');
        $container->registerAliasForArgument('b', AnotherInterface::class, 'foo.another', 'foo');

        $aDefinition = $container->register('a', IntersectionClassesWithTarget::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertSame($container->getDefinition('b'), $container->findDefinition((string) $aDefinition->getArgument(0)));
    }

    public function testTypeNotGuessableWithTypeSet()
    {
        $container = new ContainerBuilder();

        $container->register('a1', Foo::class);
        $container->register('a2', Foo::class);
        $container->register(Foo::class, Foo::class);
        $aDefinition = $container->register('a', NotGuessableArgument::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertCount(1, $container->getDefinition('a')->getArguments());
        $this->assertEquals(Foo::class, (string) $container->getDefinition('a')->getArgument(0));
    }

    public function testWithTypeSet()
    {
        $container = new ContainerBuilder();

        $container->register('c1', CollisionA::class);
        $container->register('c2', CollisionB::class);
        $container->setAlias(CollisionInterface::class, 'c2');
        $aDefinition = $container->register('a', CannotBeAutowired::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertCount(1, $container->getDefinition('a')->getArguments());
        $this->assertEquals(CollisionInterface::class, (string) $container->getDefinition('a')->getArgument(0));
    }

    public function testServicesAreNotAutoCreated()
    {
        $container = new ContainerBuilder();

        $coopTilleulsDefinition = $container->register('coop_tilleuls', LesTilleuls::class);
        $coopTilleulsDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "coop_tilleuls": argument "$j" of method "Symfony\Component\DependencyInjection\Tests\Compiler\LesTilleuls::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\Dunglas" but no such service exists.', (string) $e->getMessage());
        }
    }

    public function testResolveParameter()
    {
        $container = new ContainerBuilder();

        $container->setParameter('class_name', Bar::class);
        $container->register(Foo::class);
        $barDefinition = $container->register('bar', '%class_name%');
        $barDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertEquals(Foo::class, $container->getDefinition('bar')->getArgument(0));
    }

    #[IgnoreDeprecations]
    public function testOptionalParameter()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Foo::class);
        $optDefinition = $container->register('opt', OptionalParameter::class);
        $optDefinition->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('opt');
        $this->assertNull($definition->getArgument(0));
        $this->assertEquals(A::class, $definition->getArgument(1));
        $this->assertEquals(Foo::class, $definition->getArgument(2));
    }

    public function testParameterWithNullUnionIsSkipped()
    {
        $container = new ContainerBuilder();

        $optDefinition = $container->register('opt', UnionNull::class);
        $optDefinition->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('opt');
        $this->assertNull($definition->getArgument(0));
    }

    public function testParameterWithNullableIntersectionIsSkippedWhenAliasDoesNotExist()
    {
        $container = new ContainerBuilder();

        $optDefinition = $container->register('opt', NullableIntersection::class);
        $optDefinition->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('opt');
        $this->assertNull($definition->getArgument(0));
    }

    public function testParameterWithNullableIntersectionIsAutowiredWhenAliasExists()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stdClass::class);
        $container->setAlias(CollisionInterface::class, 'b');
        $container->setAlias(AnotherInterface::class, 'b');

        $optDefinition = $container->register('opt', NullableIntersection::class);
        $optDefinition->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('opt');
        $this->assertSame('b', (string) $definition->getArgument(0));
    }

    public function testNullableIntersectionTypedReferenceIsAutowired()
    {
        $container = new ContainerBuilder();

        $container->register('b', \stdClass::class);
        $container->setAlias(CollisionInterface::class, 'b');
        $container->setAlias(AnotherInterface::class, 'b');

        $container->register('some_locator', 'stdClass')
            ->addArgument(new TypedReference($type = '('.CollisionInterface::class.'&'.AnotherInterface::class.')|null', $type, ContainerBuilder::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('container.service_locator');

        (new AutowirePass())->process($container);

        $this->assertSame('b', (string) $container->getDefinition('some_locator')->getArgument(0));
    }

    public function testParameterWithNullUnionIsAutowired()
    {
        $container = new ContainerBuilder();

        $container->register(CollisionInterface::class, CollisionA::class);

        $optDefinition = $container->register('opt', UnionNull::class);
        $optDefinition->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('opt');
        $this->assertEquals(CollisionInterface::class, $definition->getArgument(0));
    }

    public function testDontTriggerAutowiring()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class);
        $container->register('bar', Bar::class);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertCount(0, $container->getDefinition('bar')->getArguments());
    }

    public function testClassNotFoundThrowsException()
    {
        $container = new ContainerBuilder();

        $aDefinition = $container->register('a', BadTypeHintedArgument::class);
        $aDefinition->setAutowired(true);

        $container->register(Dunglas::class, Dunglas::class);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$r" of method "Symfony\Component\DependencyInjection\Tests\Compiler\BadTypeHintedArgument::__construct()" has type "Symfony\Component\DependencyInjection\Tests\Compiler\NotARealClass" but this class was not found.', (string) $e->getMessage());
        }
    }

    public function testParentClassNotFoundThrowsException()
    {
        $container = new ContainerBuilder();

        $aDefinition = $container->register('a', BadParentTypeHintedArgument::class);
        $aDefinition->setAutowired(true);

        $container->register(Dunglas::class, Dunglas::class);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertMatchesRegularExpression('{^Cannot autowire service "a": argument "\$r" of method "(Symfony\\\\Component\\\\DependencyInjection\\\\Tests\\\\Compiler\\\\)BadParentTypeHintedArgument::__construct\(\)" has type "\1OptionalServiceClass" but this class is missing a parent class \(Class "?Symfony\\\\Bug\\\\NotExistClass"? not found}', (string) $e->getMessage());
        }
    }

    public function testParentClassNotFoundThrowsExceptionWithoutConfigComponent()
    {
        ClassExistsMock::withMockedClasses([
            ClassExistenceResource::class => false,
        ]);

        $container = new ContainerBuilder();

        $aDefinition = $container->register('a', BadParentTypeHintedArgument::class);
        $aDefinition->setAutowired(true);

        $container->register(Dunglas::class, Dunglas::class);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$r" of method "Symfony\\Component\\DependencyInjection\\Tests\\Compiler\\BadParentTypeHintedArgument::__construct()" has type "Symfony\\Component\\DependencyInjection\\Tests\\Compiler\\OptionalServiceClass" but this class couldn\'t be loaded. Either it was not found or it is missing a parent class or a trait.', $e->getMessage());
        }

        ClassExistsMock::withMockedClasses([]);
    }

    public function testDontUseAbstractServices()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class)->setAbstract(true);
        $container->register('foo', Foo::class);
        $container->register('bar', Bar::class)->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "bar": argument "$foo" of method "Symfony\Component\DependencyInjection\Tests\Compiler\Bar::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\Foo" but this service is abstract. You should maybe alias this class to the existing "foo" service.', (string) $e->getMessage());
        }
    }

    public function testSomeSpecificArgumentsAreSet()
    {
        $container = new ContainerBuilder();

        $container->register('foo', Foo::class);
        $container->register(A::class);
        $container->register(Dunglas::class);
        $container->register('multiple', MultipleArguments::class)
            ->setAutowired(true)
            // set the 2nd (index 1) argument only: autowire the first and third
            // args are: A, Foo, Dunglas
            ->setArguments([
                1 => new Reference('foo'),
                3 => ['bar'],
            ]);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('multiple');
        $this->assertEquals(
            [
                new TypedReference(A::class, A::class),
                new Reference('foo'),
                new TypedReference(Dunglas::class, Dunglas::class),
                ['bar'],
            ],
            $definition->getArguments()
        );
    }

    public function testScalarArgsCannotBeAutowired()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Dunglas::class);
        $container->register('arg_no_type_hint', MultipleArguments::class)
            ->setArguments([1 => 'foo'])
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "arg_no_type_hint": argument "$bar" of method "Symfony\Component\DependencyInjection\Tests\Compiler\MultipleArguments::__construct()" is type-hinted "array", you should configure its value explicitly.', (string) $e->getMessage());
        }
    }

    public function testUnionScalarArgsCannotBeAutowired()
    {
        $container = new ContainerBuilder();

        $container->register('union_scalars', UnionScalars::class)
            ->setAutowired(true);

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "union_scalars": argument "$timeout" of method "Symfony\Component\DependencyInjection\Tests\Compiler\UnionScalars::__construct()" is type-hinted "float|int", you should configure its value explicitly.');

        (new AutowirePass())->process($container);
    }

    public function testNoTypeArgsCannotBeAutowired()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Dunglas::class);
        $container->register('arg_no_type_hint', MultipleArguments::class)
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "arg_no_type_hint": argument "$foo" of method "Symfony\Component\DependencyInjection\Tests\Compiler\MultipleArguments::__construct()" has no type-hint, you should configure its value explicitly.', (string) $e->getMessage());
        }
    }

    public function testOptionalScalarArgsDontMessUpOrder()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Lille::class);
        $container->register('with_optional_scalar', MultipleArgumentsOptionalScalar::class)
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('with_optional_scalar');
        $this->assertEquals(
            [
                new TypedReference(A::class, A::class),
                // use the default value
                'default_val',
                new TypedReference(Lille::class, Lille::class),
            ],
            $definition->getArguments()
        );
    }

    public function testOptionalScalarArgsNotPassedIfLast()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Lille::class);
        $container->register('with_optional_scalar_last', MultipleArgumentsOptionalScalarLast::class)
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('with_optional_scalar_last');
        $this->assertEquals(
            [
                new TypedReference(A::class, A::class),
                new TypedReference(Lille::class, Lille::class),
            ],
            $definition->getArguments()
        );
    }

    public function testOptionalArgsNoRequiredForCoreClasses()
    {
        $container = new ContainerBuilder();

        $container->register('foo', \SplFileObject::class)
            ->addArgument('foo.txt')
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('foo');
        $this->assertEquals(
            ['foo.txt'],
            $definition->getArguments()
        );
    }

    public function testSetterInjectionWithAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);

        $container
            ->register('setter_injection', AutowireSetter::class)
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowireRequiredMethodsPass())->process($container);
        (new AutowirePass())->process($container);

        $methodCalls = $container->getDefinition('setter_injection')->getMethodCalls();
        $this->assertCount(1, $methodCalls);
        $this->assertSame('setFoo', $methodCalls[0][0]);
        $this->assertSame(Foo::class, (string) $methodCalls[0][1][0]);
    }

    public function testWithNonExistingSetterAndAutowiring()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid service "Symfony\Component\DependencyInjection\Tests\Fixtures\CaseSensitiveClass": method "setLogger()" does not exist.');
        $container = new ContainerBuilder();

        $definition = $container->register(CaseSensitiveClass::class, CaseSensitiveClass::class)->setAutowired(true);
        $definition->addMethodCall('setLogger');

        (new ResolveClassPass())->process($container);
        (new AutowireRequiredMethodsPass())->process($container);
        (new AutowirePass())->process($container);
    }

    public function testExplicitMethodInjectionAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class);
        $container->register(A::class);
        $container->register(CollisionA::class);
        $container->register(CollisionB::class);

        $container
            ->register('setter_injection', SetterInjection::class)
            ->setAutowired(true)
            ->addMethodCall('notASetter', [])
        ;

        (new ResolveClassPass())->process($container);
        (new AutowireRequiredMethodsPass())->process($container);
        (new AutowirePass())->process($container);

        $methodCalls = $container->getDefinition('setter_injection')->getMethodCalls();

        $this->assertEquals(
            ['notASetter', 'setFoo', 'setDependencies', 'setWithCallsConfigured', 'setChildMethodWithoutDocBlock'],
            array_column($methodCalls, 0)
        );
        $this->assertEquals(
            [new TypedReference(A::class, A::class)],
            $methodCalls[0][1]
        );
    }

    public function getCreateResourceTests()
    {
        return [
            ['IdenticalClassResource', true],
            ['ClassChangedConstructorArgs', false],
        ];
    }

    public function testIgnoreServiceWithClassNotExisting()
    {
        $container = new ContainerBuilder();

        $container->register('class_not_exist', OptionalServiceClass::class);

        $barDefinition = $container->register('bar', Bar::class);
        $barDefinition->setAutowired(true);

        $container->register(Foo::class, Foo::class);

        $pass = new AutowirePass();
        $pass->process($container);

        $this->assertTrue($container->hasDefinition('bar'));
    }

    public function testSetterInjectionFromAttributeCollisionThrowsException()
    {
        $container = new ContainerBuilder();

        $container->register('c1', CollisionA::class);
        $container->register('c2', CollisionB::class);
        $aDefinition = $container->register('setter_injection_collision', SetterInjectionCollision::class);
        $aDefinition->setAutowired(true);

        (new AutowireRequiredMethodsPass())->process($container);

        $pass = new AutowirePass();

        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "setter_injection_collision": argument "$collision" of method "Symfony\Component\DependencyInjection\Tests\Compiler\SetterInjectionCollision::setMultipleInstancesForOneArg()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\CollisionInterface" but no such service exists. You should maybe alias this interface to one of these existing services: "c1", "c2".', (string) $e->getMessage());
        }
    }

    public function testInterfaceWithNoImplementationSuggestToWriteOne()
    {
        $container = new ContainerBuilder();

        $aDefinition = $container->register('my_service', K::class);
        $aDefinition->setAutowired(true);

        (new AutowireRequiredMethodsPass())->process($container);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "my_service": argument "$i" of method "Symfony\Component\DependencyInjection\Tests\Compiler\K::__construct()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\IInterface" but no such service exists. Did you create an instantiable class that implements this interface?', (string) $e->getMessage());
        }
    }

    public function testProcessDoesNotTriggerDeprecations()
    {
        $container = new ContainerBuilder();
        $container->register('deprecated', 'Symfony\Component\DependencyInjection\Tests\Fixtures\DeprecatedClass')->setDeprecated('vendor/package', '1.1', '%service_id%');
        $container->register('foo', Foo::class);
        $container->register('bar', Bar::class)->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "bar": argument "$foo" of method "Symfony\Component\DependencyInjection\Tests\Compiler\Bar::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\Foo" but no such service exists. You should maybe alias this class to the existing "foo" service.', (string) $e->getMessage());
        }

        $this->assertTrue($container->hasDefinition('deprecated'));
        $this->assertTrue($container->hasDefinition('foo'));
        $this->assertTrue($container->hasDefinition('bar'));
    }

    public function testEmptyStringIsKept()
    {
        $container = new ContainerBuilder();

        $container->register(A::class);
        $container->register(Lille::class);
        $container->register('foo', MultipleArgumentsOptionalScalar::class)
            ->setAutowired(true)
            ->setArguments(['', '']);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertEquals([new TypedReference(A::class, A::class), '', new TypedReference(Lille::class, Lille::class)], $container->getDefinition('foo')->getArguments());
    }

    public function testWithFactory()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class);
        $definition = $container->register('a', A::class)
            ->setFactory([A::class, 'create'])
            ->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertEquals([new TypedReference(Foo::class, Foo::class)], $definition->getArguments());
    }

    #[DataProvider('provideNotWireableCalls')]
    public function testNotWireableCalls($method, $expectedMsg)
    {
        $container = new ContainerBuilder();

        $foo = $container->register('foo', NotWireable::class)->setAutowired(true)
            ->addMethodCall('setBar', [])
            ->addMethodCall('setOptionalNotAutowireable', [])
            ->addMethodCall('setOptionalNoTypeHint', [])
            ->addMethodCall('setOptionalArgNoAutowireable', [])
        ;

        if ($method) {
            $foo->addMethodCall($method, []);
        }

        (new ResolveClassPass())->process($container);
        (new AutowireRequiredMethodsPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should throw a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame($expectedMsg, (string) $e->getMessage());
        }
    }

    public static function provideNotWireableCalls()
    {
        return [
            ['setNotAutowireable', 'Cannot autowire service "foo": argument "$n" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotWireable::setNotAutowireable()" has type "Symfony\Component\DependencyInjection\Tests\Compiler\NotARealClass" but this class was not found.'],
            ['setDifferentNamespace', 'Cannot autowire service "foo": argument "$n" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotWireable::setDifferentNamespace()" references class "stdClass" but no such service exists.'],
            [null, 'Invalid service "foo": method "Symfony\Component\DependencyInjection\Tests\Compiler\NotWireable::setProtectedMethod()" must be public.'],
        ];
    }

    public function testSuggestRegisteredServicesWithSimilarCase()
    {
        $container = new ContainerBuilder();

        $container->register(LesTilleuls::class, LesTilleuls::class);
        $container->register('foo', NotWireable::class)->setAutowired(true)
            ->addMethodCall('setNotAutowireableBecauseOfATypo', [])
        ;

        (new ResolveClassPass())->process($container);
        (new AutowireRequiredMethodsPass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "foo": argument "$sam" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotWireable::setNotAutowireableBecauseOfATypo()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\lesTilleuls" but no such service exists. Did you mean "Symfony\Component\DependencyInjection\Tests\Compiler\LesTilleuls"?', (string) $e->getMessage());
        }
    }

    public function testByIdAlternative()
    {
        $container = new ContainerBuilder();

        $container->setAlias(IInterface::class, 'i');
        $container->register('i', I::class);
        $container->register('j', J::class)
            ->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "j": argument "$i" of method "Symfony\Component\DependencyInjection\Tests\Compiler\J::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\I" but no such service exists. Try changing the type-hint to "Symfony\Component\DependencyInjection\Tests\Compiler\IInterface" instead.', (string) $e->getMessage());
        }
    }

    public function testExceptionWhenAliasExists()
    {
        $container = new ContainerBuilder();

        // multiple I services... but there *is* IInterface available
        $container->setAlias(IInterface::class, 'i');
        $container->register('i', I::class);
        $container->register('i2', I::class);
        // J type-hints against I concretely
        $container->register('j', J::class)
            ->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "j": argument "$i" of method "Symfony\Component\DependencyInjection\Tests\Compiler\J::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\I" but no such service exists. Try changing the type-hint to "Symfony\Component\DependencyInjection\Tests\Compiler\IInterface" instead.', (string) $e->getMessage());
        }
    }

    public function testExceptionWhenAliasDoesNotExist()
    {
        $container = new ContainerBuilder();

        // multiple I instances... but no IInterface alias
        $container->register('i', I::class);
        $container->register('i2', I::class);
        // J type-hints against I concretely
        $container->register('j', J::class)
            ->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "j": argument "$i" of method "Symfony\Component\DependencyInjection\Tests\Compiler\J::__construct()" references class "Symfony\Component\DependencyInjection\Tests\Compiler\I" but no such service exists. You should maybe alias this class to one of these existing services: "i", "i2".', (string) $e->getMessage());
        }
    }

    public function testAutowireDecorator()
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class, NullLogger::class);
        $container->register(Decorated::class, Decorated::class);
        $container
            ->register(Decorator::class, Decorator::class)
            ->setDecoratedService(Decorated::class)
            ->setAutowired(true)
        ;

        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition(Decorator::class);
        $this->assertSame(Decorator::class.'.inner', (string) $definition->getArgument(1));
    }

    public function testAutowireDecoratorChain()
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class, NullLogger::class);
        $container->register(Decorated::class, Decorated::class);
        $container
            ->register(Decorator::class, Decorator::class)
            ->setDecoratedService(Decorated::class)
            ->setAutowired(true)
        ;
        $container
            ->register(DecoratedDecorator::class, DecoratedDecorator::class)
            ->setDecoratedService(Decorated::class)
            ->setAutowired(true)
        ;

        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition(DecoratedDecorator::class);
        $this->assertSame(DecoratedDecorator::class.'.inner', (string) $definition->getArgument(0));
    }

    public function testAutowireDecoratorRenamedId()
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class, NullLogger::class);
        $container->register(Decorated::class, Decorated::class);
        $container
            ->register(Decorator::class, Decorator::class)
            ->setDecoratedService(Decorated::class, 'renamed')
            ->setAutowired(true)
        ;

        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition(Decorator::class);
        $this->assertSame('renamed', (string) $definition->getArgument(1));
    }

    public function testDoNotAutowireDecoratorWhenSeveralArgumentOfTheType()
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class, NullLogger::class);
        $container->register(Decorated::class, Decorated::class);
        $container
            ->register(NonAutowirableDecorator::class, NonAutowirableDecorator::class)
            ->setDecoratedService(Decorated::class)
            ->setAutowired(true)
        ;

        (new DecoratorServicePass())->process($container);
        try {
            (new AutowirePass())->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "Symfony\Component\DependencyInjection\Tests\Compiler\NonAutowirableDecorator": argument "$decorated1" of method "__construct()" references interface "Symfony\Component\DependencyInjection\Tests\Compiler\DecoratorInterface" but no such service exists. You should maybe alias this interface to one of these existing services: "Symfony\Component\DependencyInjection\Tests\Compiler\NonAutowirableDecorator", "Symfony\Component\DependencyInjection\Tests\Compiler\NonAutowirableDecorator.inner".', (string) $e->getMessage());
        }
    }

    public function testErroredServiceLocator()
    {
        $container = new ContainerBuilder();
        $container->register('some_locator', 'stdClass')
            ->addArgument(new TypedReference(MissingClass::class, MissingClass::class, ContainerBuilder::RUNTIME_EXCEPTION_ON_INVALID_REFERENCE))
            ->addTag('container.service_locator');

        (new AutowirePass())->process($container);

        $this->assertSame(['Cannot autowire service "some_locator": it has type "Symfony\Component\DependencyInjection\Tests\Compiler\MissingClass" but this class was not found.'], $container->getDefinition('.errored.some_locator.'.MissingClass::class)->getErrors());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLegacyNamedArgumentAliasResolveCollisions()
    {
        $container = new ContainerBuilder();

        $container->register('c1', CollisionA::class);
        $container->register('c2', CollisionB::class);
        $container->setAlias(CollisionInterface::class.' $collision', 'c2');
        $aDefinition = $container->register('setter_injection_collision', SetterInjectionCollision::class);
        $aDefinition->setAutowired(true);

        (new AutowireRequiredMethodsPass())->process($container);

        $pass = new AutowirePass();

        $pass->process($container);

        $expected = [
            [
                'setMultipleInstancesForOneArg',
                [new TypedReference(CollisionInterface::class.' $collision', CollisionInterface::class)],
            ],
        ];
        $this->assertEquals($expected, $container->getDefinition('setter_injection_collision')->getMethodCalls());
    }

    public function testNamedArgumentAliasResolveCollisions()
    {
        $container = new ContainerBuilder();

        $container->register('c1', CollisionA::class);
        $container->register('c2', CollisionB::class);
        $container->setAlias(CollisionInterface::class.' $collision', 'c2');
        $aDefinition = $container->register('setter_injection_collision', SetterInjectionCollisionWithTarget::class);
        $aDefinition->setAutowired(true);

        (new AutowireRequiredMethodsPass())->process($container);

        $pass = new AutowirePass();

        $pass->process($container);

        $expected = [
            [
                'setMultipleInstancesForOneArg',
                [new TypedReference(CollisionInterface::class.' $collision', CollisionInterface::class)],
            ],
        ];
        $this->assertEquals($expected, $container->getDefinition('setter_injection_collision')->getMethodCalls());
    }

    public function testArgumentWithTarget()
    {
        $container = new ContainerBuilder();

        $container->register(BarInterface::class, BarInterface::class);
        $container->register('.'.BarInterface::class.' $image.storage', BarInterface::class);
        $container->register('with_target', WithTarget::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $this->assertSame('.'.BarInterface::class.' $image.storage', (string) $container->getDefinition('with_target')->getArgument(0));
    }

    public function testArgumentWithParsedTarget()
    {
        $container = new ContainerBuilder();

        $container->register(BarInterface::class, BarInterface::class);
        $container->register(BarInterface::class.' $imageStorage', BarInterface::class);
        $container->register('with_target', WithTarget::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $this->assertSame(BarInterface::class.' $imageStorage', (string) $container->getDefinition('with_target')->getArgument(0));
    }

    public function testIntersectionTypeWithTargetThatMatchesOnlyOneOfTheTypes()
    {
        $container = new ContainerBuilder();

        $container->register('another', AnotherInterface::class);
        $container->registerAliasForArgument('another', AnotherInterface::class, 'collision');
        $container->register('b', CollisionInterface::class);
        $container->setAlias(AnotherInterface::class, 'b');
        $container->setAlias(CollisionInterface::class, 'b');
        $container->register('with_target', IntersectionClassesWithCollisionTarget::class)
            ->setAutowired(true);

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "with_target": argument "$argument"');

        (new AutowirePass())->process($container);
    }

    public function testIntersectionTypeWithNamedAliasThatMatchesOnlyOneOfTheTypes()
    {
        $container = new ContainerBuilder();

        $container->register('another', AnotherInterface::class);
        $container->registerAliasForArgument('another', AnotherInterface::class, 'my_collision');
        $container->register('b', CollisionInterface::class);
        $container->setAlias(AnotherInterface::class, 'b');
        $container->setAlias(CollisionInterface::class, 'b');
        $container->register('a', IntersectionClassesWithSnakeCaseArgument::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $this->assertSame('b', (string) $container->getDefinition('a')->getArgument(0));
    }

    #[DataProvider('provideServicesWithAnAliasForOnlyOneOfTheTypes')]
    public function testCombinedTypeWithAnAliasForOnlyOneOfTheTypes(string $class, string $service, string $alias)
    {
        $container = new ContainerBuilder();

        $container->register('named', $service);
        $container->registerAliasForArgument('named', AnotherInterface::class, $alias);
        $container->register('b', CollisionInterface::class);
        $container->setAlias(AnotherInterface::class, 'b');
        $container->setAlias(CollisionInterface::class, 'b');
        $container->register('a', $class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $this->assertSame(AnotherInterface::class.' $'.$alias, (string) $container->getDefinition('a')->getArgument(0));
    }

    public static function provideServicesWithAnAliasForOnlyOneOfTheTypes(): iterable
    {
        yield 'intersection with a target' => [IntersectionClassesWithCollisionTarget::class, CollisionAndAnother::class, 'collision'];
        yield 'union with a target' => [UnionClassesWithCollisionTarget::class, AnotherInterface::class, 'collision'];
    }

    #[DataProvider('provideServicesWithANamedAliasForOnlyOneOfTheTypes')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLegacyCombinedTypeWithANamedAliasForOnlyOneOfTheTypes(string $class, string $service)
    {
        $this->testCombinedTypeWithAnAliasForOnlyOneOfTheTypes($class, $service, 'myCollision');
    }

    public static function provideServicesWithANamedAliasForOnlyOneOfTheTypes(): iterable
    {
        yield 'intersection' => [IntersectionClassesWithSnakeCaseArgument::class, CollisionAndAnother::class];
        yield 'union' => [UnionClassesWithSnakeCaseArgument::class, AnotherInterface::class];
    }

    public function testArgumentWithTypoTarget()
    {
        $container = new ContainerBuilder();

        $container->register(BarInterface::class, BarInterface::class);
        $container->registerAliasForArgument('images.storage', BarInterface::class);
        $container->register('with_target', WithTarget::class)
            ->setAutowired(true);

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "with_target": argument "$bar" of method "Symfony\Component\DependencyInjection\Tests\Fixtures\WithTarget::__construct()" has "#[Target(\'image.storage\')]" but no such target exists. Did you mean to target "images.storage" instead?');

        (new AutowirePass())->process($container);
    }

    public function testArgumentWithTypoTargetAnonymous()
    {
        $container = new ContainerBuilder();

        $container->register(BarInterface::class, BarInterface::class);
        $container->registerAliasForArgument('bar', BarInterface::class);
        $container->register('with_target', WithTargetAnonymous::class)
            ->setAutowired(true);

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot autowire service "with_target": argument "$baz" of method "Symfony\Component\DependencyInjection\Tests\Fixtures\WithTargetAnonymous::__construct()" has "#[Target(\'baz\')]" but no such target exists. Did you mean to target "bar" instead?');

        (new AutowirePass())->process($container);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNamedAliasByParameterNameIsDeprecated()
    {
        $container = new ContainerBuilder();

        $container->register('image.storage', BarInterface::class);
        $container->registerAliasForArgument('image.storage', BarInterface::class, 'imageStorage');
        $container->register('without_target', WithoutTarget::class)
            ->setAutowired(true);

        $this->expectUserDeprecationMessage('Since symfony/dependency-injection 8.1: Relying solely on the name of parameter "$imageStorage" of "Symfony\\Component\\DependencyInjection\\Tests\\Fixtures\\WithoutTarget::__construct()" to match a named autowiring alias is deprecated; use the "#[Target]" attribute.');

        (new AutowirePass())->process($container);
    }

    public function testArgumentWithIdTarget()
    {
        $container = new ContainerBuilder();

        $container->register('image.storage', BarInterface::class);
        $container->registerAliasForArgument('image.storage', BarInterface::class, 'image');
        $container->register('with_target', WithTarget::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $this->assertSame('image.storage', (string) $container->getDefinition('with_target')->getArgument(0));
    }

    public function testArgumentWithTargetThatHasTheSameParsedNameAsAnotherOne()
    {
        $container = new ContainerBuilder();

        $container->register('image.storage', BarInterface::class);
        $container->register('image_storage', BarInterface::class);
        $container->registerAliasForArgument('image.storage', BarInterface::class);
        $container->registerAliasForArgument('image_storage', BarInterface::class);
        $container->register('with_target', WithTarget::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);
        (new ResolveReferencesToAliasesPass())->process($container);

        $this->assertSame('image.storage', (string) $container->getDefinition('with_target')->getArgument(0));
    }

    public function testDecorationWithServiceAndAliasedInterface()
    {
        $container = new ContainerBuilder();

        $container->register(DecoratorImpl::class, DecoratorImpl::class)
            ->setAutowired(true)
            ->setPublic(true);
        $container->setAlias(DecoratorInterface::class, DecoratorImpl::class)->setPublic(true);
        $container->register(DecoratedDecorator::class, DecoratedDecorator::class)
            ->setAutowired(true)
            ->setPublic(true)
            ->setDecoratedService(DecoratorImpl::class);

        $container->compile();

        static::assertInstanceOf(DecoratedDecorator::class, $container->get(DecoratorInterface::class));
        static::assertInstanceOf(DecoratedDecorator::class, $container->get(DecoratorImpl::class));
    }

    public function testAutowireWithNamedArgs()
    {
        $container = new ContainerBuilder();

        $container->register('foo', MultipleArgumentsOptionalScalar::class)
            ->setArguments(['foo' => 'abc'])
            ->setAutowired(true)
            ->setPublic(true);
        $container->register(A::class, A::class);

        (new AutowirePass())->process($container);

        $this->assertEquals([new TypedReference(A::class, A::class), 'abc'], $container->getDefinition('foo')->getArguments());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLegacyAutowireUnderscoreNamedArgument()
    {
        $container = new ContainerBuilder();

        $container->autowire(\DateTimeImmutable::class.' $now_datetime', \DateTimeImmutable::class);
        $container->autowire('foo', UnderscoreNamedArgument::class)->setPublic(true);

        (new AutowirePass())->process($container);

        $this->assertInstanceOf(\DateTimeImmutable::class, $container->get('foo')->now_datetime);
    }

    public function testAutowireUnderscoreNamedArgument()
    {
        $container = new ContainerBuilder();

        $container->autowire(\DateTimeImmutable::class.' $now_datetime', \DateTimeImmutable::class);
        $container->autowire('foo', UnderscoreNamedArgumentWithTarget::class)->setPublic(true);

        (new AutowirePass())->process($container);

        $this->assertInstanceOf(\DateTimeImmutable::class, $container->get('foo')->dt);
    }

    public function testAutowireDefaultValueParametersLike()
    {
        $container = new ContainerBuilder();

        $container->register('foo', ParametersLikeDefaultValue::class)
            ->setAutowired(true)
            ->setArgument(1, 'ok');

        (new AutowirePass())->process($container);

        $this->assertSame('%%not%%one%%parameter%%here%%', $container->getDefinition('foo')->getArgument(0));
    }

    public function testAutowireAttribute()
    {
        $container = new ContainerBuilder();

        $container->register(AutowireAttribute::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->register('some.id', \stdClass::class);
        $container->setParameter('some.parameter', 'foo');
        $container->setParameter('null.parameter', null);

        (new ResolveClassPass())->process($container);
        (new AutowirePass())->process($container);

        $definition = $container->getDefinition(AutowireAttribute::class);

        $this->assertCount(10, $definition->getArguments());
        $this->assertEquals(new TypedReference('some.id', 'stdClass', attributes: [new Autowire(service: 'some.id')]), $definition->getArgument(0));
        $this->assertEquals(new Expression("parameter('some.parameter')"), $definition->getArgument(1));
        $this->assertSame('foo/bar', $definition->getArgument(2));
        $this->assertNull($definition->getArgument(3));
        $this->assertEquals(new TypedReference('some.id', 'stdClass', attributes: [new Autowire(service: 'some.id')]), $definition->getArgument(4));
        $this->assertEquals(new Expression("parameter('some.parameter')"), $definition->getArgument(5));
        $this->assertSame('bar', $definition->getArgument(6));
        $this->assertSame('@bar', $definition->getArgument(7));
        $this->assertSame('foo', $definition->getArgument(8));
        $this->assertEquals(new TypedReference('invalid.id', 'stdClass', ContainerInterface::NULL_ON_INVALID_REFERENCE, attributes: [new Autowire(service: 'invalid.id')]), $definition->getArgument(9));

        $container->compile();

        $service = $container->get(AutowireAttribute::class);

        $this->assertInstanceOf(\stdClass::class, $service->service);
        $this->assertSame('foo', $service->expression);
        $this->assertSame('foo/bar', $service->value);
        $this->assertInstanceOf(\stdClass::class, $service->serviceAsValue);
        $this->assertSame('foo', $service->expressionAsValue);
        $this->assertSame('bar', $service->rawValue);
        $this->assertSame('@bar', $service->escapedRawValue);
        $this->assertSame('foo', $service->customAutowire);
        $this->assertNull($service->invalid);
    }

    public function testAutowireAttributeNullFallbackTestRequired()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireAttributeNullFallback::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('You have requested a non-existent parameter "required.parameter".');
        (new AutowirePass())->process($container);
    }

    public function testAutowireAttributeNullFallbackTestOptional()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireAttributeNullFallback::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->setParameter('required.parameter', 'foo');

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('foo');

        $this->assertSame(['foo'], $definition->getArguments());
    }

    public function testAutowireAttributeKeepsPercentEscaping()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireAttributeNullFallback::class)
            ->setAutowired(true)
            ->setPublic(true)
        ;

        $container->setParameter('required.parameter', 'my friend %%s has %%d dogs');
        $container->setParameter('optional.parameter', '50%%%% off');

        $container->compile();

        $this->assertSame('my friend %%s has %%d dogs', $container->getDefinition('foo')->getArgument(0));

        $service = $container->get('foo');

        $this->assertSame('my friend %s has %d dogs', $service->required);
        $this->assertSame('50%% off', $service->optional);
    }

    public function testTargetWithAutowireServiceClosure()
    {
        $container = new ContainerBuilder();

        $container->register(BarInterface::class, BarInterface::class);
        $container->register('image.storage', BarInterface::class);
        $container->registerAliasForArgument('image.storage', BarInterface::class);
        $container->register('bar', BarInterface::class);
        $container->register('with_target', WithTargetAndServiceClosure::class)
            ->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('with_target');

        $this->assertSame($container->getDefinition('image.storage'), $container->findDefinition((string) $definition->getArgument(0)->getValues()[0]));
        $this->assertEquals(new Reference(BarInterface::class), $definition->getArgument(1)->getValues()[0]);
        $this->assertEquals(new Reference('bar'), $definition->getArgument(2)->getValues()[0]);
    }

    public function testAsDecoratorAttribute()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorFoo::class);
        $container->register(AsDecoratorBar10::class)->setAutowired(true)->setArgument(0, 'arg1');
        $container->register(AsDecoratorBar20::class)->setAutowired(true)->setArgument(0, 'arg1');
        $container->register(AsDecoratorBaz::class)->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertSame(AsDecoratorBar10::class.'.inner', (string) $container->getDefinition(AsDecoratorBar10::class)->getArgument(1));

        $this->assertSame(AsDecoratorBar20::class.'.inner', (string) $container->getDefinition(AsDecoratorBar20::class)->getArgument(1));
        $this->assertSame(AsDecoratorBaz::class.'.inner', (string) $container->getDefinition(AsDecoratorBaz::class)->getArgument(0));
        $this->assertSame(2, $container->getDefinition(AsDecoratorBaz::class)->getArgument(0)->getInvalidBehavior());
    }

    public function testAsDecoratorAttributeWithOrderConstraints()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorFoo::class);
        $container->register(AsDecoratorAroundBar20::class)->setAutowired(true);
        $container->register(AsDecoratorBar10::class)->setAutowired(true)->setArgument(0, 'arg1');
        $container->register(AsDecoratorBar20::class)->setAutowired(true)->setArgument(0, 'arg1');
        $container->register(AsDecoratorWithinBar10::class)->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);

        $this->assertSame([AsDecoratorFoo::class, null, 0], $container->getDefinition(AsDecoratorWithinBar10::class)->getDecoratedService());
        $this->assertSame([['within' => [AsDecoratorBar10::class], 'priority' => null]], $container->getDefinition(AsDecoratorWithinBar10::class)->getTag('container.decoration_order'));
        $this->assertSame([['around' => [AsDecoratorBar20::class]]], $container->getDefinition(AsDecoratorAroundBar20::class)->getTag('container.decoration_order'));
        $this->assertFalse($container->getDefinition(AsDecoratorBar10::class)->hasTag('container.decoration_order'));

        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $this->assertSame(AsDecoratorBar10::class, (string) $container->getAlias(AsDecoratorFoo::class));
        $this->assertSame(AsDecoratorWithinBar10::class, (string) $container->getAlias(AsDecoratorBar10::class.'.inner'));
        $this->assertSame(AsDecoratorAroundBar20::class, (string) $container->getAlias(AsDecoratorWithinBar10::class.'.inner'));
        $this->assertSame(AsDecoratorBar20::class, (string) $container->getAlias(AsDecoratorAroundBar20::class.'.inner'));
        $this->assertSame(10, $container->getDefinition(AsDecoratorWithinBar10::class)->decorationPriority);
    }

    public function testAsDecoratorAttributeReplacesTheOrderConstraintsDeclaredElsewhereOnlyWithItsOwn()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorFoo::class);
        $container->register(AsDecoratorBar10::class)->setAutowired(true)->setArgument(0, 'arg1')->addTag('container.decoration_order', ['within' => ['foo']]);
        $container->register(AsDecoratorWithinBar10::class)->setAutowired(true)->addTag('container.decoration_order', ['around' => ['foo']]);

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);

        $this->assertSame([['within' => ['foo']]], $container->getDefinition(AsDecoratorBar10::class)->getTag('container.decoration_order'));
        $this->assertSame([['within' => [AsDecoratorBar10::class], 'priority' => null]], $container->getDefinition(AsDecoratorWithinBar10::class)->getTag('container.decoration_order'));
    }

    public function testMultipleAsDecoratorAttribute()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorMultipleFoo::class);
        $container->register(AsDecoratorMultipleBar::class);
        $container->register(AsDecoratorMultiple::class)->setAutowired(true)->setArgument(0, 'arg1');

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $fooDecoratorName = '.decorator.'.AsDecoratorMultipleFoo::class.'.'.AsDecoratorMultiple::class;
        $this->assertSame($fooDecoratorName, (string) $container->getAlias(AsDecoratorMultipleFoo::class));
        $this->assertSame($fooDecoratorName.'.inner', (string) $container->getDefinition($fooDecoratorName)->getArgument(1));

        $barDecoratorName = '.decorator.'.AsDecoratorMultipleBar::class.'.'.AsDecoratorMultiple::class;
        $this->assertSame($barDecoratorName, (string) $container->getAlias(AsDecoratorMultipleBar::class));
        $this->assertSame($barDecoratorName.'.inner', (string) $container->getDefinition($barDecoratorName)->getArgument(1));
    }

    public function testAsTagDecoratorAttribute()
    {
        $container = new ContainerBuilder();

        $container->register(AsTagDecoratorFoo::class)->addTag('test.tag');
        $container->register(AsTagDecoratorBar::class)->addTag('test.tag');
        $container->register(AsTagDecoratorService::class, AsTagDecoratorService::class)->setAutowired(true);

        (new AutowirePass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new TagDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);

        $tagDecoratorTemplate = '.tag_decorator.test.tag.'.AsTagDecoratorService::class;
        $this->assertFalse($container->has($tagDecoratorTemplate));

        $fooDecorator = '.decorator.'.AsTagDecoratorFoo::class.'.'.$tagDecoratorTemplate;
        $barDecorator = '.decorator.'.AsTagDecoratorBar::class.'.'.$tagDecoratorTemplate;

        $this->assertTrue($container->has($fooDecorator));
        $this->assertTrue($container->has($barDecorator));

        $this->assertSame($fooDecorator, (string) $container->getAlias(AsTagDecoratorFoo::class));
        $this->assertSame($barDecorator, (string) $container->getAlias(AsTagDecoratorBar::class));
    }

    public function testAsTagDecoratorAttributeWithOrderConstraints()
    {
        $container = new ContainerBuilder();

        $container->register(AsTagDecoratorFoo::class)->addTag('test.tag');
        $container->register(AsTagDecoratorAroundService::class, AsTagDecoratorAroundService::class)->setAutowired(true);
        $container->register(AsTagDecoratorService::class, AsTagDecoratorService::class)->setAutowired(true);

        (new AutowirePass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);

        $aroundTemplate = '.tag_decorator.test.tag.'.AsTagDecoratorAroundService::class;
        $this->assertSame([['decorates_tag' => 'test.tag', 'priority' => 0]], $container->getDefinition($aroundTemplate)->getTag('container.tag_decorator'));
        $this->assertSame([['around' => [AsTagDecoratorService::class], 'priority' => null, 'alias' => AsTagDecoratorAroundService::class]], $container->getDefinition($aroundTemplate)->getTag('container.decoration_order'));

        (new TagDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);

        $aroundDecorator = '.decorator.'.AsTagDecoratorFoo::class.'.'.$aroundTemplate;
        $serviceDecorator = '.decorator.'.AsTagDecoratorFoo::class.'..tag_decorator.test.tag.'.AsTagDecoratorService::class;

        $this->assertSame($aroundDecorator, (string) $container->getAlias(AsTagDecoratorFoo::class));
        $this->assertSame($serviceDecorator, (string) $container->getAlias($aroundDecorator.'.inner'));
    }

    public function testRepeatedAsDecoratorAttributeCanBeTargetedByServiceId()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorMultipleFoo::class);
        $container->register(AsDecoratorMultipleBar::class);
        $container->register(AsDecoratorAroundMultiple::class)->setAutowired(true);
        $container->register('app.multiple', AsDecoratorMultiple::class)->setAutowired(true)->setArgument(0, 'arg1');

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);

        $this->assertSame(AsDecoratorAroundMultiple::class, (string) $container->getAlias(AsDecoratorMultipleFoo::class));
        $this->assertSame('.decorator.'.AsDecoratorMultipleFoo::class.'.app.multiple', (string) $container->getAlias(AsDecoratorAroundMultiple::class.'.inner'));
    }

    public function testAsTagDecoratorAttributeCanBeTargetedByServiceId()
    {
        $container = new ContainerBuilder();

        $container->register(AsTagDecoratorFoo::class)->addTag('test.tag');
        $container->register(AsTagDecoratorAroundServiceId::class, AsTagDecoratorAroundServiceId::class)->setAutowired(true);
        $container->register('app.tag_decorator', AsTagDecoratorService::class)->setAutowired(true);

        (new AutowirePass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new TagDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);

        $aroundDecorator = '.decorator.'.AsTagDecoratorFoo::class.'..tag_decorator.test.tag.'.AsTagDecoratorAroundServiceId::class;
        $serviceDecorator = '.decorator.'.AsTagDecoratorFoo::class.'..tag_decorator.test.tag.app.tag_decorator';

        $this->assertSame($aroundDecorator, (string) $container->getAlias(AsTagDecoratorFoo::class));
        $this->assertSame($serviceDecorator, (string) $container->getAlias($aroundDecorator.'.inner'));
    }

    public function testTypeSymbolExcluded()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class)->addTag('container.excluded', ['source' => 'for tests']);
        $aDefinition = $container->register('a', NotGuessableArgument::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$k" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotGuessableArgument::__construct()" needs an instance of "Symfony\Component\DependencyInjection\Tests\Compiler\Foo" but this type has been excluded for tests.', (string) $e->getMessage());
        }
    }

    public function testTypeNamespaceExcluded()
    {
        $container = new ContainerBuilder();

        $container->register(__NAMESPACE__)->addTag('container.excluded');
        $aDefinition = $container->register('a', NotGuessableArgument::class);
        $aDefinition->setAutowired(true);

        $pass = new AutowirePass();
        try {
            $pass->process($container);
            $this->fail('AutowirePass should have thrown an exception');
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Cannot autowire service "a": argument "$k" of method "Symfony\Component\DependencyInjection\Tests\Compiler\NotGuessableArgument::__construct()" needs an instance of "Symfony\Component\DependencyInjection\Tests\Compiler\Foo" but this type has been excluded from autowiring.', (string) $e->getMessage());
        }
    }

    public function testNestedAttributes()
    {
        $container = new ContainerBuilder();

        $container->register(AsDecoratorFoo::class);
        $container->register(AutowireNestedAttributes::class)->setAutowired(true);

        (new ResolveClassPass())->process($container);
        (new AutowireAsDecoratorPass())->process($container);
        (new DecoratorServicePass())->process($container);
        (new AutowirePass())->process($container);

        $expected = [
            'decorated' => new Reference(AutowireNestedAttributes::class.'.inner'),
            'iterator' => new TaggedIteratorArgument('foo'),
            'locator' => new ServiceLocatorArgument(new TaggedIteratorArgument('foo', null, true)),
            'service' => new Reference('bar'),
        ];
        $this->assertEquals($expected, $container->getDefinition(AutowireNestedAttributes::class)->getArgument(0));
    }

    public function testLazyServiceAttribute()
    {
        $container = new ContainerBuilder();
        $container->register('a', A::class)->setAutowired(true);
        $container->register('foo', LazyServiceAttributeAutowiring::class)->setAutowired(true);

        (new AutowirePass())->process($container);

        $expected = new LazyProxyArgument(new TypedReference(A::class, A::class));
        $this->assertEquals($expected, $container->getDefinition('foo')->getArgument(0));

        (new ResolveLazyProxyPass())->process($container);

        $expected->setValues([new TypedReference(A::class, A::class), [], new Reference('.lazy.'.A::class)]);
        $this->assertEquals($expected, $container->getDefinition('foo')->getArgument(0));
        $this->assertTrue($container->getDefinition('.lazy.'.A::class)->isLazy());
    }

    public function testLazyServiceAttributeOnAlreadyLazyService()
    {
        $container = new ContainerBuilder();
        $container->register(A::class, A::class)->setAutowired(true)->setLazy(true);
        $container->register('foo', LazyServiceAttributeAutowiring::class)->setAutowired(true);

        (new AutowirePass())->process($container);

        $expected = new LazyProxyArgument(new TypedReference(A::class, A::class));
        $this->assertEquals($expected, $container->getDefinition('foo')->getArgument(0));

        (new ResolveLazyProxyPass())->process($container);

        $this->assertSame(A::class, (string) $container->getDefinition('foo')->getArgument(0));
        $this->assertFalse($container->hasDefinition('.lazy.'.A::class));
    }

    public function testLazyServiceAttributeWithInterface()
    {
        $container = new ContainerBuilder();
        $container->register(FinalLazyProxyImplementation::class, FinalLazyProxyImplementation::class)->setAutowired(true);
        $container->register('foo', LazyServiceAttributeWithInterfaceAutowiring::class)->setAutowired(true);

        (new AutowirePass())->process($container);

        $expected = new LazyProxyArgument(new TypedReference(FinalLazyProxyImplementation::class, FinalLazyProxyImplementation::class), LazyProxyTestInterface::class);
        $this->assertEquals($expected, $container->getDefinition('foo')->getArgument(0));

        (new ResolveLazyProxyPass())->process($container);

        $definition = $container->getDefinition((string) $container->getDefinition('foo')->getArgument(0)->getValues()[2]);

        $this->assertTrue($definition->isLazy());
        $this->assertSame([['interface' => LazyProxyTestInterface::class]], $definition->getTag('proxy'));
    }

    public function testLazyServiceAttributeWithInterfaceProxiesUnionType()
    {
        $container = new ContainerBuilder();
        $container->register('impl', FinalLazyProxyImplementation::class);
        $container->setAlias(LazyProxyTestInterface::class, 'impl');
        $container->setAlias(AInterface::class, 'impl');
        $container->register('foo', LazyServiceAttributeWithInterfaceOnUnionTypeAutowiring::class)->setAutowired(true);

        (new AutowirePass())->process($container);
        (new ResolveLazyProxyPass())->process($container);

        $definition = $container->getDefinition((string) $container->getDefinition('foo')->getArgument(0)->getValues()[2]);

        $this->assertTrue($definition->isLazy());
        $this->assertSame([['interface' => LazyProxyTestInterface::class]], $definition->getTag('proxy'));
    }

    public function testLazyServiceAttributeWithInterfaceProxiesWholeIntersectionType()
    {
        $container = new ContainerBuilder();
        $container->register('impl', FinalLazyProxyImplementation::class);
        $container->setAlias(LazyProxyTestInterface::class, 'impl');
        $container->setAlias(AInterface::class, 'impl');
        $container->register('foo', LazyServiceAttributeWithInterfaceOnIntersectionTypeAutowiring::class)->setAutowired(true);

        (new AutowirePass())->process($container);
        (new ResolveLazyProxyPass())->process($container);

        $definition = $container->getDefinition((string) $container->getDefinition('foo')->getArgument(0)->getValues()[2]);

        $this->assertTrue($definition->isLazy());
        $this->assertSame([['interface' => AInterface::class], ['interface' => LazyProxyTestInterface::class]], $definition->getTag('proxy'));
    }

    public function testLazyNotCompatibleWithAutowire()
    {
        $container = new ContainerBuilder();
        $container->register('a', A::class)->setAutowired(true);
        $container->register('foo', LazyAutowireServiceAttributesAutowiring::class)->setAutowired(true);

        try {
            (new AutowirePass())->process($container);
        } catch (AutowiringFailedException $e) {
            $this->assertSame('Using both attributes #[Lazy] and #[Autowire] on an argument is not allowed; use the "lazy" parameter of #[Autowire] instead.', $e->getMessage());
        }
    }

    public function testLazyAutowireServiceAttributeOnUntypedArgument()
    {
        $container = new ContainerBuilder();
        $container->register('a', A::class);
        $container->register('foo', LazyAutowireServiceAttributeOnUntypedArgument::class)->setAutowired(true);

        $this->expectException(AutowiringFailedException::class);
        $this->expectExceptionMessage('Cannot use #[Autowire] with option "lazy: true" on untyped argument "$a" for service "foo"; set the option to the interface(s) that should be proxied instead.');

        (new AutowirePass())->process($container);
    }

    public function testAutowireAttributeWithEnvVar()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireAttributeEnv::class)->setAutowired(true);

        (new AutowirePass())->process($container);

        $definition = $container->getDefinition('foo');

        $this->assertSame('%env(bool:ENABLED)%', $container->resolveEnvPlaceholders($definition->getArguments()[0]));
        $this->assertSame('%env(default::OPTIONAL)%', $container->resolveEnvPlaceholders($definition->getArguments()[1]));
        $this->assertSame('%env(default::UNTYPED)%', $container->resolveEnvPlaceholders($definition->getArguments()[2]));
    }

    public function testSameInlineServiceFailsForSeveralServices()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireInlineMissingArguments::class)
            ->setAutowired(true);

        $container->register('bar', AutowireInlineMissingArguments::class)
            ->setAutowired(true);

        (new AutowirePass(false))->process($container);

        $message = 'Cannot autowire service "%s": argument "$foo" of method "'.AutowireInlineAttributesBar::class.'::__construct()" references class "'.Foo::class.'" but no such service exists.';
        $this->assertSame([\sprintf($message, 'foo')], $container->getDefinition('foo')->getErrors());
        $this->assertSame([\sprintf($message, 'bar')], $container->getDefinition('bar')->getErrors());
    }

    public function testLazyProxyForInterfaceWithFinalImplementation()
    {
        $container = new ContainerBuilder();
        $container->register('final_impl', FinalLazyProxyImplementation::class);
        $container->setAlias(LazyProxyTestInterface::class, 'final_impl');

        $container->register(LazyProxyInterfaceConsumer::class)
            ->setAutoconfigured(true)
            ->setAutowired(true)
            ->setPublic(true);

        $container->compile();

        $service = $container->get(LazyProxyInterfaceConsumer::class);
        $this->assertInstanceOf(LazyProxyInterfaceConsumer::class, $service);

        // Trigger lazy load
        $dep = $service->getDep()->getSelf();
        $this->assertInstanceOf(FinalLazyProxyImplementation::class, $dep);
    }

    public function testLazyProxyWithClassInheritance()
    {
        $container = new ContainerBuilder();
        $container->register(BaseLazyProxyClass::class, ExtendedLazyProxyClass::class);

        $container->register(LazyProxyInheritanceConsumer::class)
            ->setAutoconfigured(true)
            ->setAutowired(true)
            ->setPublic(true);

        $container->compile();

        $service = $container->get(LazyProxyInheritanceConsumer::class);
        $this->assertInstanceOf(LazyProxyInheritanceConsumer::class, $service);

        // Trigger lazy load
        $dep = $service->getDependency()->getSelf();
        $this->assertInstanceOf(ExtendedLazyProxyClass::class, $dep);
    }

    public function testLazyProxyForDecoratedService()
    {
        $container = new ContainerBuilder();

        $container->register('some_service', SomeServiceClass::class)
            ->setPublic(true);

        $container->register('some_service.decorated', DecoratedSomeServiceClass::class)
            ->setDecoratedService('some_service')
            ->addArgument(new Reference('.inner'));

        $container->register(LazyDecoratedServiceConsumer::class)
            ->setAutowired(true)
            ->setPublic(true);

        $container->setAlias(SomeServiceInterface::class, 'some_service');

        $container->compile();

        $service = $container->get(LazyDecoratedServiceConsumer::class);
        $this->assertInstanceOf(LazyDecoratedServiceConsumer::class, $service);

        $result = $service->getValue();
        $this->assertSame('decorated:original', $result);
    }
}

class IntersectionClassesWithCollisionTarget
{
    public function __construct(#[Target('collision')] CollisionInterface&AnotherInterface $argument)
    {
    }
}

class IntersectionClassesWithSnakeCaseArgument
{
    public function __construct(CollisionInterface&AnotherInterface $my_collision)
    {
    }
}

class UnionClassesWithCollisionTarget
{
    public function __construct(#[Target('collision')] CollisionInterface|AnotherInterface $argument)
    {
    }
}

class UnionClassesWithSnakeCaseArgument
{
    public function __construct(CollisionInterface|AnotherInterface $my_collision)
    {
    }
}

class CollisionAndAnother implements CollisionInterface, AnotherInterface
{
}
