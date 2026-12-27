<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Loader\Configurator\Traits;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * @internal
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
trait PrefixTrait
{
    final protected function addPrefix(RouteCollection $routes, string|array $prefix, bool $trailingSlashOnRoot): void
    {
        if (\is_array($prefix)) {
            foreach ($prefix as $locale => $localePrefix) {
                $prefix[$locale] = trim(trim($localePrefix), '/');
            }
            $aliases = [];
            foreach ($routes->getAliases() as $name => $alias) {
                $aliases[$alias->getId()][$name] = $alias;
            }
            $allRoutes = $routes->all();
            foreach ($allRoutes as $name => $route) {
                if (null === $locale = $route->getDefault('_locale')) {
                    $priority = $routes->getPriority($name) ?? 0;
                    $routes->remove($name);
                    $routeAliases = [];
                    $ids = [$name];
                    while (null !== $id = array_pop($ids)) {
                        foreach ($aliases[$id] ?? [] as $aliasName => $alias) {
                            $routeAliases[$aliasName] = $alias;
                            $ids[] = $aliasName;
                        }
                    }
                    foreach ($prefix as $locale => $localePrefix) {
                        // a localized path has precedence over the path without a locale
                        if ($name !== ($allRoutes[$name.'.'.$locale] ?? null)?->getDefault('_canonical_route')) {
                            $localizedRoute = clone $route;
                            $localizedRoute->setDefault('_locale', $locale);
                            $localizedRoute->setRequirement('_locale', preg_quote($locale));
                            $localizedRoute->setDefault('_canonical_route', $name);
                            $localizedRoute->setPath($localePrefix.(!$trailingSlashOnRoot && '/' === $route->getPath() ? '' : $route->getPath()));
                            $routes->add($name.'.'.$locale, $localizedRoute, $priority);
                        }
                        foreach ($routeAliases as $aliasName => $alias) {
                            $localizedAlias = $routes->addAlias($aliasName.'.'.$locale, $alias->getId().'.'.$locale);

                            if ($alias->isDeprecated()) {
                                $deprecation = $alias->getDeprecation('%alias_id%');
                                $localizedAlias->setDeprecated($deprecation['package'], $deprecation['version'], $deprecation['message']);
                            }
                        }
                    }
                } elseif (!isset($prefix[$locale])) {
                    throw new \InvalidArgumentException(\sprintf('Route "%s" with locale "%s" is missing a corresponding prefix in its parent collection.', $name, $locale));
                } else {
                    $route->setPath($prefix[$locale].(!$trailingSlashOnRoot && '/' === $route->getPath() ? '' : $route->getPath()));
                    $routes->add($name, $route, $routes->getPriority($name) ?? 0);
                }
            }

            return;
        }

        $routes->addPrefix($prefix);
        if (!$trailingSlashOnRoot) {
            $rootPath = (new Route(trim(trim($prefix), '/').'/'))->getPath();
            foreach ($routes->all() as $route) {
                if ($route->getPath() === $rootPath) {
                    $route->setPath(rtrim($rootPath, '/'));
                }
            }
        }
    }
}
