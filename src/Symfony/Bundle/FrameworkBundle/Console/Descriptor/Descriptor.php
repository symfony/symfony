<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Console\Descriptor;

use Symfony\Component\Config\Resource\ClassExistenceResource;
use Symfony\Component\Console\Descriptor\DescriptorInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceReferenceGraphEdge;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
abstract class Descriptor implements DescriptorInterface
{
    /**
     * The env vars that Symfony reads itself, outside the container, and that apps set in their .env files.
     */
    private const ENV_VARS_READ_OUTSIDE_THE_CONTAINER = [
        // the runtime and the kernel
        'APP_ENV', 'APP_DEBUG', 'APP_RUNTIME', 'APP_RUNTIME_OPTIONS', 'APP_CACHE_DIR', 'APP_BUILD_DIR', 'APP_SHARE_DIR', 'APP_LOG_DIR',
        // the console, the error handler and the dumper
        'SHELL_VERBOSITY', 'SYMFONY_IDE', 'VAR_DUMPER_FORMAT', 'VAR_DUMPER_SERVER',
        // the tests
        'KERNEL_CLASS', 'SYMFONY_DEPRECATIONS_HELPER', 'SYMFONY_HTTP_RECORDER',
    ];

    protected OutputInterface $output;

    public function describe(OutputInterface $output, mixed $object, array $options = []): void
    {
        $this->output = $output;

        if ($object instanceof ContainerBuilder) {
            (new AnalyzeServiceReferencesPass(false, false))->process($object);
        }

        $deprecatedParameters = [];
        if ($object instanceof ContainerBuilder && isset($options['parameter']) && ($parameterBag = $object->getParameterBag()) instanceof ParameterBag) {
            $deprecatedParameters = $parameterBag->allDeprecated();
        }

        match (true) {
            $object instanceof RouteCollection => $this->describeRouteCollection($this->sortRouteCollection($this->filterRoutesByHttpMethod($object, $options['method'] ?? ''), $options['sort'] ?? null), $options),
            $object instanceof Route => $this->describeRoute($object, $options),
            $object instanceof ParameterBag => $this->describeContainerParameters($object, $options),
            $object instanceof ContainerBuilder && !empty($options['env-vars']) => $this->describeContainerEnvVars($this->getContainerEnvVars($object), $options),
            $object instanceof ContainerBuilder && isset($options['group_by']) && 'tags' === $options['group_by'] => $this->describeContainerTags($object, $options),
            $object instanceof ContainerBuilder && isset($options['id']) => $this->describeContainerService($this->resolveServiceDefinition($object, $options['id']), $options, $object),
            $object instanceof ContainerBuilder && isset($options['parameter']) => $this->describeContainerParameter($this->getParameterValue($object, $options['parameter'], $options['resolve_env'] ?? false), $deprecatedParameters[$options['parameter']] ?? null, $options),
            $object instanceof ContainerBuilder && isset($options['deprecations']) => $this->describeContainerDeprecations($object, $options),
            $object instanceof ContainerBuilder => $this->describeContainerServices($object, $options),
            $object instanceof Definition => $this->describeContainerDefinition($object, $options),
            $object instanceof Alias => $this->describeContainerAlias($object, $options),
            $object instanceof EventDispatcherInterface => $this->describeEventDispatcherListeners($object, $options),
            \is_callable($object) => $this->describeCallable($object, $options),
            default => throw new \InvalidArgumentException(\sprintf('Object of type "%s" is not describable.', get_debug_type($object))),
        };

        if ($object instanceof ContainerBuilder) {
            $object->getCompiler()->getServiceReferenceGraph()->clear();
        }
    }

    protected function getOutput(): OutputInterface
    {
        return $this->output;
    }

    protected function write(string $content, bool $decorated = false): void
    {
        $this->output->write($content, false, $decorated ? OutputInterface::OUTPUT_NORMAL : OutputInterface::OUTPUT_RAW);
    }

    abstract protected function describeRouteCollection(RouteCollection $routes, array $options = []): void;

    abstract protected function describeRoute(Route $route, array $options = []): void;

    abstract protected function describeContainerParameters(ParameterBag $parameters, array $options = []): void;

    abstract protected function describeContainerTags(ContainerBuilder $container, array $options = []): void;

    /**
     * Describes a container service by its name.
     *
     * Common options are:
     * * name: name of described service
     *
     * @param Definition|Alias|object $service
     */
    abstract protected function describeContainerService(object $service, array $options = [], ?ContainerBuilder $container = null): void;

    /**
     * Describes container services.
     *
     * Common options are:
     * * tag: filters described services by given tag
     */
    abstract protected function describeContainerServices(ContainerBuilder $container, array $options = []): void;

    abstract protected function describeContainerDeprecations(ContainerBuilder $container, array $options = []): void;

    abstract protected function describeContainerDefinition(Definition $definition, array $options = [], ?ContainerBuilder $container = null): void;

    abstract protected function describeContainerAlias(Alias $alias, array $options = [], ?ContainerBuilder $container = null): void;

    abstract protected function describeContainerParameter(mixed $parameter, ?array $deprecation, array $options = []): void;

    abstract protected function describeContainerEnvVars(array $envs, array $options = []): void;

    /**
     * Describes event dispatcher listeners.
     *
     * Common options are:
     * * name: name of listened event
     */
    abstract protected function describeEventDispatcherListeners(EventDispatcherInterface $eventDispatcher, array $options = []): void;

    abstract protected function describeCallable(mixed $callable, array $options = []): void;

    protected function formatValue(mixed $value): string
    {
        if ($value instanceof \UnitEnum) {
            return ltrim(var_export($value, true), '\\');
        }

        if (\is_object($value)) {
            return \sprintf('object(%s)', $value::class);
        }

        if (\is_string($value)) {
            return $value;
        }

        return preg_replace("/\n\s*/s", '', var_export($value, true));
    }

    protected function formatParameter(mixed $value): string
    {
        if ($value instanceof \UnitEnum) {
            return ltrim(var_export($value, true), '\\');
        }

        // Recursively search for enum values, so we can replace it
        // before json_encode (which will not display anything for \UnitEnum otherwise)
        if (\is_array($value)) {
            array_walk_recursive($value, static function (&$value) {
                if ($value instanceof \UnitEnum) {
                    $value = ltrim(var_export($value, true), '\\');
                }
            });
        }

        if (\is_bool($value) || \is_array($value) || (null === $value)) {
            $jsonString = json_encode($value);

            if (preg_match('/^(.{60})./us', $jsonString, $matches)) {
                return $matches[1].'...';
            }

            return $jsonString;
        }

        return (string) $value;
    }

    protected function resolveServiceDefinition(ContainerBuilder $container, string $serviceId): mixed
    {
        if ($container->hasDefinition($serviceId)) {
            return $container->getDefinition($serviceId);
        }

        // Some service IDs don't have a Definition, they're aliases
        if ($container->hasAlias($serviceId)) {
            return $container->getAlias($serviceId);
        }

        if ('service_container' === $serviceId) {
            return (new Definition(ContainerInterface::class))->setPublic(true)->setSynthetic(true);
        }

        // the service has been injected in some special way, just return the service
        return $container->get($serviceId);
    }

    protected function findDefinitionsByTag(ContainerBuilder $container, bool $showHidden): array
    {
        $definitions = [];
        $tags = $container->findTags();
        asort($tags);

        foreach ($tags as $tag) {
            foreach ($container->findTaggedServiceIds($tag) as $serviceId => $attributes) {
                $definition = $this->resolveServiceDefinition($container, $serviceId);

                if ($showHidden xor '.' === ($serviceId[0] ?? null)) {
                    continue;
                }

                if (!isset($definitions[$tag])) {
                    $definitions[$tag] = [];
                }

                $definitions[$tag][$serviceId] = $definition;
            }
        }

        return $definitions;
    }

    protected function sortParameters(ParameterBag $parameters): array
    {
        $parameters = $parameters->all();
        ksort($parameters);

        return $parameters;
    }

    protected function sortServiceIds(array $serviceIds): array
    {
        asort($serviceIds);

        return $serviceIds;
    }

    protected function sortTaggedServicesByPriority(array $services): array
    {
        $maxPriority = [];
        foreach ($services as $service => $tags) {
            $maxPriority[$service] = \PHP_INT_MIN;
            foreach ($tags as $tag) {
                $currentPriority = $tag['priority'] ?? 0;
                if ($maxPriority[$service] < $currentPriority) {
                    $maxPriority[$service] = $currentPriority;
                }
            }
        }
        uasort($maxPriority, static fn ($a, $b) => $b <=> $a);

        return array_keys($maxPriority);
    }

    protected function sortTagsByPriority(array $tags): array
    {
        $sortedTags = [];
        foreach ($tags as $tagName => $tag) {
            $sortedTags[$tagName] = $this->sortByPriority($tag);
        }

        return $sortedTags;
    }

    protected function resolvePriorityServiceTags(ContainerBuilder $container, Definition $definition, ?string $tagName = null): array
    {
        $tags = null !== $tagName ? $definition->getTag($tagName) : $definition->getTags();

        if (!$r = $container->getReflectionClass($definition->getClass(), false)) {
            return $tags;
        }

        $priority = null;
        if ($r->hasMethod('getDefaultPriority')) {
            $rm = $r->getMethod('getDefaultPriority');
            if ($rm->isPublic() && $rm->isStatic() && !$rm->isAbstract() && \is_int($defaultPriority = $rm->invoke(null))) {
                $priority = $defaultPriority;
            }
        } elseif ($definition->isAutoconfigured() && !$definition->hasTag('container.ignore_attributes')) {
            $priority = ($r->getAttributes(AsTaggedItem::class)[0] ?? null)?->newInstance()->priority;
        }

        if (!$priority) {
            return $tags;
        }

        if (null !== $tagName) {
            foreach ($tags as &$tag) {
                $tag['priority'] ??= $priority;
            }
        } else {
            foreach ($tags as &$tagConfigs) {
                foreach ($tagConfigs as &$tag) {
                    $tag['priority'] ??= $priority;
                }
            }
        }

        return $tags;
    }

    protected function sortByPriority(array $tag): array
    {
        usort($tag, static fn ($a, $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));

        return $tag;
    }

    /**
     * @return array<string, string[]>
     */
    protected function getReverseAliases(RouteCollection $routes): array
    {
        $reverseAliases = [];
        foreach ($routes->getAliases() as $name => $alias) {
            $reverseAliases[$alias->getId()][] = $name;
        }

        return $reverseAliases;
    }

    public static function getClassDescription(string $class, ?string &$resolvedClass = null): string
    {
        $resolvedClass = $class;
        try {
            $resource = new ClassExistenceResource($class, false);

            // isFresh() will explode ONLY if a parent class/trait does not exist
            $resource->isFresh(0);

            $r = new \ReflectionClass($class);
            $resolvedClass = $r->name;

            if ($docComment = $r->getDocComment()) {
                $docComment = preg_split('#\n\s*\*\s*[\n@]#', substr($docComment, 3, -2), 2)[0];
                $docComment = preg_replace_callback('#\{@(?:see|link)\s++([^\s}]++)\s*+([^}]*)\}#', static fn ($m) => rtrim($m[2]) ?: $m[1], $docComment);

                if (str_starts_with(ltrim($docComment), '@')) {
                    return '';
                }

                return trim(preg_replace('#\s*\n\s*\*\s*#', ' ', $docComment));
            }
        } catch (\ReflectionException) {
        }

        return '';
    }

    private function getContainerEnvVars(ContainerBuilder $container): array
    {
        if (!$container->hasParameter('.debug.container.env_vars')) {
            return [];
        }

        // a chain ending on the separator, as in "not:default:kernel.runtime_mode.web:", reads a
        // container parameter rather than the environment, so it has no name to report
        $envVars = array_values(array_filter($container->getParameter('.debug.container.env_vars'), static fn (string $env): bool => '' !== self::splitEnvName($env)[0]));

        $used = [];
        foreach ($envVars as $env) {
            $used[self::splitEnvName($env)[0]] = true;
        }

        // variables declared in .env that the container never references: they are the point of
        // the listing, and the compiler knows nothing about them
        foreach ($this->getDotenvVars() as $name) {
            if (!isset($used[$name])) {
                $envVars[] = $name;
            }
        }

        foreach (self::ENV_VARS_READ_OUTSIDE_THE_CONTAINER as $name) {
            $used[$name] = true;
        }

        $inlined = $container->hasParameter('.debug.container.inlined_env_vars') ? array_flip($container->getParameter('.debug.container.inlined_env_vars')) : [];

        $bag = $container->getParameterBag();
        $getDefaultParameter = fn (string $name) => parent::get($name);
        $getDefaultParameter = $getDefaultParameter->bindTo($bag, $bag::class);

        $getEnvReflection = new \ReflectionMethod($container, 'getEnv');

        $envs = [];

        foreach ($envVars as $env) {
            [$name, $processor] = self::splitEnvName($env);
            $defaultValue = ($hasDefault = $container->hasParameter("env($name)")) ? $getDefaultParameter("env($name)") : null;
            if (false === ($runtimeValue = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name))) {
                $runtimeValue = null;
            }
            $processedValue = ($hasRuntime = null !== $runtimeValue) || $hasDefault ? $getEnvReflection->invoke($container, $env) : null;

            $envs["$name$processor"] = [
                'name' => $name,
                'processor' => $processor,
                'default_available' => $hasDefault,
                'default_value' => $defaultValue,
                'runtime_available' => $hasRuntime,
                'runtime_value' => $runtimeValue,
                'processed_value' => $processedValue,
                'used' => isset($used[$name]),
                'inlined' => isset($inlined[$env]),
            ];
        }
        ksort($envs);

        return array_values($envs);
    }

    /**
     * @return array{string, string} the variable name and the processor chain applied to it
     */
    private static function splitEnvName(string $env): array
    {
        if (false === $i = strrpos($env, ':')) {
            return [$env, 'string'];
        }

        return [substr($env, $i + 1), substr($env, 0, $i)];
    }

    /**
     * @return list<string>
     */
    private function getDotenvVars(): array
    {
        return array_filter(explode(',', $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? ''));
    }

    protected function getServiceEdges(ContainerBuilder $container, string $serviceId): array
    {
        try {
            return array_values(array_unique(\array_map(
                static fn (ServiceReferenceGraphEdge $edge) => $edge->getSourceNode()->getId(),
                $container->getCompiler()->getServiceReferenceGraph()->getNode($serviceId)->getInEdges()
            )));
        } catch (InvalidArgumentException $exception) {
            return [];
        }
    }

    /**
     * @return array<array{id: string, class: ?string, priority: int}>
     */
    protected function getDecorationStack(ContainerBuilder $container, string $id): array
    {
        $stack = [];

        while ($container->hasDefinition($id) || $container->hasAlias($id)) {
            // resolve Alias and continue
            if ($container->hasAlias($id)) {
                $id = (string) $container->getAlias($id);
                continue;
            }

            $definition = $container->getDefinition($id);
            $class = $definition->getClass();
            $priority = $definition->decorationPriority ?? 0;

            $stack[] = ['id' => $id, 'class' => $class, 'priority' => $priority];

            if (!$nextId = $definition->innerServiceId) {
                break;
            }

            $id = $nextId;
        }

        return $stack;
    }

    private function filterRoutesByHttpMethod(RouteCollection $routes, string $method): RouteCollection
    {
        if (!$method) {
            return $routes;
        }
        $filteredRoutes = clone $routes;

        foreach ($filteredRoutes as $routeName => $route) {
            if ($route->getMethods() && !\in_array($method, $route->getMethods(), true)) {
                $filteredRoutes->remove($routeName);
            }
        }

        return $filteredRoutes;
    }

    private function sortRouteCollection(RouteCollection $routes, ?string $sort): RouteCollection
    {
        if (null === $sort) {
            return $routes;
        }

        $sort = strtolower($sort);
        $routesArray = $routes->all();

        $getSortValue = match ($sort) {
            'name' => static fn (string $name, Route $route) => strtolower($name),
            'path' => static fn (string $name, Route $route) => strtolower($route->getPath()),
            'method' => static fn (string $name, Route $route) => $route->getMethods() ? strtolower(implode('|', $route->getMethods())) : '',
            'scheme' => static fn (string $name, Route $route) => $route->getSchemes() ? strtolower(implode('|', $route->getSchemes())) : '',
            'host' => static fn (string $name, Route $route) => strtolower($route->getHost()),
            default => throw new \InvalidArgumentException(\sprintf('The sort column "%s" is not supported.', $sort)),
        };

        $sortValues = [];
        foreach ($routesArray as $name => $route) {
            $sortValues[$name] = $getSortValue($name, $route);
        }
        asort($sortValues);

        $sortedRoutes = new RouteCollection();
        foreach (array_keys($sortValues) as $name) {
            $sortedRoutes->add($name, $routesArray[$name]);
        }

        foreach ($routes->getAliases() as $aliasName => $alias) {
            $newAlias = $sortedRoutes->addAlias($aliasName, $alias->getId());
            if ($alias->isDeprecated()) {
                $deprecation = $alias->getDeprecation($aliasName);
                $newAlias->setDeprecated($deprecation['package'], $deprecation['version'], str_replace($aliasName, '%alias_id%', $deprecation['message']));
            }
        }

        return $sortedRoutes;
    }

    private function getParameterValue(ContainerBuilder $container, string $name, bool $resolveEnv): mixed
    {
        $value = $container->getParameter($name);

        if (!$resolveEnv) {
            return $container->resolveEnvPlaceholders($value);
        }

        // resolveEnvPlaceholders() reads and returns escaped values, while the parameters of the debug container are unescaped
        $bag = $container->getParameterBag();

        return $bag->unescapeValue($container->resolveEnvPlaceholders($bag->escapeValue($value), true));
    }
}
