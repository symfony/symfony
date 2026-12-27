<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Drops the services that the container cannot wire, because what they depend on is missing.
 *
 * @internal
 */
class RemoveMissingDependenciesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        // FrameworkBundle aliases "error_renderer" to the default renderer; the serializer-aware one
        // wins when it is available. That used to be a matter of load order inside a single extension,
        // which no longer decides anything now that the two live in different ones.
        // Any other "error_renderer" comes from the app or from another bundle and has to be kept.
        if ($container->hasAlias('error_renderer.serializer') && (!$container->has('error_renderer') || $container->hasAlias('error_renderer') && 'error_renderer.default' === (string) $container->getAlias('error_renderer'))) {
            $container->setAlias('error_renderer', 'error_renderer.serializer');
        }

        if (!$container->has('property_accessor')) {
            // an alias carries no tag of its own, so it cannot say what it needs
            $container->removeAlias('serializer.property_accessor');
        }
    }
}
