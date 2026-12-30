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
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveAutowireInlineAttributesPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveNamedArgumentsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;

require_once __DIR__.'/../Fixtures/includes/autowiring_classes.php';

class ResolveAutowireInlineAttributesPassTest extends TestCase
{
    public function testAttribute()
    {
        $container = new ContainerBuilder();
        $container->register(Foo::class, Foo::class)
            ->setAutowired(true);

        $container->register('autowire_inline1', AutowireInlineAttributes1::class)
            ->setAutowired(true);

        $container->register('autowire_inline2', AutowireInlineAttributes2::class)
            ->setArgument(1, 234)
            ->setAutowired(true);

        $container->register('autowire_inline3', AutowireInlineAttributes3::class)
            ->setAutowired(true);

        (new ResolveAutowireInlineAttributesPass())->process($container);
        (new ResolveChildDefinitionsPass())->process($container);
        (new ResolveNamedArgumentsPass())->process($container);
        (new AutowirePass())->process($container);

        $a = $container->get('autowire_inline1');
        self::assertInstanceOf(AutowireInlineAttributes1::class, $a);

        $a = $container->get('autowire_inline2');
        self::assertInstanceOf(AutowireInlineAttributes2::class, $a);

        $a = $container->get('autowire_inline3');
        self::assertInstanceOf(AutowireInlineAttributes2::class, $a->inlined);
        self::assertSame(345, $a->inlined->bar);
    }

    public function testChildDefinition()
    {
        $container = new ContainerBuilder();

        $container->setDefinition('autowire_inline1', (new ChildDefinition('parent'))->setClass(AutowireInlineAttributes1::class))
            ->setAutowired(true);

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $this->assertSame(['$inlined'], array_keys($container->getDefinition('autowire_inline1')->getArguments()));
    }

    public function testNestedAttribute()
    {
        $container = new ContainerBuilder();

        $container->register('nested_autowire_inline', NestedAutowireInlineAttribute::class)
            ->setAutowired(true);

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $this->assertEquals([new Reference('.autowire_inline.nested_autowire_inline.1')], $container->getDefinition('nested_autowire_inline')->getArguments());
        $this->assertSame(AutowireInlineAttributesBar::class, $container->getDefinition('.autowire_inline.nested_autowire_inline.1')->getClass());

        $this->assertEquals([new Reference('.autowire_inline.nested_autowire_inline.2'), 'testString'], $container->getDefinition('.autowire_inline.nested_autowire_inline.1')->getArguments());
        $this->assertSame(Foo::class, $container->getDefinition('.autowire_inline.nested_autowire_inline.2')->getClass());
    }

    public function testNestedDefinitionDoesNotShareInlineServicesWithItsParent()
    {
        $container = new ContainerBuilder();

        $container->register(Foo::class, Foo::class)
            ->setAutowired(true);

        $container->register('parent', AutowireInlineAttributes1::class)
            ->setAutowired(true)
            ->setProperty('nested', (new Definition(NestedAutowireInlineAttribute::class))->setAutowired(true));

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $parent = $container->getDefinition('parent');
        $nested = $parent->getProperties()['nested'];

        $this->assertNotEquals($parent->getArguments(), $nested->getArguments());
        $this->assertSame(['$someString', '$foo'], array_keys($container->getDefinition($parent->getArgument(0))->getArguments()));
        $this->assertSame([0, 1], array_keys($container->getDefinition($nested->getArgument(0))->getArguments()));
    }

    public function testNestedDefinitionInNonAutowiredService()
    {
        $container = new ContainerBuilder();

        $container->register('parent', \ArrayObject::class)
            ->setArguments([[(new Definition(AutowireInlineAttributes1::class))->setAutowired(true)]]);

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $this->assertEquals([new Reference('.autowire_inline.parent.1')], $container->getDefinition('parent')->getArgument(0)[0]->getArguments());
    }

    #[DataProvider('provideCircularReferences')]
    public function testCircularReference(string $class, array $path)
    {
        $container = new ContainerBuilder();

        $container->register('foo', $class)
            ->setAutowired(true);

        $this->expectExceptionObject(new ServiceCircularReferenceException('foo', $path));

        (new ResolveAutowireInlineAttributesPass())->process($container);
    }

    public static function provideCircularReferences(): iterable
    {
        yield 'self' => [
            AutowireInlineSelfReference::class,
            [
                AutowireInlineSelfReference::class.'::__construct($inlined)',
                AutowireInlineSelfReference::class.'::__construct($inlined)',
            ],
        ];

        yield 'indirect' => [
            AutowireInlineCircularReference1::class,
            [
                AutowireInlineCircularReference1::class.'::__construct($inlined2)',
                AutowireInlineCircularReference2::class.'::__construct($inlined1)',
                AutowireInlineCircularReference1::class.'::__construct($inlined2)',
            ],
        ];
    }

    public function testCircularReferenceInChildOfNonAutowiredParent()
    {
        $container = new ContainerBuilder();

        $container->register('parent', AutowireInlineSelfReference::class)
            ->setAbstract(true);

        $container->setDefinition('child', new ChildDefinition('parent'))
            ->setAutowired(true);

        $this->expectExceptionObject(new ServiceCircularReferenceException('child', [
            AutowireInlineSelfReference::class.'::__construct($inlined)',
            AutowireInlineSelfReference::class.'::__construct($inlined)',
        ]));

        $container->compile();
    }

    public function testFiniteRecursion()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireInlineFiniteRecursion::class)
            ->setAutowired(true);

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $this->assertInstanceOf(AutowireInlineFiniteRecursion::class, $inlined = $container->get('foo')->inlined->inlined);
        $this->assertNull($inlined->inlined);
    }

    public function testRepeatedMethodCall()
    {
        $container = new ContainerBuilder();

        $container->register('foo', AutowireInlineMethodArgument::class)
            ->setAutowired(true)
            ->addMethodCall('add')
            ->addMethodCall('add');

        (new ResolveAutowireInlineAttributesPass())->process($container);

        $this->assertEquals([
            ['add', [new Reference('.autowire_inline.foo.1')]],
            ['add', [new Reference('.autowire_inline.foo.2')]],
        ], $container->getDefinition('foo')->getMethodCalls());
    }
}
