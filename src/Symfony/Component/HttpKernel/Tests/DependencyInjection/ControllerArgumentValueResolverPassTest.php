<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DateTimeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\QueryParameterValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
use Symfony\Component\HttpKernel\DependencyInjection\ControllerArgumentValueResolverPass;
use Symfony\Component\Stopwatch\Stopwatch;

class ControllerArgumentValueResolverPassTest extends TestCase
{
    public function testServicesAreOrderedAccordingToPriority()
    {
        $services = [
            'n3' => [[]],
            'n1' => [['priority' => 200]],
            'n2' => [['priority' => 100]],
        ];

        $expected = [
            new Reference('n1'),
            new Reference('n2'),
            new Reference('n3'),
        ];

        $definition = new Definition(ArgumentResolver::class, [null, []]);
        $container = new ContainerBuilder();
        $container->setDefinition('argument_resolver', $definition);

        foreach ($services as $id => [$tag]) {
            $container->register($id)->addTag('controller.argument_value_resolver', $tag);
        }

        $container->setParameter('kernel.debug', false);

        (new ControllerArgumentValueResolverPass())->process($container);
        $this->assertEquals($expected, $definition->getArgument(1)->getValues());

        $this->assertFalse($container->hasDefinition('n1.traceable'));
        $this->assertFalse($container->hasDefinition('n2.traceable'));
        $this->assertFalse($container->hasDefinition('n3.traceable'));
    }

    public function testInDebugWithStopWatchDefinition()
    {
        $services = [
            'n3' => [[]],
            'n1' => [['priority' => 200]],
            'n2' => [['priority' => 100]],
        ];

        $expected = [
            new Reference('.debug.value_resolver.n1'),
            new Reference('.debug.value_resolver.n2'),
            new Reference('.debug.value_resolver.n3'),
        ];

        $definition = new Definition(ArgumentResolver::class, [null, []]);
        $container = new ContainerBuilder();
        $container->register('debug.stopwatch', Stopwatch::class);
        $container->setDefinition('argument_resolver', $definition);

        foreach ($services as $id => [$tag]) {
            $container->register($id)->addTag('controller.argument_value_resolver', $tag);
        }

        $container->setParameter('kernel.debug', true);

        (new ControllerArgumentValueResolverPass())->process($container);
        $this->assertEquals($expected, $definition->getArgument(1)->getValues());

        $this->assertTrue($container->hasDefinition('.debug.value_resolver.n1'));
        $this->assertTrue($container->hasDefinition('.debug.value_resolver.n2'));
        $this->assertTrue($container->hasDefinition('.debug.value_resolver.n3'));

        $this->assertTrue($container->hasDefinition('n1'));
        $this->assertTrue($container->hasDefinition('n2'));
        $this->assertTrue($container->hasDefinition('n3'));
    }

    public function testInDebugPinnedSourceResolverKeepsTheResolverChain()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->register('debug.stopwatch', Stopwatch::class);
        $container->register('argument_resolver', ArgumentResolver::class)->setArguments([null, []])->setPublic(true);
        $container->register('query', QueryParameterValueResolver::class)->addTag('controller.targeted_value_resolver', ['name' => QueryParameterValueResolver::class]);
        $container->register('date_time', DateTimeValueResolver::class)->addTag('controller.argument_value_resolver');
        $container->register('attribute', RequestAttributeValueResolver::class)->addTag('controller.argument_value_resolver');
        $container->addCompilerPass(new ControllerArgumentValueResolverPass());
        $container->compile();

        $arguments = $container->get('argument_resolver')->getArguments(Request::create('/?from=2026-01-15'), static fn (#[MapQueryParameter] \DateTimeImmutable $from): \DateTimeImmutable => $from);

        $this->assertSame('2026-01-15', $arguments[0]->format('Y-m-d'));
    }

    public function testInDebugWithouStopWatchDefinition()
    {
        $expected = [new Reference('n1')];

        $definition = new Definition(ArgumentResolver::class, [null, []]);
        $container = new ContainerBuilder();
        $container->register('n1')->addTag('controller.argument_value_resolver');
        $container->setDefinition('argument_resolver', $definition);

        $container->setParameter('kernel.debug', true);

        (new ControllerArgumentValueResolverPass())->process($container);
        $this->assertEquals($expected, $definition->getArgument(1)->getValues());

        $this->assertFalse($container->hasDefinition('debug.n1'));
        $this->assertTrue($container->hasDefinition('n1'));
    }

    public function testReturningEmptyArrayWhenNoService()
    {
        $definition = new Definition(ArgumentResolver::class, [null, []]);
        $container = new ContainerBuilder();
        $container->setDefinition('argument_resolver', $definition);

        $container->setParameter('kernel.debug', false);

        (new ControllerArgumentValueResolverPass())->process($container);
        $this->assertEquals([], $definition->getArgument(1)->getValues());
    }

    public function testNoArgumentResolver()
    {
        $container = new ContainerBuilder();

        (new ControllerArgumentValueResolverPass())->process($container);

        $this->assertFalse($container->hasDefinition('argument_resolver'));
    }

    public function testInDebugDisabledResolverIsSkipped()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->register('debug.stopwatch', Stopwatch::class);
        $container->register('argument_resolver', ArgumentResolver::class)->setArguments([null, []])->setPublic(true);
        $container->register('attribute', RequestAttributeValueResolver::class)->addTag('controller.argument_value_resolver', ['priority' => 100]);
        $container->register('default', DefaultValueResolver::class)->addTag('controller.argument_value_resolver', ['priority' => -100]);
        $container->addCompilerPass(new ControllerArgumentValueResolverPass());
        $container->compile();

        $request = Request::create('/');
        $request->attributes->set('foo', 2);

        $arguments = $container->get('argument_resolver')->getArguments($request, static fn (#[ValueResolver(RequestAttributeValueResolver::class, disabled: true)] int $foo = 1): int => $foo);

        $this->assertSame([1], $arguments);
    }
}
