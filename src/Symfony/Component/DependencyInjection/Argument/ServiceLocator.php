<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Argument;

use Symfony\Component\DependencyInjection\ServiceLocator as BaseServiceLocator;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
class ServiceLocator extends BaseServiceLocator
{
    public function __construct(
        private \Closure $factory,
        private array $serviceMap,
        private ?array $serviceTypes = null,
    ) {
        parent::__construct($serviceMap);
    }

    public function get(string $id): mixed
    {
        if (!$map = $this->serviceMap[$id] ?? []) {
            return parent::get($id);
        }

        if (1 === \count($map)) {
            return $map[0];
        }

        $service = ($this->factory)(...$map);

        // shared services don't change once they're created, except the synthetic ones, which have a fifth item
        if (null !== $service && isset($map[2]) && false !== $map[0] && !isset($map[4])) {
            $this->serviceMap[$id] = [$service];
        }

        return $service;
    }

    public function getProvidedServices(): array
    {
        return $this->serviceTypes ??= \array_map(static fn () => '?', $this->serviceMap);
    }
}
