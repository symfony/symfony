<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ArgumentResolver\ArgumentResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\BuiltinTypeValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\DefaultValueResolver;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\ValueResolver;
use Symfony\Component\Console\DependencyInjection\ConsoleArgumentValueResolverPass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Stopwatch\Stopwatch;

class ConsoleArgumentValueResolverPassTest extends TestCase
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

        $definition = new Definition(ArgumentResolver::class, [[], null]);
        $container = new ContainerBuilder();
        $container->setDefinition('console.argument_resolver', $definition);

        foreach ($services as $id => [$tag]) {
            $container->register($id)->addTag('console.argument_value_resolver', $tag);
        }

        $container->setParameter('kernel.debug', false);

        (new ConsoleArgumentValueResolverPass())->process($container);
        $this->assertEquals($expected, $definition->getArgument(0)->getValues());

        $this->assertFalse($container->hasDefinition('.debug.console.value_resolver.n1'));
        $this->assertFalse($container->hasDefinition('.debug.console.value_resolver.n2'));
        $this->assertFalse($container->hasDefinition('.debug.console.value_resolver.n3'));
    }

    public function testInDebugWithStopWatchDefinition()
    {
        $services = [
            'n3' => [[]],
            'n1' => [['priority' => 200]],
            'n2' => [['priority' => 100]],
        ];

        $expected = [
            new Reference('.debug.console.value_resolver.n1'),
            new Reference('.debug.console.value_resolver.n2'),
            new Reference('.debug.console.value_resolver.n3'),
        ];

        $definition = new Definition(ArgumentResolver::class, [[], null]);
        $container = new ContainerBuilder();
        $container->register('debug.stopwatch', Stopwatch::class);
        $container->setDefinition('console.argument_resolver', $definition);

        foreach ($services as $id => [$tag]) {
            $container->register($id)->addTag('console.argument_value_resolver', $tag);
        }

        $container->setParameter('kernel.debug', true);

        (new ConsoleArgumentValueResolverPass())->process($container);
        $this->assertEquals($expected, $definition->getArgument(0)->getValues());

        $this->assertTrue($container->hasDefinition('.debug.console.value_resolver.n1'));
        $this->assertTrue($container->hasDefinition('.debug.console.value_resolver.n2'));
        $this->assertTrue($container->hasDefinition('.debug.console.value_resolver.n3'));

        $this->assertTrue($container->hasDefinition('n1'));
        $this->assertTrue($container->hasDefinition('n2'));
        $this->assertTrue($container->hasDefinition('n3'));
    }

    public function testInDebugDisabledResolverIsSkipped()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->register('debug.stopwatch', Stopwatch::class);
        $container->register('console.argument_resolver', ArgumentResolver::class)->setArguments([[], null])->setPublic(true);
        $container->register('builtin', BuiltinTypeValueResolver::class)->addTag('console.argument_value_resolver', ['priority' => 100]);
        $container->register('default', DefaultValueResolver::class)->addTag('console.argument_value_resolver', ['priority' => -100]);
        $container->addCompilerPass(new ConsoleArgumentValueResolverPass());
        $container->compile();

        $input = new ArrayInput(['foo' => 'resolved'], new InputDefinition([new InputArgument('foo')]));

        $arguments = $container->get('console.argument_resolver')->getArguments($input, static fn (#[Argument, ValueResolver(BuiltinTypeValueResolver::class, disabled: true)] string $foo = 'default'): string => $foo);

        $this->assertSame(['default'], $arguments);
    }
}
