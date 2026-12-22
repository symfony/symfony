<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Loader;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\Config\Resource\ReflectionClassResource;
use Symfony\Component\Routing\Attribute\DeprecatedAlias;
use Symfony\Component\Routing\Attribute\RedirectFrom;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Controller\RedirectController;
use Symfony\Component\Routing\Exception\InvalidArgumentException;
use Symfony\Component\Routing\Exception\LogicException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * AttributeClassLoader loads routing information from a PHP class and its methods.
 *
 * You need to define an implementation for the configureRoute() method. Most of the
 * time, this method should define some PHP callable to be called for the route
 * (a controller in MVC speak).
 *
 * The #[Route] attribute can be set on the class (for global parameters),
 * and on each method.
 *
 * The #[Route] attribute main value is the route path. The attribute also
 * recognizes several parameters: requirements, options, defaults, schemes,
 * methods, host, and name. The name parameter is mandatory.
 * Here is an example of how you should be able to use it:
 *
 *     #[Route('/Blog')]
 *     class Blog
 *     {
 *         #[Route('/', name: 'blog_index')]
 *         public function index()
 *         {
 *         }
 *         #[Route('/{id}', name: 'blog_post', requirements: ["id" => '\d+'])]
 *         public function show()
 *         {
 *         }
 *     }
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Alexander M. Turek <me@derrabus.de>
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
abstract class AttributeClassLoader implements LoaderInterface
{
    private const ROUTE_PLACEHOLDER = '#\{!?route[}<?:]#';
    private const LOCALE_PLACEHOLDER = '#\{!?_locale[}<?:]#';

    private string $routeAttributeClass = RouteAttribute::class;
    protected int $defaultRouteIndex = 0;

    public function __construct(
        protected readonly ?string $env = null,
    ) {
    }

    /**
     * Sets the attribute class to read route properties from.
     */
    public function setRouteAttributeClass(string $class): void
    {
        $this->routeAttributeClass = $class;
    }

    /**
     * @throws \InvalidArgumentException When route can't be parsed
     */
    public function load(mixed $class, ?string $type = null): RouteCollection
    {
        if (!class_exists($class)) {
            throw new \InvalidArgumentException(\sprintf('Class "%s" does not exist.', $class));
        }

        $class = new \ReflectionClass($class);
        if ($class->isAbstract()) {
            throw new \InvalidArgumentException(\sprintf('Attributes from class "%s" cannot be read as it is abstract.', $class->getName()));
        }

        $globals = $this->getGlobals($class);
        $collection = new RouteCollection();
        $collection->addResource(new ReflectionClassResource($class));
        if ($globals['env'] && !\in_array($this->env, $globals['env'], true)) {
            return $collection;
        }
        $fqcnAlias = false;
        $redirectRoutes = [];

        if (!$class->hasMethod('__invoke')) {
            foreach ($this->getAttributes($class) as $attr) {
                if ($attr->aliases) {
                    throw new InvalidArgumentException(\sprintf('Route aliases cannot be used on non-invokable class "%s".', $class->getName()));
                }
            }
        }

        foreach ($class->getMethods() as $method) {
            $this->defaultRouteIndex = 0;
            $routesBefore = $collection->all();
            $routeNamesBefore = array_keys($routesBefore);
            foreach ($this->getAttributes($method) as $attr) {
                $this->addRoute($collection, $attr, $globals, $class, $method);
                if ('__invoke' === $method->name && $collection->all() !== $routesBefore) {
                    $fqcnAlias = true;
                }
            }

            if (1 === $collection->count() - \count($routeNamesBefore)) {
                $newRouteName = current(array_diff(array_keys($collection->all()), $routeNamesBefore));
                if ($newRouteName !== $aliasName = \sprintf('%s::%s', $class->name, $method->name)) {
                    $collection->addAlias($aliasName, $newRouteName);
                }
            }

            $this->addRedirectRoutes($redirectRoutes, $collection, $routesBefore, $method, $globals['name']);
        }
        if (0 === $collection->count() && $class->hasMethod('__invoke')) {
            $globals = $this->resetGlobals();
            foreach ($this->getAttributes($class) as $attr) {
                $this->addRoute($collection, $attr, $globals, $class, $class->getMethod('__invoke'));
                $fqcnAlias = true;
            }

            $this->addRedirectRoutes($redirectRoutes, $collection, [], $class, $globals['name']);
        } elseif ($class->getAttributes(RedirectFrom::class)) {
            throw new InvalidArgumentException(\sprintf('The #[RedirectFrom] attribute of class "%s" must be moved to the method that defines the route to redirect to.', $class->name));
        }
        if ($fqcnAlias && 1 === $collection->count() - \count($redirectRoutes)) {
            $invokeRouteName = key(array_diff_key($collection->all(), array_flip(array_column($redirectRoutes, 0))));
            if ($invokeRouteName !== $class->name) {
                $collection->addAlias($class->name, $invokeRouteName);
            }

            if ($invokeRouteName !== $aliasName = \sprintf('%s::__invoke', $class->name)) {
                $collection->addAlias($aliasName, $invokeRouteName);
            }
        }

        foreach ($redirectRoutes as [$name, $route, $context]) {
            self::checkRedirectName($collection, $name, $context, $route);
        }

        return $collection;
    }

    /**
     * @param RouteAttribute $attr or an object that exposes a similar interface
     */
    protected function addRoute(RouteCollection $collection, object $attr, array $globals, \ReflectionClass $class, \ReflectionMethod $method): void
    {
        if ($attr->envs && !\in_array($this->env, $attr->envs, true)) {
            return;
        }

        $name = $attr->name ?? $this->getDefaultRouteName($class, $method);
        $name = $globals['name'].$name;

        $requirements = $attr->requirements;

        foreach ($requirements as $placeholder => $requirement) {
            if (\is_int($placeholder)) {
                throw new \InvalidArgumentException(\sprintf('A placeholder name must be a string (%d given). Did you forget to specify the placeholder key for the requirement "%s" of route "%s" in "%s::%s()"?', $placeholder, $requirement, $name, $class->getName(), $method->getName()));
            }
        }

        if (\is_array($globals['requirements']['_query'] ?? null) && \is_array($requirements['_query'] ?? null)) {
            $requirements['_query'] = array_replace($globals['requirements']['_query'], $requirements['_query']);
        }

        $defaults = array_replace($globals['defaults'], $attr->defaults);
        $requirements = array_replace($globals['requirements'], $requirements);
        $options = array_replace($globals['options'], $attr->options);
        $schemes = array_unique(array_merge($globals['schemes'], $attr->schemes));
        $methods = array_unique(array_merge($globals['methods'], $attr->methods));

        $host = $attr->host ?? $globals['host'];
        $condition = $attr->condition ?? $globals['condition'];
        $priority = $attr->priority ?? $globals['priority'];

        $path = $attr->path;
        $prefix = $globals['localized_paths'] ?: $globals['path'];
        $paths = [];

        if (\is_array($path)) {
            if (!\is_array($prefix)) {
                foreach ($path as $locale => $localePath) {
                    $paths[$locale] = $prefix.$localePath;
                }
            } elseif ($missing = array_diff_key($prefix, $path)) {
                throw new \LogicException(\sprintf('Route to "%s" is missing paths for locale(s) "%s".', $class->name.'::'.$method->name, implode('", "', array_keys($missing))));
            } else {
                foreach ($path as $locale => $localePath) {
                    if (!isset($prefix[$locale])) {
                        throw new \LogicException(\sprintf('Route to "%s" with locale "%s" is missing a corresponding prefix in class "%s".', $method->name, $locale, $class->name));
                    }

                    $paths[$locale] = $prefix[$locale].$localePath;
                }
            }
        } elseif (\is_array($prefix)) {
            foreach ($prefix as $locale => $localePrefix) {
                $paths[$locale] = $localePrefix.$path;
            }
        } else {
            $paths[] = $prefix.$path;
        }

        foreach ($method->getParameters() as $param) {
            if (isset($defaults[$param->name]) || !$param->isDefaultValueAvailable()) {
                continue;
            }
            foreach ($paths as $locale => $path) {
                if (preg_match(\sprintf('/\{(?|([^\}:<]++):%s(?:\.[^\}<]++)?|(%1$s))(?:<.*?>)?\}/', preg_quote($param->name)), $path, $matches)) {
                    if (\is_scalar($defaultValue = $param->getDefaultValue()) || null === $defaultValue) {
                        $defaults[$matches[1]] = $defaultValue;
                    } elseif ($defaultValue instanceof \BackedEnum) {
                        $defaults[$matches[1]] = $defaultValue->value;
                    }
                    break;
                }
            }
        }

        foreach ($paths as $locale => $path) {
            $route = $this->createRoute($path, $defaults, $requirements, $options, $host, $schemes, $methods, $condition);
            $this->configureRoute($route, $class, $method, $attr);
            if (0 !== $locale) {
                $route->setDefault('_locale', $locale);
                $route->setRequirement('_locale', preg_quote($locale));
                $route->setDefault('_canonical_route', $name);
                $collection->add($name.'.'.$locale, $route, $priority);
            } else {
                $collection->add($name, $route, $priority);
            }
        }

        foreach ($attr->aliases as $aliasAttribute) {
            $aliasName = $aliasAttribute instanceof DeprecatedAlias ? $aliasAttribute->aliasName : $aliasAttribute;

            foreach (array_keys($paths) as $locale) {
                $suffix = 0 !== $locale ? '.'.$locale : '';
                $alias = $collection->addAlias($aliasName.$suffix, $name.$suffix);

                if ($aliasAttribute instanceof DeprecatedAlias) {
                    $alias->setDeprecated(
                        $aliasAttribute->package,
                        $aliasAttribute->version,
                        $aliasAttribute->message
                    );
                }
            }
        }
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return \is_string($resource) && preg_match('/^(?:\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+$/', $resource) && (!$type || 'attribute' === $type);
    }

    public function setResolver(LoaderResolverInterface $resolver): void
    {
    }

    public function getResolver(): LoaderResolverInterface
    {
        throw new LogicException(\sprintf('The "%s()" method must not be called.', __METHOD__));
    }

    /**
     * Gets the default route name for a class method.
     */
    protected function getDefaultRouteName(\ReflectionClass $class, \ReflectionMethod $method): string
    {
        $name = str_replace('\\', '_', $class->name).'_'.$method->name;
        $name = \function_exists('mb_strtolower') && preg_match('//u', $name) ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if ($this->defaultRouteIndex > 0) {
            $name .= '_'.$this->defaultRouteIndex;
        }
        ++$this->defaultRouteIndex;

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getGlobals(\ReflectionClass $class): array
    {
        $globals = $this->resetGlobals();

        if ($attribute = $class->getAttributes($this->routeAttributeClass, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null) {
            $attr = $attribute->newInstance();

            if (null !== $attr->name) {
                $globals['name'] = $attr->name;
            }

            if (\is_string($attr->path)) {
                $globals['path'] = $attr->path;
                $globals['localized_paths'] = [];
            } else {
                $globals['localized_paths'] = $attr->path ?? [];
            }

            if (null !== $attr->requirements) {
                $globals['requirements'] = $attr->requirements;
            }

            if (null !== $attr->options) {
                $globals['options'] = $attr->options;
            }

            if (null !== $attr->defaults) {
                $globals['defaults'] = $attr->defaults;
            }

            if (null !== $attr->schemes) {
                $globals['schemes'] = $attr->schemes;
            }

            if (null !== $attr->methods) {
                $globals['methods'] = $attr->methods;
            }

            if (null !== $attr->host) {
                $globals['host'] = $attr->host;
            }

            if (null !== $attr->condition) {
                $globals['condition'] = $attr->condition;
            }

            $globals['priority'] = $attr->priority ?? 0;
            $globals['env'] = $attr->envs;

            foreach ($globals['requirements'] as $placeholder => $requirement) {
                if (\is_int($placeholder)) {
                    throw new \InvalidArgumentException(\sprintf('A placeholder name must be a string (%d given). Did you forget to specify the placeholder key for the requirement "%s" in "%s"?', $placeholder, $requirement, $class->getName()));
                }
            }
        }

        return $globals;
    }

    private function resetGlobals(): array
    {
        return [
            'path' => null,
            'localized_paths' => [],
            'requirements' => [],
            'options' => [],
            'defaults' => [],
            'schemes' => [],
            'methods' => [],
            'host' => '',
            'condition' => '',
            'name' => '',
            'priority' => 0,
            'env' => null,
        ];
    }

    protected function createRoute(string $path, array $defaults, array $requirements, array $options, ?string $host, array $schemes, array $methods, ?string $condition): Route
    {
        return new Route($path, $defaults, $requirements, $options, $host, $schemes, $methods, $condition);
    }

    /**
     * @param RouteAttribute $attr or an object that exposes a similar interface
     */
    abstract protected function configureRoute(Route $route, \ReflectionClass $class, \ReflectionMethod $method, object $attr): void;

    /**
     * @return iterable<int, RouteAttribute>
     */
    private function getAttributes(\ReflectionClass|\ReflectionMethod $reflection): iterable
    {
        foreach ($reflection->getAttributes($this->routeAttributeClass, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            yield $attribute->newInstance();
        }
    }

    /**
     * @param list<array{string, Route, string}> $redirectRoutes The redirect routes added right after their route, with their name and context
     * @param array<string, Route>               $routesBefore   The routes added before the ones of the class or method
     */
    private function addRedirectRoutes(array &$redirectRoutes, RouteCollection $collection, array $routesBefore, \ReflectionClass|\ReflectionMethod $reflection, string $namePrefix): void
    {
        if (!$attributes = $reflection->getAttributes(RedirectFrom::class)) {
            return;
        }

        $context = $reflection instanceof \ReflectionMethod ? $reflection->class.'::'.$reflection->name.'()' : $reflection->name;

        if (1 !== \count($reflection->getAttributes($this->routeAttributeClass, \ReflectionAttribute::IS_INSTANCEOF))) {
            throw new InvalidArgumentException(\sprintf('The #[RedirectFrom] attribute requires a single #[Route] attribute on "%s".', $context));
        }

        $redirects = [];
        foreach ($attributes as $attribute) {
            $redirects[] = $redirect = $attribute->newInstance();

            if (preg_match(self::ROUTE_PLACEHOLDER, $redirect->path)) {
                throw new InvalidArgumentException(\sprintf('The path "%s" of the #[RedirectFrom] attribute on "%s" must not contain a "{route}" placeholder.', $redirect->path, $context));
            }
        }

        $targets = [];
        $priority = 0;
        foreach ($collection->all() as $name => $route) {
            if ($route !== ($routesBefore[$name] ?? null)) {
                $targets[$route->getDefault('_canonical_route') ?? $name][] = $route;
                $priority = $collection->getPriority($name) ?? 0;
            }
        }

        if (!$targets) {
            return;
        }
        $target = (string) key($targets);
        $targetRoutes = current($targets);
        $targetRoute = array_find($targetRoutes, static fn (Route $route) => null === $route->getDefault('_canonical_route')) ?? $targetRoutes[0];

        if (preg_match(self::ROUTE_PLACEHOLDER, $targetRoute->getHost())) {
            throw new InvalidArgumentException(\sprintf('The #[RedirectFrom] attribute on "%s" cannot redirect to a route whose host "%s" contains a "{route}" placeholder.', $context, $targetRoute->getHost()));
        }

        $targetVariables = self::getVariables($targetRoute->getHost().$targetRoute->getPath());
        $queryRequirements = Route::getQueryRequirements($targetRoute->getRequirements());
        $targetHasLocale = \in_array('_locale', $targetVariables, true) || isset($queryRequirements['_locale']);
        $hasPathWithoutLocale = null === $targetRoute->getDefault('_canonical_route');
        $isLocalized = array_any($targetRoutes, static fn (Route $route) => null !== $route->getDefault('_canonical_route'));

        $requirements = [];

        if (!$hasPathWithoutLocale) {
            $requirements['_locale'] = implode('|', array_map(static fn (Route $route) => $route->getRequirement('_locale'), $targetRoutes));
        }

        $variableDefaults = self::filterVariables($targetRoute->getDefaults(), $targetRoute);

        $index = 0;
        foreach ($redirects as $redirect) {
            if (null !== $redirect->name) {
                $name = $namePrefix.$redirect->name;
            } else {
                $name = $target.'_redirect'.($index ? '_'.$index : '');
                ++$index;
            }

            $ignoredAttributes = !$targetHasLocale && (preg_match(self::LOCALE_PLACEHOLDER, $redirect->path) ? $hasPathWithoutLocale : $isLocalized && $redirect->keepQueryParams) ? ['_locale'] : [];

            $defaults = ['_controller' => RedirectController::class.'::redirectAction', 'route' => $target] + array_filter([
                'permanent' => $redirect->permanent,
                'ignoreAttributes' => true === $redirect->ignoreAttributes ? true : array_unique([...($redirect->ignoreAttributes ?: []), ...$ignoredAttributes]),
                'keepRequestMethod' => $redirect->keepRequestMethod,
                'keepQueryParams' => $redirect->keepQueryParams,
            ]) + array_intersect_key($targetRoute->getDefaults(), ['_firewall' => true, '_stateless' => true]);

            $route = (clone $targetRoute)->setDefaults($defaults)->addRequirements($requirements)->setOption('redirect_from', true)->setPath($redirect->path);

            if ($variables = array_intersect(self::getVariables($route->getPath()), self::getVariables($route->getHost()))) {
                throw new InvalidArgumentException(\sprintf('The path "%s" of the #[RedirectFrom] attribute on "%s" must not contain the "{%s}" placeholder of the host "%s" of its route.', $redirect->path, $context, current($variables), $route->getHost()));
            }

            // a placeholder of the path gives its value to the query parameter of the same name, unless the route has a variable of that name
            $pathRequirements = array_intersect_key($queryRequirements, array_flip(array_diff(self::getVariables($route->getPath()), $targetVariables)));

            if (!$redirect->keepQueryParams && $missing = array_diff_key($queryRequirements, $pathRequirements)) {
                throw new InvalidArgumentException(\sprintf('The #[RedirectFrom] attribute on "%s" must set "keepQueryParams" to true, as its route requires query parameters ("%s").', $context, implode('", "', array_keys($missing))));
            }

            if ($pathRequirements) {
                $movedKeys = array_map(static fn ($parameter) => '_query['.$parameter.']', array_keys($pathRequirements));
                $route->setRequirements(array_diff_key($route->getRequirements(), array_flip($movedKeys)) + $pathRequirements);
            }

            $route->setDefaults(array_diff_key($route->getDefaults(), ['_route_mapping' => true]) + self::filterVariables($variableDefaults, $route));

            self::checkRedirectName($collection, $name, $context);
            $collection->add($name, $route, $priority);
            $redirectRoutes[] = [$name, $route, $context];
        }
    }

    /**
     * @param Route|null $route The route that must have this name: none before adding the redirect route, the redirect route after
     */
    private static function checkRedirectName(RouteCollection $collection, string $name, string $context, ?Route $route = null): void
    {
        if ($route !== $collection->get($name) || null !== $collection->getAlias($name) || array_any($collection->all(), static fn (Route $other) => $name === $other->getDefault('_canonical_route'))) {
            throw new InvalidArgumentException(\sprintf('The route name "%s" of the #[RedirectFrom] attribute on "%s" is already used. Set the "name" argument of the attribute to choose another one.', $name, $context));
        }
    }

    private static function filterVariables(array $parameters, Route $route): array
    {
        return array_intersect_key($parameters, array_flip(self::getVariables($route->getHost().$route->getPath())));
    }

    /**
     * @return list<string>
     */
    private static function getVariables(string $pattern): array
    {
        preg_match_all('#\{!?([\w\x80-\xFF]+)\}#', $pattern, $matches);

        return $matches[1];
    }
}
