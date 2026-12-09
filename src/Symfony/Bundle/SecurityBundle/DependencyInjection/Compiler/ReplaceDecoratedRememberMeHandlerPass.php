<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DependencyInjection\Compiler;

use Symfony\Bundle\SecurityBundle\RememberMe\DecoratedRememberMeHandler;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Security\Http\RememberMe\AbstractRememberMeHandler;

/**
 * Replaces the DecoratedRememberMeHandler services with the real definition.
 *
 * @author Wouter de Jong <wouter@wouterj.nl>
 *
 * @internal
 */
final class ReplaceDecoratedRememberMeHandlerPass implements CompilerPassInterface
{
    private const HANDLER_TAG = 'security.remember_me_handler';

    /**
     * {@inheritdoc}
     */
    public function process(ContainerBuilder $container): void
    {
        $handledFirewalls = [];
        foreach ($container->findTaggedServiceIds(self::HANDLER_TAG) as $definitionId => $rememberMeHandlerTags) {
            $definition = $container->findDefinition($definitionId);
            if (DecoratedRememberMeHandler::class !== $definition->getClass()) {
                continue;
            }

            // get the actual custom remember me handler definition (passed to the decorator)
            $realRememberMeHandler = $container->findDefinition((string) $definition->getArgument(0));
            if (null === $realRememberMeHandler) {
                throw new \LogicException(sprintf('Invalid service definition for custom remember me handler; no service found with ID "%s".', (string) $definition->getArgument(0)));
            }

            foreach ($rememberMeHandlerTags as $rememberMeHandlerTag) {
                // some custom handlers may be used on multiple firewalls in the same application
                if (\in_array($rememberMeHandlerTag['firewall'], $handledFirewalls, true)) {
                    continue;
                }

                $rememberMeHandler = clone $realRememberMeHandler;
                $rememberMeHandler->addTag(self::HANDLER_TAG, $rememberMeHandlerTag);
                $this->addFirewallOptions($container, $rememberMeHandler, $definition->getArguments()[1] ?? []);
                $container->setDefinition('security.authenticator.remember_me_handler.'.$rememberMeHandlerTag['firewall'], $rememberMeHandler);

                $handledFirewalls[] = $rememberMeHandlerTag['firewall'];
            }
        }
    }

    /**
     * Passes the options of the firewall to handlers that extend AbstractRememberMeHandler.
     *
     * The options set on the service definition, or as the default value of the parameter, win.
     */
    private function addFirewallOptions(ContainerBuilder $container, Definition $definition, array $firewallOptions): void
    {
        if (!$firewallOptions || $definition->getFactory() || !($class = $definition->getClass()) || !($r = $container->getReflectionClass($class, false)) || !$r->isSubclassOf(AbstractRememberMeHandler::class) || !($constructor = $r->getConstructor())) {
            return;
        }

        $arguments = $definition->getArguments();

        foreach ($constructor->getParameters() as $i => $parameter) {
            if ('options' !== $parameter->name) {
                continue;
            }

            if (\array_key_exists('$options', $arguments)) {
                $key = '$options';
            } elseif (\array_key_exists($i, $arguments)) {
                $key = $i;
            } elseif (array_filter(array_keys($arguments), 'is_string')) {
                // autowiring switches to named arguments when it skips a default value
                $key = 'options';
            } elseif (\count($arguments) === $i) {
                $key = $i;
            } else {
                return;
            }

            $options = $arguments[$key] ?? ($parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : []);

            if (\is_array($options)) {
                $definition->setArgument($key, $options + $firewallOptions);
            }

            return;
        }
    }
}
