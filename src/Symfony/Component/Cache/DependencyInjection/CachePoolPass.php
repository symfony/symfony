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

use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\ParameterNormalizer;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 */
class CachePoolPass implements CompilerPassInterface
{
    private const ADAPTERS_WITHOUT_PROVIDER = [ApcuAdapter::class, ArrayAdapter::class, FilesystemAdapter::class, FilesystemTagAwareAdapter::class, NullAdapter::class, PhpFilesAdapter::class];

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition('.cache.configured_pools')) {
            $appServices = $container->hasDefinition('.cache.app_services') ? $container->getDefinition('.cache.app_services')->getArgument(0) : [];

            foreach ($container->getDefinition('.cache.configured_pools')->getArgument(0) as $id => $definition) {
                if (!\in_array($id, $appServices, true)) {
                    $container->setDefinition($id, $definition);
                }
            }
            $container->removeDefinition('.cache.configured_pools');
        }
        $container->removeDefinition('.cache.app_services');

        if ($container->hasParameter('cache.prefix.seed')) {
            $seed = $container->getParameterBag()->resolveValue($container->getParameter('cache.prefix.seed'));
        } else {
            $seed = '_'.$container->getParameter('kernel.project_dir');
            $seed .= '.'.$container->getParameter('kernel.container_class');
        }

        $needsMessageHandler = false;
        $allPools = [];
        $clearers = [];
        $tagAwarePools = [];
        $attributes = [
            'provider',
            'name',
            'namespace',
            'default_lifetime',
            'early_expiration_message_bus',
            'reset',
            'pruneable',
        ];
        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $tags) {
            $adapter = $pool = $container->getDefinition($id);
            if ($pool->isAbstract()) {
                continue;
            }
            $class = $adapter->getClass();
            $factory = $adapter->getFactory();
            $providers = $adapter->getArguments();
            while ($adapter instanceof ChildDefinition) {
                $adapter = $container->findDefinition($adapter->getParent());
                $class = $class ?: $adapter->getClass();
                $factory = $factory ?: $adapter->getFactory();
                $providers += $adapter->getArguments();
                if ($t = $adapter->getTag('cache.pool')) {
                    $tags[0] += $t[0];
                }
            }
            $name = $tags[0]['name'] ?? $id;
            if (!isset($tags[0]['namespace'])) {
                $namespaceSeed = $seed;
                if (null !== $class) {
                    $namespaceSeed .= '.'.$class;
                }

                $tags[0]['namespace'] = $this->getNamespace($namespaceSeed, $name);
            }
            if (isset($tags[0]['clearer'])) {
                $clearer = $tags[0]['clearer'];
                while ($container->hasAlias($clearer)) {
                    $clearer = (string) $container->getAlias($clearer);
                }
            } else {
                $clearer = null;
            }
            $marshallerServiceId = $tags[0]['marshaller'] ?? null;
            unset($tags[0]['clearer'], $tags[0]['name'], $tags[0]['marshaller']);

            // count the env vars of ignored attributes, so that the dumper doesn't report them as unused
            if (\in_array($class, self::ADAPTERS_WITHOUT_PROVIDER, true) || [AbstractAdapter::class, 'createSystemCache'] === $factory) {
                $container->resolveEnvPlaceholders($tags[0]['provider'] ?? null);
                unset($tags[0]['provider']);
            }
            if (NullAdapter::class === $class) {
                $container->resolveEnvPlaceholders($tags[0]['default_lifetime'] ?? null);
                unset($tags[0]['default_lifetime']);
            }

            if (isset($tags[0]['provider'])) {
                $tags[0]['provider'] = new Reference(static::getServiceProvider($container, $tags[0]['provider']));
            }

            $pruneable = $tags[0]['pruneable'] ?? $container->getReflectionClass($class, false)?->implementsInterface(PruneableInterface::class) ?? false;

            if (ChainAdapter::class === $class) {
                $adapters = [];
                foreach ($providers['index_0'] ?? $providers[0] as $provider => $adapter) {
                    if ($adapter instanceof ChildDefinition) {
                        $chainedPool = clone $adapter;
                    } else {
                        // a parent chain lists its adapters as references
                        $chainedPool = $adapter = new ChildDefinition((string) $adapter);
                    }

                    $chainedTags = [\is_int($provider) ? [] : ['provider' => $provider]];
                    $chainedClass = '';

                    while ($adapter instanceof ChildDefinition) {
                        $adapter = $container->findDefinition($adapter->getParent());
                        $chainedClass = $chainedClass ?: $adapter->getClass();
                        if ($t = $adapter->getTag('cache.pool')) {
                            $chainedTags[0] += $t[0];
                        }
                    }

                    if (ChainAdapter::class === $chainedClass) {
                        throw new InvalidArgumentException(\sprintf('Invalid service "%s": chain of adapters cannot reference another chain, found "%s".', $id, $chainedPool->getParent()));
                    }

                    $i = 0;

                    if (isset($chainedTags[0]['provider']) && !\in_array($chainedClass, self::ADAPTERS_WITHOUT_PROVIDER, true)) {
                        $chainedPool->replaceArgument($i++, new Reference(static::getServiceProvider($container, $chainedTags[0]['provider'])));
                    }

                    if (isset($tags[0]['namespace']) && !\in_array($adapter->getClass(), [ArrayAdapter::class, NullAdapter::class], true)) {
                        $chainedPool->replaceArgument($i++, $tags[0]['namespace']);
                    }

                    if (isset($tags[0]['default_lifetime']) && NullAdapter::class !== $chainedClass) {
                        $defaultLifetime = $tags[0]['default_lifetime'];

                        if (!is_numeric($defaultLifetime)) {
                            $defaultLifetime = (new Definition('int', [$defaultLifetime]))
                                ->setFactory([ParameterNormalizer::class, 'normalizeDuration']);
                        }

                        $chainedPool->replaceArgument($i++, $defaultLifetime);
                    }

                    if (null !== $marshallerServiceId) {
                        if (null !== $marshallerIndex = $this->findDefaultMarshallerArgumentIndex($adapter)) {
                            $chainedPool->replaceArgument($marshallerIndex, new Reference($marshallerServiceId));
                        } elseif (!\in_array($chainedClass, [ArrayAdapter::class, NullAdapter::class], true)) {
                            throw new InvalidArgumentException(\sprintf('The "marshaller" attribute of the "cache.pool" tag for service "%s" is not supported by chained adapter "%s".', $id, $chainedClass));
                        }
                    }

                    if ($tags[0]['reset'] ?? false) {
                        $this->addResetTag($chainedPool, $chainedTags[0]['reset'] ?? null);
                    }

                    $container->setDefinition($chainedId = '.'.$id.'.chained.'.\count($adapters), $chainedPool->setPublic(false)->setShared($pool->isShared()));
                    $adapters[] = new Reference($chainedId);
                }

                $pool->replaceArgument(0, $adapters);
                unset($tags[0]['provider'], $tags[0]['namespace']);
                $i = 1;
            } else {
                $i = 0;
            }

            foreach ($attributes as $attr) {
                if (!isset($tags[0][$attr])) {
                    // no-op
                } elseif ('reset' === $attr) {
                    $this->addResetTag($pool, $tags[0][$attr]);
                } elseif ('early_expiration_message_bus' === $attr) {
                    $needsMessageHandler = true;
                    $pool->addMethodCall('setCallbackWrapper', [(new Definition(EarlyExpirationDispatcher::class))
                        ->addArgument(new Reference($tags[0]['early_expiration_message_bus']))
                        ->addArgument(new Reference('reverse_container'))
                        ->addArgument((new Definition('callable'))
                            ->setFactory([new Reference($id), 'setCallbackWrapper'])
                            ->addArgument(null)
                        ),
                    ]);
                    $pool->addTag('container.reversible');
                } elseif ('pruneable' === $attr) {
                    // no-op
                } elseif ('namespace' !== $attr || !\in_array($class, [ArrayAdapter::class, NullAdapter::class, TagAwareAdapter::class], true)) {
                    $argument = $tags[0][$attr];

                    if ('default_lifetime' === $attr && !is_numeric($argument)) {
                        $argument = (new Definition('int', [$argument]))
                            ->setFactory([ParameterNormalizer::class, 'normalizeDuration']);
                    }

                    $pool->replaceArgument($i++, $argument);
                }
                unset($tags[0][$attr]);
            }

            if (null !== $marshallerServiceId && ChainAdapter::class !== $class) {
                if (null === $marshallerIndex = $this->findDefaultMarshallerArgumentIndex($adapter)) {
                    throw new InvalidArgumentException(\sprintf('The "marshaller" attribute of the "cache.pool" tag for service "%s" is not supported by adapter "%s"; its service definition must wire "cache.default_marshaller" as one of its arguments.', $id, $class));
                }
                $pool->replaceArgument($marshallerIndex, new Reference($marshallerServiceId));
            }

            if (!empty($tags[0])) {
                throw new InvalidArgumentException(\sprintf('Invalid "cache.pool" tag for service "%s": accepted attributes are "clearer", "provider", "name", "namespace", "default_lifetime", "early_expiration_message_bus", "reset", "pruneable" and "marshaller", found "%s".', $id, implode('", "', array_keys($tags[0]))));
            }

            if (null !== $clearer) {
                $clearers[$clearer][$name] = new Reference($id, $container::IGNORE_ON_UNINITIALIZED_REFERENCE);
            }

            $poolTags = $pool->getTags();
            $poolTags['cache.pool'][0]['pruneable'] ??= $pruneable;
            $pool->setTags($poolTags);

            $allPools[$name] = new Reference($id, $container::IGNORE_ON_UNINITIALIZED_REFERENCE);

            if (is_subclass_of($class, TagAwareAdapterInterface::class) && is_subclass_of($class, TagAwareCacheInterface::class)) {
                $tagAwarePools[$id] = true;
            }
        }

        $this->unwrapTagAwarePools($container, $tagAwarePools);

        if (!$needsMessageHandler) {
            $container->removeDefinition('cache.early_expiration_handler');
        }

        $notAliasedCacheClearerId = 'cache.global_clearer';
        while ($container->hasAlias($notAliasedCacheClearerId)) {
            $notAliasedCacheClearerId = (string) $container->getAlias($notAliasedCacheClearerId);
        }
        if ($container->hasDefinition($notAliasedCacheClearerId)) {
            $clearers[$notAliasedCacheClearerId] = $allPools;
        }

        foreach ($clearers as $id => $pools) {
            $clearer = $container->getDefinition($id);
            if ($clearer instanceof ChildDefinition) {
                $clearer->replaceArgument(0, $pools);
            } else {
                $clearer->setArgument(0, $pools);
            }
            $clearer->addTag('cache.pool.clearer');
        }

        $allPoolsKeys = array_keys($allPools);

        if ($container->hasDefinition('console.command.cache_pool_list')) {
            $container->getDefinition('console.command.cache_pool_list')->replaceArgument(0, $allPoolsKeys);
        }

        if ($container->hasDefinition('console.command.cache_pool_clear')) {
            $container->getDefinition('console.command.cache_pool_clear')->addArgument($allPoolsKeys);
        }

        if ($container->hasDefinition('console.command.cache_pool_delete')) {
            $container->getDefinition('console.command.cache_pool_delete')->addArgument($allPoolsKeys);
        }
    }

    private function addResetTag(Definition $definition, mixed $method): void
    {
        if ('reset' === $method) {
            $definition->addTag('kernel.reset', ['method' => 'reset', 'on_shutdown' => 'flag']);
        } elseif ($method) {
            $definition->addTag('kernel.reset', ['method' => $method]);
        }
    }

    private function getNamespace(string $seed, string $id): string
    {
        return substr(str_replace('/', '-', base64_encode(hash('xxh128', $id.$seed, true))), 0, 10);
    }

    /**
     * @internal
     */
    public static function getServiceProvider(ContainerBuilder $container, string $name): string
    {
        $container->resolveEnvPlaceholders($name, null, $usedEnvs);

        if ($usedEnvs || preg_match('#^[a-z]++:#', $name)) {
            $dsn = $name;

            if (!$container->hasDefinition($name = '.cache_connection.'.ContainerBuilder::hash($dsn))) {
                $definition = new Definition(AbstractAdapter::class);
                $definition->setFactory([AbstractAdapter::class, 'createConnection']);
                $definition->setArguments([$dsn, ['lazy' => true]]);
                $container->setDefinition($name, $definition);
            }
        }

        return $name;
    }

    private function findDefaultMarshallerArgumentIndex(Definition $definition): int|string|null
    {
        foreach ($definition->getArguments() as $index => $argument) {
            if ($argument instanceof Reference && 'cache.default_marshaller' === (string) $argument) {
                return \is_int($index) ? $index : (str_starts_with($index, 'index_') ? (int) substr($index, 6) : $index);
            }
        }

        return null;
    }

    /**
     * Pools that support tags natively must not be wrapped in a TagAwareAdapter: they'd read the tag versions it generates as tags.
     *
     * @param array<string, true> $tagAwarePools
     */
    private function unwrapTagAwarePools(ContainerBuilder $container, array $tagAwarePools): void
    {
        foreach ($container->findTaggedServiceIds('cache.taggable') as $id => $tags) {
            $wrapper = $container->getDefinition($id);
            $pool = $wrapper->getArguments()[0] ?? null;

            if (TagAwareAdapter::class !== $wrapper->getClass() || !$pool instanceof Reference) {
                continue;
            }

            $poolId = (string) $pool;
            while ($container->hasAlias($poolId)) {
                $poolId = (string) $container->getAlias($poolId);
            }

            if ($poolId === $id || !isset($tagAwarePools[$poolId])) {
                continue;
            }

            $poolDefinition = $container->getDefinition($poolId);
            if (!$poolDefinition->hasTag('cache.taggable')) {
                $poolDefinition->addTag('cache.taggable', $tags[0]);
            }
            $container->setAlias($id, new Alias($poolId, $wrapper->isPublic()));
        }
    }
}
