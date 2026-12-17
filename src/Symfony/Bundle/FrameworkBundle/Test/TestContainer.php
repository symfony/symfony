<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Test;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * A special container used in tests. This gives access to both public and
 * private services. The container will not include private services that have
 * been inlined or removed. Private services will be removed when they are not
 * used by other services.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
class TestContainer extends Container
{
    /**
     * @var array<string, list<object>>
     */
    private array $keptState = [];

    /**
     * @param iterable<string, object>    $keptServices The services tagged "kernel.test_state" with "keep", when they are instantiated
     * @param array<string, list<string>> $stateMethods The methods given by the "kernel.test_state" tag, by service id
     */
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly string $privateServicesLocatorId,
        private readonly array $renamedIds = [],
        private readonly array $nonSharedServices = [],
        private readonly iterable $keptServices = [],
        private readonly array $stateMethods = [],
        private readonly array $privateServiceIds = [],
    ) {
    }

    public function compile(): void
    {
        $this->getPublicContainer()->compile();
    }

    public function isCompiled(): bool
    {
        return $this->getPublicContainer()->isCompiled();
    }

    public function getParameterBag(): ParameterBagInterface
    {
        return $this->getPublicContainer()->getParameterBag();
    }

    public function getParameter(string $name): array|bool|string|int|float|\UnitEnum|null
    {
        return $this->getPublicContainer()->getParameter($name);
    }

    public function hasParameter(string $name): bool
    {
        return $this->getPublicContainer()->hasParameter($name);
    }

    public function setParameter(string $name, mixed $value): void
    {
        $this->getPublicContainer()->setParameter($name, $value);
    }

    public function set(string $id, mixed $service): void
    {
        $container = $this->getPublicContainer();
        $renamedId = $this->renamedIds[$id] ?? $id;

        if (isset($this->nonSharedServices[$renamedId])) {
            if (!$service instanceof \Closure) {
                throw new InvalidArgumentException(\sprintf('The "%s" service is non-shared and must be replaced by a closure that should act as a factory.', $id));
            }
            $container->factories[$renamedId] = $container->factories['service_container'][$renamedId] = $service;

            return;
        }

        if (!$this->getPrivateContainer()->has($renamedId)) {
            $container->set($renamedId, $service);
        } elseif (isset($container->privates[$renamedId])) {
            throw new InvalidArgumentException(\sprintf('The "%s" service is already initialized, you cannot replace it.', $id));
        } else {
            $container->privates[$renamedId] = $service;
        }
    }

    public function has(string $id): bool
    {
        return $this->getPublicContainer()->has($id) || $this->getPrivateContainer()->has($id);
    }

    public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
    {
        return $this->getPrivateContainer()->has($id) ? $this->getPrivateContainer()->get($id) : $this->getPublicContainer()->get($id, $invalidBehavior);
    }

    public function initialized(string $id): bool
    {
        $container = $this->getPublicContainer();

        if (!isset($this->privateServiceIds[$id])) {
            return $container->initialized($id);
        }

        $id = $this->privateServiceIds[$id];

        return 'service_container' !== $id && ($container->initialized($id) || isset($container->privates[$id]));
    }

    /**
     * @param bool $shutdown Whether the container is being shut down
     */
    public function reset(/* bool $shutdown = false */): void
    {
        // ignore the call
    }

    public function getServiceIds(): array
    {
        return $this->getPublicContainer()->getServiceIds();
    }

    public function getRemovedIds(): array
    {
        return $this->getPublicContainer()->getRemovedIds();
    }

    /**
     * Keeps a copy of the services tagged "kernel.test_state" with "keep", before the kernel resets them.
     *
     * @return array<string, list<object>> The copies kept so far, by service id
     */
    public function keepState(): array
    {
        foreach ($this->keptServices as $id => $service) {
            $this->keptState[$id][] = clone $service;
        }

        return $this->keptState;
    }

    /**
     * Keeps a copy of the services tagged "kernel.test_state" with "keep" when the services resetter runs, unless the container is being shut down.
     *
     * @param bool $shutdown Whether the container is being shut down
     */
    public function keepStateBeforeReset(bool $shutdown = false): void
    {
        if (!$shutdown) {
            $this->keepState();
        }
    }

    /**
     * Receives the copies kept by the container that the kernel used before it rebooted.
     *
     * @param array<string, list<object>> $state
     */
    public function setKeptState(array $state): void
    {
        $this->keptState = $state;
    }

    /**
     * Returns the copies of a service kept before the kernel reset it, the oldest first.
     *
     * @return list<object>
     */
    public function getKeptState(string $id): array
    {
        return $this->keptState[$id] ?? [];
    }

    /**
     * Calls the methods given by the "kernel.test_state" tag, so that the next test starts from a clean state.
     */
    public function resetState(): void
    {
        foreach ($this->stateMethods as $id => $methods) {
            if (!$this->has($id)) {
                continue;
            }

            $service = $this->get($id);

            foreach ($methods as $method) {
                $service->$method();
            }
        }
    }

    private function getPublicContainer(): Container
    {
        return $this->kernel->getContainer() ?? throw new \LogicException('Cannot access the container on a non-booted kernel. Did you forget to boot it?');
    }

    private function getPrivateContainer(): ContainerInterface
    {
        return $this->getPublicContainer()->get($this->privateServicesLocatorId);
    }
}
