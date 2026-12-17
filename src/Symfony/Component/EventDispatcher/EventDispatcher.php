<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\EventDispatcher;

use Psr\EventDispatcher\StoppableEventInterface;
use Symfony\Component\EventDispatcher\Debug\WrappedListener;

/**
 * The EventDispatcherInterface is the central point of Symfony's event listener system.
 *
 * Listeners are registered on the manager and events are dispatched through the
 * manager.
 *
 * @author Guilherme Blanco <guilhermeblanco@hotmail.com>
 * @author Jonathan Wage <jonwage@gmail.com>
 * @author Roman Borschel <roman@code-factory.org>
 * @author Bernhard Schussek <bschussek@gmail.com>
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Jordi Boggiano <j.boggiano@seld.be>
 * @author Jordan Alliot <jordan.alliot@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
class EventDispatcher implements EventDispatcherInterface
{
    private array $listeners = [];
    /** @var array<string, list<callable>> */
    private array $sorted = [];
    /** @var array<string, list<WrappedListener|\Closure>|WrappedListener|\Closure> */
    private array $optimized;
    /** @var array<string, \WeakMap<object, array<string, bool>>> */
    private array $removedListeners = [];

    public function __construct()
    {
        if (__CLASS__ === static::class) {
            $this->optimized = [];
        }
    }

    public function dispatch(object $event, ?string $eventName = null): object
    {
        $eventName ??= $event::class;

        if (isset($this->optimized)) {
            $listeners = $this->optimized[$eventName] ?? (empty($this->listeners[$eventName]) ? [] : $this->optimizeListeners($eventName));
        } else {
            $listeners = $this->getListeners($eventName);
        }

        if ($listeners) {
            if (\is_array($listeners)) {
                $this->callListeners($listeners, $eventName, $event);
            } elseif (!$event instanceof StoppableEventInterface || !$event->isPropagationStopped()) {
                $listeners($event, $eventName, $this);
            }
        }

        return $event;
    }

    public function getListeners(?string $eventName = null): array
    {
        if (null !== $eventName) {
            if (empty($this->listeners[$eventName])) {
                return [];
            }

            if (!isset($this->sorted[$eventName])) {
                $this->sortListeners($eventName);
            }

            return $this->sorted[$eventName];
        }

        foreach ($this->listeners as $eventName => $eventListeners) {
            if (!isset($this->sorted[$eventName])) {
                $this->sortListeners($eventName);
            }
        }

        return array_filter($this->sorted);
    }

    public function getListenerPriority(string $eventName, callable|array $listener): ?int
    {
        if (empty($this->listeners[$eventName])) {
            return null;
        }

        if (isset($this->removedListeners[$eventName])) {
            $this->sortListeners($eventName);
        }

        if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
            $listener[0] = $listener[0]();
            $listener[1] ??= '__invoke';
        }

        foreach ($this->listeners[$eventName] as $priority => &$listeners) {
            foreach ($listeners as &$v) {
                // Lazy listeners are arrays, they can never match a non-array listener
                if (\is_array($listener) && $v !== $listener && \is_array($v) && isset($v[0]) && $v[0] instanceof \Closure && 2 >= \count($v)) {
                    $v[0] = $v[0]();
                    $v[1] ??= '__invoke';
                }
                if ($v === $listener || ($listener instanceof \Closure && $v == $listener)) {
                    return $priority;
                }
            }
        }

        return null;
    }

    public function hasListeners(?string $eventName = null): bool
    {
        if (null !== $eventName) {
            if (empty($this->listeners[$eventName])) {
                return false;
            }

            if (isset($this->removedListeners[$eventName])) {
                $this->sortListeners($eventName);
            }

            return !empty($this->listeners[$eventName]);
        }

        foreach (array_keys($this->listeners) as $eventName) {
            if ($this->hasListeners($eventName)) {
                return true;
            }
        }

        return false;
    }

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
    {
        $this->listeners[$eventName][$priority][] = $listener;
        unset($this->sorted[$eventName], $this->optimized[$eventName]);
    }

    public function removeListener(string $eventName, callable|array $listener): void
    {
        if (empty($this->listeners[$eventName])) {
            return;
        }

        if (($isArray = \is_array($listener) && isset($listener[0]) && 2 >= \count($listener)) && $listener[0] instanceof \Closure) {
            $listener[0] = $listener[0]();
            $listener[1] ??= '__invoke';
        }

        $lazy = false;

        foreach ($this->listeners[$eventName] as $priority => &$listeners) {
            foreach ($listeners as $k => &$v) {
                if (\is_array($v) && isset($v[0]) && $v[0] instanceof \Closure && 2 >= \count($v)) {
                    // Comparing would require initializing the listener, defer instead
                    $lazy = true;
                    continue;
                }
                if ($v === $listener || ($listener instanceof \Closure && $v == $listener)) {
                    unset($listeners[$k], $this->sorted[$eventName], $this->optimized[$eventName]);
                }
            }

            if (!$listeners) {
                unset($this->listeners[$eventName][$priority]);
            }
        }

        if ($lazy && $isArray && \is_object($listener[0])) {
            // The listener might be one of the services that are not initialized yet.
            // Defer the removal to the moment they are instantiated anyway.
            $removedListeners = $this->removedListeners[$eventName] ??= new \WeakMap();
            $methods = $removedListeners[$listener[0]] ?? [];
            $methods[\is_string($listener[1] ?? null) ? $listener[1] : '__invoke'] = true;
            $removedListeners[$listener[0]] = $methods;
        }
    }

    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        foreach ($subscriber->getSubscribedEvents() as $eventName => $params) {
            if (\is_string($params)) {
                $this->addListener($eventName, [$subscriber, $params]);
            } elseif (isset($params['method'])) {
                $this->addListener($eventName, [$subscriber, $params['method']], $params['priority'] ?? self::getDefaultPriority($subscriber, $eventName, $params));
            } elseif (\is_string($params[0])) {
                $this->addListener($eventName, [$subscriber, $params[0]], $params[1] ?? 0);
            } else {
                foreach ($params as $listener) {
                    $this->addListener($eventName, [$subscriber, $listener['method'] ?? $listener[0]], $listener['priority'] ?? $listener[1] ?? self::getDefaultPriority($subscriber, $eventName, $listener));
                }
            }
        }
    }

    public function removeSubscriber(EventSubscriberInterface $subscriber): void
    {
        foreach ($subscriber->getSubscribedEvents() as $eventName => $params) {
            if (\is_array($params) && !isset($params['method']) && \is_array($params[0])) {
                foreach ($params as $listener) {
                    $this->removeListener($eventName, [$subscriber, $listener['method'] ?? $listener[0]]);
                }
            } else {
                $this->removeListener($eventName, [$subscriber, \is_string($params) ? $params : ($params['method'] ?? $params[0])]);
            }
        }
    }

    /**
     * Triggers the listeners of an event.
     *
     * This method can be overridden to add functionality that is executed
     * for each listener.
     *
     * @param callable[] $listeners The event listeners
     * @param string     $eventName The name of the event to dispatch
     * @param object     $event     The event object to pass to the event handlers/listeners
     */
    protected function callListeners(iterable $listeners, string $eventName, object $event): void
    {
        $stoppable = $event instanceof StoppableEventInterface;

        foreach ($listeners as $listener) {
            if ($stoppable && $event->isPropagationStopped()) {
                break;
            }
            $listener($event, $eventName, $this);
        }
    }

    /**
     * Sorts the internal list of listeners for the given event by priority.
     */
    /**
     * Rejects "before"/"after" keys when no priority is declared, since the dispatcher would otherwise ignore them and use 0.
     */
    private static function getDefaultPriority(EventSubscriberInterface $subscriber, string $eventName, array $params): int
    {
        if ((array) ($params['before'] ?? []) || (array) ($params['after'] ?? [])) {
            throw new \LogicException(\sprintf('The "before"/"after" keys of "%s::getSubscribedEvents()" for event "%s" need a "priority" when the subscriber is added with "addSubscriber()": they only apply to subscribers registered as services.', get_debug_type($subscriber), $eventName));
        }

        return 0;
    }

    private function sortListeners(string $eventName): void
    {
        $removedListeners = $this->removedListeners[$eventName] ?? null;
        unset($this->removedListeners[$eventName]);

        do {
            krsort($this->listeners[$eventName]);
            // Initializing a lazy listener can add listeners for the same event.
            // That unsets $this->sorted[$eventName], which is the signal to sort again.
            $this->sorted[$eventName] = [];
            $sorted = [];

            foreach ($this->listeners[$eventName] as $priority => &$listeners) {
                foreach ($listeners as $k => &$listener) {
                    if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
                        $listener[0] = $listener[0]();
                        $listener[1] ??= '__invoke';

                        if (isset($removedListeners[$listener[0]][$listener[1]])) {
                            unset($listeners[$k]);
                            continue;
                        }
                    }
                    $sorted[] = $listener;
                }

                if (!$listeners) {
                    unset($this->listeners[$eventName][$priority]);
                }
            }
            unset($listeners, $listener);
        } while (!isset($this->sorted[$eventName]));

        $this->sorted[$eventName] = $sorted;
    }

    /**
     * Optimizes the internal list of listeners for the given event by priority.
     */
    private function optimizeListeners(string $eventName): array|\Closure|WrappedListener
    {
        if (isset($this->removedListeners[$eventName])) {
            $this->sortListeners($eventName);
        }

        krsort($this->listeners[$eventName]);
        $this->optimized[$eventName] = [];

        foreach ($this->listeners[$eventName] as &$listeners) {
            foreach ($listeners as &$listener) {
                if (\is_array($listener) && isset($listener[0]) && $listener[0] instanceof \Closure && 2 >= \count($listener)) {
                    $closure = &$this->optimized[$eventName][];
                    $closure = static function (...$args) use (&$listener, &$closure): void {
                        if ($listener[0] instanceof \Closure) {
                            $listener[0] = $listener[0]();
                            $listener[1] ??= '__invoke';
                        }
                        ($closure = $listener(...))(...$args);
                    };
                } else {
                    $this->optimized[$eventName][] = $listener instanceof WrappedListener ? $listener : $listener(...);
                }
            }
        }

        if (1 === \count($this->optimized[$eventName])) {
            $this->optimized[$eventName] = &$this->optimized[$eventName][0];
        }

        return $this->optimized[$eventName];
    }
}
