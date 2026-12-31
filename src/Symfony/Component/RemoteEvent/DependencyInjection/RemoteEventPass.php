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
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
class RemoteEventPass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('remote_event.messenger.handler')) {
            return;
        }

        $parameterBag = $container->getParameterBag();
        $taggedServices = $container->findTaggedServiceIds('remote_event.consumer', true);
        $serviceIds = array_keys($taggedServices);
        $serviceIdsByName = [];

        foreach ($taggedServices as $serviceId => $tags) {
            // resolving the names one service at a time keeps the services that share a name
            $names = $this->findAndSortTaggedServices(new TaggedIteratorArgument('remote_event.consumer', 'consumer', true), $container, array_diff($serviceIds, [$serviceId]));

            foreach ($names as $name => $reference) {
                $attributes = array_find($tags, static fn ($tag) => isset($tag['consumer']) && (string) $name === (string) $parameterBag->resolveValue($tag['consumer']))
                    ?? array_find($tags, static fn ($tag) => !isset($tag['consumer']))
                    ?? [];

                // a temporary tag per name, to sort the consumers of that name only
                $container->getDefinition($serviceId)->addTag('remote_event.consumer.'.$name, $attributes);
                $serviceIdsByName[$name][] = $serviceId;
            }
        }

        $consumers = [];
        foreach ($serviceIdsByName as $name => $ids) {
            $references = $this->findAndSortTaggedServices(new TaggedIteratorArgument('remote_event.consumer.'.$name), $container);
            $consumers[$name] = 1 === \count($references) ? $references[0] : new IteratorArgument($references);

            foreach ($ids as $id) {
                $container->getDefinition($id)->clearTag('remote_event.consumer.'.$name);
            }
        }

        $container->getDefinition('remote_event.messenger.handler')
            ->replaceArgument(0, ServiceLocatorTagPass::register($container, $consumers));
    }
}
