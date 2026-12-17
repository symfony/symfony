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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface as ContractsEventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\ListenerIntrospectionInterface;

/**
 * Adds listeners to those of another dispatcher, without mutating it.
 *
 * Use it to give a listener the lifetime of a scope, a console command or a test
 * case for example, when the dispatcher it has to run on is a shared one.
 *
 * The listeners of the wrapped dispatcher are copied over when a listener is added
 * or removed for the same event, so that the two sets interleave by priority. An
 * event no listener was added or removed for here is dispatched by the wrapped
 * dispatcher itself.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class ScopedEventDispatcher extends EventDispatcher
{
    private array $merged = [];

    public function __construct(
        private readonly ContractsEventDispatcherInterface&ListenerIntrospectionInterface $dispatcher,
    ) {
        parent::__construct();
    }

    public function dispatch(object $event, ?string $eventName = null): object
    {
        $eventName ??= $event::class;

        return isset($this->merged[$eventName]) ? parent::dispatch($event, $eventName) : $this->dispatcher->dispatch($event, $eventName);
    }

    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
    {
        $this->merge($eventName);

        parent::addListener($eventName, $listener, $priority);
    }

    public function removeListener(string $eventName, callable|array $listener): void
    {
        $this->merge($eventName);

        parent::removeListener($eventName, $listener);
    }

    public function getListeners(?string $eventName = null): array
    {
        if (null === $eventName) {
            return parent::getListeners() + array_diff_key($this->dispatcher->getListeners(), $this->merged);
        }

        return isset($this->merged[$eventName]) ? parent::getListeners($eventName) : $this->dispatcher->getListeners($eventName);
    }

    public function getListenerPriority(string $eventName, callable|array $listener): ?int
    {
        return isset($this->merged[$eventName]) ? parent::getListenerPriority($eventName, $listener) : $this->dispatcher->getListenerPriority($eventName, $listener);
    }

    public function hasListeners(?string $eventName = null): bool
    {
        if (null === $eventName) {
            return parent::hasListeners() || ($this->merged ? array_diff_key($this->dispatcher->getListeners(), $this->merged) : $this->dispatcher->hasListeners());
        }

        return isset($this->merged[$eventName]) ? parent::hasListeners($eventName) : $this->dispatcher->hasListeners($eventName);
    }

    private function merge(string $eventName): void
    {
        if (isset($this->merged[$eventName])) {
            return;
        }

        $this->merged[$eventName] = true;
        $priority = \PHP_INT_MAX;

        foreach ($this->dispatcher->getListeners($eventName) as $listener) {
            // Capping keeps the order of the wrapped dispatcher when a listener was added twice with different priorities
            $priority = min($priority, $this->dispatcher->getListenerPriority($eventName, $listener) ?? 0);
            parent::addListener($eventName, $listener, $priority);
        }
    }
}
