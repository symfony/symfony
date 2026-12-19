<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Removes the signing of "cache.default_marshaller" when no secret is configured.
 *
 * The signing key is derived from the "kernel.secret" parameter, which is defined by
 * FrameworkBundle only. Without it, the marshaller doesn't sign values.
 *
 * @internal
 */
class RemoveDefaultMarshallerSigningPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('.cache.default_marshaller.signing_key')) {
            return;
        }

        if ($container->hasParameter('kernel.secret') && !\in_array($container->getParameter('kernel.secret'), ['', null], true)) {
            return;
        }

        $container->removeDefinition('.cache.default_marshaller.signing_key');
        $container->removeDefinition('.cache.default_marshaller.signing');
    }
}
