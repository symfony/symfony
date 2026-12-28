<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection;

use ProxyManager\Proxy\LazyLoadingInterface;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * Resets provided services.
 *
 * @author Alexander M. Turek <me@derrabus.de>
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @final since Symfony 8.2
 */
class ServicesResetter implements ServicesResetterInterface
{
    /**
     * @var array<class-string, \ReflectionClass>
     */
    private static array $reflectors = [];

    /**
     * Services already known to be initialized, by id: an initialized lazy
     * object never becomes uninitialized again, so the lazy check can be
     * skipped for them on subsequent resets.
     *
     * @var array<string, object>
     */
    private array $initializedServices = [];
    private bool $trackInitialized = false;

    /**
     * @param \Traversable<string, object>                                               $resettableServices
     * @param array<string, string|list<string|array{string, bool, 'flag'|'only'|null}>> $resetMethods
     */
    public function __construct(
        private \Traversable $resettableServices,
        private array $resetMethods,
        private ?\WeakMap $resetMap = null,
    ) {
    }

    /**
     * @param bool $shutdown Whether the services are being shut down
     */
    public function reset(bool $shutdown = false): void
    {
        $throwable = null;
        $track = $this->trackInitialized;

        try {
            foreach ($this->resettableServices as $id => $service) {
                $methods = $this->resetMethods[$id];

                // fast path for the shape compiled containers generate for a
                // single, non-optional reset method without shutdown semantics
                if (!isset($methods[1]) && \is_array($method = $methods[0] ?? null) && isset($method[0]) && empty($method[1]) && empty($method[2])) {
                    if (!$track || ($this->initializedServices[$id] ?? null) !== $service) {
                        if ($this->isUninitializedLazyObject($service)) {
                            continue;
                        }
                        if ($track) {
                            $this->initializedServices[$id] = $service;
                        }
                    }

                    try {
                        $service->{$method[0]}();
                    } catch (\Throwable $e) {
                        $throwable ??= $e;
                    }

                    continue;
                }

                $this->resetInstance($service, (array) $methods, $throwable, $shutdown, $id);
            }

            if (null !== $this->resetMap) {
                foreach ($this->resetMap as $service => $methods) {
                    $this->resetInstance($service, $methods, $throwable, $shutdown, null);
                }
            }
        } finally {
            if ($shutdown) {
                $this->resettableServices = new \EmptyIterator();
                $this->resetMethods = [];
                $this->resetMap = null;
                $this->initializedServices = [];
            } else {
                // only pay for tracking initialized services when reset() is
                // called repeatedly, as in worker mode
                $this->trackInitialized = true;
            }
        }

        if (null !== $throwable) {
            throw $throwable;
        }
    }

    /**
     * @param list<string|array{string, bool, 'flag'|'only'|null}> $methods
     */
    private function resetInstance(object $service, array $methods, ?\Throwable &$throwable, bool $shutdown, ?string $id): void
    {
        if (null !== $id) {
            if (!$this->trackInitialized || ($this->initializedServices[$id] ?? null) !== $service) {
                if ($this->isUninitializedLazyObject($service)) {
                    return;
                }
                if ($this->trackInitialized) {
                    $this->initializedServices[$id] = $service;
                }
            }
        } elseif ($this->isUninitializedLazyObject($service)) {
            return;
        }

        foreach ($methods as $resetMethod) {
            if (\is_array($resetMethod)) {
                if (!isset($resetMethod[0])) {
                    // a container compiled by an older 8.2-dev lists the methods as [$method => $onShutdown]
                    $resetMethod = [ltrim(key($resetMethod), '?'), '?' === key($resetMethod)[0], current($resetMethod)];
                }

                [$resetMethod, $optional, $onShutdown] = $resetMethod;

                if (!$shutdown && 'only' === $onShutdown) {
                    continue;
                }
            } else {
                $onShutdown = null;
                if ($optional = '?' === $resetMethod[0]) {
                    $resetMethod = substr($resetMethod, 1);
                }
            }

            if ($optional && !method_exists($service, $resetMethod)) {
                continue;
            }

            try {
                if ($shutdown && 'flag' === $onShutdown) {
                    $service->$resetMethod(true);
                } else {
                    $service->$resetMethod();
                }
            } catch (\Throwable $e) {
                // failing to reset one service should not prevent resetting the remaining ones
                $throwable ??= $e;
            }
        }
    }

    /** @psalm-suppress UndefinedClass */
    private function isUninitializedLazyObject(object $service): bool
    {
        if ($service instanceof LazyObjectInterface && !$service->isLazyObjectInitialized(true)) {
            return true;
        }

        if ($service instanceof LazyLoadingInterface && !$service->isProxyInitialized()) {
            return true;
        }

        return (self::$reflectors[$service::class] ??= new \ReflectionClass($service))->isUninitializedLazyObject($service);
    }
}

if (!class_exists('Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter', false)) {
    class_alias(ServicesResetter::class, 'Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter');
}
