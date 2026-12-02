<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
class RemoteEventPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('remote_event.messenger.handler')) {
            return;
        }

        $parameterBag = $container->getParameterBag();
        $consumersByName = [];

        foreach ($container->findTaggedServiceIds('remote_event.consumer', true) as $serviceId => $tags) {
            $seen = [];
            foreach ($tags as $attributes) {
                $name = $parameterBag->resolveValue($attributes['consumer'] ?? $serviceId);

                // a service tagged twice for the same name must still consume the event only once
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;

                $priority = (int) $parameterBag->resolveValue($attributes['priority'] ?? 0);
                $consumersByName[$name][] = [$priority, new Reference($serviceId)];
            }
        }

        $consumers = [];
        foreach ($consumersByName as $name => $entries) {
            // usort() is stable, so consumers sharing a priority keep their registration order
            usort($entries, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
            $references = array_column($entries, 1);
            $consumers[$name] = 1 === \count($references) ? $references[0] : new IteratorArgument($references);
        }

        $container->getDefinition('remote_event.messenger.handler')
            ->replaceArgument(0, ServiceLocatorTagPass::register($container, $consumers));
    }
}
